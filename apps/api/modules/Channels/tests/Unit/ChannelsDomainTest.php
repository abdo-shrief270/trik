<?php

declare(strict_types=1);

use Modules\Channels\Domain\AdSourceUrl;
use Modules\Channels\Domain\AllowedOrigin;
use Modules\Channels\Domain\Channel;
use Modules\Channels\Domain\ChannelWindow;
use Modules\Channels\Domain\CommentText;
use Modules\Channels\Domain\Meta\MetaWebhook;
use Modules\Channels\Domain\VisitorToken;

it('reads Messenger messages, echoes, postbacks, reactions and receipts', function (): void {
    $entry = ['id' => '1001', 'messaging' => [
        ['sender' => ['id' => '7001'], 'recipient' => ['id' => '1001'], 'timestamp' => 1_766_000_000_000, 'message' => ['mid' => 'm_1', 'text' => 'hi']],
        ['sender' => ['id' => '1001'], 'recipient' => ['id' => '7001'], 'timestamp' => 1_766_000_001_000, 'message' => ['mid' => 'm_2', 'text' => 'hello', 'is_echo' => true]],
        ['sender' => ['id' => '7001'], 'recipient' => ['id' => '1001'], 'timestamp' => 1_766_000_002_000, 'postback' => ['mid' => 'm_3', 'title' => 'Order', 'payload' => 'ORDER']],
        ['sender' => ['id' => '7001'], 'recipient' => ['id' => '1001'], 'timestamp' => 1_766_000_003_000, 'reaction' => ['mid' => 'm_2', 'action' => 'react', 'emoji' => '❤️']],
        ['sender' => ['id' => '7001'], 'recipient' => ['id' => '1001'], 'timestamp' => 1_766_000_004_000, 'read' => ['watermark' => 1_766_000_001_000]],
        ['sender' => ['id' => '7001'], 'recipient' => ['id' => '1001'], 'timestamp' => 1_766_000_005_000, 'message' => ['mid' => 'm_4', 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://cdn.example/a.jpg']], ['type' => 'file', 'payload' => ['url' => 'http://insecure.example/x']]]]],
        ['sender' => ['id' => "7001'; drop"], 'recipient' => ['id' => '1001'], 'message' => ['mid' => 'bad', 'text' => 'x']],
        ['sender' => ['id' => '7001'], 'recipient' => ['id' => '1001'], 'message' => ['mid' => 'm_5', 'is_deleted' => true]],
        'not an array',
    ]];
    $out = MetaWebhook::parse('messenger', $entry, ['1001']);

    expect(array_map(fn ($m) => [$m->mid, $m->customerId, $m->echo, $m->type], $out['messages']))->toBe([
        ['m_1', '7001', false, 'text'],
        ['m_2', '7001', true, 'text'],
        ['m_3', '7001', false, 'postback'],
        ['reaction.m_2.7001.1766000003', '7001', false, 'reaction'],
        ['m_4', '7001', false, 'image'],
    ])
        ->and($out['messages'][0]->timestamp)->toBe(1_766_000_000)
        ->and($out['messages'][4]->body['attachments'])->toBe([['type' => 'image', 'url' => 'https://cdn.example/a.jpg'], ['type' => 'file']])
        ->and($out['receipts'][0]->kind)->toBe('read')
        ->and($out['receipts'][0]->watermark)->toBe(1_766_000_001_000);
});

it('reads Instagram story replies, mentions and comments, and skips the account\'s own comments', function (): void {
    $out = MetaWebhook::parse('instagram', ['id' => '178', 'messaging' => [
        ['sender' => ['id' => '5001'], 'recipient' => ['id' => '178'], 'timestamp' => 1, 'message' => ['mid' => 'a', 'text' => 'nice', 'reply_to' => ['story' => ['id' => '9', 'url' => 'https://lookaside.example/s']]]],
        ['sender' => ['id' => '5001'], 'recipient' => ['id' => '178'], 'timestamp' => 2, 'message' => ['mid' => 'b', 'attachments' => [['type' => 'story_mention', 'payload' => ['url' => 'https://lookaside.example/m']]]]],
    ], 'changes' => [
        ['field' => 'comments', 'value' => ['id' => 'c1', 'text' => 'بكام', 'from' => ['id' => '5001', 'username' => 'sara'], 'media' => ['id' => 'p1']]],
        ['field' => 'comments', 'value' => ['id' => 'c2', 'text' => 'thanks', 'from' => ['id' => '178', 'username' => 'shop']]],
        ['field' => 'feed', 'value' => ['item' => 'comment', 'verb' => 'add', 'comment_id' => 'x']],
    ]], ['178', '1001']);

    expect(array_column(array_map(fn ($m) => (array) $m, $out['messages']), 'type'))->toBe(['story_reply', 'story_mention'])
        ->and($out['messages'][0]->body['story'])->toBe(['id' => '9', 'url' => 'https://lookaside.example/s'])
        ->and(array_map(fn ($c) => [$c->commentId, $c->postId, $c->authorName], $out['comments']))->toBe([['c1', 'p1', 'sara']]);

    $page = MetaWebhook::parse('messenger', ['id' => '1001', 'changes' => [
        ['field' => 'feed', 'value' => ['item' => 'comment', 'verb' => 'add', 'comment_id' => '1_2', 'post_id' => '1_1', 'parent_id' => '1_1', 'from' => ['id' => '9', 'name' => 'Sara'], 'message' => 'Price?', 'created_time' => 1_766_000_000]],
        ['field' => 'feed', 'value' => ['item' => 'comment', 'verb' => 'edited', 'comment_id' => '1_3']],
        ['field' => 'feed', 'value' => ['item' => 'reaction', 'verb' => 'add']],
    ]], ['1001']);
    expect($page['comments'])->toHaveCount(1)->and($page['comments'][0]->parentId)->toBeNull()->and($page['comments'][0]->timestamp)->toBe(1_766_000_000);
});

it('signs visitor tokens that can\'t be moved, extended or forged', function (): void {
    $widget = '01a286d9-ff58-7b99-a4c3-c7072a57e95b';
    $visitor = '6f1c1a5e-6a4e-4b4e-9b1e-3c0b2a1d9e8f';
    $token = VisitorToken::issue('secret', $widget, $visitor, 2_000);

    expect(VisitorToken::read('secret', $token, 1_000))->toBe(['widget_id' => $widget, 'visitor_id' => $visitor, 'expires_at' => 2_000])
        ->and(VisitorToken::read('secret', $token, 2_000))->toBeNull()
        ->and(VisitorToken::read('other', $token, 1_000))->toBeNull()
        ->and(VisitorToken::read('secret', $token.'x', 1_000))->toBeNull()
        ->and(VisitorToken::read('secret', str_replace('wv1.', 'wv2.', $token), 1_000))->toBeNull();
    [, $payload, $sig] = explode('.', $token);
    $longer = rtrim(strtr(base64_encode("{$widget}|{$visitor}|9999999999"), '+/', '-_'), '=');
    expect(VisitorToken::read('secret', "wv1.{$longer}.{$sig}", 1_000))->toBeNull();
});

it('matches allowed origins exactly', function (): void {
    expect(AllowedOrigin::normalise('HTTPS://Shop.Example/'))->toBe('https://shop.example')
        ->and(AllowedOrigin::normalise('https://shop.example:8443'))->toBe('https://shop.example:8443')
        ->and(AllowedOrigin::normalise('http://localhost:3000'))->toBe('http://localhost:3000')
        ->and(AllowedOrigin::allows(['https://shop.example'], 'https://shop.example'))->toBeTrue()
        ->and(AllowedOrigin::allows(['https://shop.example'], 'https://shop.example.evil.example'))->toBeFalse()
        ->and(AllowedOrigin::allows(['https://shop.example'], 'http://shop.example'))->toBeFalse()
        ->and(AllowedOrigin::allows(['https://shop.example'], 'null'))->toBeFalse()
        ->and(AllowedOrigin::allows(['https://shop.example'], null))->toBeFalse();
    foreach (['http://shop.example', 'https://shop.example/x', 'ftp://shop.example', 'https://a b.example', 'https://u:p@shop.example', 'https://shop.example?x=1'] as $bad) {
        expect(fn () => AllowedOrigin::normalise($bad))->toThrow(InvalidArgumentException::class);
    }
});

it('matches comment keywords as words, Arabic forms and digits folded', function (): void {
    expect(CommentText::matches(['السعر'], 'السّعر كام؟'))->toBeTrue()
        ->and(CommentText::matches(['بكام'], 'بـكام ده'))->toBeTrue()
        ->and(CommentText::matches(['اسعار'], 'أسعار'))->toBeTrue()
        ->and(CommentText::matches(['price'], 'PRICE?'))->toBeTrue()
        ->and(CommentText::matches(['price'], 'priceless'))->toBeFalse()
        ->and(CommentText::matches(['450'], 'هو ب٤٥٠؟'))->toBeFalse()
        ->and(CommentText::matches(['450'], 'هو ٤٥٠؟'))->toBeTrue()
        ->and(CommentText::matches([], 'anything'))->toBeTrue()
        ->and(CommentText::matches(['a.b'], 'axb'))->toBeFalse();
});

it('keeps Meta\'s 24-hour window and the human agent tag', function (): void {
    $now = new DateTimeImmutable('2026-12-18 12:00:00');
    $open = ChannelWindow::at(Channel::Instagram, $now, $now->modify('-23 hours'), false);
    $closed = ChannelWindow::at(Channel::Messenger, $now, $now->modify('-25 hours'), false);
    $tagged = ChannelWindow::at(Channel::Messenger, $now, $now->modify('-25 hours'), true);
    $tooLate = ChannelWindow::at(Channel::Messenger, $now, $now->modify('-8 days'), true);

    expect($open->replyMode())->toBe('free')
        ->and($closed->replyMode())->toBeNull()
        ->and($tagged->replyMode())->toBe('human_agent')
        ->and($tagged->toArray()['human_agent_until'])->toBe('2026-12-24T11:00:00+00:00')
        ->and($tooLate->replyMode())->toBeNull()
        ->and(ChannelWindow::at(Channel::Webchat, $now, null, false)->replyMode())->toBe('free')
        ->and(ChannelWindow::at(Channel::Instagram, $now, null, true)->replyMode())->toBeNull();
});

it('keeps an ad\'s source_url only when it is an https link (#584 follow-up)', function (mixed $url, ?string $kept): void {
    expect(AdSourceUrl::https($url))->toBe($kept);
})->with([
    ['https://fb.me/abc', 'https://fb.me/abc'],
    ['HTTPS://www.facebook.com/ads/1?x=1', 'HTTPS://www.facebook.com/ads/1?x=1'],
    ['http://fb.me/abc', null],
    ['javascript:alert(1)', null],
    ['data:text/html,<b>x</b>', null],
    ['//fb.me/abc', null],
    ['https://', null],
    ['https://user:pass@fb.me/x', null],
    ["https://fb.me/a\nb", null],
    [null, null],
    [42, null],
]);
