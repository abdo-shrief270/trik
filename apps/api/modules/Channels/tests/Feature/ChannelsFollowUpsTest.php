<?php

declare(strict_types=1);

use App\Support\Http\Problem;
use App\Support\Privacy\DataSubject;
use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Modules\Channels\Application\ChannelsPersonalData;
use Modules\Channels\Application\Comments;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;

require_once dirname(__DIR__).'/ChannelsHelpers.php';

/* Review follow-ups of WP26 (#586): one public reply per comment under concurrency, automatic answers and the block
   list, privacy exports of suggested people, the inbox search by a person's name, the AI assistant on these
   conversations, and the foreign keys' indexes. */
beforeEach(function (): void {
    config(['channels.meta.app_secret' => WP26_SECRET, 'channels.meta.client' => 'fake']);
    app()->instance(Realtime::class, new RecordingRealtime);
    RateLimiter::clear('channels:public-replies:x');
});

/** A comment on the Page's post, by a person (`from`), delivered through the webhook; its row id. */
function cfuComment(string $ws, string $commentId, string $text, string $from = '7001'): string
{
    wp26Deliver(['object' => 'page', 'entry' => [['id' => '1001', 'time' => now()->getTimestamp(), 'changes' => [['field' => 'feed', 'value' => [
        'item' => 'comment', 'verb' => 'add', 'comment_id' => $commentId, 'post_id' => '1001_55', 'parent_id' => '1001_55',
        'from' => ['id' => $from, 'name' => 'Mona'], 'message' => $text, 'created_time' => now()->getTimestamp(),
    ]]]]]])->assertOk();

    return (string) inWs($ws, fn () => DB::table('channels_comments')->where('comment_id', $commentId)->value('id'));
}

/** The WhatsApp customer's workspace with the same person writing on Messenger (id 7001), linked to that customer. */
function cfuLinkedInbox(): array
{
    $inbox = inboxWithConversation(from: '201012345678');
    wp26Account($inbox['workspace'], 'messenger', '1001');
    wp26Deliver(wp26Message('1001', '7001', 'hello from messenger', 'm_'.Str::random(8)))->assertOk();
    $identity = (string) inWs($inbox['workspace'], fn () => DB::table('channels_identities')->where('external_id', '7001')->value('id'));
    $contact = (string) inWs($inbox['workspace'], fn () => app(ContactDirectory::class)->idForPhone('201012345678'));
    inboxAs($inbox['headers'])->putJson("/v1/channels/identities/{$identity}/contact", ['contact_id' => $contact])->assertOk();

    return [...$inbox, 'identity' => $identity, 'contact' => $contact];
}

it('posts one public reply per comment when two people answer at the same moment', function (): void {
    $owner = ownerWithWorkspace();
    wp26Account($owner['workspace'], 'messenger', '1001');
    $comment = cfuComment($owner['workspace'], '1001_55_1', 'how much?');

    // the second person's reply arrives while Meta is still answering the first
    $second = null;
    wp26Fake()->whilePublicReplying = function () use ($owner, $comment, &$second): void {
        try {
            inWs($owner['workspace'], fn () => app(Comments::class)->reply($comment, 'From Ali', null));
            $second = 'sent';
        } catch (Problem $p) {
            $second = $p->problemCode;
        }
    };
    inboxAs([...$owner['headers'], 'Idempotency-Key' => 'r-1'])->postJson("/v1/channels/comments/{$comment}/reply", ['text' => 'From Sara'])
        ->assertOk()->assertJsonPath('data.public_reply.text', 'From Sara');

    expect($second)->toBe('comment-replied')
        ->and(wp26Fake()->callsTo('publicReply'))->toHaveCount(1);
    inboxAs([...$owner['headers'], 'Idempotency-Key' => 'r-2'])->postJson("/v1/channels/comments/{$comment}/reply", ['text' => 'again'])
        ->assertStatus(409)->assertJsonPath('code', 'comment-replied');
});

it('gives a public reply\'s claim back when Meta refuses it', function (): void {
    $owner = ownerWithWorkspace();
    wp26Account($owner['workspace'], 'messenger', '1001');
    $comment = cfuComment($owner['workspace'], '1001_55_1', 'how much?');

    inboxAs([...$owner['headers'], 'Idempotency-Key' => 'r-1'])->postJson("/v1/channels/comments/{$comment}/reply", ['text' => 'no [fail]'])->assertStatus(422);
    expect(inWs($owner['workspace'], fn () => DB::table('channels_comments')->where('id', $comment)->value('public_reply_at')))->toBeNull();
    inboxAs([...$owner['headers'], 'Idempotency-Key' => 'r-2'])->postJson("/v1/channels/comments/{$comment}/reply", ['text' => 'We sent you a message'])->assertOk();
});

it('sends no automatic answer to a commenter linked to a blocked or opted-out customer', function (): void {
    $s = cfuLinkedInbox();
    $ws = $s['workspace'];
    inboxAs($s['headers'])->postJson('/v1/channels/comment-rules', ['name' => 'Price', 'keywords' => ['price'],
        'private_reply' => 'Price is 450, write to us here', 'public_replies' => ['Sent you a message']])->assertCreated();

    // opted out (a stop word revokes every purpose): no private message, no public reply; open for a person
    inWs($ws, fn () => app(ContactConsents::class)->revokePhones(['201012345678'], ConsentPurpose::Marketing, ConsentSource::StopWord));
    $optedOut = cfuComment($ws, '1001_55_1', 'price?');
    expect(inWs($ws, fn () => DB::table('channels_comments')->where('id', $optedOut)->first(['rule_outcome', 'status', 'private_reply_at', 'public_reply_at'])))
        ->rule_outcome->toBe('opted-out')->status->toBe('open')->private_reply_at->toBeNull()->public_reply_at->toBeNull();

    // blocked (#72)
    inWs($ws, fn () => DB::table('contacts_contacts')->where('id', $s['contact'])->update(['blocked_at' => now()]));
    $blocked = cfuComment($ws, '1001_55_2', 'price please');
    expect(inWs($ws, fn () => DB::table('channels_comments')->where('id', $blocked)->value('rule_outcome')))->toBe('blocked');
    expect(wp26Fake()->callsTo('privateReply'))->toBe([])->and(wp26Fake()->callsTo('publicReply'))->toBe([]);

    // a commenter nobody linked still gets the rule's answers
    $stranger = cfuComment($ws, '1001_55_3', 'price?', '7002');
    expect(inWs($ws, fn () => DB::table('channels_comments')->where('id', $stranger)->value('status')))->toBe('done')
        ->and(wp26Fake()->callsTo('privateReply'))->toHaveCount(1);
});

it('exports only the people linked to the customer, never those a hand-off only suggested', function (): void {
    $s = cfuLinkedInbox();
    $ws = $s['workspace'];
    // a second person, suggested for the same customer by a hand-off (maybe someone else on a shared phone)
    wp26Deliver(wp26Message('1001', '7002', 'my secret address', 'm_'.Str::random(8)))->assertOk();
    inWs($ws, fn () => DB::table('channels_identities')->where('external_id', '7002')->update(['suggested_contact_id' => $s['contact']]));

    $export = inWs($ws, fn (): array => app(ChannelsPersonalData::class)->export(new DataSubject(['201012345678'])));
    expect($export)->toHaveCount(1)
        ->and($export[0]['linked'])->toBeTrue()
        ->and(json_encode($export, JSON_UNESCAPED_UNICODE))->not->toContain('my secret address');

    // the customer's erasure still forgets the suggestion
    inWs($ws, fn (): int => app(ChannelsPersonalData::class)->redact(new DataSubject(['201012345678'], erase: true)));
    expect(inWs($ws, fn () => DB::table('channels_identities')->where('external_id', '7002')->value('suggested_contact_id')))->toBeNull();
});

it('finds Messenger, Instagram and website chat people in the inbox search by name and through their customer', function (): void {
    $s = cfuLinkedInbox();
    wp26Deliver(wp26Message('1001', '8123', 'hi', 'm_'.Str::random(8)))->assertOk(); // "Messenger 8123" (Meta's profile)
    $ids = fn (string $q): array => array_column(inboxAs($s['headers'])->getJson('/v1/inbox/conversations?status=all&q='.urlencode($q))->assertOk()->json('data'), 'channel');

    expect($ids('Messenger 8123'))->toBe(['messenger'])
        ->and($ids('messenger 812'))->toBe(['messenger']);
    // the WhatsApp customer's name finds their WhatsApp conversation and the Messenger person linked to them
    inWs($s['workspace'], fn () => DB::table('contacts_contacts')->where('id', $s['contact'])->update(['name' => 'Yasmin Adel']));
    expect($ids('Yasmin'))->toEqualCanonicalizing(['whatsapp', 'messenger'])
        ->and($ids('nobody-like-this'))->toBe([]);
});

it('answers the AI assistant on a Messenger conversation with a clear 422, not a 404', function (): void {
    $s = cfuLinkedInbox();
    $conversation = (string) inWs($s['workspace'], fn () => DB::table('inbox_conversations')->where('identity_id', $s['identity'])->value('id'));

    inboxAs($s['headers'])->postJson("/v1/ai/assist/conversations/{$conversation}/suggestion")->assertStatus(422)->assertJsonPath('code', 'ai-channel-unsupported');
    inboxAs($s['headers'])->postJson("/v1/ai/assist/conversations/{$conversation}/summary")->assertStatus(422)->assertJsonPath('code', 'ai-channel-unsupported');
    inboxAs($s['headers'])->getJson("/v1/ai/conversations/{$conversation}")->assertStatus(422)->assertJsonPath('code', 'ai-channel-unsupported');
    // an unknown conversation is still a 404
    inboxAs($s['headers'])->postJson('/v1/ai/assist/conversations/'.Str::uuid7().'/summary')->assertNotFound();
});

it('indexes the foreign keys a customer\'s or a chat link\'s deletion follows', function (): void {
    $indexed = fn (string $table, string $column): bool => DB::selectOne(<<<'SQL'
        select exists (
            select 1 from pg_index i join pg_attribute a on a.attrelid = i.indrelid and a.attnum = i.indkey[0]
            where i.indrelid = to_regclass(?) and a.attname = ? and i.indisvalid
        ) as ok
        SQL, ['public.'.$table, $column])->ok;

    expect($indexed('channels_identities', 'suggested_contact_id'))->toBeTrue()
        ->and($indexed('channels_handoffs', 'contact_id'))->toBeTrue()
        ->and($indexed('channels_handoffs', 'chat_link_id'))->toBeTrue();
});
