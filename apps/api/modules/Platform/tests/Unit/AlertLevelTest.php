<?php

declare(strict_types=1);

use Modules\Platform\Domain\AlertLevel;

$rate = fn (AlertLevel $now, int $n): AlertLevel => AlertLevel::forRate($now, $n, 25, 10);
$total = fn (AlertLevel $now, int $n): AlertLevel => AlertLevel::forTotal($now, $n, 100_000, 80_000);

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

it('opens the total alert at 100,000 rows kept and closes it under 80,000', function () use ($total): void {
    expect($total(AlertLevel::Ok, 99_999))->toBe(AlertLevel::Ok)
        ->and($total(AlertLevel::Ok, 100_000))->toBe(AlertLevel::Alert)
        ->and($total(AlertLevel::Alert, 85_000))->toBe(AlertLevel::Alert)
        ->and($total(AlertLevel::Alert, 80_000))->toBe(AlertLevel::Alert)
        ->and($total(AlertLevel::Alert, 79_999))->toBe(AlertLevel::Ok)
        ->and($total(AlertLevel::Ok, 85_000))->toBe(AlertLevel::Ok)
        ->and($total(AlertLevel::Alert, 0))->toBe(AlertLevel::Ok);
});

describe('forValue (a warn line, an alert line, a lower recovery line)', function (): void {
    it('warns, alerts, and stays open down to the recovery line', function (): void {
        expect(AlertLevel::forValue(AlertLevel::Ok, 0, 150, 300, 120))->toBe(AlertLevel::Ok)
            ->and(AlertLevel::forValue(AlertLevel::Ok, 150, 150, 300, 120))->toBe(AlertLevel::Warn)
            ->and(AlertLevel::forValue(AlertLevel::Warn, 300, 150, 300, 120))->toBe(AlertLevel::Alert)
            ->and(AlertLevel::forValue(AlertLevel::Alert, 120, 150, 300, 120))->toBe(AlertLevel::Alert)
            ->and(AlertLevel::forValue(AlertLevel::Alert, 119, 150, 300, 120))->toBe(AlertLevel::Ok)
            ->and(AlertLevel::forValue(AlertLevel::Ok, 200, 150, 300, 120))->toBe(AlertLevel::Warn);
    });

    it('closes at the alert line when no recovery line is given, and never alerts without an alert line', function (): void {
        expect(AlertLevel::forValue(AlertLevel::Alert, 299, 150, 300))->toBe(AlertLevel::Warn)
            ->and(AlertLevel::forValue(AlertLevel::Ok, 0.99, 0.95, null))->toBe(AlertLevel::Warn)
            ->and(AlertLevel::forValue(AlertLevel::Alert, 0.5, 0.95, null))->toBe(AlertLevel::Ok);
    });

    it('takes the loudest of several', function (): void {
        expect(AlertLevel::loudest())->toBe(AlertLevel::Ok)
            ->and(AlertLevel::loudest(AlertLevel::Warn, AlertLevel::Ok))->toBe(AlertLevel::Warn)
            ->and(AlertLevel::loudest(AlertLevel::Warn, AlertLevel::Alert, AlertLevel::Ok))->toBe(AlertLevel::Alert);
    });
});
