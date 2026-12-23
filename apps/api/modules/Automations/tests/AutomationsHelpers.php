<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Automations\Application\AutomationTick;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Domain\Template;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;

/** A workspace with a connected Fake number and approved utility and marketing templates. */
function autoWorkspace(string $name = 'Auto Store'): array
{
    $owner = ownerWithWorkspace($name);
    $fake = app(FakeWhatsApp::class);
    $fake->templates['order_update'] = new Template('order_update', 'ar', 'APPROVED', 'UTILITY', [['type' => 'BODY', 'text' => 'Hi {{1}}, order {{2}}']]);
    $fake->templates['come_back'] = new Template('come_back', 'ar', 'APPROVED', 'MARKETING', [['type' => 'BODY', 'text' => 'We miss you {{1}}']]);
    $pnid = 'PNID-AU'.substr(md5($owner['workspace']), 0, 6);
    $number = inWs($owner['workspace'], fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, $pnid, ['api_key' => 'k']));

    return [...$owner, 'ws' => $owner['workspace'], 'number' => $number];
}

/** A customer message through the real webhook intake. */
function autoWrites(WhatsAppNumber $number, string $from, string $text, ?string $id = null): void
{
    deliver($number, CloudApi::wrap($number->external_id, [
        'contacts' => [['profile' => ['name' => 'Mona Ali'], 'wa_id' => $from]],
        'messages' => [['from' => $from, 'id' => $id ?? 'wamid.'.bin2hex(random_bytes(6)), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
    ]));
}

/** @param array<string, mixed> $definition */
function autoCreate(array $headers, array $definition, string $name = 'Rule', array $extra = []): TestResponse
{
    return inboxAs($headers)->postJson('/v1/automations', ['name' => $name, 'definition' => $definition, ...$extra]);
}

/** Creates and publishes; returns the automation id. @param array<string, mixed> $definition */
function autoLive(array $headers, array $definition, string $name = 'Rule', array $extra = []): string
{
    $id = (string) autoCreate($headers, $definition, $name, $extra)->assertCreated()->json('data.id');
    inboxAs($headers)->postJson("/v1/automations/{$id}/publish")->assertOk();

    return $id;
}

/** Outbound messages to a phone, oldest first, with the decoded Cloud API body. @return list<array<string, mixed>> */
function autoSent(string $ws, string $phone): array
{
    return inWs($ws, fn (): array => DB::table('whatsapp_messages')->where('direction', 'out')->where('contact_phone', $phone)
        ->orderBy('created_at')->orderBy('id')->get()->map(fn (object $m): array => ['body' => json_decode((string) $m->body, true), 'automatic' => (bool) $m->automatic, 'status' => $m->status])->all());
}

/** @return list<object> */
function autoRuns(string $ws, ?string $automationId = null): array
{
    return inWs($ws, fn (): array => DB::table('automations_runs')->when($automationId !== null, fn ($q) => $q->where('automation_id', $automationId))
        ->orderBy('id')->get()->all());
}

/** @return list<object> */
function autoSteps(string $ws, string $runId): array
{
    return inWs($ws, fn (): array => DB::table('automations_run_steps')->where('run_id', $runId)->orderBy('created_at')->orderBy('id')->get()->all());
}

/**
 * What automations:tick does on the workspace's shard. Its owner connection can't see the test's uncommitted rows, so
 * the workspace's own connection reads as the owner for a moment (inside the test's transaction), then works as the app.
 */
function autoTick(string $ws): void
{
    $db = shardOf($ws);
    $appRole = (string) config('database.connections.pgsql.role');
    $db->statement('set role "'.$db->scalar('select session_user').'"');
    $tick = app(AutomationTick::class);
    $due = $tick->dueRuns($db, 100);
    $scheduled = $tick->scheduledAutomations($db);
    $db->statement('set role "'.$appRole.'"');
    foreach ($due as $workspaceId => $ids) {
        $tick->wake($workspaceId, $ids);
    }
    foreach ($scheduled as $workspaceId => $ids) {
        $tick->runScheduled($workspaceId, $ids);
    }
}
