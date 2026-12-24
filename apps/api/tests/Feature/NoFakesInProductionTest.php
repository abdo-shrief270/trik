<?php

declare(strict_types=1);

use App\Support\Http\Problem;
use App\Support\Messaging\SmsSender;
use Modules\Ai\Application\Contracts\LlmProvider;
use Modules\Ai\Infrastructure\Llm\DisabledLlmProvider;
use Modules\Billing\Infrastructure\Gateways\FakeGateway;
use Modules\Commerce\Application\Sheets\SheetsClient;
use Modules\Commerce\Infrastructure\Sheets\GoogleSheetsClient;
use Modules\Couriers\Application\CourierProviders;
use Modules\Media\Application\Contracts\VirusScanner;
use Modules\Media\Application\Exceptions\ScannerUnavailable;
use Modules\Payments\Application\PaymentGateways;
use Modules\Profit\Application\AdSpendSources;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Domain\Provider;
use Modules\Workspaces\Infrastructure\Models\Workspace;

/*
 * The stand-ins for providers (ads, AI, couriers, payments, sheets, scanning, SMS, WhatsApp) make things up: right for tests,
 * local work and the System Lab, a lie in a seller's shop. In production each one is refused even when a setting asks for
 * it, and the defaults never ask.
 */
afterEach(fn () => app()->detectEnvironment(fn () => 'testing'));

it('refuses every stand-in in production, whatever the settings say', function (): void {
    $ws = ownerWithWorkspace()['workspace'];
    config(['profit.ad_spend_driver' => 'fake', 'ai.provider' => 'fake', 'trik.couriers.fake.enabled' => true, 'payments.deposit_gateway' => 'fake',
        'billing.gateway' => 'fake', 'commerce.sheets.driver' => 'fake', 'media.scanner.driver' => 'fake', 'whatsapp.onboarding.provider' => 'fake']);
    app()->detectEnvironment(fn () => 'production');

    expect(app(AdSpendSources::class)->available($ws))->toBeFalse()
        ->and(fn () => app(AdSpendSources::class)->for($ws, 'meta'))->toThrow(Problem::class)
        ->and(app(LlmProvider::class))->toBeInstanceOf(DisabledLlmProvider::class)
        ->and(app(CourierProviders::class)->keys())->not->toContain('fake')
        ->and(array_keys(app(PaymentGateways::class)->enabled()))->not->toContain('fake')
        ->and(FakeGateway::usable())->toBeFalse()
        ->and(app(SheetsClient::class))->toBeInstanceOf(GoogleSheetsClient::class)
        ->and(app(ProviderRegistry::class)->available())->not->toContain(Provider::Fake)
        ->and(app(SmsSender::class)->usable())->toBeFalse()
        ->and(fn () => app(VirusScanner::class)->scan(__FILE__))->toThrow(ScannerUnavailable::class);
});

it('asks for no stand-in by default in production', function (): void {
    // The defaults only: a local .env (or .env.example, which CI copies) may name a stand-in itself.
    $settings = ['APP_ENV', 'PROFIT_AD_SPEND_DRIVER', 'AI_PROVIDER', 'GOOGLE_SHEETS_DRIVER', 'MEDIA_SCANNER', 'META_MESSAGING_CLIENT', 'WHATSAPP_ONBOARDING_PROVIDER'];
    $read = function (string $file) use ($settings): array {
        $before = [$_ENV, $_SERVER, array_map(getenv(...), array_combine($settings, $settings))];
        foreach ($settings as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
        }
        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'production';
        try {
            return require config_path($file.'.php');
        } finally {
            [$_ENV, $_SERVER, $process] = $before;
            foreach ($process as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }
    };
    expect($read('profit')['ad_spend_driver'])->toBe('none')->and($read('ai')['provider'])->toBe('none')
        ->and($read('commerce')['sheets']['driver'])->toBe('google')->and($read('media')['scanner']['driver'])->toBe('clamav')
        ->and($read('channels')['meta']['client'])->toBe('graph')->and($read('whatsapp')['onboarding']['provider'])->toBe('360dialog');
});

it('says ad accounts are not available instead of connecting one', function (): void {
    config(['trik.features.profit' => 'all', 'trik.features.ad_spend' => 'all', 'profit.ad_spend_driver' => 'none']);
    $owner = ownerWithWorkspace();
    inboxAs($owner['headers'])->getJson('/v1/profit/ad-accounts')->assertOk()->assertJsonPath('meta.can_connect', false);
    inboxAs([...$owner['headers'], 'Idempotency-Key' => 'ads-1'])->postJson('/v1/profit/ad-accounts', [
        'platform' => 'meta', 'external_id' => '1234567', 'name' => 'Main', 'currency' => 'EGP', 'access_token' => 'token-12345',
    ])->assertStatus(409)->assertJsonPath('code', 'ad-platforms-unavailable');
    expect(inboxAs($owner['headers'])->getJson('/v1/profit/ad-accounts')->json('data'))->toBe([]);

    // the System Lab still plays with invented spend
    Workspace::query()->whereKey($owner['workspace'])->update(['sandbox' => true]);
    app()->forgetScopedInstances();
    expect(app(AdSpendSources::class)->available($owner['workspace']))->toBeTrue();
});
