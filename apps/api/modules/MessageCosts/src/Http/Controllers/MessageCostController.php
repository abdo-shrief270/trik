<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Http\Controllers;

use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\MessageCosts\Application\Budgets;
use Modules\MessageCosts\Application\CostMeter;
use Modules\MessageCosts\Application\RateCatalog;
use Modules\MessageCosts\Domain\PricingCategory;

/** The live cost meter (#133, #134), Meta's rates, and the message budget (#136). */
final class MessageCostController
{
    public function meter(CostMeter $meter, TenantContext $tenant): JsonResponse
    {
        return response()->json(['data' => $meter->read($tenant->require())]);
    }

    public function rates(Request $request, RateCatalog $rates): JsonResponse
    {
        $in = $request->validate(['as_of' => ['sometimes', 'date_format:Y-m-d', 'after:2020-01-01', 'before:2100-01-01']]);
        $on = isset($in['as_of']) ? CarbonImmutable::createFromFormat('Y-m-d', $in['as_of']) : CarbonImmutable::now();

        return response()->json(['data' => $rates->inEffect($on ?: CarbonImmutable::now())]);
    }

    public function budget(Budgets $budgets, TenantContext $tenant): JsonResponse
    {
        return response()->json(['data' => $budgets->status($tenant->require())]);
    }

    public function updateBudget(Request $request, Budgets $budgets, TenantContext $tenant): JsonResponse
    {
        $micros = ['nullable', 'integer', 'min:0', 'max:1000000000000'];
        $rules = [
            'monthly_micros' => ['sometimes', ...$micros],
            'categories' => ['sometimes', 'array:'.implode(',', PricingCategory::values())],
            'hard_stop_marketing' => ['sometimes', 'boolean'],
        ];
        foreach (PricingCategory::values() as $category) {
            $rules['categories.'.$category] = ['sometimes', ...$micros];
        }
        /** @var array{monthly_micros?: int|null, categories?: array<string, int|null>, hard_stop_marketing?: bool} $data */
        $data = $request->validate($rules);
        if (isset($data['categories'])) {
            $data['categories'] = array_map(fn (mixed $v): ?int => $v === null ? null : (int) $v, $data['categories']);
        }
        if (array_key_exists('monthly_micros', $data) && $data['monthly_micros'] !== null) {
            $data['monthly_micros'] = (int) $data['monthly_micros'];
        }
        if (isset($data['hard_stop_marketing'])) {
            $data['hard_stop_marketing'] = (bool) $data['hard_stop_marketing'];
        }

        return response()->json(['data' => $budgets->update($tenant->require(), $data, $request->user()?->getAuthIdentifier() === null ? null : (string) $request->user()->getAuthIdentifier())]);
    }
}
