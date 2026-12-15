<?php

declare(strict_types=1);

use Modules\Confirmation\Domain\CallOutcome;
use Modules\Confirmation\Domain\CallPriority;
use Modules\Confirmation\Domain\PhoneRules;
use Modules\Confirmation\Domain\RiskActionRule;
use Modules\Payments\Domain\DepositAmount;

it('tells a mobile number that cannot exist from a real one (#198)', function (string $digits, bool $invalid): void {
    expect(PhoneRules::invalid($digits))->toBe($invalid);
})->with([
    'Egypt, Vodafone' => ['201012345678', false],
    'Egypt, WE' => ['201512345678', false],
    'Egypt, a landline prefix' => ['201312345678', true],
    'Egypt, too short' => ['20101234567', true],
    'Saudi mobile' => ['966512345678', false],
    'Saudi, not a mobile' => ['966112345678', true],
    'UAE mobile' => ['971501234567', false],
    'all one digit' => ['201111111111', true],
    'another country: not judged' => ['447700900123', false],
]);

it('picks the strongest risk action the score meets, and never a weaker one later (#190)', function (): void {
    expect(RiskActionRule::decide(null, 30, 50, 80))->toBeNull()
        ->and(RiskActionRule::decide(20, 30, 50, 80))->toBeNull()
        ->and(RiskActionRule::decide(35, 30, 50, 80))->toBe(['deposit', 30])
        ->and(RiskActionRule::decide(60, 30, 50, 80))->toBe(['call', 50])
        ->and(RiskActionRule::decide(95, 30, 50, 80))->toBe(['hold', 80])
        ->and(RiskActionRule::decide(95, 30, null, null))->toBe(['deposit', 30])
        ->and(RiskActionRule::stronger('call', 'deposit'))->toBeTrue()
        ->and(RiskActionRule::stronger('hold', 'call'))->toBeTrue()
        ->and(RiskActionRule::stronger('deposit', 'call'))->toBeFalse()
        ->and(RiskActionRule::stronger('call', 'call'))->toBeFalse()
        ->and(RiskActionRule::stronger('deposit', null))->toBeTrue();
});

it('works out a deposit in whole pounds, never more than the order (#191)', function (): void {
    expect(DepositAmount::of('percent', 20, 95000))->toBe(19000)
        ->and(DepositAmount::of('percent', 15, 95050))->toBe(14300) // 142.58 rounds up to 143
        ->and(DepositAmount::of('fixed', 5000, 95000))->toBe(5000)
        ->and(DepositAmount::of('fixed', 500000, 95000))->toBe(95000)
        ->and(DepositAmount::of('percent', 100, 95000))->toBe(95000)
        ->and(fn () => DepositAmount::of('fixed', 100, 0))->toThrow(InvalidArgumentException::class);
});

it('ranks calls by value, risk and waiting, and a due call-back first (#193)', function (): void {
    $small = CallPriority::of(20000, 10, 0, false);
    $big = CallPriority::of(400000, 10, 0, false);
    $risky = CallPriority::of(20000, 90, 0, false);
    $waiting = CallPriority::of(20000, 10, 3 * 3600, false);
    $callback = CallPriority::of(20000, 10, 0, true);

    expect($small)->toBe(2 + 5)
        ->and($big)->toBeGreaterThan($small)
        ->and($risky)->toBeGreaterThan($small)
        ->and($waiting)->toBe(2 + 5 + 18)
        ->and(CallPriority::of(99_000_000, 100, 10 ** 7, false))->toBe(50 + 50 + 50)
        ->and($callback)->toBeGreaterThan(CallPriority::of(400000, 90, 3 * 3600, false)); // a promised call-back before a big risky order
});

it('keeps the call in the queue only for no answer and call back later', function (): void {
    expect(array_values(array_filter(CallOutcome::cases(), fn (CallOutcome $o): bool => $o->keepsCall())))->toBe([CallOutcome::NoAnswer, CallOutcome::CallBack])
        ->and(CallOutcome::values())->toBe(['no_answer', 'wrong_number', 'call_back', 'confirmed', 'cancelled', 'refused']);
});
