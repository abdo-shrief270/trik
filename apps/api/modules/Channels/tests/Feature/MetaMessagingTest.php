<?php

declare(strict_types=1);

use App\Support\Privacy\DataSubject;
use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardDirectory;
use Illuminate\Support\Facades\DB;
use Modules\Channels\Application\ChannelsPersonalData;
use Modules\Channels\Application\Jobs\ProcessMetaEvent;
use Modules\Channels\Application\Jobs\SendChannelMessage;
use Modules\Channels\Infrastructure\Models\ChannelMessage;
use Modules\Channels\Infrastructure\Models\Identity;
use Modules\Channels\Infrastructure\Models\MetaEvent;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once dirname(__DIR__).'/ChannelsHelpers.php';

beforeEach(function (): void {
    config(['channels.meta.app_secret' => WP26_SECRET, 'channels.meta.client' => 'fake', 'channels.meta.webhook_verify_token' => 'verify-me']);
    app()->instance(Realtime::class, $this->realtime = new RecordingRealtime);
});

describe('the Meta webhook', function (): void {
    it('answers the subscription handshake only with the verify token', function (): void {
        $this->get('/webhooks/meta/messaging?hub_mode=subscribe&hub_verify_token=verify-me&hub_challenge=12345')->assertOk()->assertSeeText('12345');
        $this->get('/webhooks/meta/messaging?hub_mode=subscribe&hub_verify_token=wrong&hub_challenge=12345')->assertForbidden();
        config(['channels.meta.webhook_verify_token' => '']);
        $this->get('/webhooks/meta/messaging?hub_mode=subscribe&hub_verify_token=&hub_challenge=12345')->assertForbidden();
    });

    it('refuses anything not signed with the app secret, before reading it', function (): void {
        $owner = ownerWithWorkspace();
        wp26Account($owner['workspace']);
        $payload = wp26Message('1001', '7001', 'hello', 'm_1');

        wp26Deliver($payload, 'sha256=deadbeef')->assertStatus(401)->assertJsonPath('code', 'invalid-signature');
        wp26Deliver($payload, '')->assertStatus(401);
        wp26Deliver($payload, 'sha256='.hash_hmac('sha256', 'another body', WP26_SECRET))->assertStatus(401);
        config(['channels.meta.app_secret' => '']);
        wp26Deliver($payload, 'sha256='.hash_hmac('sha256', (string) json_encode($payload), ''))->assertStatus(401);

        expect(inWs($owner['workspace'], fn (): int => DB::table('channels_meta_events')->count()))->toBe(0);
    });

    it('routes each entry to its account\'s workspace only, and drops unknown accounts', function (): void {
        $a = ownerWithWorkspace('A');
        $b = ownerWithWorkspace('B');
        wp26Account($a['workspace'], 'messenger', '1001');
        wp26Account($b['workspace'], 'messenger', '2002');

        wp26Deliver(['object' => 'page', 'entry' => [
            wp26Message('1001', '7001', 'for A', 'm_a')['entry'][0],
            wp26Message('9999', '7002', 'for nobody', 'm_x')['entry'][0],
        ]])->assertOk();

        expect(inWs($a['workspace'], fn (): int => DB::table('channels_messages')->count()))->toBe(1)
            ->and(inWs($b['workspace'], fn (): int => DB::table('channels_messages')->count()))->toBe(0)
            ->and(inWs($b['workspace'], fn (): int => DB::table('channels_meta_events')->count()))->toBe(0);
        // an Instagram entry with a Page's id is not that Page's
        wp26Deliver(wp26Message('1001', '7001', 'wrong object', 'm_ig', 'instagram'))->assertOk();
        expect(inWs($a['workspace'], fn (): int => DB::table('channels_messages')->count()))->toBe(1);
    });

    it('finds an account on the second shard before any workspace is active', function (): void {
        useSecondShard();
        config(['shards.placement' => 2]);
        try {
            $owner = ownerWithWorkspace('Shard Two Store');
            expect(app(ShardDirectory::class)->of($owner['workspace']))->toBe(2);
            wp26Account($owner['workspace'], 'instagram', '17841400000002', '3003');
            wp26Deliver(wp26Message('17841400000002', '5005', 'from shard two', 'm_s2', 'instagram'))->assertOk();

            expect(inWs($owner['workspace'], fn (): int => DB::table('channels_messages')->count()))->toBe(1)
                ->and(DB::connection('pgsql')->table('channels_accounts')->where('external_id', '17841400000002')->exists())->toBeFalse();
        } finally {
            if (! secondShardIsConfigured()) {
                DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
            }
            leaveSecondShard();
        }
    });

    it('ignores deliveries while the channel is off for the workspace', function (): void {
        $owner = ownerWithWorkspace();
        wp26Account($owner['workspace']);
        wp26FeatureOff($owner['workspace'], 'messenger');

        wp26Deliver(wp26Message('1001', '7001', 'hello', 'm_off'))->assertOk();

        expect(inWs($owner['workspace'], fn (): array => [DB::table('channels_messages')->count(), DB::table('channels_meta_events')->value('status')]))->toBe([0, 'ignored']);
    });
});

describe('Messenger and Instagram in the inbox', function (): void {
    it('opens one conversation per person with the channel, their name and no phone', function (): void {
        $owner = ownerWithWorkspace();
        wp26Account($owner['workspace']);

        wp26Deliver(wp26Message('1001', '7001', 'عندكم مقاس كبير؟', 'm_1'))->assertOk();
        wp26Deliver(wp26Message('1001', '7001', 'السعر كام', 'm_2'))->assertOk();
        wp26Deliver(wp26Message('1001', '7001', 'السعر كام', 'm_2'))->assertOk(); // Meta redelivers

        $list = inboxAs($owner['headers'])->getJson('/v1/inbox/conversations')->assertOk();
        expect($list->json('data'))->toHaveCount(1)
            ->and($list->json('data.0.channel'))->toBe('messenger')
            ->and($list->json('data.0.unread_count'))->toBe(2)
            ->and($list->json('data.0.contact'))->toBe(['name' => 'Messenger 7001', 'phone' => null, 'blocked' => false, 'flags' => []])
            ->and($list->json('data.0.identity.channel'))->toBe('messenger')
            ->and($list->json('data.0.window.open'))->toBeTrue()
            ->and($list->json('data.0.last_message.preview'))->toBe('السعر كام')
            ->and(wp26Fake()->callsTo('profile'))->toHaveCount(1); // the name is read once

        $id = $list->json('data.0.id');
        $messages = inboxAs($owner['headers'])->getJson("/v1/inbox/conversations/{$id}/messages")->assertOk();
        expect($messages->json('data'))->toHaveCount(2)
            ->and($messages->json('data.0.channel'))->toBe('messenger')
            ->and($messages->json('data.0.content.text'))->toBe('السعر كام')
            ->and($messages->json('data.0.contact_phone'))->toBeNull();

        inboxAs($owner['headers'])->getJson('/v1/inbox/conversations?channel=whatsapp')->assertOk()->assertJsonCount(0, 'data');
        inboxAs($owner['headers'])->getJson('/v1/inbox/conversations?channel=messenger,instagram')->assertOk()->assertJsonCount(1, 'data');
        inboxAs($owner['headers'])->getJson('/v1/inbox/conversations?channel=sms')->assertStatus(422);
    });

    it('keeps the WhatsApp conversation of the same workspace apart, and its blocked-contact filter working', function (): void {
        $inbox = inboxWithConversation();
        wp26Account($inbox['workspace']);
        wp26Deliver(wp26Message('1001', '7001', 'hi', 'm_1'))->assertOk();

        $list = inboxAs($inbox['headers'])->getJson('/v1/inbox/conversations')->assertOk()->json('data');
        expect(array_column($list, 'channel'))->toEqualCanonicalizing(['whatsapp', 'messenger']);

        inWs($inbox['workspace'], fn () => DB::table('contacts_contacts')->update(['blocked_at' => now()]));
        $list = inboxAs($inbox['headers'])->getJson('/v1/inbox/conversations')->assertOk()->json('data');
        expect(array_column($list, 'channel'))->toBe(['messenger']);
    });

    it('reads Instagram story replies and mentions', function (): void {
        $owner = ownerWithWorkspace();
        wp26Account($owner['workspace'], 'instagram', '17841400000001', '1001');
        wp26Deliver(wp26Message('17841400000001', '5001', 'بكام ده؟', 'ig_1', 'instagram', ['reply_to' => ['story' => ['id' => '1799', 'url' => 'https://lookaside.example/story.jpg']]]))->assertOk();
        wp26Deliver(['object' => 'instagram', 'entry' => [['id' => '17841400000001', 'messaging' => [[
            'sender' => ['id' => '5001'], 'recipient' => ['id' => '17841400000001'], 'timestamp' => now()->getTimestamp() * 1000,
            'message' => ['mid' => 'ig_2', 'attachments' => [['type' => 'story_mention', 'payload' => ['url' => 'https://lookaside.example/m.jpg']]]],
        ]]]]])->assertOk();

        $types = inWs($owner['workspace'], fn (): array => DB::table('channels_messages')->orderBy('created_at')->orderBy('id')->pluck('type')->all());
        expect($types)->toEqualCanonicalizing(['story_reply', 'story_mention']);
        $conversation = inboxAs($owner['headers'])->getJson('/v1/inbox/conversations')->json('data.0');
        expect($conversation['channel'])->toBe('instagram')
            ->and($conversation['contact']['name'])->toBe('IG 5001');
    });

    it('replies from the inbox through Meta, and marks the conversation read', function (): void {
        $owner = ownerWithWorkspace();
        wp26Account($owner['workspace']);
        wp26Deliver(wp26Message('1001', '7001', 'hello', 'm_1'))->assertOk();
        $id = inboxAs($owner['headers'])->getJson('/v1/inbox/conversations')->json('data.0.id');

        $sent = inboxAs($owner['headers'])->withHeader('Idempotency-Key', 'r-1')
            ->postJson("/v1/inbox/conversations/{$id}/messages", ['type' => 'text', 'text' => 'أهلاً، متاح'])->assertStatus(202);
        expect($sent->json('data.channel'))->toBe('messenger')
            ->and($sent->json('data.sent_by'))->toBe($owner['user']->id);

        $row = inWs($owner['workspace'], fn () => DB::table('channels_messages')->where('direction', 'out')->first());
        expect($row->status)->toBe('sent')
            ->and($row->provider_message_id)->toStartWith('m_fake_')
            ->and(wp26Fake()->callsTo('send')[0])->toBe(['messenger', '1001', '7001', 'أهلاً، متاح', null]);
        $c = inboxAs($owner['headers'])->getJson("/v1/inbox/conversations/{$id}")->json('data');
        expect($c['unread_count'])->toBe(0)->and($c['last_message']['direction'])->toBe('out');

        // Meta's echo of that message finds the row it already has
        wp26Deliver(['object' => 'page', 'entry' => [['id' => '1001', 'messaging' => [[
            'sender' => ['id' => '1001'], 'recipient' => ['id' => '7001'], 'timestamp' => now()->getTimestamp() * 1000,
            'message' => ['mid' => $row->provider_message_id, 'text' => 'أهلاً، متاح', 'is_echo' => true],
        ]]]]])->assertOk();
        // and the customer reads it
        wp26Deliver(['object' => 'page', 'entry' => [['id' => '1001', 'messaging' => [[
            'sender' => ['id' => '7001'], 'recipient' => ['id' => '1001'], 'timestamp' => now()->getTimestamp() * 1000,
            'read' => ['watermark' => (now()->getTimestamp() + 5) * 1000],
        ]]]]])->assertOk();
        expect(inWs($owner['workspace'], fn (): array => DB::table('channels_messages')->where('direction', 'out')->pluck('status')->all()))->toBe(['read']);
    });

    it('keeps the 24-hour window, and the human agent tag up to 7 days when Meta allows it', function (): void {
        $owner = ownerWithWorkspace();
        wp26Account($owner['workspace']);
        wp26Deliver(wp26Message('1001', '7001', 'hello', 'm_1'))->assertOk();
        $id = inboxAs($owner['headers'])->getJson('/v1/inbox/conversations')->json('data.0.id');
        $this->travel(25)->hours();

        $closed = inboxAs($owner['headers'])->withHeader('Idempotency-Key', 'w-1')->postJson("/v1/inbox/conversations/{$id}/messages", ['type' => 'text', 'text' => 'late'])
            ->assertStatus(409)->assertJsonPath('code', 'window-closed');
        expect($closed->json('window.human_agent_until'))->toBeNull();

        config(['channels.meta.human_agent' => true]);
        inboxAs($owner['headers'])->withHeader('Idempotency-Key', 'w-2')->postJson("/v1/inbox/conversations/{$id}/messages", ['type' => 'text', 'text' => 'late'])
            ->assertStatus(409)->assertJsonPath('code', 'window-closed');
        inboxAs($owner['headers'])->withHeader('Idempotency-Key', 'w-3')->postJson("/v1/inbox/conversations/{$id}/messages", ['type' => 'text', 'text' => 'late', 'tag' => 'human_agent'])
            ->assertStatus(202)->assertJsonPath('data.tag', 'human_agent');
        expect(wp26Fake()->callsTo('send')[0][4])->toBe('human_agent');
        expect(inboxAs($owner['headers'])->getJson("/v1/inbox/conversations/{$id}")->json('data.window.open'))->toBeFalse();

        $this->travel(7)->days();
        inboxAs($owner['headers'])->withHeader('Idempotency-Key', 'w-4')->postJson("/v1/inbox/conversations/{$id}/messages", ['type' => 'text', 'text' => 'later', 'tag' => 'human_agent'])
            ->assertStatus(409)->assertJsonPath('code', 'window-closed');
    });

    it('fails a message Meta refuses, with Meta\'s reason, and guards against a colleague\'s newer reply', function (): void {
        $owner = ownerWithWorkspace();
        wp26Account($owner['workspace']);
        wp26Deliver(wp26Message('1001', '7001', 'hello', 'm_1'))->assertOk();
        $id = inboxAs($owner['headers'])->getJson('/v1/inbox/conversations')->json('data.0.id');
        $seen = inWs($owner['workspace'], fn () => DB::table('channels_messages')->value('id'));

        inboxAs($owner['headers'])->withHeader('Idempotency-Key', 'f-1')->postJson("/v1/inbox/conversations/{$id}/messages", ['type' => 'text', 'text' => 'oops [fail]'])->assertStatus(202);
        expect(inWs($owner['workspace'], fn () => DB::table('channels_messages')->where('direction', 'out')->value('status')))->toBe('failed');

        $agent = teammate($owner['workspace'], WorkspaceRole::Agent);
        inboxAs($agent['headers'])->withHeader('Idempotency-Key', 'g-1')->postJson("/v1/inbox/conversations/{$id}/messages", ['type' => 'text', 'text' => 'x', 'last_seen_message_id' => $seen])
            ->assertStatus(409)->assertJsonPath('code', 'conversation-changed');
        inboxAs($agent['headers'])->withHeader('Idempotency-Key', 'g-2')->postJson("/v1/inbox/conversations/{$id}/messages", ['type' => 'text', 'text' => 'x', 'last_seen_message_id' => $seen, 'force' => true])
            ->assertStatus(202);
        inboxAs($agent['headers'])->withHeader('Idempotency-Key', 'g-3')->postJson("/v1/inbox/conversations/{$id}/messages", ['type' => 'template', 'template' => ['name' => 'x']])
            ->assertStatus(422);
    });

    it('answers 409 when the account was disconnected, and keeps the history', function (): void {
        $owner = ownerWithWorkspace();
        $account = wp26Account($owner['workspace']);
        wp26Deliver(wp26Message('1001', '7001', 'hello', 'm_1'))->assertOk();
        $id = inboxAs($owner['headers'])->getJson('/v1/inbox/conversations')->json('data.0.id');

        inboxAs($owner['headers'])->deleteJson("/v1/channels/accounts/{$account->id}")->assertOk()->assertJsonPath('data.status', 'disconnected');
        expect(wp26Fake()->callsTo('unsubscribe'))->toBe([['1001']]);
        inboxAs($owner['headers'])->withHeader('Idempotency-Key', 'd-1')->postJson("/v1/inbox/conversations/{$id}/messages", ['type' => 'text', 'text' => 'x'])
            ->assertStatus(409)->assertJsonPath('code', 'channel-disconnected');
        inboxAs($owner['headers'])->getJson("/v1/inbox/conversations/{$id}/messages")->assertOk()->assertJsonCount(1, 'data');
        // and nothing more comes in
        wp26Deliver(wp26Message('1001', '7001', 'again', 'm_2'))->assertOk();
        inboxAs($owner['headers'])->getJson("/v1/inbox/conversations/{$id}/messages")->assertOk()->assertJsonCount(1, 'data');
    });

    it('links a person to a customer only when someone on the team does it', function (): void {
        $inbox = inboxWithConversation();
        wp26Account($inbox['workspace']);
        wp26Deliver(wp26Message('1001', '7001', 'hi', 'm_1'))->assertOk();
        $conversation = collect(inboxAs($inbox['headers'])->getJson('/v1/inbox/conversations?channel=messenger')->json('data'))->first();
        $identity = $conversation['identity']['id'];
        $contact = inWs($inbox['workspace'], fn (): string => (string) app(ContactDirectory::class)->idForPhone('201012345678'));

        inboxAs($inbox['headers'])->getJson("/v1/inbox/conversations/{$conversation['id']}/customer")->assertStatus(409)->assertJsonPath('code', 'conversation-not-linked');

        $readOnly = teammate($inbox['workspace'], WorkspaceRole::ReadOnly);
        inboxAs($readOnly['headers'])->putJson("/v1/channels/identities/{$identity}/contact", ['contact_id' => $contact])->assertForbidden();
        $agent = teammate($inbox['workspace'], WorkspaceRole::Agent);
        inboxAs($agent['headers'])->putJson("/v1/channels/identities/{$identity}/contact", ['contact_id' => $contact])->assertOk()->assertJsonPath('data.contact_id', $contact);

        $after = inboxAs($inbox['headers'])->getJson("/v1/inbox/conversations/{$conversation['id']}")->json('data');
        expect($after['contact']['id'])->toBe($contact)
            ->and($after['contact']['phone'])->toBe('201012345678')
            ->and($after['channel'])->toBe('messenger');
        inboxAs($inbox['headers'])->getJson("/v1/inbox/conversations/{$conversation['id']}/customer")->assertOk()->assertJsonPath('data.contact.id', $contact);
        // the two conversations stay apart: nothing merged
        expect(inboxAs($inbox['headers'])->getJson('/v1/inbox/conversations')->json('data'))->toHaveCount(2);
        expect(inWs($inbox['workspace'], fn (): int => Catalog::table('workspaces_audit_events')->where('action', 'channels.identity_linked')->count()))->toBe(1);

        inboxAs($agent['headers'])->deleteJson("/v1/channels/identities/{$identity}/contact")->assertOk()->assertJsonPath('data.contact_id', null);
    });

    it('never shows or links another workspace\'s people', function (): void {
        $a = ownerWithWorkspace('A');
        $b = inboxWithConversation('B');
        wp26Account($a['workspace']);
        wp26Deliver(wp26Message('1001', '7001', 'hi', 'm_1'))->assertOk();
        $conversation = inboxAs($a['headers'])->getJson('/v1/inbox/conversations')->json('data.0');
        $identity = $conversation['identity']['id'];
        $bContact = inWs($b['workspace'], fn (): string => (string) app(ContactDirectory::class)->idForPhone('201012345678'));

        inboxAs($b['headers'])->getJson("/v1/channels/identities/{$identity}")->assertNotFound();
        inboxAs($b['headers'])->putJson("/v1/channels/identities/{$identity}/contact", ['contact_id' => $bContact])->assertNotFound();
        inboxAs($b['headers'])->getJson("/v1/inbox/conversations/{$conversation['id']}/messages")->assertNotFound();
        inboxAs($b['headers'])->withHeader('Idempotency-Key', 'i-1')->postJson("/v1/inbox/conversations/{$conversation['id']}/messages", ['type' => 'text', 'text' => 'x'])->assertNotFound();
        // A can't link its person to B's customer
        inboxAs($a['headers'])->putJson("/v1/channels/identities/{$identity}/contact", ['contact_id' => $bContact])->assertStatus(422);
    });
});

describe('privacy requests (#293)', function (): void {
    it('exports a linked person\'s messages and erases them with the customer', function (): void {
        $inbox = inboxWithConversation();
        wp26Account($inbox['workspace']);
        wp26Deliver(wp26Message('1001', '7001', 'my address is 12 Tahrir St', 'm_1'))->assertOk();
        $identity = inboxAs($inbox['headers'])->getJson('/v1/inbox/conversations?channel=messenger')->json('data.0.identity.id');
        $contact = inWs($inbox['workspace'], fn (): string => (string) app(ContactDirectory::class)->idForPhone('201012345678'));
        inboxAs($inbox['headers'])->putJson("/v1/channels/identities/{$identity}/contact", ['contact_id' => $contact])->assertOk();

        $source = app(ChannelsPersonalData::class);
        $export = inWs($inbox['workspace'], fn (): array => $source->export(new DataSubject(['201012345678'])));
        expect($export)->toHaveCount(1)
            ->and($export[0]['linked'])->toBeTrue()
            ->and($export[0]['messages'][0]['text'])->toBe('my address is 12 Tahrir St');

        // a store's request leaves them; the customer's own erasure deletes the person, messages and conversation
        expect(inWs($inbox['workspace'], fn (): int => $source->redact(new DataSubject(['201012345678']))))->toBe(0);
        expect(inWs($inbox['workspace'], fn (): int => $source->redact(new DataSubject(['201012345678'], erase: true))))->toBe(1);
        expect(inWs($inbox['workspace'], fn (): array => [DB::table('channels_identities')->count(), DB::table('channels_messages')->count(), DB::table('inbox_conversations')->where('channel', 'messenger')->count()]))
            ->toBe([0, 0, 0]);
    });
});

it('marks a delivery and a message failed in their workspace when their job gives up', function (): void {
    $owner = ownerWithWorkspace();
    $account = wp26Account($owner['workspace']);
    [$event, $message] = inWs($owner['workspace'], function () use ($account): array {
        $event = MetaEvent::query()->create(['account_id' => $account->id, 'payload' => ['object' => 'page', 'entry' => []], 'status' => 'pending', 'created_at' => now()]);
        $identity = Identity::query()->create(['account_id' => $account->id, 'channel' => 'messenger', 'external_id' => '7001']);
        $message = ChannelMessage::query()->create(['account_id' => $account->id, 'identity_id' => $identity->id, 'channel' => 'messenger', 'direction' => 'out', 'type' => 'text', 'body' => ['text' => 'x'], 'status' => 'queued', 'created_at' => now()]);

        return [$event->id, $message->id];
    });

    // the queue has already cleared the workspace when failed() runs
    (new ProcessMetaEvent($event, $owner['workspace']))->failed(new RuntimeException('boom'));
    (new SendChannelMessage($message, $owner['workspace']))->failed(new RuntimeException('boom'));

    expect(inWs($owner['workspace'], fn (): array => [DB::table('channels_meta_events')->value('status'), DB::table('channels_messages')->value('status')]))->toBe(['failed', 'failed']);
});
