<?php

declare(strict_types=1);

use Modules\Platform\Domain\AlertLevel;

$rate = fn (AlertLevel $now, int $n): AlertLevel => AlertLevel::forRate($now, $n, 25, 10);
$total = fn (AlertLevel $now, ?int $n): AlertLevel => AlertLevel::forTotal($now, $n, 100_000, 80_000);

it('opens the rate alert at 25 failures in 5 minutes and warns below', function () use ($rate): void {
    expect($rate(AlertLevel::Ok, 0))->toBe(AlertLevel::Ok)
        ->and($rate(AlertLevel::Ok, 1))->toBe(AlertLevel::Warn)
        ->and($rate(AlertLevel::Ok, 24))->toBe(AlertLevel::Warn)
        ->and($rate(AlertLevel::Ok, 25))->toBe(AlertLevel::Alert)
        ->and($rate(AlertLevel::Warn, 24))->toBe(AlertLevel::Warn)
        ->and($rate(AlertLevel::Warn, 0))->toBe(AlertLevel::Ok)
        ->and($rate(AlertLevel::Warn, 300))->toBe(AlertLevel::Alert);
});

it('keeps an open rate alert down to 10 (hysteresis), then warns, then clears', function () use ($rate): void {
    expect($rate(AlertLevel::Alert, 24))->toBe(AlertLevel::Alert)
        ->and($rate(AlertLevel::Alert, 12))->toBe(AlertLevel::Alert)
        ->and($rate(AlertLevel::Alert, 10))->toBe(AlertLevel::Alert)
        ->and($rate(AlertLevel::Alert, 9))->toBe(AlertLevel::Warn)
        ->and($rate(AlertLevel::Alert, 1))->toBe(AlertLevel::Warn)
        ->and($rate(AlertLevel::Alert, 0))->toBe(AlertLevel::Ok)
        // a warn at 12 doesn't open it: only 25 does
        ->and($rate(AlertLevel::Warn, 12))->toBe(AlertLevel::Warn);
});

it('opens the total alert at 100,000 rows kept and closes it under 80,000; an unknown estimate changes nothing', function () use ($total): void {
    expect($total(AlertLevel::Ok, 99_999))->toBe(AlertLevel::Ok)
        ->and($total(AlertLevel::Ok, 100_000))->toBe(AlertLevel::Alert)
        ->and($total(AlertLevel::Alert, 85_000))->toBe(AlertLevel::Alert)
        ->and($total(AlertLevel::Alert, 80_000))->toBe(AlertLevel::Alert)
        ->and($total(AlertLevel::Alert, 79_999))->toBe(AlertLevel::Ok)
        ->and($total(AlertLevel::Ok, 85_000))->toBe(AlertLevel::Ok)
        ->and($total(AlertLevel::Ok, null))->toBe(AlertLevel::Ok)
        ->and($total(AlertLevel::Alert, null))->toBe(AlertLevel::Alert);
});
