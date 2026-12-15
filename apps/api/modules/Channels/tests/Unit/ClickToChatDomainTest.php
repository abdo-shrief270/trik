<?php

declare(strict_types=1);

use Modules\Channels\Domain\ClickFilter;
use Modules\Channels\Domain\LinkCode;
use Modules\Channels\Domain\PersonalToken;
use Modules\Channels\Domain\RefToken;
use Modules\Channels\Domain\Visit;
use Modules\Channels\Domain\WhatsAppLink;

it('makes random codes in its alphabet', function (): void {
    $codes = array_map(fn (): string => LinkCode::make(), range(1, 200));
    expect(count(array_unique($codes)))->toBe(200);
    foreach ($codes as $code) {
        expect(LinkCode::valid($code))->toBeTrue();
    }
    expect(LinkCode::valid('k7x2q9ab3'))->toBeFalse()   // too short
        ->and(LinkCode::valid('k7x2q9ab3i'))->toBeFalse() // no i, l, o, u
        ->and(LinkCode::valid('K7X2Q9AB3M'))->toBeFalse()
        ->and(LinkCode::valid(LinkCode::make(16), 16))->toBeTrue();
});

it('appends the ref and finds it again, also when the customer edits around it', function (): void {
    expect(RefToken::append('  عايز أعرف أكتر  ', 'k7x2q9ab3m'))->toBe("عايز أعرف أكتر\n\nref: k7x2q9ab3m")
        ->and(RefToken::append('', 'k7x2q9ab3m'))->toBe('ref: k7x2q9ab3m')
        ->and(RefToken::find("عايز أعرف أكتر\n\nref: k7x2q9ab3m"))->toBe('k7x2q9ab3m')
        ->and(RefToken::find('السلام عليكم REF:K7X2Q9AB3M شكرا'))->toBe('k7x2q9ab3m')
        ->and(RefToken::find('ref k7x2q9ab3m'))->toBe('k7x2q9ab3m')
        ->and(RefToken::find('preference: k7x2q9ab3m'))->toBeNull()   // not a word "ref"
        ->and(RefToken::find('ref: k7x2q9ab3mz'))->toBeNull()        // longer than a code
        ->and(RefToken::find('ref: short'))->toBeNull()
        ->and(RefToken::find(null))->toBeNull();
});

it('seals a phone in a personal token only its own key opens', function (): void {
    $key = random_bytes(16);
    $token = PersonalToken::make($key, '201012345678');
    expect($token)->toHaveLength(PersonalToken::LENGTH)->toMatch('/^[A-Za-z0-9_-]+$/')
        ->and(PersonalToken::read($key, (string) $token))->toBe('201012345678')
        ->and(PersonalToken::read(random_bytes(16), (string) $token))->toBeNull()
        ->and(PersonalToken::read($key, str_repeat('A', 22)))->toBeNull()
        ->and(PersonalToken::read($key, substr((string) $token, 0, 21).((string) $token)[21] === 'A' ? 'B' : 'A'))->toBeNull()
        ->and(PersonalToken::read($key, 'short'))->toBeNull()
        ->and(PersonalToken::make($key, 'not-a-phone'))->toBeNull()
        // deterministic: nothing stored per recipient
        ->and(PersonalToken::make($key, '201012345678'))->toBe($token);
});

it('counts people, not previews, bots or prefetches', function (string $method, ?string $ua, array $headers, bool $person): void {
    expect(ClickFilter::isPerson($method, $ua, $headers))->toBe($person);
})->with([
    'a phone browser' => ['GET', 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Instagram 300.0', [], true],
    'a desktop browser' => ['GET', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36', [], true],
    'WhatsApp\'s preview' => ['GET', 'WhatsApp/2.23.20.0 A', [], false],
    'Facebook\'s crawler' => ['GET', 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)', [], false],
    'Googlebot' => ['GET', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', [], false],
    'curl' => ['GET', 'curl/8.5.0', [], false],
    'Telegram\'s preview' => ['GET', 'TelegramBot (like TwitterBot)', [], false],
    'LinkedIn\'s preview' => ['GET', 'LinkedInBot/1.0 (compatible; Mozilla/5.0; Apache-HttpClient +http://www.linkedin.com)', [], false],
    'Discord\'s preview' => ['GET', 'Mozilla/5.0 (compatible; Discordbot/2.0; +https://discordapp.com)', [], false],
    'Telegram\'s in-app browser' => ['GET', 'Mozilla/5.0 (Linux; Android 14; SM-A546E) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36 Telegram-Android/11.5.3', [], true],
    'LinkedIn\'s in-app browser' => ['GET', 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 [LinkedInApp]/9.29', [], true],
    'no user agent' => ['GET', null, [], false],
    'HEAD' => ['HEAD', 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0', [], false],
    'a prefetch' => ['GET', 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0', ['sec-purpose' => 'prefetch;prerender'], false],
]);

it('hashes visitors per day, never keeping the IP', function (): void {
    $a = Visit::visitor('key', '2026-12-15', '41.33.1.2', 'UA');
    expect($a)->toHaveLength(32)->not->toContain('41.33')
        ->and(Visit::visitor('key', '2026-12-15', '41.33.1.2', 'UA'))->toBe($a)
        ->and(Visit::visitor('key', '2026-12-16', '41.33.1.2', 'UA'))->not->toBe($a);
});

it('goes to wa.me with the number and the message, in the visitor\'s language', function (): void {
    expect(WhatsAppLink::to('201000000000', "أهلا\n\nref: k7x2q9ab3m"))->toBe('https://wa.me/201000000000?text='.rawurlencode("أهلا\n\nref: k7x2q9ab3m"))
        ->and(WhatsAppLink::to('+20 100', 'x'))->toBeNull()
        ->and(WhatsAppLink::language(null, 'en-US,en;q=0.9,ar;q=0.8'))->toBe('en')
        ->and(WhatsAppLink::language(null, 'ar-EG,ar;q=0.9,en;q=0.8'))->toBe('ar')
        ->and(WhatsAppLink::language(null, null))->toBe('ar')
        ->and(WhatsAppLink::language('en', 'ar'))->toBe('en')
        ->and(WhatsAppLink::language('fr', 'fr-FR'))->toBe('ar');
});
