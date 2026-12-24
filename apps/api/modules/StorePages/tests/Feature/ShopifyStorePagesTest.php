<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Modules\Commerce\Application\DisconnectStore;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;

require_once dirname(__DIR__).'/StorePagesHelpers.php';
require_once dirname(__DIR__, 3).'/Commerce/tests/ShopifyHelpers.php';

/* The store pages API with Shopify's tokens (Commerce\Application\StorePages\ShopifyCaller): two shops, each its own. */

const OTHER_SHOP = 'other-shop.myshopify.com';

function staffToken(array $claims = [], string $shop = SHOP, string $secret = 'emb-secret'): string
{
    return sessionToken(['aud' => 'emb', ...$claims], $secret, $shop);
}

/** The thank-you page's token: no issuer, the shop without a scheme, five minutes. */
function checkoutToken(array $claims = [], string $shop = SHOP, string $secret = 'emb-secret'): string
{
    return sessionToken(['aud' => 'emb', 'iss' => null, 'dest' => $shop, 'sub' => null, 'sid' => null, 'exp' => now()->getTimestamp() + 300, ...$claims], $secret, $shop);
}

/** Every endpoint of the store pages: [method, path, body]. */
function everyStorePage(): array
{
    return [['GET', 'summary', []], ['GET', 'settings', []], ['PUT', 'settings', ['expected_revision' => 'x']], ['POST', 'orders/lookup', ['external_ids' => ['1']]],
        ['POST', 'orders/1/send-again', []], ['POST', 'test-message', ['phone' => '01012345678']], ['GET', 'shopper/confirm-link?order=1', []]];
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    config(['trik.features.commerce' => 'all', 'trik.features.store_pages' => 'all', 'trik.features.risk' => 'none',
        'commerce.shopify.client_id' => 'cid', 'commerce.shopify.client_secret' => 'shh', 'commerce.shopify.embedded_apps' => 'emb:emb-secret']);
    $shop = confirmationWorkspace('Beit El Otn');
    [$this->owner, $this->ws, $this->number] = [$shop['owner'], $shop['ws'], $shop['number']];
    inWs($this->ws, fn () => $this->number->forceFill(['display_phone_number' => '+20 11 0000 0001'])->save());
    [$this->store] = pagesStore($this->ws, SHOP, [], Platform::Shopify);
    $this->other = ownerWithWorkspace('Other shop');
    [$this->otherStore] = pagesStore($this->other['workspace'], OTHER_SHOP, [], Platform::Shopify);
});

it('opens the shop\'s own day to its staff, and records who changed a setting', function (): void {
    storePages(staffToken(), 'GET', 'summary')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Frame-Options', 'DENY');
    $settings = storePages(staffToken(), 'GET', 'settings')->assertOk()->assertJsonPath('data.tag_when_confirmed', true)->assertJsonPath('data.cancel_in_store', false)->json('data');

    storePages(staffToken(['sub' => '77']), 'PUT', 'settings', ['expected_revision' => $settings['revision'], 'cancel_in_store' => true])->assertOk()->assertJsonPath('data.cancel_in_store', true);
    expect(json_decode((string) auditRow($this->ws, 'commerce.page_settings_changed')->data, true))
        ->toMatchArray(['channel' => 'shopify', 'actor' => ['type' => 'shopify_user', 'id' => '77', 'label' => null], 'changed' => ['cancel_in_store']])
        ->and(inWs($this->other['workspace'], fn () => Store::query()->sole()->setting('cancel_in_store')))->toBeFalse();
});

it('keeps two shops apart: a token of one never sees or touches an order of the other', function (): void {
    storeOrder($this->ws, $this->store, '9001');
    storeOrder($this->other['workspace'], $this->otherStore, '9002', phone: '01099999999', name: 'Somebody Else');

    storePages(staffToken(), 'POST', 'orders/lookup', ['external_ids' => ['9001', '9002']])->assertOk()
        ->assertJsonPath('data.0.found', true)->assertExactJsonStructure(['data' => [0 => array_keys(storePages(staffToken(), 'POST', 'orders/lookup', ['external_ids' => ['9001']])->json('data.0')), 1 => ['external_id', 'found']]])
        ->assertJsonPath('data.1.found', false);
    storePages(staffToken(), 'POST', 'orders/9002/send-again', [], sendAgainKey())->assertNotFound();
    $theirs = storePages(staffToken(shop: OTHER_SHOP), 'GET', 'summary')->assertOk();
    expect($theirs->getContent())->not->toContain('Mona');
    // a signature of ours, but claims of two shops
    storePages(staffToken(['dest' => 'https://'.OTHER_SHOP]), 'GET', 'summary')->assertUnauthorized();
});

it('refuses a token that does not check out, everywhere', function (Closure $token): void {
    foreach (everyStorePage() as [$method, $path, $body]) {
        storePages($token(), $method, $path, $body, sendAgainKey())->assertUnauthorized()->assertJsonPath('code', 'invalid-store-credential');
    }
})->with([
    'wrong signature' => [fn () => staffToken(secret: 'guess')],
    'another audience' => [fn () => staffToken(['aud' => 'someone-else'])],
    'the app that is not embedded' => [fn () => sessionToken()],
    'expired' => [fn () => staffToken(['exp' => now()->getTimestamp() - 30])],
    'a shop that is not connected' => [fn () => staffToken(shop: 'nobody.myshopify.com')],
    'a checkout token with an issuer' => [fn () => checkoutToken(['iss' => 'https://'.OTHER_SHOP.'/admin'])],
    'an expired checkout token' => [fn () => checkoutToken(['exp' => now()->getTimestamp() - 30])],
]);

it('ends with the connection: tokens still in their minute are refused after an uninstall or a disconnect', function (): void {
    [$staff, $shopper] = [staffToken(), checkoutToken()];
    storePages($staff, 'GET', 'summary')->assertOk();
    storePages($shopper, 'GET', 'shopper/confirm-link?order=1041')->assertOk();

    inWs($this->ws, fn () => $this->store->update(['app_client_id' => 'emb']));
    shopifyHook('app/uninstalled', ['id' => 1], secret: 'emb-secret')->assertOk();
    foreach ([[$staff, 'summary'], [$shopper, 'shopper/confirm-link?order=1041']] as [$token, $path]) {
        storePages($token, 'GET', $path)->assertUnauthorized();
    }

    inWs($this->other['workspace'], fn () => app(DisconnectStore::class)->handle($this->otherStore->id));
    storePages(staffToken(shop: OTHER_SHOP), 'GET', 'summary')->assertUnauthorized();
});

it('gives a shopper the link and nothing else, and the link says nothing about the order', function (): void {
    foreach (everyStorePage() as [$method, $path, $body]) {
        str_starts_with($path, 'shopper/')
            ? storePages(checkoutToken(), $method, $path)->assertOk()
            : storePages(checkoutToken(), $method, $path, $body, sendAgainKey())->assertForbidden()->assertJsonPath('code', 'insufficient-scope');
    }
    $order = storeOrder($this->ws, $this->store, '9001');
    $link = fn (string $id): TestResponse => storePages(checkoutToken(['sub' => 'gid://shopify/Customer/5']), 'GET', "shopper/confirm-link?order={$id}&number=QX7R2M&language=en")->assertOk();
    $real = $link('9001')->json('data');
    expect(array_keys($real))->toBe(array_keys($link('123456789')->json('data')))
        ->and($real['url'])->toStartWith('https://wa.me/201100000001?text=')->not->toContain($order)->not->toContain('Mona');
    // Shopify's rule: only an issuer that ends with /admin is staff; a checkout token may have another one
    $other = checkoutToken(['iss' => 'https://'.SHOP.'/checkouts']);
    storePages($other, 'GET', 'shopper/confirm-link?order=9001')->assertOk();
    storePages($other, 'GET', 'summary')->assertForbidden();
    // staff never get it: their token is not a shopper's
    storePages(staffToken(), 'GET', 'shopper/confirm-link?order=9001')->assertForbidden();
});

it('is off with its flag, before anything about the shop is said', function (): void {
    config(['trik.features.store_pages' => 'none']);
    foreach (everyStorePage() as [$method, $path, $body]) {
        storePages(staffToken(), $method, $path, $body, sendAgainKey())->assertNotFound();
    }
    storePages(checkoutToken(), 'GET', 'shopper/confirm-link?order=1')->assertNotFound();
});

it('answers Shopify\'s extensions from any origin, without ever taking a cookie for a login', function (): void {
    app('auth')->forgetGuards();
    $ask = $this->flushHeaders()->call('OPTIONS', '/v1/store-pages/orders/lookup', server: ['HTTP_ORIGIN' => 'https://extensions.shopifycdn.com', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,content-type,idempotency-key']);
    $ask->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*')->assertHeaderMissing('Access-Control-Allow-Credentials');
    expect((string) $ask->headers->get('Access-Control-Allow-Headers'))->toContain('Authorization')->toContain('Idempotency-Key');

    $origin = ['Origin' => 'https://extensions.shopifycdn.com'];
    storePages(staffToken(), 'GET', 'summary', [], $origin)->assertOk()->assertHeader('Access-Control-Allow-Origin', '*')->assertHeaderMissing('Access-Control-Allow-Credentials');
    storePages('a.b.c', 'GET', 'summary', [], $origin)->assertUnauthorized()->assertHeader('Access-Control-Allow-Origin', '*');
    // the rest of the API keeps its one origin
    $rest = $this->flushHeaders()->call('OPTIONS', '/v1/commerce/stores', server: ['HTTP_ORIGIN' => 'https://extensions.shopifycdn.com', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET']);
    expect($rest->headers->get('Access-Control-Allow-Origin'))->not->toBe('*')->not->toBe('https://extensions.shopifycdn.com');
});
