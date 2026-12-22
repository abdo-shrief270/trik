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
use Modules\Contacts\Application\ContactDirectory;

require_once dirname(__DIR__).'/ChannelsHelpers.php';

/* Review follow-ups of 2026-12-22: a public reply's claim survives an unknown outcome; erasure set-based per batch. */
beforeEach(function (): void {
    config(['channels.meta.app_secret' => WP26_SECRET, 'channels.meta.client' => 'fake']);
    app()->instance(Realtime::class, new RecordingRealtime);
});

/** One open comment on the workspace's Messenger account, straight in the table. */
function crfComment(string $ws, string $commentId): string
{
    $account = wp26Account($ws, 'messenger', '1001');
    $id = (string) Str::uuid7();
    inWs($ws, fn () => DB::table('channels_comments')->insert(['id' => $id, 'workspace_id' => $ws, 'account_id' => $account->id,
        'channel' => 'facebook', 'comment_id' => $commentId, 'post_id' => 'post_1', 'author_id' => '5001', 'text' => 'price?', 'status' => 'open',
        'commented_at' => now(), 'created_at' => now(), 'updated_at' => now()]));
    RateLimiter::clear("channels:public-replies:{$account->id}");

    return $id;
}

function crfReply(string $ws, string $comment, string $text): ?string
{
    try {
        inWs($ws, fn () => app(Comments::class)->reply($comment, $text, null));

        return null;
    } catch (Problem $p) {
        return $p->problemCode;
    }
}

it('keeps a public reply claim when Meta may have posted (read timeout, 5xx), until the claim gets stale', function (string $marker): void {
    $owner = ownerWithWorkspace();
    $ws = $owner['workspace'];
    $comment = crfComment($ws, '55_8101');

    expect(crfReply($ws, $comment, "thanks {$marker}"))->toBe('meta-no-answer');
    $row = inWs($ws, fn () => DB::table('channels_comments')->where('id', $comment)->first());
    expect($row)->public_reply_at->not->toBeNull()->public_reply_id->toBeNull()->public_reply_text->toBe("thanks {$marker}");

    // a retry inside the claim timeout is refused: nothing posted twice
    expect(crfReply($ws, $comment, 'retry'))->toBe('comment-replied')
        ->and(wp26Fake()->callsTo('publicReply'))->toHaveCount(1);

    // once the claim is stale, someone can answer
    $this->travel(Comments::claimSeconds() + 5)->seconds();
    expect(crfReply($ws, $comment, 'later'))->toBeNull()
        ->and(wp26Fake()->callsTo('publicReply'))->toHaveCount(2);
})->with(['read timeout' => '[timeout]', 'server error' => '[5xx]']);

it('gives a public reply claim back at once when Meta proves nothing was posted', function (string $marker, string $code): void {
    $owner = ownerWithWorkspace();
    $ws = $owner['workspace'];
    $comment = crfComment($ws, '55_8201');

    expect(crfReply($ws, $comment, "thanks {$marker}"))->toBe($code);
    expect(inWs($ws, fn () => DB::table('channels_comments')->where('id', $comment)->first()))->public_reply_at->toBeNull();
    expect(crfReply($ws, $comment, 'fixed'))->toBeNull();
})->with([
    'refused' => ['[fail]', 'meta-refused'],
    'rate limited by Meta' => ['[retry]', 'meta-unavailable'],
    'outside the window' => ['[window]', 'window-closed'],
]);

it('answers 503 meta-no-answer with Retry-After over HTTP when the outcome is unknown', function (): void {
    $owner = ownerWithWorkspace();
    $ws = $owner['workspace'];
    $comment = crfComment($ws, '55_8301');
    inboxAs([...$owner['headers'], 'Idempotency-Key' => 'crf-1'])->postJson("/v1/channels/comments/{$comment}/reply", ['text' => 'hi [timeout]'])
        ->assertStatus(503)->assertJsonPath('code', 'meta-no-answer')->assertHeader('Retry-After', (string) Comments::claimSeconds());
});

it('erases a customer\'s linked people and their commenter links in one statement per batch, and exports only confirmed links', function (): void {
    $inbox = inboxWithConversation(from: '201012345678');
    $ws = $inbox['workspace'];
    $account = wp26Account($ws, 'messenger', '1001');
    $contact = (string) inWs($ws, fn () => app(ContactDirectory::class)->idForPhone('201012345678'));
    $person = function (string $external, ?string $linked, ?string $suggested = null) use ($ws, $account): void {
        inWs($ws, fn () => DB::table('channels_identities')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $ws, 'account_id' => $account->id,
            'channel' => 'messenger', 'external_id' => $external, 'name' => 'P '.$external, 'contact_id' => $linked, 'suggested_contact_id' => $suggested,
            'created_at' => now(), 'updated_at' => now()]));
        inWs($ws, fn () => DB::table('channels_commenter_links')->insert(['workspace_id' => $ws, 'account_id' => $account->id,
            'commenter_id' => 'c-'.$external, 'recipient_id' => $external, 'comment_id' => '55_'.$external]));
    };
    $person('p1', $contact);
    $person('p2', $contact);
    $person('p3', null);
    $person('p4', null, $contact); // only suggested by a hand-off

    // the export: the two confirmed people, never the one merely suggested
    $exported = inWs($ws, fn (): array => app(ChannelsPersonalData::class)->export(new DataSubject(['201012345678'])));
    expect(array_column($exported, 'name'))->toEqualCanonicalizing(['P p1', 'P p2']);

    $db = shardOf($ws); // the workspace's shard (two-shard CI)
    $db->flushQueryLog();
    $db->enableQueryLog();
    inWs($ws, fn (): int => app(ChannelsPersonalData::class)->redact(new DataSubject(['201012345678'], erase: true)));
    $deletes = array_filter($db->getQueryLog(), fn (array $q): bool => str_starts_with(ltrim($q['query']), 'delete from channels_commenter_links'));
    $db->disableQueryLog();

    expect($deletes)->toHaveCount(1)
        ->and(inWs($ws, fn () => DB::table('channels_commenter_links')->orderBy('recipient_id')->pluck('recipient_id')->all()))->toBe(['p3', 'p4'])
        ->and(inWs($ws, fn () => DB::table('channels_identities')->orderBy('external_id')->pluck('external_id')->all()))->toBe(['p3', 'p4'])
        ->and(inWs($ws, fn () => DB::table('channels_identities')->where('external_id', 'p4')->value('suggested_contact_id')))->toBeNull();
});
