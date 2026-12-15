<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Modules\MessageCosts\Application\CostCounters;
use Modules\MessageCosts\Application\LocalEstimate;
use Modules\MessageCosts\Domain\BudgetLevels;
use Modules\MessageCosts\Domain\Market;
use Modules\MessageCosts\Domain\PricingCategory;
use Modules\MessageCosts\Domain\RateCard;
use Modules\WhatsApp\Application\Events\DeliveredMessage;

it('finds the pricing market from the country code', function (string $phone, Market $market): void {
    expect(Market::fromPhone($phone))->toBe($market);
})->with([
    ['201012345678', Market::Egypt],
    ['00201012345678', Market::Egypt],
    ['966501234567', Market::SaudiArabia],
    ['971501234567', Market::Uae],
    ['96550123456', Market::RestOfMiddleEast],
    ['97433123456', Market::RestOfMiddleEast],
    ['212612345678', Market::Other], // Morocco: not 20
    ['14155550100', Market::Other],
    ['', Market::Other],
]);

it('folds Meta\'s categories into the four rated ones', function (): void {
    expect(PricingCategory::fromMeta('MARKETING'))->toBe(PricingCategory::Marketing)
        ->and(PricingCategory::fromMeta('marketing_lite'))->toBe(PricingCategory::Marketing)
        ->and(PricingCategory::fromMeta('authentication_international'))->toBe(PricingCategory::Authentication)
        ->and(PricingCategory::fromMeta('referral_conversion'))->toBe(PricingCategory::Service)
        ->and(PricingCategory::fromMeta('utility'))->toBe(PricingCategory::Utility)
        ->and(PricingCategory::fromMeta('nonsense'))->toBeNull()
        ->and(PricingCategory::fromMeta(null))->toBeNull();
});

it('classifies why a message was free', function (array $m, string $category, ?string $free): void {
    $msg = new DeliveredMessage('n', '201000000000', CarbonImmutable::now(), $m['source'] ?? 'api', $m['template'] ?? false, null,
        $m['category'] ?? null, $m['billable'] ?? null, $m['type'] ?? null, $m['subtype'] ?? null);
    [$c, $f] = CostCounters::classify($msg);
    expect($c->value)->toBe($category)->and($f)->toBe($free);
})->with([
    'meta billable' => [['category' => 'marketing', 'billable' => true, 'type' => 'regular'], 'marketing', null],
    'entry point' => [['category' => 'utility', 'billable' => false, 'type' => 'free_entry_point'], 'utility', 'entry_point'],
    'referral' => [['category' => 'referral_conversion', 'billable' => false], 'service', 'entry_point'],
    'free tier' => [['category' => 'service', 'billable' => false, 'type' => 'free_customer_service', 'subtype' => 'free_tier'], 'service', 'free_tier'],
    'service window' => [['category' => 'utility', 'billable' => false, 'type' => 'free_customer_service'], 'utility', 'service_window'],
    'billable false' => [['category' => 'utility', 'billable' => false], 'utility', 'free'],
    'service paid' => [['category' => 'service', 'billable' => true, 'type' => 'regular'], 'service', null],
    'no pricing, text' => [[], 'service', 'free_tier'],
    'no pricing, template' => [['template' => true], 'utility', null],
    'no pricing, broadcast' => [['template' => true, 'source' => 'campaign'], 'marketing', null],
]);

it('raises each budget level once, the highest when several are crossed', function (): void {
    expect(BudgetLevels::crossed(1000, [], 499, [], []))->toBe([])
        ->and(BudgetLevels::crossed(1000, [], 500, [], []))->toBe([['scope' => 'total', 'level' => 50, 'spent' => 500, 'limit' => 1000]])
        ->and(BudgetLevels::crossed(1000, [], 850, [], ['total' => 50]))->toBe([['scope' => 'total', 'level' => 80, 'spent' => 850, 'limit' => 1000]])
        ->and(BudgetLevels::crossed(1000, [], 850, [], ['total' => 80]))->toBe([])
        ->and(BudgetLevels::crossed(null, ['marketing' => 100], 0, ['marketing' => 100], []))->toBe([['scope' => 'marketing', 'level' => 100, 'spent' => 100, 'limit' => 100]])
        ->and(BudgetLevels::level(0, 0))->toBeNull()
        ->and(BudgetLevels::level(1, 0))->toBe(100)
        ->and(BudgetLevels::percent(1720, 1000))->toBe(172)
        ->and(BudgetLevels::alertedIn('2026-12', ['month' => '2026-11', 'total' => 100]))->toBe([])
        ->and(BudgetLevels::alertedIn('2026-12', ['month' => '2026-12', 'total' => 80]))->toBe(['total' => 80]);
});

it('converts to pounds as an estimate, in piastres', function (): void {
    config(['message_costs.egp_per_usd' => 48.5]);
    expect(LocalEstimate::egp(1_000_000))->toBe(['currency' => 'EGP', 'amount_minor' => 4850, 'rate_per_usd' => 48.5, 'estimate' => true])
        ->and(LocalEstimate::egp(3600)['amount_minor'])->toBe(17);
    config(['message_costs.egp_per_usd' => 'nope']);
    expect(LocalEstimate::rate())->toBe(50.0);
});

it('seeds a rate for every market and category', function (): void {
    foreach (Market::values() as $market) {
        expect(array_keys(RateCard::RATES[$market]))->toBe(PricingCategory::values());
    }
});
