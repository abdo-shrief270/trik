<?php

declare(strict_types=1);

use App\Support\Http\SafeUrl;
use App\Support\Http\StaticHostResolver;
use App\Support\Http\UnsafeUrl;
use Illuminate\Support\Facades\Http;

/* SSRF protection for addresses sellers give Trik (store URLs, webhook endpoints). */

function safeUrl(array $answers = ['*' => ['93.184.216.34']]): SafeUrl
{
    return new SafeUrl(new StaticHostResolver($answers));
}

it('accepts public https addresses and pins the resolved address', function (): void {
    $target = safeUrl()->check('https://Shop.Example.com/path?x=1');
    expect($target->host)->toBe('shop.example.com')->and($target->resolveEntry())->toBe('shop.example.com:443:93.184.216.34');
});

it('refuses what could reach Trik itself or a private network', function (string $url, string $reason, array $dns): void {
    expect(fn () => safeUrl($dns)->check($url))->toThrow(fn (UnsafeUrl $e) => expect($e->reason)->toBe($reason));
})->with([
    ['http://shop.example.com', 'scheme', ['*' => ['93.184.216.34']]],
    ['ftp://shop.example.com', 'scheme', ['*' => ['93.184.216.34']]],
    ['https://u:p@shop.example.com', 'credentials', ['*' => ['93.184.216.34']]],
    ['https://shop.example.com:22', 'port', ['*' => ['93.184.216.34']]],
    ['https://127.0.0.1', 'host', []],
    ['https://[::1]', 'host', []],
    ['https://2130706433', 'host', []],
    ['https://127.1', 'host', []],
    ['https://0177.0.0.1', 'host', []],
    ['https://0x7f.0.0.1', 'host', []],
    ['https://0x7f000001', 'host', []],
    ['https://169.254.169.254.', 'host', []],
    ['https://[::ffff:127.0.0.1]', 'host', []],
    ['https://localhost', 'host', []],
    ['https://api.internal', 'host', []],
    ['https://nowhere.example', 'unresolvable', []],
    ['https://a.example', 'private-address', ['*' => ['10.1.2.3']]],
    ['https://a.example', 'private-address', ['*' => ['172.16.0.1']]],
    ['https://a.example', 'private-address', ['*' => ['192.168.0.10']]],
    ['https://a.example', 'private-address', ['*' => ['127.0.0.53']]],
    ['https://a.example', 'private-address', ['*' => ['169.254.169.254']]],
    ['https://a.example', 'private-address', ['*' => ['100.64.0.1']]],
    ['https://a.example', 'private-address', ['*' => ['0.0.0.0']]],
    ['https://a.example', 'private-address', ['*' => ['fd00::1']]],
    ['https://a.example', 'private-address', ['*' => ['fe80::1']]],
    ['https://a.example', 'private-address', ['*' => ['::ffff:10.0.0.1']]],
    ['https://a.example', 'private-address', ['*' => ['::7f00:1']]], // IPv4-compatible ::127.0.0.1
    ['https://a.example', 'private-address', ['*' => ['100.100.100.200']]], // Alibaba metadata
    ['https://a.example', 'private-address', ['*' => ['64:ff9b::a9fe:a9fe']]],
    ['https://a.example', 'private-address', ['*' => ['93.184.216.34', '10.0.0.1']]], // any private answer refuses
]);

it('sends without following redirects, and follows them by hand only when asked, checking each hop', function (): void {
    Http::fake([
        'https://a.example/start' => Http::response('', 302, ['Location' => 'https://b.example/next']),
        'https://b.example/next' => Http::response('', 302, ['Location' => 'https://evil.example/']),
        '*' => Http::response('ok'),
    ]);
    $safe = safeUrl(['a.example' => ['93.184.216.34'], 'b.example' => ['93.184.216.35'], 'evil.example' => ['127.0.0.1']]);

    expect($safe->send(Http::timeout(5), 'GET', 'https://a.example/start')->status())->toBe(302);
    expect(fn () => $safe->send(Http::timeout(5), 'GET', 'https://a.example/start', [], 3))->toThrow(UnsafeUrl::class);
    expect($safe->send(Http::timeout(5), 'POST', 'https://a.example/start', [], 3)->status())->toBe(302); // never re-sends a POST
});
