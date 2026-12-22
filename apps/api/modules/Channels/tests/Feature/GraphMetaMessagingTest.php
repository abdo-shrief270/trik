<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Modules\Channels\Application\Exceptions\MetaRequestFailed;
use Modules\Channels\Infrastructure\Meta\GraphMetaMessaging;

/*
 * The Graph adapter against HTTP fakes only (untested against the live API): the requests Trik makes, and how Meta's
 * errors map to stable codes.
 */
beforeEach(function (): void {
    config(['channels.meta.app_secret' => 'app-secret', 'channels.meta.app_id' => '42', 'channels.meta.graph_url' => 'https://graph.test', 'channels.meta.graph_version' => 'v24.0']);
});

it('sends text through the Page with an app secret proof, and the human agent tag when asked', function (): void {
    Http::fake(['graph.test/*' => Http::response(['recipient_id' => '7001', 'message_id' => 'm_abc'])]);
    $client = new GraphMetaMessaging;

    expect($client->send('messenger', '1001', 'page-token', '7001', 'مرحبا', null))->toBe('m_abc');
    $client->send('instagram', '1001', 'page-token', '5001', 'late', 'human_agent');

    $sent = Http::recorded()->map(fn (array $pair): Request => $pair[0])->values();
    expect($sent[0]->url())->toStartWith('https://graph.test/v24.0/1001/messages?')
        ->and($sent[0]->url())->toContain('appsecret_proof='.hash_hmac('sha256', 'page-token', 'app-secret'))
        ->and($sent[0]->data())->toBe(['recipient' => ['id' => '7001'], 'message' => ['text' => 'مرحبا'], 'messaging_type' => 'RESPONSE'])
        ->and($sent[1]->data())->toMatchArray(['messaging_type' => 'MESSAGE_TAG', 'tag' => 'HUMAN_AGENT']);
});

it('replies to comments privately by comment id, and publicly on each network\'s own edge', function (): void {
    Http::fake([
        'graph.test/v24.0/1001/messages*' => Http::response(['message_id' => 'm_private']),
        'graph.test/v24.0/c1/comments' => Http::response(['id' => 'c1_r']),
        'graph.test/v24.0/c2/replies' => Http::response(['id' => 'c2_r']),
        'graph.test/v24.0/c3' => Http::response(['success' => true]),
    ]);
    $client = new GraphMetaMessaging;

    expect($client->privateReply('messenger', '1001', 't', 'c1', 'hi')->messageId)->toBe('m_private')
        ->and($client->publicReply('messenger', 't', 'c1', 'thanks'))->toBe('c1_r')
        ->and($client->publicReply('instagram', 't', 'c2', 'thanks'))->toBe('c2_r');
    $client->hideComment('instagram', 't', 'c3', true);

    $requests = Http::recorded()->map(fn (array $pair): Request => $pair[0])->values();
    expect($requests[0]->data())->toBe(['recipient' => ['comment_id' => 'c1'], 'message' => ['text' => 'hi']])
        ->and($requests[3]->data())->toMatchArray(['hide' => 'true']);
});

it('maps Meta\'s errors to stable codes, retryable or not', function (int $status, array $error, string $code, bool $retryable): void {
    Http::fake(['graph.test/*' => Http::response(['error' => $error], $status)]);

    try {
        (new GraphMetaMessaging)->send('messenger', '1001', 't', '7001', 'x', null);
        $this->fail('no exception');
    } catch (MetaRequestFailed $e) {
        expect($e->errorCode)->toBe($code)->and($e->retryable)->toBe($retryable);
    }
})->with([
    'expired token' => [400, ['code' => 190, 'message' => 'Error validating access token'], 'token-invalid', false],
    'outside the window' => [400, ['code' => 10, 'error_subcode' => 2018278, 'message' => 'outside of allowed window'], 'window-closed', false],
    'person unavailable' => [400, ['code' => 551, 'message' => 'This person isn\'t available right now.'], 'recipient-unavailable', false],
    'rate limited' => [400, ['code' => 613, 'message' => 'Calls to this api have exceeded the rate limit.'], 'rate-limited', true],
    'meta down' => [503, ['code' => 2, 'message' => 'Service temporarily unavailable'], 'meta-unavailable', true],
    'anything else' => [400, ['code' => 100, 'message' => 'Invalid parameter'], 'meta-error', false],
]);

it('reads the granted Pages with their Instagram accounts, and needs the app secret', function (): void {
    Http::fake([
        'graph.test/v24.0/oauth/access_token*' => Http::response(['access_token' => 'user-token']),
        'graph.test/v24.0/me/accounts*' => Http::response(['data' => [
            ['id' => '1001', 'name' => 'Mona Shop', 'access_token' => 'pt-1', 'instagram_business_account' => ['id' => '178', 'username' => 'mona.shop']],
            ['id' => '1002', 'name' => 'No IG', 'access_token' => 'pt-2'],
            ['id' => '1003', 'name' => 'No token'],
        ]]),
    ]);
    $client = new GraphMetaMessaging;
    expect($client->exchangeCode('code-1'))->toBe('user-token');
    $pages = $client->pages('user-token');
    expect(array_map(fn ($p) => [$p->id, $p->instagramId, $p->instagramUsername], $pages))->toBe([['1001', '178', 'mona.shop'], ['1002', null, null]]);

    config(['channels.meta.app_secret' => '']);
    expect(fn () => $client->pages('user-token'))->toThrow(MetaRequestFailed::class);
});

it('reads the recipient\'s Page-scoped id from Meta\'s answer to a private reply (recorded payload)', function (): void {
    $answer = json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/graph/private-reply.json'), true);
    Http::fake(['graph.test/v24.0/1001/messages*' => Http::sequence()->push($answer)->push(['message_id' => 'm_2'])->push(['message_id' => 'm_3', 'recipient_id' => 'bad id; drop'])]);
    $client = new GraphMetaMessaging;

    $sent = $client->privateReply('messenger', '1001', 't', '1001_55_1', 'hi');
    expect($sent->messageId)->toBe($answer['message_id'])->and($sent->recipientId)->toBe($answer['recipient_id'])
        // Meta left it out, or sent something that is no id: none
        ->and($client->privateReply('messenger', '1001', 't', '1001_55_2', 'hi')->recipientId)->toBeNull()
        ->and($client->privateReply('messenger', '1001', 't', '1001_55_3', 'hi')->recipientId)->toBeNull();
});
