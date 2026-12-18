<?php

declare(strict_types=1);

use Modules\Contacts\Domain\TombstoneToken;

const TT_WS = '0193f1a2-0000-7000-8000-000000000001';
const TT_OTHER = '0193f1a2-0000-7000-8000-000000000002';

it('seals a number deterministically, per workspace and key, as 64 hex characters without the number', function (): void {
    $key = TombstoneToken::key(random_bytes(32));
    $token = TombstoneToken::seal(TT_WS, '201012345678', $key);

    expect($token)->toMatch('/^[0-9a-f]{64}$/')
        ->and(TombstoneToken::seal(TT_WS, '201012345678', $key))->toBe($token)
        ->and(TombstoneToken::seal(TT_WS, '201012345679', $key))->not->toBe($token)
        ->and(TombstoneToken::seal(TT_OTHER, '201012345678', $key))->not->toBe($token)
        ->and(TombstoneToken::seal(TT_WS, '201012345678', TombstoneToken::key(random_bytes(32))))->not->toBe($token)
        ->and($token)->not->toContain('1012345678')
        ->and($token)->not->toBe(hash('sha256', '201012345678'));
});

it('opens a token only with its key and workspace, and reseals it to another key without the number', function (): void {
    $old = TombstoneToken::key(random_bytes(32));
    $new = TombstoneToken::key(random_bytes(32));
    $token = TombstoneToken::seal(TT_WS, '201012345678', $old);

    expect(TombstoneToken::open(TT_WS, $token, $old))->toBeString()
        ->and(TombstoneToken::open(TT_WS, $token, $new))->toBeNull()
        ->and(TombstoneToken::open(TT_OTHER, $token, $old))->toBeNull()
        ->and(TombstoneToken::open(TT_WS, 'not-a-token', $old))->toBeNull()
        ->and(TombstoneToken::reseal(TT_WS, $token, $old, $new))->toBe(TombstoneToken::seal(TT_WS, '201012345678', $new))
        ->and(TombstoneToken::reseal(TT_WS, $token, $new, $old))->toBeNull()
        // a legacy (#588) HMAC is no token of any key
        ->and(TombstoneToken::open(TT_WS, TombstoneToken::legacy(TT_WS, '201012345678', TombstoneToken::legacySecret('base64:abc')), $old))->toBeNull();
});
