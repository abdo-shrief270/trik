<?php

declare(strict_types=1);

/* Browser cookies for the store consent flows (#564 review): required, not a test file. */

use Illuminate\Testing\TestResponse;
use Modules\Commerce\Application\Consent\BrowserBinding;
use Pest\Support\HigherOrderTapProxy;
use Tests\TestCase;

/** Another browser: every cookie dropped, then the given ones (name => raw value, as a browser sends them). */
function browserWith(array $cookies = []): TestCase
{
    $proxy = test();
    /** @var TestCase $test */
    $test = $proxy instanceof HigherOrderTapProxy ? $proxy->target : $proxy;
    foreach (['defaultCookies', 'unencryptedCookies'] as $property) {
        (new ReflectionProperty($test, $property))->setValue($test, []);
    }
    foreach ($cookies as $name => $value) {
        $test->withUnencryptedCookie($name, $value);
    }
    app('auth')->forgetGuards();

    return $test->flushHeaders();
}

/** The consent cookie a response set for $flow, as the browser would keep it; the test client then sends it back. */
function keepConsentCookie(TestResponse $response, string $flow): string
{
    $cookie = $response->getCookie(BrowserBinding::name($flow), false);
    expect($cookie)->not->toBeNull()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($cookie->getDomain())->toBeNull();
    test()->withUnencryptedCookie($cookie->getName(), (string) $cookie->getValue());

    return (string) $cookie->getValue();
}
