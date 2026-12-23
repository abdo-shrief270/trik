<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once dirname(__DIR__).'/ChannelsHelpers.php';

beforeEach(function (): void {
    config(['channels.meta.app_secret' => WP26_SECRET, 'channels.meta.client' => 'fake']);
    app()->instance(Realtime::class, new RecordingRealtime);
    RateLimiter::clear('channels:private-replies:x');
});

/** A comment on a Page's post (the `feed` field). */
function wp26PageComment(string $page, string $commentId, string $text, string $from = '880', string $post = '1001_55', ?string $parent = null): array
{
    return ['object' => 'page', 'entry' => [['id' => $page, 'time' => now()->getTimestamp(), 'changes' => [['field' => 'feed', 'value' => array_filter([
        'item' => 'comment', 'verb' => 'add', 'comment_id' => $commentId, 'post_id' => $post, 'parent_id' => $parent ?? $post,
        'from' => ['id' => $from, 'name' => 'Sara'], 'message' => $text, 'created_time' => now()->getTimestamp(),
    ])]]]]];
}

/** A comment on an Instagram post (the `comments` field). */
function wp26IgComment(string $account, string $commentId, string $text, string $from = '990', string $media = '1790'): array
{
    return ['object' => 'instagram', 'entry' => [['id' => $account, 'time' => now()->getTimestamp(), 'changes' => [['field' => 'comments', 'value' => [
        'id' => $commentId, 'text' => $text, 'from' => ['id' => $from, 'username' => 'sara.eg'], 'media' => ['id' => $media, 'media_product_type' => 'FEED'],
    ]]]]]];
}

function wp26Rule(array $headers, array $body = []): array
{
    return inboxAs($headers)->postJson('/v1/channels/comment-rules', ['name' => 'Price', 'keywords' => ['السعر', 'price', 'بكام'],
        'private_reply' => 'أهلاً! السعر ٤٥٠ جنيه، ابعتلنا هنا ونأكد الطلب', 'public_replies' => ['بعتنالك رسالة 💬'], ...$body])->assertCreated()->json('data');
}

it('queues comments on Page and Instagram posts, once each, never the business\'s own', function (): void {
    $owner = ownerWithWorkspace();
    wp26Account($owner['workspace'], 'messenger', '1001');
    wp26Account($owner['workspace'], 'instagram', '17841400000001', '1001');

    wp26Deliver(wp26PageComment('1001', '1001_55_1', 'Price?'))->assertOk();
    wp26Deliver(wp26PageComment('1001', '1001_55_1', 'Price?'))->assertOk(); // redelivered
    wp26Deliver(wp26PageComment('1001', '1001_55_2', 'thanks!', '1001'))->assertOk(); // the Page's own reply
    wp26Deliver(wp26IgComment('17841400000001', '1795', 'بكام ده؟'))->assertOk();

    $list = inboxAs($owner['headers'])->getJson('/v1/channels/comments')->assertOk()->json('data');
    expect($list)->toHaveCount(2)
        ->and(array_column($list, 'channel'))->toEqualCanonicalizing(['facebook', 'instagram'])
        ->and(collect($list)->firstWhere('channel', 'facebook')['author'])->toBe(['id' => '880', 'name' => 'Sara']);
    inboxAs($owner['headers'])->getJson('/v1/channels/comments?channel=instagram')->assertOk()->assertJsonCount(1, 'data');
});

it('answers a matching comment with one private message and a public reply, by itself', function (): void {
    $owner = ownerWithWorkspace();
    wp26Account($owner['workspace'], 'messenger', '1001');
    $rule = wp26Rule($owner['headers']);

    wp26Deliver(wp26PageComment('1001', '1001_55_1', 'السعر كام؟'))->assertOk();
    wp26Deliver(wp26PageComment('1001', '1001_55_2', 'nice colour'))->assertOk();
    wp26Deliver(wp26PageComment('1001', '1001_55_3', 'Price please', '881'))->assertOk();
    // the same person again on the same post: no second private message in 24 hours
    wp26Deliver(wp26PageComment('1001', '1001_55_4', 'price??'))->assertOk();
    // a reply inside a thread is not new interest
    wp26Deliver(wp26PageComment('1001', '1001_55_5', 'price', '882', '1001_55', '1001_55_1'))->assertOk();

    $byId = collect(inboxAs($owner['headers'])->getJson('/v1/channels/comments?status=all')->json('data'))->keyBy('comment_id');
    expect($byId['1001_55_1']['rule_id'])->toBe($rule['id'])
        ->and($byId['1001_55_1']['private_reply']['automatic'])->toBeTrue()
        ->and($byId['1001_55_1']['public_reply']['text'])->toBe('بعتنالك رسالة 💬')
        ->and($byId['1001_55_1']['status'])->toBe('done')
        ->and($byId['1001_55_2']['rule_outcome'])->toBe('no-match')
        ->and($byId['1001_55_2']['status'])->toBe('open')
        ->and($byId['1001_55_3']['private_reply'])->not->toBeNull()
        ->and($byId['1001_55_4']['private_reply'])->toBeNull()
        ->and($byId['1001_55_4']['rule_outcome'])->toContain('private-repeat')
        ->and($byId['1001_55_5']['rule_outcome'])->toBe('no-match');
    $private = wp26Fake()->callsTo('privateReply');
    expect(array_column($private, 2))->toBe(['1001_55_1', '1001_55_3'])
        ->and($private[0][3])->toBe('أهلاً! السعر ٤٥٠ جنيه، ابعتلنا هنا ونأكد الطلب');
});

it('sends at most one private message per comment, within 7 days, whoever sends it', function (): void {
    $owner = ownerWithWorkspace();
    wp26Account($owner['workspace'], 'messenger', '1001');
    wp26Deliver(wp26PageComment('1001', '1001_55_1', 'hello'))->assertOk();
    $id = inboxAs($owner['headers'])->getJson('/v1/channels/comments')->json('data.0.id');
    $agent = teammate($owner['workspace'], WorkspaceRole::Agent);

    inboxAs($agent['headers'])->withHeader('Idempotency-Key', 'p-1')->postJson("/v1/channels/comments/{$id}/private-reply", ['text' => 'Hi Sara'])
        ->assertOk()->assertJsonPath('data.private_reply.by', $agent['user']->id);
    inboxAs($owner['headers'])->withHeader('Idempotency-Key', 'p-2')->postJson("/v1/channels/comments/{$id}/private-reply", ['text' => 'Again'])
        ->assertStatus(409)->assertJsonPath('code', 'private-reply-sent');
    inboxAs($agent['headers'])->withHeader('Idempotency-Key', 'r-1')->postJson("/v1/channels/comments/{$id}/reply", ['text' => 'Sent you a message'])->assertOk();
    inboxAs($agent['headers'])->withHeader('Idempotency-Key', 'r-2')->postJson("/v1/channels/comments/{$id}/reply", ['text' => 'again'])->assertStatus(409);
    $hidden = inboxAs($agent['headers'])->postJson("/v1/channels/comments/{$id}/hide", ['hidden' => true]);
    $hidden->assertOk()->assertJsonPath('data.hidden', true);
    inboxAs($agent['headers'])->patchJson("/v1/channels/comments/{$id}", ['status' => 'open'])->assertOk()->assertJsonPath('data.status', 'open');
    expect(wp26Fake()->callsTo('privateReply'))->toHaveCount(1);

    wp26Deliver(wp26PageComment('1001', '1001_55_9', 'old one'))->assertOk();
    $old = collect(inboxAs($owner['headers'])->getJson('/v1/channels/comments?status=all')->json('data'))->firstWhere('comment_id', '1001_55_9')['id'];
    $this->travel(8)->days();
    inboxAs($agent['headers'])->withHeader('Idempotency-Key', 'p-3')->postJson("/v1/channels/comments/{$old}/private-reply", ['text' => 'late'])
        ->assertStatus(409)->assertJsonPath('code', 'private-reply-window-closed');
});

it('gives the private message back when Meta refuses it, and keeps to the hourly limit', function (): void {
    $owner = ownerWithWorkspace();
    $account = wp26Account($owner['workspace'], 'messenger', '1001');
    wp26Deliver(wp26PageComment('1001', '1001_55_1', 'a'))->assertOk();
    wp26Deliver(wp26PageComment('1001', '1001_55_2', 'b'))->assertOk();
    [$first, $second] = array_column(inboxAs($owner['headers'])->getJson('/v1/channels/comments')->json('data'), 'id');

    inboxAs($owner['headers'])->withHeader('Idempotency-Key', 'f-1')->postJson("/v1/channels/comments/{$first}/private-reply", ['text' => 'x [fail]'])
        ->assertStatus(422)->assertJsonPath('code', 'meta-refused');
    inboxAs($owner['headers'])->getJson("/v1/channels/comments/{$first}")->assertOk()->assertJsonPath('data.private_reply', null);

    config(['channels.meta.private_replies_per_hour' => 1]);
    RateLimiter::clear("channels:private-replies:{$account->id}");
    inboxAs($owner['headers'])->withHeader('Idempotency-Key', 'f-2')->postJson("/v1/channels/comments/{$first}/private-reply", ['text' => 'ok'])->assertOk();
    inboxAs($owner['headers'])->withHeader('Idempotency-Key', 'f-3')->postJson("/v1/channels/comments/{$second}/private-reply", ['text' => 'ok'])
        ->assertStatus(429)->assertJsonPath('code', 'reply-rate-limited');
    inboxAs($owner['headers'])->getJson("/v1/channels/comments/{$second}")->assertOk()->assertJsonPath('data.private_reply', null);
});

it('keeps comments and rules to their workspace, and to the people allowed', function (): void {
    $a = ownerWithWorkspace('A');
    $b = ownerWithWorkspace('B');
    wp26Account($a['workspace'], 'messenger', '1001');
    $bAccount = wp26Account($b['workspace'], 'messenger', '2002');
    wp26Deliver(wp26PageComment('1001', '1001_55_1', 'hello'))->assertOk();
    $comment = inboxAs($a['headers'])->getJson('/v1/channels/comments')->json('data.0.id');
    $rule = wp26Rule($a['headers']);

    inboxAs($b['headers'])->getJson('/v1/channels/comments')->assertOk()->assertJsonCount(0, 'data');
    inboxAs($b['headers'])->getJson("/v1/channels/comments/{$comment}")->assertNotFound();
    inboxAs($b['headers'])->withHeader('Idempotency-Key', 'x-1')->postJson("/v1/channels/comments/{$comment}/private-reply", ['text' => 'x'])->assertNotFound();
    inboxAs($b['headers'])->withHeader('Idempotency-Key', 'x-2')->postJson("/v1/channels/comments/{$comment}/reply", ['text' => 'x'])->assertNotFound();
    inboxAs($b['headers'])->patchJson("/v1/channels/comment-rules/{$rule['id']}", ['name' => 'taken'])->assertNotFound();
    inboxAs($b['headers'])->deleteJson("/v1/channels/comment-rules/{$rule['id']}")->assertNotFound();
    inboxAs($a['headers'])->postJson('/v1/channels/comment-rules', ['name' => 'x', 'account_id' => $bAccount->id, 'private_reply' => 'x'])->assertStatus(422);
    inboxAs($a['headers'])->postJson('/v1/channels/comment-rules', ['name' => 'nothing to send'])->assertStatus(422);

    $readOnly = teammate($a['workspace'], WorkspaceRole::ReadOnly);
    inboxAs($readOnly['headers'])->getJson('/v1/channels/comments')->assertOk();
    inboxAs($readOnly['headers'])->withHeader('Idempotency-Key', 'y-1')->postJson("/v1/channels/comments/{$comment}/reply", ['text' => 'x'])->assertForbidden();
    $agent = teammate($a['workspace'], WorkspaceRole::Agent);
    inboxAs($agent['headers'])->postJson('/v1/channels/comment-rules', ['name' => 'x', 'private_reply' => 'x'])->assertForbidden();
    $marketer = teammate($a['workspace'], WorkspaceRole::Marketer);
    inboxAs($marketer['headers'])->patchJson("/v1/channels/comment-rules/{$rule['id']}", ['active' => false, 'workspace_id' => $b['workspace']])->assertOk()->assertJsonPath('data.active', false);
    expect(inWs($a['workspace'], fn () => DB::table('channels_comment_rules')->where('id', $rule['id'])->value('workspace_id')))->toBe($a['workspace']);
    inboxAs($marketer['headers'])->deleteJson("/v1/channels/comment-rules/{$rule['id']}")->assertNoContent();
});

it('shows each comment with its post, as far as Meta\'s webhooks said (W16), and how many are open', function (): void {
    $owner = ownerWithWorkspace();
    wp26Account($owner['workspace'], 'messenger', '1001');
    wp26Account($owner['workspace'], 'instagram', '17841400000001', '1001');
    $feed = fn (array $value): array => ['object' => 'page', 'entry' => [['id' => '1001', 'time' => now()->getTimestamp(), 'changes' => [['field' => 'feed', 'value' => $value]]]]];
    wp26Deliver($feed(['item' => 'photo', 'verb' => 'add', 'post_id' => '1001_55', 'from' => ['id' => '1001', 'name' => 'Shop'], 'message' => 'Winter dresses', 'link' => 'https://scontent.example/p.jpg', 'created_time' => 1766000000]))->assertOk();
    // a visitor's own post on the Page is not the business's: nothing is kept of it
    wp26Deliver($feed(['item' => 'status', 'verb' => 'add', 'post_id' => '1001_66', 'from' => ['id' => '880', 'name' => 'Sara'], 'message' => 'my phone is 010']))->assertOk();
    $comment = wp26PageComment('1001', '1001_55_1', 'Price?');
    $comment['entry'][0]['changes'][0]['value']['post'] = ['permalink_url' => 'https://facebook.example/55', 'id' => '1001_55'];
    wp26Deliver($comment)->assertOk();
    wp26Deliver(wp26PageComment('1001', '1001_55_2', 'Nice'))->assertOk();
    wp26Deliver(wp26PageComment('1001', '1001_66_1', 'Hm', post: '1001_66'))->assertOk();
    wp26Deliver(wp26IgComment('17841400000001', '1795', 'بكام؟'))->assertOk();

    $list = inboxAs($owner['headers'])->getJson('/v1/channels/comments')->assertOk();
    $by = collect($list->json('data'))->keyBy('comment_id');
    expect($list->json('meta.open'))->toBe(4)
        ->and($by['1001_55_1']['post'])->toMatchArray(['id' => '1001_55', 'caption' => 'Winter dresses', 'picture_url' => 'https://scontent.example/p.jpg', 'permalink_url' => 'https://facebook.example/55', 'comments' => 2, 'open' => 2])
        ->and($by['1001_55_1']['post']['posted_at'])->toStartWith('2025-12-17')
        ->and($by['1001_66_1']['post'])->toMatchArray(['caption' => null, 'picture_url' => null, 'comments' => 1])
        ->and($by['1795']['post'])->toMatchArray(['id' => '1790', 'caption' => null, 'permalink_url' => null]);

    $id = $by['1001_55_2']['id'];
    inboxAs($owner['headers'])->patchJson("/v1/channels/comments/{$id}", ['status' => 'done'])->assertOk()->assertJsonPath('data.post.open', 1)->assertJsonPath('data.post.comments', 2);
    // the total is every open comment, whatever the page shows; the side panel says the same
    expect(inboxAs($owner['headers'])->getJson('/v1/channels/comments?channel=instagram')->json('meta.open'))->toBe(3)
        ->and(inboxAs($owner['headers'])->getJson('/v1/inbox/counts')->json('data.comments'))->toBe(3);
    $other = ownerWithWorkspace('Other');
    expect(inboxAs($other['headers'])->getJson('/v1/channels/comments')->json('meta.open'))->toBe(0);
});
