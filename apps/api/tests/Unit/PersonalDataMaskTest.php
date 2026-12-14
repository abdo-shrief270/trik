<?php

declare(strict_types=1);

use App\Support\Privacy\PersonalDataMask;

it('masks phones and emails the same way everywhere (#85)', function (): void {
    expect(PersonalDataMask::phone('201012345678', false))->toBe('+2010••••5678')
        ->and(PersonalDataMask::phone('+20 101 234 5678', false))->toBe('+2010••••5678')
        ->and(PersonalDataMask::phone('966501234567', false))->toBe('+9665••••4567')
        ->and(PersonalDataMask::phone('1234567', false))->toBe('+12•••67')
        ->and(PersonalDataMask::phone('123', false))->toBe('••••')
        ->and(PersonalDataMask::phone(null, false))->toBeNull()
        ->and(PersonalDataMask::phone('201012345678', true))->toBe('201012345678')
        ->and(PersonalDataMask::email('mona@example.com', false))->toBe('m•••@example.com')
        ->and(PersonalDataMask::email('nope', false))->toBe('••••')
        ->and(PersonalDataMask::email('mona@example.com', true))->toBe('mona@example.com');
});
