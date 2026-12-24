<?php

declare(strict_types=1);

namespace Modules\Selling\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\QueryFlag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Addresses\Application\RegionRule;
use Modules\Selling\Application\Discounts;
use Modules\Selling\Application\Receipts;
use Modules\Selling\Application\Reorder;
use Modules\Selling\Application\ShippingRates;
use Modules\Selling\Application\StockAlerts;
use Modules\Selling\Application\StockReplies;
use Modules\Selling\Http\Strict;
use Modules\Selling\Infrastructure\Models\Discount;
use Modules\Selling\Infrastructure\Models\SellingSettings;
use Modules\Selling\Infrastructure\Models\ShippingRate;
use Modules\Selling\Infrastructure\Models\StockAlert;
use Modules\WhatsApp\Application\TemplateLanguages;

/** Selling settings, discounts (#216), shipping rates and quotes (#122), stock (#199, #219) and receipts (#217). */
final class SellingController
{
    public function settings(): JsonResponse
    {
        return response()->json(['data' => self::settingsArray(SellingSettings::current())]);
    }

    public function updateSettings(Request $request, TemplateLanguages $languages): JsonResponse
    {
        $data = Strict::validate($request, [
            'receipts_enabled' => ['sometimes', 'boolean'],
            'language' => ['sometimes', 'in:ar,en'],
            'default_weight_grams' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'back_in_stock_template' => ['sometimes', 'nullable', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'back_in_stock_template_language' => ['sometimes', 'nullable', 'string', 'max:15', 'regex:/^[a-z]{2,3}(_[A-Z]{2})?$/'],
            'stock_alert_days' => ['sometimes', 'integer', 'min:1', 'max:90'],
            'checkout_links_enabled' => ['sometimes', 'boolean'],
        ]);
        $settings = SellingSettings::current();
        $template = fn (): array => ['back_in_stock_template' => [$settings->back_in_stock_template, $settings->back_in_stock_template_language ?? (string) $settings->language]];
        $saved = $template();
        $settings->fill([...$data, 'updated_by' => Strict::actor($request)]);
        $languages->check(null, $template(), $saved);
        $settings->save();

        return response()->json(['data' => self::settingsArray($settings)]);
    }

    public function discounts(Request $request): JsonResponse
    {
        $request->validate(['archived' => QueryFlag::rules()]);
        $page = Discount::query()->when(! $request->boolean('archived'), fn ($q) => $q->whereNull('archived_at'))->orderByDesc('created_at')->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, fn (Discount $d): array => Discounts::present($d));
    }

    public function storeDiscount(Request $request, Discounts $discounts): JsonResponse
    {
        $data = Strict::validate($request, Discounts::rules(true));

        return response()->json(['data' => Discounts::present($discounts->create($data, Strict::actor($request))->refresh())], 201);
    }

    public function updateDiscount(Request $request, string $discount, Discounts $discounts): JsonResponse
    {
        $data = Strict::validate($request, Discounts::rules(false));

        return response()->json(['data' => Discounts::present($discounts->update($discount, $data)->refresh())]);
    }

    public function destroyDiscount(string $discount, Discounts $discounts): Response
    {
        $discounts->delete($discount);

        return response()->noContent();
    }

    public function rates(Request $request): JsonResponse
    {
        $page = ShippingRate::query()->orderByRaw('governorate nulls first')->orderByRaw('district nulls first')->orderBy('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['id' => 'uuid']));

        return CursorPage::response($page, fn (ShippingRate $r): array => ShippingRates::present($r));
    }

    public function storeRate(Request $request, ShippingRates $rates): JsonResponse
    {
        $data = Strict::validate($request, ShippingRates::rules(true));

        return response()->json(['data' => ShippingRates::present($rates->create($data)->refresh())], 201);
    }

    public function updateRate(Request $request, string $rate, ShippingRates $rates): JsonResponse
    {
        $data = Strict::validate($request, ShippingRates::rules(false));

        return response()->json(['data' => ShippingRates::present($rates->update($rate, $data)->refresh())]);
    }

    public function destroyRate(string $rate): Response
    {
        ShippingRate::query()->findOrFail($rate)->delete();

        return response()->noContent();
    }

    /** The delivery fee and days to a place, for a weight and subtotal (#122). */
    public function quote(Request $request, ShippingRates $rates): JsonResponse
    {
        $data = Strict::validate($request, [
            'governorate' => ['required', 'string', 'max:8', new RegionRule('')],
            'area' => ['sometimes', 'nullable', 'string', 'max:120'],
            'weight_grams' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'subtotal' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
        ]);
        $governorate = (string) $data['governorate']; // an Egyptian governorate or a Gulf region (#296)
        $area = is_string($data['area'] ?? null) ? $data['area'] : null;
        $quote = $rates->quote($governorate, $area, (int) ($data['weight_grams'] ?? SellingSettings::current()->default_weight_grams), (int) ($data['subtotal'] ?? 0));

        return response()->json(['data' => [...$quote, 'district' => $rates->district($governorate, $area)]]);
    }

    public function alerts(Request $request): JsonResponse
    {
        $request->validate(['status' => ['sometimes', 'in:waiting,notified,cancelled,expired'], 'product_id' => ['sometimes', 'uuid']]);
        $page = StockAlert::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('product_id'), fn ($q) => $q->where('product_id', $request->string('product_id')->toString()))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, fn (StockAlert $a): array => StockAlerts::present($a));
    }

    public function cancelAlert(string $alert, StockAlerts $alerts): JsonResponse
    {
        return response()->json(['data' => StockAlerts::present($alerts->cancel($alert))]);
    }

    public function availability(Request $request, string $product, StockReplies $replies): JsonResponse
    {
        $request->validate(['variant_id' => ['sometimes', 'string', 'max:64']]);

        return response()->json(['data' => $replies->availability($product, $request->filled('variant_id') ? $request->string('variant_id')->toString() : null)]);
    }

    public function orderStock(string $order, Reorder $reorder): JsonResponse
    {
        return response()->json(['data' => $reorder->stockCheck($order)]);
    }

    public function receipt(Request $request, string $order, Receipts $receipts): JsonResponse
    {
        $request->validate(['language' => ['sometimes', 'in:ar,en']]);

        return response()->json(['data' => $receipts->show($order, $request->filled('language') ? $request->string('language')->toString() : null)]);
    }

    public function sendReceipt(Request $request, string $order, Receipts $receipts): JsonResponse
    {
        Strict::validate($request, []);

        return response()->json(['data' => $receipts->send($order, Strict::actor($request), true)], 202);
    }

    /** @return array<string, mixed> */
    private static function settingsArray(SellingSettings $s): array
    {
        return [
            'receipts_enabled' => $s->receipts_enabled, 'language' => $s->language, 'default_weight_grams' => $s->default_weight_grams,
            'back_in_stock_template' => $s->back_in_stock_template, 'back_in_stock_template_language' => $s->back_in_stock_template_language,
            'stock_alert_days' => $s->stock_alert_days, 'checkout_links_enabled' => $s->checkout_links_enabled,
        ];
    }
}
