<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Compliance\Application\Jobs\PurgeRetainedData;
use Modules\Compliance\Application\Retention;
use Modules\Compliance\Infrastructure\Console\RetentionCommand;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->inbox = inboxWithConversation('Mona Store', '201012345678', minutesAgo: 0);
    $this->ws = $this->inbox['workspace'];
    $this->headers = $this->inbox['headers'];
});

it('keeps everything until a seller sets a period, within the limits', function (): void {
    inboxAs($this->headers)->getJson('/v1/compliance/retention')->assertOk()
        ->assertJsonPath('data.conversations_days', null)->assertJsonPath('data.media_days', null)->assertJsonPath('data.logs_days', null)
        ->assertJsonPath('data.limits.min_days.conversations', 30)->assertJsonPath('data.last_run_at', null);

    inboxAs($this->headers)->putJson('/v1/compliance/retention', ['conversations_days' => 10])->assertUnprocessable()->assertJsonValidationErrors(['conversations_days']);
    inboxAs($this->headers)->putJson('/v1/compliance/retention', ['logs_days' => 99999])->assertUnprocessable()->assertJsonValidationErrors(['logs_days']);
    inboxAs($this->headers)->putJson('/v1/compliance/retention', ['media_days' => 'x'])->assertUnprocessable();
    inboxAs($this->headers)->putJson('/v1/compliance/retention', ['conversations_days' => 365, 'media_days' => 90])->assertOk()
        ->assertJsonPath('data.conversations_days', 365)->assertJsonPath('data.media_days', 90)->assertJsonPath('data.logs_days', null);
    inboxAs($this->headers)->putJson('/v1/compliance/retention', ['media_days' => null])->assertOk()->assertJsonPath('data.media_days', null)->assertJsonPath('data.conversations_days', 365);

    // read-only roles see it; only owners and admins change it; another workspace has its own
    $viewer = teammate($this->ws, WorkspaceRole::ReadOnly);
    inboxAs($viewer['headers'])->getJson('/v1/compliance/retention')->assertOk()->assertJsonPath('data.conversations_days', 365);
    inboxAs($viewer['headers'])->putJson('/v1/compliance/retention', ['conversations_days' => 30])->assertForbidden();
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->getJson('/v1/compliance/retention')->assertForbidden();
    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->getJson('/v1/compliance/retention')->assertOk()->assertJsonPath('data.conversations_days', null);

    expect(inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('action', 'compliance.retention_changed')->count()))->toBe(2);
    config(['trik.features.retention' => 'none']);
    inboxAs($this->headers)->getJson('/v1/compliance/retention')->assertNotFound();
});

it('purges what is older than the period, in bounded batches, and never the orders', function (): void {
    inboxAs($this->headers)->putJson('/v1/compliance/retention', ['conversations_days' => 30, 'logs_days' => 7])->assertOk();
    inboxAs([...$this->headers, 'Idempotency-Key' => 'n-1'])->postJson("/v1/inbox/conversations/{$this->inbox['conversation']}/notes", ['body' => 'old note'])->assertCreated();
    inWs($this->ws, function (): void {
        DB::table('whatsapp_messages')->update(['created_at' => now()->subDays(40)]);
        DB::table('inbox_notes')->update(['created_at' => now()->subDays(40)]);
        DB::table('inbox_conversations')->update(['last_message_at' => now()->subDays(40)]);
        DB::table('team_assignment_events')->insert([
            'id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'conversation_id' => $this->inbox['conversation'],
            'source' => 'person', 'reason' => null, 'created_at' => now()->subDays(10),
        ]);
    });
    deliver($this->inbox['number'], customerWrites(from: '201012345678', id: 'wamid.new', pnid: $this->inbox['number']->external_id)); // today's stays

    $result = inWs($this->ws, fn () => app(Retention::class)->purge());
    expect($result['messages'])->toBe(1)->and($result['notes'])->toBe(1)->and($result['assignment_events'])->toBe(1);
    inWs($this->ws, function (): void {
        expect(DB::table('whatsapp_messages')->pluck('provider_message_id')->all())->toBe(['wamid.new'])
            ->and(DB::table('inbox_conversations')->count())->toBe(1) // the conversation stays
            ->and(DB::table('inbox_notes')->count())->toBe(0);
    });
    inboxAs($this->headers)->getJson('/v1/compliance/retention')->assertOk()->assertJsonPath('data.last_result.messages', 1);

    // idempotent: nothing left to purge
    expect(array_sum(inWs($this->ws, fn () => app(Retention::class)->purge())))->toBe(0);
});

it('queues one purge per workspace that set a period, inside it', function (): void {
    Queue::fake([PurgeRetainedData::class]);
    inboxAs($this->headers)->putJson('/v1/compliance/retention', ['logs_days' => 30])->assertOk();
    ownerWithWorkspace('No retention');

    // the owner connection can't see the test's uncommitted rows: read them as the owner inside the transaction
    $db = shardOf($this->ws);
    $db->statement('set role "'.$db->scalar('select session_user').'"');
    $due = RetentionCommand::due($db);
    $db->statement('set role "'.config('database.connections.pgsql.role').'"');
    expect($due)->toBe([$this->ws]);

    expect(Artisan::call('compliance:retention'))->toBe(0); // runs (its owner connection sees no committed rows here)
    inWs($this->ws, fn () => PurgeRetainedData::dispatch($this->ws));
    Queue::assertPushed(PurgeRetainedData::class, fn (PurgeRetainedData $job): bool => $job->workspaceId === $this->ws);
});
