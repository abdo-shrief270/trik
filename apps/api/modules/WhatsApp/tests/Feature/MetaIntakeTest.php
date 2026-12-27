<?php

declare(strict_types=1);

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\MetaIntake;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;

/*
 * The short way in for Meta's deliveries (MetaIntake), which the API's worker asks before it builds a request. What it stores is what the
 * usual way stores: MetaWebhookFixtureTest.
 */

beforeEach(function (): void {
    config(['whatsapp.providers.meta_cloud.app_secret' => 'meta-app-secret']);
    Http::fake(['graph.facebook.com/*' => Http::response(['display_phone_number' => '+20 100 000 0000', 'verified_name' => 'Store'])]);
    $this->shops = [];
    foreach (['A', 'B'] as $shop) {
        $ws = ownerWithWorkspace('Shop '.$shop)['workspace'];
        $this->shops[$shop] = ['ws' => $ws, 'pnid' => $pnid = 'PNID-'.$shop.Str::random(6),
            'number' => app(TenantContext::class)->run($ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::MetaCloud, $pnid, ['access_token' => 't'], 'waba'))->id];
    }
    $this->take = function (array|string $payload, ?string $signature = null): bool {
        $body = is_array($payload) ? json_encode($payload, JSON_THROW_ON_ERROR) : $payload;

        return app(MetaIntake::class)->take($body, $signature ?? 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'));
    };
    $this->stored = fn (string $shop): int => (int) inWs($this->shops[$shop]['ws'], fn () => DB::table('whatsapp_webhook_events')->count());
    $this->wrote = fn (string $shop, string $text = 'hello'): array => CloudApi::inboundText($this->shops[$shop]['pnid'], 'wamid.'.Str::random(12), text: $text);
});

it('stores each number\'s part in its own workspace, and wakes that one\'s drain', function (): void {
    useRedisQueue();
    $both = ($this->wrote)('A');
    $both['entry'] = [...$both['entry'], ...($this->wrote)('B')['entry']];

    expect(app(TenantContext::class)->has())->toBeFalse()
        ->and(($this->take)($both))->toBeTrue()
        ->and(($this->stored)('A'))->toBe(1)->and(($this->stored)('B'))->toBe(1)
        ->and(app(TenantContext::class)->has())->toBeFalse()->and(Context::all())->toBe([]);

    $jobs = [queueTake(), queueTake()];
    expect(array_map(fn ($job): string => $job->payload()['workspace_id'], $jobs))->toEqualCanonicalizing(array_column($this->shops, 'ws'));
    foreach ($jobs as $job) {
        queueRun($job);
    }
    foreach ($this->shops as $shop) {
        inWs($shop['ws'], fn () => expect(Message::query()->sole()->number_id)->toBe($shop['number']));
    }
});

it('leaves everything it isn\'t sure of to the usual way, with nothing stored', function (Closure $try): void {
    Queue::fake();
    expect($try->call($this))->toBeFalse()->and(($this->stored)('A'))->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'a wrong signature' => [fn () => ($this->take)(($this->wrote)('A'), 'sha256='.str_repeat('0', 64))],
    'no signature' => [fn () => ($this->take)(($this->wrote)('A'), '')],
    'no secret of ours' => [function () {
        config(['whatsapp.providers.meta_cloud.app_secret' => '']);
        $body = json_encode(($this->wrote)('A'));

        return ($this->take)($body, 'sha256='.hash_hmac('sha256', $body, ''));
    }],
    'too large' => [function () {
        config(['trik.max_body_bytes.whatsapp_webhooks' => 100]);

        return ($this->take)(($this->wrote)('A'));
    }],
    'an account\'s news beside a message' => [function () {
        $payload = ($this->wrote)('A');
        $payload['entry'][] = ['id' => '1001', 'changes' => [['field' => 'account_update', 'value' => ['event' => 'VERIFIED_ACCOUNT']]]];

        return ($this->take)($payload);
    }],
    'switched off' => [function () {
        config(['whatsapp.short_intake' => false]);

        return ($this->take)(($this->wrote)('A'));
    }],
]);

it('stores nothing for a number that isn\'t here, was disconnected, or receives through its seller\'s own app', function (): void {
    Queue::fake();
    expect(($this->take)(CloudApi::inboundText('PNID-nobody')))->toBeTrue();
    inWs($this->shops['A']['ws'], fn () => WhatsAppNumber::query()->update(['status' => 'disconnected']));
    expect(($this->take)(($this->wrote)('A')))->toBeTrue();
    inWs($this->shops['B']['ws'], function (): void {
        $app = (string) Str::uuid7();
        DB::table('whatsapp_meta_apps')->insert(['id' => $app, 'workspace_id' => $this->shops['B']['ws'], 'app_id' => '1', 'credentials' => 'x']);
        WhatsAppNumber::query()->update(['meta_app_id' => $app, 'own_app_verified_at' => now()]);
    });
    expect(($this->take)(($this->wrote)('B')))->toBeTrue()
        ->and(($this->stored)('A') + ($this->stored)('B'))->toBe(0);
    Queue::assertNothingPushed();
});

it('says yes when the queue is away: the delivery is stored, and the sweep wakes the drain', function (): void {
    Exceptions::fake();
    config(['queue.default' => 'nowhere']);
    expect(($this->take)(($this->wrote)('A')))->toBeTrue()->and(($this->stored)('A'))->toBe(1)->and(Context::all())->toBe([]);
    Exceptions::assertReportedCount(1);
});

it('costs one statement, without opening a workspace', function (): void {
    Queue::fake();
    ($this->take)(($this->wrote)('A')); // with several shards the first one asks each of them where the number is (ShardRouter)
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });
    ($this->take)(($this->wrote)('A'));
    expect($statements)->toHaveCount(1)->and($statements[0])->toContain('whatsapp_webhook_accept');
});
