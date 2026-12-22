<?php

declare(strict_types=1);

use App\Support\Http\Problem;
use App\Support\Privacy\DataSubject;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Modules\Channels\Application\ChannelsPersonalData;
use Modules\Channels\Application\Comments;
use Modules\Channels\Application\Identities;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;

require_once dirname(__DIR__).'/ChannelsHelpers.php';

/* Review follow-ups of #592: Facebook commenters found through their Messenger identity (block and opt-out checks on
   automatic answers), public reply claims left behind by an error, and the people search on trigram indexes. */
beforeEach(function (): void {
    config(['channels.meta.app_secret' => WP26_SECRET, 'channels.meta.client' => 'fake']);
    app()->instance(Realtime::class, new RecordingRealtime);
    RateLimiter::clear('channels:public-replies:x');
});

/**
 * The recorded `feed` delivery of a Facebook comment (tests/Fixtures/graph/feed-comment.json): the author is named by
 * an id that is not their Messenger (Page-scoped) id. Times moved to now; comment id and author as given.
 */
function cpoFeedComment(string $commentId, string $text, ?string $from = null): array
{
    $payload = json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/graph/feed-comment.json'), true, flags: JSON_THROW_ON_ERROR);
    $payload['entry'][0]['time'] = now()->getTimestamp();
    $value = &$payload['entry'][0]['changes'][0]['value'];
    $value['comment_id'] = $commentId;
    $value['message'] = $text;
    $value['created_time'] = now()->getTimestamp();
    if ($from !== null) {
        $value['from']['id'] = $from;
    }

    return $payload;
}

function cpoCommentRow(string $ws, string $commentId): object
{
    return inWs($ws, fn () => DB::table('channels_comments')->where('comment_id', $commentId)->first());
}

/** The WhatsApp customer's workspace with the same person on Messenger (PSID 7001), linked to that customer. */
function cpoLinkedInbox(): array
{
    $inbox = inboxWithConversation(from: '201012345678');
    wp26Account($inbox['workspace'], 'messenger', '1001');
    wp26Deliver(wp26Message('1001', '7001', 'hello from messenger', 'm_'.Str::random(8)))->assertOk();
    $identity = (string) inWs($inbox['workspace'], fn () => DB::table('channels_identities')->where('external_id', '7001')->value('id'));
    $contact = (string) inWs($inbox['workspace'], fn () => app(ContactDirectory::class)->idForPhone('201012345678'));
    inboxAs($inbox['headers'])->putJson("/v1/channels/identities/{$identity}/contact", ['contact_id' => $contact])->assertOk();

    return [...$inbox, 'identity' => $identity, 'contact' => $contact];
}

it('finds a Facebook commenter\'s Messenger person through Meta\'s answer to a private reply, so blocked and opted-out customers get no automatic answer', function (): void {
    $s = cpoLinkedInbox();
    $ws = $s['workspace'];
    inboxAs($s['headers'])->postJson('/v1/channels/comment-rules', ['name' => 'Price', 'keywords' => ['price'],
        'private_reply' => 'Price is 450, write to us here', 'public_replies' => ['Sent you a message']])->assertCreated();
    $commenter = '8137465029183746'; // the id the feed names, not the PSID 7001

    // the first comment: nobody knows who this is yet, answered as any stranger's (as before); Meta's answer names the PSID
    wp26Fake()->privateReplyRecipients['55_9001'] = '7001';
    wp26Deliver(cpoFeedComment('55_9001', 'price please?'))->assertOk();
    expect(cpoCommentRow($ws, '55_9001')->status)->toBe('done')
        ->and(inWs($ws, fn () => DB::table('channels_commenter_links')->get(['commenter_id', 'recipient_id', 'comment_id'])->map(fn ($r) => (array) $r)->all()))
        ->toBe([['commenter_id' => $commenter, 'recipient_id' => '7001', 'comment_id' => '55_9001']])
        ->and(inWs($ws, fn () => app(Identities::class)->linkedContactsOfCommenter(cpoAccountId($ws), $commenter)))->toBe([$s['contact']]);

    // the customer is blocked (#72): the same commenter's next comment, on any post, gets nothing automatic
    inWs($ws, fn () => DB::table('contacts_contacts')->where('id', $s['contact'])->update(['blocked_at' => now()]));
    wp26Deliver(cpoFeedComment('55_9002', 'price again'))->assertOk();
    expect(cpoCommentRow($ws, '55_9002'))->rule_outcome->toBe('blocked')->status->toBe('open')->public_reply_at->toBeNull();

    // unblocked but opted out (a stop word revokes every purpose)
    inWs($ws, fn () => DB::table('contacts_contacts')->where('id', $s['contact'])->update(['blocked_at' => null]));
    inWs($ws, fn () => app(ContactConsents::class)->revokePhones(['201012345678'], ConsentPurpose::Marketing, ConsentSource::StopWord));
    wp26Deliver(cpoFeedComment('55_9003', 'price?'))->assertOk();
    expect(cpoCommentRow($ws, '55_9003')->rule_outcome)->toBe('opted-out')
        ->and(wp26Fake()->callsTo('privateReply'))->toHaveCount(1)
        ->and(wp26Fake()->callsTo('publicReply'))->toHaveCount(1);

    // a commenter with no link fails safe as before: answered (Meta gives no phone to check)
    wp26Deliver(cpoFeedComment('55_9004', 'price?', '9999999999'))->assertOk();
    expect(cpoCommentRow($ws, '55_9004')->status)->toBe('done')
        ->and(inWs($ws, fn () => DB::table('channels_commenter_links')->count()))->toBe(1); // Meta named nobody for it

    // another workspace sees none of it (row-level security)
    $other = ownerWithWorkspace('Other Store');
    expect(inWs($other['workspace'], fn () => DB::table('channels_commenter_links')->count()))->toBe(0);

    // the customer's erasure deletes the person and the comment id that led to them
    inWs($ws, fn (): int => app(ChannelsPersonalData::class)->redact(new DataSubject(['201012345678'], erase: true)));
    expect(inWs($ws, fn () => DB::table('channels_commenter_links')->count()))->toBe(0);
});

it('keeps Instagram as it was: the commenter id is the id they write with, no link row', function (): void {
    $inbox = inboxWithConversation(from: '201012345678');
    $ws = $inbox['workspace'];
    $account = wp26Account($ws, 'instagram', '1789', '1001');
    wp26Fake()->privateReplyRecipients['ig_c1'] = '5001';
    inWs($ws, fn () => DB::table('channels_comments')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $ws, 'account_id' => $account->id,
        'channel' => 'instagram', 'comment_id' => 'ig_c1', 'post_id' => 'media_1', 'author_id' => '5001', 'text' => 'price?', 'status' => 'open',
        'commented_at' => now(), 'created_at' => now(), 'updated_at' => now()]));
    $id = (string) inWs($ws, fn () => DB::table('channels_comments')->where('comment_id', 'ig_c1')->value('id'));

    inWs($ws, fn () => app(Comments::class)->privateReply($id, 'We sent you a message', null));
    expect(inWs($ws, fn () => DB::table('channels_commenter_links')->count()))->toBe(0);
});

it('takes over a public reply claim left without a reply id after the timeout, still one winner at a time', function (): void {
    $owner = ownerWithWorkspace();
    $ws = $owner['workspace'];
    wp26Account($ws, 'messenger', '1001');
    wp26Deliver(cpoFeedComment('55_7001', 'how much?'))->assertOk();
    $comment = (string) cpoCommentRow($ws, '55_7001')->id;
    $post = fn (string $key, string $text) => inboxAs([...$owner['headers'], 'Idempotency-Key' => $key])->postJson("/v1/channels/comments/{$comment}/reply", ['text' => $text]);

    // an error that is not Meta's answer escapes after the claim (a dropped connection, a dead worker): the claim stays
    wp26Fake()->whilePublicReplying = fn () => throw new RuntimeException('connection reset by peer');
    expect(fn () => inWs($ws, fn () => app(Comments::class)->reply($comment, 'first try', null)))->toThrow(RuntimeException::class);
    expect(cpoCommentRow($ws, '55_7001'))->public_reply_at->not->toBeNull()->public_reply_id->toBeNull();

    // inside the timeout the claim holds: no second post while the first might still be on its way
    $post('r-1', 'too soon')->assertStatus(409)->assertJsonPath('code', 'comment-replied');

    // after it, two people at once: one posts, the other is refused
    $this->travel(Comments::claimSeconds() + 5)->seconds();
    $second = null;
    wp26Fake()->whilePublicReplying = function () use ($ws, $comment, &$second): void {
        try {
            inWs($ws, fn () => app(Comments::class)->reply($comment, 'From Ali', null));
            $second = 'sent';
        } catch (Problem $p) {
            $second = $p->problemCode;
        }
    };
    $post('r-2', 'From Sara')->assertOk()->assertJsonPath('data.public_reply.text', 'From Sara');
    expect($second)->toBe('comment-replied')
        ->and(wp26Fake()->callsTo('publicReply'))->toHaveCount(2) // the lost attempt and Sara's
        ->and(cpoCommentRow($ws, '55_7001'))->public_reply_id->not->toBeNull()->status->toBe('done');

    // answered: never again, however long after
    $this->travel(1)->hours();
    $post('r-3', 'again')->assertStatus(409)->assertJsonPath('code', 'comment-replied');
});

it('never posts on a claim that got old before Meta was asked, and a late failure never gives back a newer claim', function (): void {
    $owner = ownerWithWorkspace();
    $ws = $owner['workspace'];
    wp26Account($ws, 'messenger', '1001');
    wp26Deliver(cpoFeedComment('55_7101', 'how much?'))->assertOk();
    $comment = (string) cpoCommentRow($ws, '55_7101')->id;

    // a request whose claim was taken over while Meta was being asked fails late: the newer claim stays
    $newer = null;
    wp26Fake()->whilePublicReplying = function () use ($ws, $comment, &$newer): void {
        $this->travel(Comments::claimSeconds() + 5)->seconds();
        $newer = now()->startOfSecond();
        inWs($ws, fn () => DB::table('channels_comments')->where('id', $comment)->update(['public_reply_at' => $newer, 'public_reply_text' => 'the newer claim']));
    };
    expect(fn () => inWs($ws, fn () => app(Comments::class)->reply($comment, 'late [fail]', null)))->toThrow(Problem::class);
    expect(cpoCommentRow($ws, '55_7101'))->public_reply_text->toBe('the newer claim')->public_reply_at->not->toBeNull();

    // the worker stalls between the claim and Meta (the hourly limit's Redis call here) until someone could take over:
    // it gives its claim back and never posts, so a takeover can't post next to it
    inWs($ws, fn () => DB::table('channels_comments')->where('id', $comment)->update(['public_reply_at' => null, 'public_reply_text' => null]));
    $before = count(wp26Fake()->callsTo('publicReply'));
    RateLimiter::shouldReceive('tooManyAttempts')->once()->andReturnUsing(function (): bool {
        $this->travel(Comments::claimSeconds() + 1)->seconds();

        return false;
    });
    RateLimiter::shouldReceive('hit')->once();
    try {
        inWs($ws, fn () => app(Comments::class)->reply($comment, 'stalled', null));
        $code = null;
    } catch (Problem $p) {
        $code = $p->problemCode;
    }
    expect($code)->toBe('meta-unavailable')
        ->and(wp26Fake()->callsTo('publicReply'))->toHaveCount($before)
        ->and(cpoCommentRow($ws, '55_7101'))->public_reply_at->toBeNull()->public_reply_id->toBeNull();
});

it('searches people by name and username through the definer function, on the trigram index', function (): void {
    $s = cpoLinkedInbox();
    $ws = $s['workspace'];
    inWs($ws, fn () => DB::table('channels_identities')->where('external_id', '7001')->update(['name' => 'منى عادل', 'username' => 'mona.adel']));

    // folded like the customers' name search (alef forms, case), by name or username; nothing without a workspace
    expect(inWs($ws, fn () => app(Identities::class)->search('مني', [])))->toBe([$s['identity']])
        ->and(inWs($ws, fn () => app(Identities::class)->search('MONA.AD', [])))->toBe([$s['identity']])
        ->and(inWs($ws, fn () => app(Identities::class)->search('x', [])))->toBe([])
        ->and(inWs($ws, fn () => app(Identities::class)->search("عادل\u{1}mona", [])))->toBe([]); // never across name and username
    $other = ownerWithWorkspace('Other Store');
    expect(inWs($other['workspace'], fn () => app(Identities::class)->search('mona', [])))->toBe([]);
    app(TenantContext::class)->forget();
    expect(DB::select("select * from channels_search_identities('mona', 10)"))->toBe([]);

    // the plan: as the function runs (its owner), with only the primary key and the search index left (a handful of
    // rows makes the planner's pick a coin toss otherwise; all inside the test's transaction, rolled back)
    $appRole = (string) config('database.connections.pgsql.role');
    $plan = inWs($ws, function () use ($appRole): string {
        DB::statement('set role "'.DB::scalar('select session_user').'"');
        $keep = ['channels_identities_search_idx'];
        $others = DB::select("select i.relname as name, c.conname from pg_index x join pg_class i on i.oid = x.indexrelid
            left join pg_constraint c on c.conindid = x.indexrelid and c.conrelid = x.indrelid
            where x.indrelid = 'channels_identities'::regclass and not x.indisprimary and i.relname <> all(?::text[])", ['{'.implode(',', $keep).'}']);
        foreach ($others as $index) {
            DB::statement($index->conname !== null ? "alter table channels_identities drop constraint \"{$index->conname}\" cascade" : "drop index \"{$index->name}\"");
        }
        DB::statement('set local enable_seqscan = off');
        $plan = (string) preg_replace('/\s+/', ' ', collect(DB::select(
            "explain select i.id from channels_identities i where i.workspace_id = ? and trik_search_normalize(coalesce(i.name, '') || chr(1) || coalesce(i.username, '')) like trik_search_pattern(?)",
            [app(TenantContext::class)->require(), 'mona'],
        ))->pluck('QUERY PLAN')->implode(' '));
        DB::statement('set role "'.$appRole.'"');

        return $plan;
    });
    expect($plan)->toMatch('/Index Scan on channels_identities_search_idx .*Index Cond: \(\(workspace_id = .*~~/');
});

function cpoAccountId(string $ws): string
{
    return (string) inWs($ws, fn () => DB::table('channels_accounts')->where('external_id', '1001')->value('id'));
}

it('takes the trigram index for a workspace\'s people search with the planner left alone (two busy workspaces)', function (): void {
    $a = ownerWithWorkspace('Store A');
    $b = ownerWithWorkspace('Store B');
    $accounts = [$a['workspace'] => wp26Account($a['workspace'], 'messenger', '1001')->id, $b['workspace'] => wp26Account($b['workspace'], 'messenger', '2002')->id];
    $appRole = (string) config('database.connections.pgsql.role');
    $plan = inWs($a['workspace'], function () use ($accounts, $appRole, $a): string {
        // as the definer function runs (its owner): 40,000 people in two workspaces, statistics up to date, no planner switches
        DB::statement('set role "'.DB::scalar('select session_user').'"');
        foreach ($accounts as $ws => $account) {
            DB::statement("insert into channels_identities (id, workspace_id, account_id, channel, external_id, name, username, last_inbound_at, created_at, updated_at)
                select gen_random_uuid(), ?::uuid, ?::uuid, 'messenger', 'p' || g, 'Person ' || md5(g::text), 'user_' || md5((g * 7)::text), now() - (g || ' minutes')::interval, now(), now()
                from generate_series(1, 20000) g", [$ws, $account]);
        }
        DB::statement('analyze channels_identities');
        $plan = (string) preg_replace('/\s+/', ' ', collect(DB::select(
            "explain select i.id from channels_identities i where i.workspace_id = ? and trik_search_normalize(coalesce(i.name, '') || chr(1) || coalesce(i.username, '')) like trik_search_pattern(?)",
            [$a['workspace'], 'ab12cd'],
        ))->pluck('QUERY PLAN')->implode(' '));
        DB::statement('set role "'.$appRole.'"');

        return $plan;
    });
    expect($plan)->toContain('channels_identities_search_idx')->not->toContain('Seq Scan');
});
