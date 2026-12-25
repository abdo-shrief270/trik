<?php

declare(strict_types=1);

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\ApplyEarlyStatuses;
use Modules\WhatsApp\Application\Jobs\ProcessWebhookEvents;
use Modules\WhatsApp\Application\WebhookBatchProcessor;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WebhookEvent;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;

/*
 * The sweeper works across workspaces on the owner connection, so its fixtures are committed
 * through that connection (the test's own transaction is invisible to it) and removed afterwards.
 */
beforeEach(function (): void {
    $o = DB::connection('owner');
    $this->ids = ['user' => (string) Str::uuid7(), 'ws' => (string) Str::uuid7(), 'number' => (string) Str::uuid7()];
    $o->table('users')->insert(['id' => $this->ids['user'], 'name' => 'Sweep', 'email' => $this->ids['user'].'@probe.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    $this->ids['org'] = (string) Str::uuid7();
    $o->table('workspaces_organizations')->insert(['id' => $this->ids['org'], 'name' => 'Sweep', 'created_at' => now(), 'updated_at' => now()]);
    $o->table('workspaces')->insert(['id' => $this->ids['ws'], 'organization_id' => $this->ids['org'], 'name' => 'Sweep', 'slug' => 'sweep-'.$this->ids['ws'], 'created_at' => now(), 'updated_at' => now()]);
    $o->table('whatsapp_numbers')->insert(['id' => $this->ids['number'], 'workspace_id' => $this->ids['ws'], 'provider' => 'fake', 'external_id' => 'sweep-'.$this->ids['number'], 'credentials' => encrypt([]), 'created_at' => now(), 'updated_at' => now()]);
});

afterEach(function (): void {
    DB::connection('owner')->table('workspaces')->where('id', $this->ids['ws'])->delete(); // cascades
    DB::connection('owner')->table('workspaces_organizations')->where('id', $this->ids['org'])->delete();
    DB::connection('owner')->table('users')->where('id', $this->ids['user'])->delete();
});

it('wakes the drain job for deliveries that were stored but never queued', function (): void {
    Queue::fake();
    DB::connection('owner')->table('whatsapp_webhook_events')->insert([
        'id' => (string) Str::uuid7(), 'workspace_id' => $this->ids['ws'], 'number_id' => $this->ids['number'],
        'provider' => 'fake', 'payload' => '{}', 'created_at' => now()->subMinutes(5),
    ]);

    $this->artisan('whatsapp:sweep')->assertSuccessful();

    Queue::assertPushed(ProcessWebhookEvents::class, fn (ProcessWebhookEvents $job) => $job->workspaceId === $this->ids['ws']);
});

it('has statuses that came before their message applied, and forgets them after a day', function (): void {
    Queue::fake();
    $row = fn (string $wamid, int $hours): array => ['id' => (string) Str::uuid7(), 'workspace_id' => $this->ids['ws'], 'number_id' => $this->ids['number'], 'provider_message_id' => $wamid,
        'statuses' => json_encode(['sent' => now()->toIso8601String()]), 'created_at' => now()->subHours($hours)];
    DB::connection('owner')->table('whatsapp_early_statuses')->insert([$row('wamid.A', 0), $row('wamid.B', 1), $row('wamid.C', 25)]);

    $this->artisan('whatsapp:sweep')->assertSuccessful();

    Queue::assertPushed(ApplyEarlyStatuses::class, 1);
    Queue::assertPushed(ApplyEarlyStatuses::class, fn (ApplyEarlyStatuses $job): bool => $job->workspaceId === $this->ids['ws'] && $job->all);
    expect(DB::connection('owner')->table('whatsapp_early_statuses')->where('workspace_id', $this->ids['ws'])->orderBy('provider_message_id')->pluck('provider_message_id')->all())->toBe(['wamid.A', 'wamid.B']);
});

it('never takes a kept status that another worker is applying', function (): void {
    $o = DB::connection('owner');
    foreach (['wamid.A', 'wamid.B'] as $wamid) {
        $o->table('whatsapp_messages')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $this->ids['ws'], 'number_id' => $this->ids['number'], 'direction' => 'out', 'contact_phone' => '201012345678',
            'type' => 'text', 'body' => '{}', 'status' => 'sent', 'provider_message_id' => $wamid, 'created_at' => now()]);
        $o->table('whatsapp_early_statuses')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $this->ids['ws'], 'number_id' => $this->ids['number'], 'provider_message_id' => $wamid,
            'statuses' => json_encode(['delivered' => now()->toIso8601String()])]);
    }
    $o->beginTransaction();
    $o->select("select 1 from whatsapp_early_statuses where provider_message_id = 'wamid.A' and workspace_id = ? for update", [$this->ids['ws']]);
    try {
        $batch = app(TenantContext::class)->run($this->ids['ws'], fn (): array => DB::transaction(function (): array {
            $batch = app(WebhookBatchProcessor::class)->processEarly($this->ids['ws'], 10);
            DB::rollBack(); // the fixtures are removed through the other connection: hold no row of theirs
            DB::beginTransaction();

            return $batch;
        }));
    } finally {
        $o->rollBack();
    }

    expect($batch['taken'])->toBe(1)->and(array_map(fn (object $e): string => $e->providerMessageId, $batch['events']))->toBe(['wamid.B']);
});

it('marks messages that were never sent as failed instead of sending them late', function (): void {
    $id = (string) Str::uuid7();
    DB::connection('owner')->table('whatsapp_messages')->insert([
        'id' => $id, 'workspace_id' => $this->ids['ws'], 'number_id' => $this->ids['number'], 'direction' => 'out',
        'contact_phone' => '201012345678', 'type' => 'text', 'body' => '{}', 'status' => 'queued',
        'created_at' => now()->subHours(3), 'updated_at' => now()->subHours(3),
    ]);

    $this->artisan('whatsapp:sweep')->assertSuccessful();

    $row = DB::connection('owner')->table('whatsapp_messages')->where('id', $id)->first();
    expect($row->status)->toBe('failed')->and(json_decode($row->error, true)['code'])->toBe('dispatch-lost');
});

it('marks broadcast sends stuck past the broadcast window as failed, and moves the broadcast\'s counters', function (): void {
    $id = (string) Str::uuid7();
    $broadcast = (string) Str::uuid7();
    DB::connection('owner')->table('whatsapp_broadcast_sends')->insert([
        'id' => $id, 'workspace_id' => $this->ids['ws'], 'number_id' => $this->ids['number'], 'broadcast_id' => $broadcast,
        'contact_phone' => '201012345678', 'template' => 'sale', 'status' => 'queued',
        'created_at' => now()->subHours(14), 'updated_at' => now()->subHours(14),
    ]);
    DB::connection('owner')->table('whatsapp_broadcast_stats')->insert([
        'broadcast_id' => $broadcast, 'workspace_id' => $this->ids['ws'], 'number_id' => $this->ids['number'], 'queued' => 1, 'sent' => 4,
    ]);

    $this->artisan('whatsapp:sweep')->assertSuccessful()->expectsOutputToContain('1 messages marked failed');

    expect(DB::connection('owner')->table('whatsapp_broadcast_sends')->where('id', $id)->value('status'))->toBe('failed')
        ->and((array) DB::connection('owner')->table('whatsapp_broadcast_stats')->where('broadcast_id', $broadcast)->first(['queued', 'sent', 'failed']))
        ->toEqual(['queued' => 0, 'sent' => 4, 'failed' => 1]);
});

it('still answers 200 when the queue is down, because the delivery is stored', function (): void {
    $owner = ownerWithWorkspace();
    $number = app(TenantContext::class)->run($owner['workspace'], fn () => app(ConnectNumber::class)
        ->handle(Provider::Fake, 'down-1', ['api_key' => 'k']));
    config(['queue.default' => 'broken']);
    config(['queue.connections.broken' => ['driver' => 'redis', 'connection' => 'missing', 'queue' => 'default']]);

    $this->withHeader('X-Trik-Webhook-Secret', $number->webhookSecret())
        ->postJson("/webhooks/whatsapp/fake/{$number->id}", CloudApi::inboundText())
        ->assertOk();

    expect(app(TenantContext::class)->run($owner['workspace'], fn () => WebhookEvent::query()->count()))->toBe(1);
});
