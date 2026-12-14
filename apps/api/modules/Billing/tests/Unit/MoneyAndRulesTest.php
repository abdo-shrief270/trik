<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Modules\Billing\Domain\Access;
use Modules\Billing\Domain\Discount;
use Modules\Billing\Domain\Interval;
use Modules\Billing\Domain\Money;
use Modules\Billing\Domain\Plan;
use Modules\Billing\Domain\SubscriptionStatus;

it('prorates in whole piastres, rounding down, never past the whole', function (): void {
    expect(Money::prorate(100_000, 1, 3))->toBe(33_333)
        ->and(Money::prorate(100_000, 3, 3))->toBe(100_000)
        ->and(Money::prorate(100_000, 5, 3))->toBe(100_000)
        ->and(Money::prorate(-5, 1, 2))->toBe(0)
        ->and(Money::prorate(100, 1, 0))->toBe(0)
        ->and(Money::prorate(PHP_INT_MAX >> 24, 2_592_000, 2_592_000))->toBe(PHP_INT_MAX >> 24);
});

it('applies basis points rounding half up, and formats piastres', function (): void {
    expect(Money::basisPoints(49_999, 1_400))->toBe(7_000)
        ->and(Money::basisPoints(35, 1_400))->toBe(5) // 4.9
        ->and(Money::basisPoints(25, 1_400))->toBe(4) // 3.5
        ->and(Money::basisPoints(0, 1_400))->toBe(0)
        ->and(Money::format(149_900, 'EGP'))->toBe('1,499.00 EGP')
        ->and(Money::format(-5, 'EGP'))->toBe('-0.05 EGP');
});

it('prices a year as twelve months less the discount', function (): void {
    $plan = new Plan('growth', 'Growth', 149_900, 1_500, 100, 5, 2, 15);
    expect($plan->price(Interval::Month))->toBe(149_900)->and($plan->price(Interval::Year))->toBe(1_528_980);
    expect(Interval::Month->after(CarbonImmutable::parse('2027-01-31'))->toDateString())->toBe('2027-02-28');
});

it('takes a discount off the plan price only while it has invoices left, never below zero', function (): void {
    expect((new Discount('percent', 50, 1))->off(49_900))->toBe(24_950)
        ->and((new Discount('percent', 100, null))->off(49_900))->toBe(49_900)
        ->and((new Discount('fixed', 100_000, 2))->off(49_900))->toBe(49_900)
        ->and((new Discount('fixed', 5_000, 0))->off(49_900))->toBe(0)
        ->and((new Discount('percent', 33, 1))->off(10))->toBe(3);
});

it('limits a workspace only after the trial, the grace period or the term', function (): void {
    $now = CarbonImmutable::parse('2027-01-10 12:00:00');
    expect(Access::restriction(SubscriptionStatus::Active, null, null, 7, $now))->toBeNull()
        ->and(Access::restriction(SubscriptionStatus::Trialing, $now->addSecond(), null, 7, $now))->toBeNull()
        ->and(Access::restriction(SubscriptionStatus::Trialing, $now, null, 7, $now))->toBe('trial_ended')
        ->and(Access::restriction(SubscriptionStatus::PastDue, null, $now->subDays(6), 7, $now))->toBeNull()
        ->and(Access::restriction(SubscriptionStatus::PastDue, null, $now->subDays(7), 7, $now))->toBe('payment_overdue')
        ->and(Access::restriction(SubscriptionStatus::Expired, null, null, 7, $now))->toBe('trial_ended')
        ->and(Access::restriction(SubscriptionStatus::Cancelled, null, null, 7, $now))->toBe('cancelled');
});
