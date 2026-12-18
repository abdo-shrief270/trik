<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Channels\Application\Jobs\SendChannelMessage;
use Modules\Channels\Infrastructure\Models\ChannelMessage;
use Modules\Channels\Infrastructure\Models\Identity;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once dirname(__DIR__).'/ChannelsHelpers.php';

/* Review fixes of WP26: connect sessions bound to their member, customer merges and channel people, the migration. */
beforeEach(function (): void {
    config(['channels.meta.app_secret' => WP26_SECRET, 'channels.meta.client' => 'fake', 'channels.meta.app_id' => '123456', 'channels.meta.login_config_id' => 'cfg-1']);
    app()->instance(Realtime::class, new RecordingRealtime);
});

/** A WhatsApp customer's workspace with a Messenger person writing to its Page. */
function wp26MixedInbox(): array
{
    $inbox = inboxWithConversation(from: '201012345678');
    $ws = $inbox['workspace'];
    wp26Account($ws, 'messenger', '1001');
    wp26Deliver(wp26Message('1001', '7001', 'hello from messenger', 'm_'.Str::random(8)))->assertOk();
    $identity = (string) inWs($ws, fn () => DB::table('channels_identities')->value('id'));
    $conversation = (string) inWs($ws, fn () => DB::table('inbox_conversations')->where('identity_id', $identity)->value('id'));

    return [...$inbox, 'identity' => $identity, 'channel_conversation' => $conversation];
}

it('lets only the member who started a Facebook login finish it', function (): void {
    $owner = ownerWithWorkspace();
    $admin = teammate($owner['workspace'], WorkspaceRole::Admin);
    $session = inboxAs($owner['headers'])->postJson('/v1/channels/meta/connect')->assertCreated()->json('data');

    // another manager of the same workspace, even holding the state, gets the same 404 as a stranger
    inboxAs($admin['headers'])->postJson("/v1/channels/meta/connect/{$session['id']}/authorize", ['state' => $session['state'], 'code' => 'fake-code-1'])
        ->assertNotFound();
    $pages = inboxAs($owner['headers'])->postJson("/v1/channels/meta/connect/{$session['id']}/authorize", ['state' => $session['state'], 'code' => 'fake-code-1'])
        ->assertOk()->json('data.pages');
    inboxAs($admin['headers'])->postJson("/v1/channels/meta/connect/{$session['id']}/accounts", ['state' => $session['state'], 'page_id' => $pages[0]['id'], 'channels' => ['messenger']])
        ->assertNotFound();
    expect(inWs($owner['workspace'], fn (): int => DB::table('channels_accounts')->count()))->toBe(0);

    inboxAs($owner['headers'])->postJson("/v1/channels/meta/connect/{$session['id']}/accounts", ['state' => $session['state'], 'page_id' => $pages[0]['id'], 'channels' => ['messenger']])
        ->assertCreated();
});

it('refuses to merge a Messenger conversation as a customer (422, not a 500)', function (): void {
    $m = wp26MixedInbox();

    foreach ([[$m['conversation'], $m['channel_conversation']], [$m['channel_conversation'], $m['conversation']]] as [$into, $from]) {
        inboxAs($m['headers'])->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/v1/inbox/conversations/{$into}/merge", ['conversation_id' => $from])
            ->assertUnprocessable()->assertJsonValidationErrors('conversation_id');
    }
});

it('moves the people linked or suggested to a customer with a merge, and back with its undo', function (): void {
    $m = wp26MixedInbox();
    $ws = $m['workspace'];
    $target = (string) inWs($ws, fn () => DB::table('contacts_contacts')->where('phone', '201012345678')->value('id'));
    deliver($m['number'], customerWrites(from: '201155556666', text: 'second phone', id: 'wamid.'.Str::random(10), pnid: $m['number']->external_id));
    $source = (string) inWs($ws, fn () => DB::table('contacts_contacts')->where('phone', '201155556666')->value('id'));
    inboxAs($m['headers'])->putJson("/v1/channels/identities/{$m['identity']}/contact", ['contact_id' => $source])->assertOk();
    // a second person only suggested for the source customer (a WhatsApp hand-off)
    $suggested = (string) Str::uuid7();
    inWs($ws, fn () => DB::table('channels_identities')->insert(['id' => $suggested, 'workspace_id' => $ws,
        'account_id' => DB::table('channels_accounts')->value('id'), 'channel' => 'messenger', 'external_id' => '7002',
        'suggested_contact_id' => $source, 'created_at' => now(), 'updated_at' => now()]));

    $merge = inboxAs($m['headers'])->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/v1/contacts/{$target}/merge", ['source_id' => $source])->assertCreated()->json('data');

    expect(inWs($ws, fn () => DB::table('channels_identities')->where('id', $m['identity'])->value('contact_id')))->toBe($target)
        ->and(inWs($ws, fn () => DB::table('channels_identities')->where('id', $suggested)->value('suggested_contact_id')))->toBe($target);
    // the Messenger conversation now shows the merged customer, and stays its own conversation
    $list = inboxAs($m['headers'])->getJson('/v1/inbox/conversations?channel=messenger')->assertOk()->json('data');
    expect($list)->toHaveCount(1)->and($list[0]['contact']['id'])->toBe($target);

    inboxAs($m['headers'])->postJson("/v1/crm/merges/{$merge['id']}/undo")->assertNoContent();
    expect(inWs($ws, fn () => DB::table('channels_identities')->where('id', $m['identity'])->value('contact_id')))->toBe($source)
        ->and(inWs($ws, fn () => DB::table('channels_identities')->where('id', $suggested)->value('suggested_contact_id')))->toBe($source);
});

it('adds the channel without blocking writes: constraints validated, the identity index built concurrently and valid', function (): void {
    $c = DB::select("select conname, convalidated from pg_constraint where conrelid = 'inbox_conversations'::regclass and conname in ('inbox_conversations_channel_check', 'inbox_conversations_identity_id_fkey') order by conname");
    expect(array_map(fn ($r) => [$r->conname, (bool) $r->convalidated], $c))->toBe([['inbox_conversations_channel_check', true], ['inbox_conversations_identity_id_fkey', true]]);
    $index = DB::selectOne("select i.indisvalid, i.indisunique from pg_index i where i.indexrelid = to_regclass('public.inbox_conversations_identity_idx')");
    expect($index)->not->toBeNull()->and((bool) $index->indisvalid)->toBeTrue()->and((bool) $index->indisunique)->toBeTrue();

    $migrations = glob(base_path('modules/Inbox/database/migrations/2026_12_30_004*.php')) ?: [];
    foreach ($migrations as $file) {
        expect((require $file)->withinTransaction)->toBeFalse();
    }
    expect($migrations)->toHaveCount(2);
});

it('never sends a message twice when Meta took it but did not answer, and retries only what never reached Meta', function (string $error, string $code): void {
    config(['channels.meta.client' => 'graph', 'channels.meta.graph_url' => 'https://graph.test', 'channels.meta.app_secret' => 'app-secret']);
    Http::fake(['graph.test/*' => fn () => throw new ConnectionException($error)]);
    $owner = ownerWithWorkspace();
    $account = wp26Account($owner['workspace']);
    $message = inWs($owner['workspace'], function () use ($account): string {
        $identity = Identity::query()->create(['account_id' => $account->id, 'channel' => 'messenger', 'external_id' => '7001']);

        return ChannelMessage::query()->create(['account_id' => $account->id, 'identity_id' => $identity->id, 'channel' => 'messenger',
            'direction' => 'out', 'type' => 'text', 'body' => ['text' => 'x'], 'status' => 'queued', 'created_at' => now()])->id;
    });

    try {
        inWs($owner['workspace'], fn () => app()->call([new SendChannelMessage($message, $owner['workspace']), 'handle']));
    } catch (Throwable) {
        // released for a retry outside a worker
    }

    expect(inWs($owner['workspace'], fn () => DB::table('channels_messages')->where('id', $message)->first()))
        ->status->toBe($code === 'send-outcome-unknown' ? 'failed' : 'queued')
        ->and(json_decode((string) inWs($owner['workspace'], fn () => DB::table('channels_messages')->where('id', $message)->value('error')), true)['code'] ?? null)->toBe($code === 'send-outcome-unknown' ? $code : null);
})->with([
    'read timeout: may have been sent' => ['cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received', 'send-outcome-unknown'],
    'refused: never reached Meta' => ['cURL error 7: Failed to connect to graph.test port 443: Connection refused', 'retry'],
]);

it('keeps one row when Meta\'s echo of a sent message arrives before Meta\'s answer', function (): void {
    $owner = ownerWithWorkspace();
    $account = wp26Account($owner['workspace']);
    [$identity, $message] = inWs($owner['workspace'], function () use ($account): array {
        $identity = Identity::query()->create(['account_id' => $account->id, 'channel' => 'messenger', 'external_id' => '7001']);

        return [$identity->id, ChannelMessage::query()->create(['account_id' => $account->id, 'identity_id' => $identity->id, 'channel' => 'messenger',
            'direction' => 'out', 'type' => 'text', 'body' => ['text' => 'on its way'], 'status' => 'queued', 'created_at' => now()])->id];
    });
    // the fake's id for this send, delivered as an echo first
    $mid = 'm_fake_'.substr(hash('sha256', '1001'.'7001'.'on its way'.'1'), 0, 24);
    wp26Deliver(['object' => 'page', 'entry' => [['id' => '1001', 'time' => now()->getTimestamp() * 1000, 'messaging' => [[
        'sender' => ['id' => '1001'], 'recipient' => ['id' => '7001'], 'timestamp' => now()->getTimestamp() * 1000,
        'message' => ['mid' => $mid, 'text' => 'on its way', 'is_echo' => true],
    ]]]]])->assertOk();
    expect(inWs($owner['workspace'], fn (): int => DB::table('channels_messages')->where('identity_id', $identity)->count()))->toBe(2);

    inWs($owner['workspace'], fn () => app()->call([new SendChannelMessage($message, $owner['workspace']), 'handle']));

    $rows = inWs($owner['workspace'], fn () => DB::table('channels_messages')->where('identity_id', $identity)->get(['id', 'status', 'provider_message_id'])->all());
    expect($rows)->toHaveCount(1)->and($rows[0]->id)->toBe($message)->and($rows[0]->status)->toBe('sent')->and($rows[0]->provider_message_id)->toBe($mid);
});
