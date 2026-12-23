<?php

declare(strict_types=1);

namespace Modules\Risk\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Privacy\PersonalDataMask;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\Addresses\Application\AddressRules;
use Modules\Addresses\Domain\Address;
use Modules\Orders\Application\OrderReader;
use Modules\Risk\Application\Jobs\RescoreWorkspace;
use Modules\Risk\Application\RiskReasons;
use Modules\Risk\Application\ScoreOrder;
use Modules\Risk\Domain\RiskScore;
use Modules\Risk\Domain\RiskWeights;
use Modules\Risk\Infrastructure\Models\RiskAssessment;
use Modules\Risk\Infrastructure\Models\RiskSettings;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Application\WorkspaceLocale;

final class RiskController
{
    /** An order's refusal risk: the score, whether it is flagged, and why, in Arabic and English. */
    public function show(string $order, OrderReader $orders, TenantContext $tenant, WorkspaceLocale $locale): JsonResponse
    {
        $assessment = Str::isUuid($order) ? RiskAssessment::query()->find($order) : null;
        if ($assessment === null) {
            throw Problem::notFound('risk-not-scored', 'This order has no risk score yet.');
        }
        $threshold = RiskSettings::current()->threshold;
        $currency = $orders->find($order)->currency ?? $locale->get($tenant->require())['currency'];
        $reasons = array_map(fn (array $r): array => RiskReasons::describe($r, $currency), $assessment->reasons);

        return response()->json(['data' => [
            'order_id' => $assessment->order_id,
            'score' => $assessment->score,
            'threshold' => $threshold,
            'flagged' => $assessment->score >= $threshold,
            'top' => array_slice(array_values(array_filter($reasons, fn (array $r): bool => $r['code'] !== 'baseline')), 0, 3),
            'reasons' => $reasons,
            'model' => $assessment->model,
            'computed_at' => $assessment->computed_at->toIso8601String(),
        ]]);
    }

    /**
     * The refusal risk of an order not created yet (W7): the customer's phone, the amount (minor units), how it is
     * paid and, optionally, the address so far. Nothing is stored; the order gets its own score once created. The
     * answer has the score, the seller's threshold and the reasons, as an order's risk does, plus the customer's
     * history counts the score used. It says whether a number is a customer and how their orders went, so it needs
     * `contacts.pii.view` like every lookup by phone (403 `pii-required`).
     */
    public function estimate(Request $request, ScoreOrder $scoring, TenantContext $tenant, WorkspaceLocale $locale): JsonResponse
    {
        PersonalDataMask::guardPhoneSearch();
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'total' => ['required', 'integer', 'between:0,100000000'],
            'payment_method' => ['sometimes', 'in:cod,prepaid'],
            ...AddressRules::for('address'),
        ]);
        try {
            $phone = PhoneNumber::fromString((string) $data['phone'], WorkspaceLocale::localCallingCode())->digits;
        } catch (\InvalidArgumentException) {
            throw Problem::invalid(['phone' => ['That is not a valid phone number. Use the international form: +201012345678.']]);
        }
        $address = isset($data['address']) && is_array($data['address']) ? Address::fromArray($data['address']) : null;
        ['score' => $score, 'input' => $input, 'threshold' => $threshold] = $scoring->estimate($phone, (int) $data['total'], ($data['payment_method'] ?? 'cod') === 'prepaid', $address);
        $currency = $locale->get($tenant->require())['currency']; // `total` is in the shop's own minor units
        $reasons = array_map(fn (array $r): array => RiskReasons::describe($r, $currency), $score->reasons);

        return response()->json(['data' => [
            'score' => $score->score,
            'threshold' => $threshold,
            'flagged' => $score->score >= $threshold,
            'top' => array_slice(array_values(array_filter($reasons, fn (array $r): bool => $r['code'] !== 'baseline')), 0, 3),
            'reasons' => $reasons,
            'history' => ['orders' => $input->previousOrders, 'delivered' => $input->delivered, 'refused' => $input->refused, 'cancelled' => $input->cancelled],
            'model' => RiskScore::MODEL,
            'estimate' => true,
        ]])->header('Cache-Control', 'no-store');
    }

    public function settings(): JsonResponse
    {
        return response()->json(['data' => $this->presentSettings(RiskSettings::current())]);
    }

    /** Threshold and weights; open orders are scored again with them (queued). */
    public function updateSettings(Request $request, TenantContext $tenant): JsonResponse
    {
        $rules = array_keys(RiskWeights::DEFAULTS);
        $data = $request->validate([
            'threshold' => ['sometimes', 'integer', 'between:1,100'],
            'weights' => ['sometimes', 'array:'.implode(',', $rules)],
            'weights.*' => ['integer', 'between:-50,50'],
        ]);

        $settings = RiskSettings::current();
        if (array_key_exists('threshold', $data)) {
            $settings->threshold = (int) $data['threshold'];
        }
        if (array_key_exists('weights', $data)) {
            // only what differs from the defaults is kept, so later default changes still reach the seller
            $settings->weights = array_filter(array_map('intval', $data['weights']) + $settings->weights,
                fn (int $points, string $rule): bool => in_array($rule, $rules, true) && $points !== RiskWeights::DEFAULTS[$rule], ARRAY_FILTER_USE_BOTH);
        }
        $settings->save();

        RescoreWorkspace::dispatch($tenant->require());

        return response()->json(['data' => $this->presentSettings($settings)]);
    }

    /** @return array<string, mixed> */
    private function presentSettings(RiskSettings $s): array
    {
        return [
            'threshold' => $s->threshold,
            'weights' => $s->riskWeights()->points,
            'defaults' => ['threshold' => RiskSettings::DEFAULT_THRESHOLD, 'weights' => RiskWeights::DEFAULTS],
        ];
    }
}
