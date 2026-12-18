<?php

declare(strict_types=1);

use Modules\Profit\Domain\AdPlatform;
use Modules\Profit\Domain\AdSpendCsv;
use Modules\Profit\Domain\CostSettings;
use Modules\Profit\Domain\CsvTable;
use Modules\Profit\Domain\Currency;
use Modules\Profit\Domain\DayAllocation;
use Modules\Profit\Domain\OrderFacts;
use Modules\Profit\Domain\ProductCostCsv;
use Modules\Profit\Domain\ProfitFormula;
use Modules\Profit\Domain\Split;

describe('split', function (): void {
    it('splits evenly and weighted without losing a piastre', function (int $amount, array $weights): void {
        $even = Split::even($amount, count($weights));
        $weighted = Split::weighted($amount, $weights);

        expect(array_sum($even))->toBe($amount)->and(array_sum($weighted))->toBe($amount)
            ->and(max($even) - min($even))->toBeLessThanOrEqual(1)
            ->and(array_is_list($weighted))->toBeTrue();
    })->with([
        [100, [1, 1, 1]],
        [1, [5, 5, 5]],
        [99_999, [1, 2, 3, 4]],
        [0, [1, 2]],
        [-7, [1, 1]],
        [12_345, [0, 0, 0]],
    ]);

    it('gives remainders to the earlier parts, the same every time', function (): void {
        expect(Split::even(10, 3))->toBe([4, 3, 3])
            ->and(Split::weighted(10, [1, 1, 1]))->toBe([4, 3, 3])
            ->and(Split::weighted(100, [3, 1]))->toBe([75, 25])
            ->and(Split::even(5, 0))->toBe([]);
    });
});

describe('currency', function (): void {
    it('converts between minor units of currencies with different digits', function (): void {
        // 10.00 USD at 50.5 EGP = 505.00 EGP
        expect(Currency::convert(1000, 'USD', 'EGP', 50_500_000))->toBe(50500)
            // 1.000 KWD at 3.25 USD = 3.25 USD
            ->and(Currency::convert(1000, 'KWD', 'USD', 3_250_000))->toBe(325)
            ->and(Currency::convert(777, 'EGP', 'EGP', 1))->toBe(777);
    });

    it('converts exactly, rounding half away from zero, with no float drift', function (): void {
        // 0.29 USD at 0.5 = 0.145 → 0.15 (a float product gives 14.499… and loses the piastre)
        expect(Currency::convert(29, 'USD', 'EGP', 500_000))->toBe(15)
            ->and(Currency::convert(201, 'USD', 'EGP', 500_000))->toBe(101)
            ->and(Currency::convert(-29, 'USD', 'EGP', 500_000))->toBe(-15)
            // the intermediate product needs more than 64 bits; the result is clamped to the int range
            ->and(Currency::convert(100_000_000_000, 'USD', 'EGP', 999_999_999_999_999))->toBe(PHP_INT_MAX)
            ->and(Currency::mulDiv(1, 1, 2))->toBe(1)
            ->and(Currency::mulDiv(1, 1, 3))->toBe(0);
    });

    it('scales the platforms\' decimal amounts without float drift', function (): void {
        expect(Currency::scaleDecimal('12.345', 2))->toBe(1235)
            ->and(Currency::scaleDecimal('1.005', 2))->toBe(101)
            ->and(Currency::scaleDecimal(1.005, 2))->toBe(101)
            ->and(Currency::scaleDecimal('1234567', -4))->toBe(123)
            ->and(Currency::scaleDecimal(7, 2))->toBe(700)
            ->and(Currency::scaleDecimal('nope', 2))->toBeNull();
    });

    it('reads amounts as sellers type them and refuses the rest', function (): void {
        expect(Currency::parse('1,250.50', 'EGP'))->toBe(125050)
            ->and(Currency::parse('١٢٥٠٫٥', 'EGP'))->toBe(125050)
            ->and(Currency::parse('12', 'KWD'))->toBe(12000)
            ->and(Currency::parse('EGP 99.9', 'EGP'))->toBe(9990)
            ->and(Currency::parse('1.234', 'EGP'))->toBeNull()
            ->and(Currency::parse('-5', 'EGP'))->toBeNull()
            ->and(Currency::parse('=1+1', 'EGP'))->toBeNull()
            ->and(Currency::rateMicros('50.25'))->toBe(50_250_000)
            ->and(Currency::rateMicros('0'))->toBeNull()
            ->and(Currency::rateMicros('1e5'))->toBeNull();
    });
});

describe('the profit formula', function (): void {
    $settings = new CostSettings(shippingCost: 5000, returnCost: 4000, codFeeBps: 100, codFeeFixed: 200, paymentFeeBps: 250);

    it('counts every cost on a delivered cash-on-delivery order', function () use ($settings): void {
        $b = ProfitFormula::compute(new OrderFacts('delivered', 'cod', 100000, 100000, 40000, true, null, 300, 2000), $settings);

        expect($b->outcome)->toBe('delivered')
            ->and($b->parts())->toBe(['revenue' => 100000, 'product_cost' => 40000, 'shipping_cost' => 5000, 'return_cost' => 0, 'cod_fee' => 1200, 'payment_fee' => 0, 'message_cost' => 300, 'ad_cost' => 2000])
            ->and($b->profit())->toBe(100000 - 40000 - 5000 - 1200 - 300 - 2000)
            ->and($b->estimated())->toBeFalse();
    });

    it('charges a refused order shipping both ways and no product cost', function () use ($settings): void {
        $b = ProfitFormula::compute(new OrderFacts('returned', 'cod', 100000, 100000, 40000, true, null, 300, 2000), $settings);
        expect($b->outcome)->toBe('refused')->and($b->revenue)->toBe(0)->and($b->productCost)->toBe(0)
            ->and($b->shippingCost)->toBe(5000)->and($b->returnCost)->toBe(4000)->and($b->codFee)->toBe(0)
            ->and($b->profit())->toBe(-(5000 + 4000 + 300 + 2000));

        // without a return cost, the outbound amount again
        $both = ProfitFormula::compute(new OrderFacts('returned', 'cod', 100000, 100000, 0, true), new CostSettings(shippingCost: 5000, codFeeBps: 0));
        expect($both->returnCost)->toBe(5000);
    });

    it('adds no return leg on top of a settled courier fee for a refused order', function () use ($settings): void {
        $b = ProfitFormula::compute(new OrderFacts('returned', 'cod', 100000, 100000, 40000, true, 7000), $settings);
        expect($b->shippingCost)->toBe(7000)->and($b->returnCost)->toBe(0)->and($b->codFee)->toBe(0)->and($b->profit())->toBe(-7000);
    });

    it('keeps only messages and ads on a cancelled order', function () use ($settings): void {
        $b = ProfitFormula::compute(new OrderFacts('cancelled', 'cod', 100000, 100000, 40000, false, null, 300, 2000), $settings);
        expect($b->profit())->toBe(-2300)->and($b->missing)->toBe([])->and($b->estimated())->toBeFalse();
    });

    it('uses the courier\'s own fee instead of shipping and the COD fee', function () use ($settings): void {
        $b = ProfitFormula::compute(new OrderFacts('delivered', 'cod', 100000, 100000, 40000, true, 6500), $settings);
        expect($b->shippingCost)->toBe(6500)->and($b->codFee)->toBe(0);
    });

    it('charges the payment fee on prepaid orders', function () use ($settings): void {
        $b = ProfitFormula::compute(new OrderFacts('delivered', 'prepaid', 100000, 0, 40000, true), $settings);
        expect($b->paymentFee)->toBe(2500)->and($b->codFee)->toBe(0);
    });

    it('marks open orders and orders with missing costs as estimated, listing what is missing', function (): void {
        $b = ProfitFormula::compute(new OrderFacts('confirmed', 'cod', 100000, 100000, 0, false, converted: false), new CostSettings);
        expect($b->outcome)->toBe('open')->and($b->estimated())->toBeTrue()
            ->and($b->missing)->toBe(['product_cost', 'shipping_cost', 'cod_fee', 'fx_rate'])
            ->and($b->profit())->toBe(100000);
        $noMessages = ProfitFormula::compute(new OrderFacts('delivered', 'cod', 1000, 1000, 0, true, 0, 50), new CostSettings(includeMessageCosts: false));
        expect($noMessages->messageCost)->toBe(0);
    });
});

describe('the day allocation', function (): void {
    it('gives an ad\'s spend to its orders, a campaign\'s to its chat link orders, and blends the rest', function (): void {
        $orders = [
            'a1' => ['ad' => 'AD1', 'campaigns' => []],
            'a2' => ['ad' => 'AD1', 'campaigns' => []],
            'l1' => ['ad' => null, 'campaigns' => ['winter']],
            'o1' => ['ad' => null, 'campaigns' => []],
        ];
        $spend = [
            ['ad_id' => 'AD1', 'campaign_id' => 'C1', 'campaign_name' => 'Winter', 'amount' => 1001],
            ['ad_id' => 'AD9', 'campaign_id' => 'C2', 'campaign_name' => 'Winter', 'amount' => 500], // no order from AD9: its campaign's
            ['ad_id' => '', 'campaign_id' => 'C3', 'campaign_name' => 'Brand', 'amount' => 400], // no match: blended
        ];
        $a = DayAllocation::allocate($orders, $spend, 103);

        expect($a['ad'])->toBe(['a1' => 501 + 100, 'a2' => 500 + 100, 'l1' => 500 + 100, 'o1' => 100])
            ->and(array_sum($a['ad']))->toBe(1901)
            ->and($a['message'])->toBe(['a1' => 26, 'a2' => 26, 'l1' => 26, 'o1' => 25])
            ->and($a['unallocated'])->toBe(0);
    });

    it('keeps the day\'s spend and costs unallocated when no order was placed', function (): void {
        $a = DayAllocation::allocate([], [['ad_id' => 'X', 'campaign_id' => '', 'campaign_name' => null, 'amount' => 700]], 50);
        expect($a)->toBe(['ad' => [], 'message' => [], 'unallocated' => 750]);
    });
});

describe('spreadsheets', function (): void {
    it('reads a product costs sheet in Arabic, reporting bad rows', function (): void {
        $csv = "\xEF\xBB\xBFكود المنتج,التكلفة,من تاريخ\nDRESS-1,120.50,2026-11-01\nDRESS-2,abc,\n,10,\nDRESS-3,15,31/12/2026\n";
        $r = ProductCostCsv::parse(CsvTable::read($csv), 'EGP', '2026-12-18');

        expect($r['costs'])->toBe([
            ['sku' => 'DRESS-1', 'cost' => 12050, 'currency' => 'EGP', 'effective_from' => '2026-11-01'],
            ['sku' => 'DRESS-3', 'cost' => 1500, 'currency' => 'EGP', 'effective_from' => '2026-12-31'],
        ])->and($r['rejected'])->toBe(2)
            ->and(array_column($r['errors'], 'reason'))->toBe(['invalid_amount', 'invalid_sku']);
    });

    it('reads a Meta Ads Manager export, with the currency from the spend header', function (): void {
        $csv = "Reporting starts,Campaign name,Ad set name,Ad name,Ad ID,Amount spent (USD),Impressions,Link clicks\n"
            ."2026-12-01,Winter,Women,Dress 1,120200000,12.34,1500,40\n"
            ."2026-12-01,Winter,Women,Dress 1,120200000,0.66,100,2\n"
            ."not a day,Winter,Women,Dress 1,120200000,1,1,1\n";
        $r = AdSpendCsv::parse(CsvTable::read($csv), AdPlatform::Meta, 'EGP');

        expect($r['spend'])->toHaveCount(1)
            ->and($r['spend'][0])->toMatchArray(['platform' => 'meta', 'day' => '2026-12-01', 'campaign_id' => 'Winter', 'campaign_name' => 'Winter', 'ad_id' => '120200000', 'currency' => 'USD', 'spend' => 1300, 'impressions' => 1600, 'clicks' => 42])
            ->and($r['rejected'])->toBe(1);
    });

    it('needs a platform, a day and a spend column', function (): void {
        $r = AdSpendCsv::parse(CsvTable::read("Day,Spend\n2026-12-01,10\n"), null, 'EGP');
        expect($r['errors'][0]['reason'])->toBe('missing_columns');
        $tiktok = AdSpendCsv::parse(CsvTable::read("platform;date;campaign;cost\nTikTok;2026-12-02;Eid;100\nfoo;2026-12-02;Eid;5\n"), null, 'EGP');
        expect($tiktok['spend'][0]['platform'])->toBe('tiktok')->and($tiktok['errors'][0]['reason'])->toBe('invalid_platform');
    });
});
