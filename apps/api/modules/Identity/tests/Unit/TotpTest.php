<?php

declare(strict_types=1);

use Modules\Identity\Domain\Totp;

// RFC 6238, Appendix B: the SHA-1 seed "12345678901234567890", 8 digits.
$seed = Totp::base32Encode('12345678901234567890');

it('matches the RFC 6238 test vectors', function (int $time, string $expected) use ($seed): void {
    expect(Totp::code($seed, Totp::step($time), 8))->toBe($expected);
})->with([
    [59, '94287082'],
    [1111111109, '07081804'],
    [1111111111, '14050471'],
    [1234567890, '89005924'],
    [2000000000, '69279037'],
    [20000000000, '65353130'],
]);

it('round-trips base32 and makes 160-bit secrets', function (): void {
    expect(Totp::base32Decode(Totp::base32Encode('12345678901234567890')))->toBe('12345678901234567890')
        ->and(Totp::base32Encode('12345678901234567890'))->toBe('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ')
        ->and(strlen(Totp::newSecret()))->toBe(32)
        ->and(Totp::newSecret())->not->toBe(Totp::newSecret());
});

it('accepts the code for now and one step either side, and nothing else', function (): void {
    $secret = Totp::newSecret();
    $t = 1_800_000_000;
    $now = Totp::step($t);

    expect(Totp::verify($secret, Totp::code($secret, $now), $t))->toBe($now)
        ->and(Totp::verify($secret, Totp::code($secret, $now - 1), $t))->toBe($now - 1)
        ->and(Totp::verify($secret, Totp::code($secret, $now + 1), $t))->toBe($now + 1)
        ->and(Totp::verify($secret, Totp::code($secret, $now - 2), $t))->toBeNull()
        ->and(Totp::verify($secret, Totp::code($secret, $now + 2), $t))->toBeNull()
        ->and(Totp::verify($secret, '12345', $t))->toBeNull()
        ->and(Totp::verify($secret, 'abcdef', $t))->toBeNull()
        ->and(Totp::verify($secret, substr(Totp::code($secret, $now), 0, 3).' '.substr(Totp::code($secret, $now), 3), $t))->toBe($now);
});

it('never accepts the same step twice', function (): void {
    $secret = Totp::newSecret();
    $t = 1_800_000_000;
    $now = Totp::step($t);

    expect(Totp::verify($secret, Totp::code($secret, $now), $t, lastUsedStep: $now))->toBeNull()
        ->and(Totp::verify($secret, Totp::code($secret, $now - 1), $t, lastUsedStep: $now))->toBeNull()
        ->and(Totp::verify($secret, Totp::code($secret, $now + 1), $t, lastUsedStep: $now))->toBe($now + 1);
});

it('builds the link authenticator apps read', function (): void {
    expect(Totp::uri('JBSWY3DPEHPK3PXP', 'nour@example.com'))
        ->toBe('otpauth://totp/Trik:nour%40example.com?secret=JBSWY3DPEHPK3PXP&issuer=Trik&algorithm=SHA1&digits=6&period=30');
});
