<?php

declare(strict_types=1);

/* Helpers shared by the more-channels tests (WP26; required, not a test file). */

use App\Support\Features\Features;
use App\Support\Sharding\Catalog;
use Illuminate\Testing\TestResponse;
use Modules\Channels\Infrastructure\Meta\FakeMetaMessaging;
use Modules\Channels\Infrastructure\Models\Account;

const WP26_SECRET = 'test-meta-app-secret';

/** A connected Page (messenger) or Instagram account in a workspace, with a token. */
function wp26Account(string $ws, string $kind = 'messenger', string $external = '1001', ?string $page = null): Account
{
    return inWs($ws, fn (): Account => Account::query()->create([
        'kind' => $kind, 'external_id' => $external, 'page_id' => $page ?? ($kind === 'messenger' ? $external : '1001'),
        'name' => $kind === 'messenger' ? 'Mona Shop' : 'mona.shop', 'credentials' => ['page_token' => 'page-token-'.$external],
        'status' => 'active', 'connected_at' => now(),
    ]));
}

/** Meta's webhook POST, signed with the app secret (or not). */
function wp26Deliver(array $payload, ?string $signature = null): TestResponse
{
    $raw = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    app('auth')->forgetGuards();

    return test()->flushHeaders()->call('POST', '/webhooks/meta/messaging', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => $signature ?? 'sha256='.hash_hmac('sha256', $raw, WP26_SECRET),
    ], $raw);
}

/** A Messenger (object page) or Instagram message from a customer to the account. */
function wp26Message(string $account, string $from, string $text, string $mid, string $object = 'page', array $extra = []): array
{
    return ['object' => $object, 'entry' => [['id' => $account, 'time' => now()->getTimestamp() * 1000, 'messaging' => [[
        'sender' => ['id' => $from], 'recipient' => ['id' => $account], 'timestamp' => now()->getTimestamp() * 1000,
        'message' => ['mid' => $mid, 'text' => $text, ...$extra],
    ]]]]];
}

function wp26FeatureOff(string $ws, string $feature): void
{
    Catalog::table('workspace_features')->insert(['workspace_id' => $ws, 'feature' => $feature, 'enabled' => false, 'reason' => 'test']);
    Features::invalidate($ws);
}

function wp26Fake(): FakeMetaMessaging
{
    return app(FakeMetaMessaging::class);
}
