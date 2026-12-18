<?php

declare(strict_types=1);

namespace Modules\Payments\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Orders\Application\OrderReader;
use Modules\Payments\Application\PaymentLinks;
use Modules\Payments\Infrastructure\Models\PaymentLink;
use Modules\Payments\Infrastructure\Models\PaymentsSettings;

/** Payment links on the seller's gateway (#215), the prepaid offer (#189), refunds; and the payment settings. */
final class LinkController
{
    public function index(string $order, OrderReader $orders, PaymentLinks $links): JsonResponse
    {
        $orders->find($order) ?? throw Problem::notFound();

        return response()->json(['data' => array_map(fn (PaymentLink $l): array => $l->toApi(), $links->forOrder($order))]);
    }

    public function store(Request $request, string $order, PaymentLinks $links): JsonResponse
    {
        $data = $request->validate([
            'purpose' => ['required', 'in:order,prepaid'],
            'account_id' => ['sometimes', 'nullable', 'uuid'],
            'send' => ['sometimes', 'boolean'],
        ]);
        $link = $links->create($order, $data['purpose'], $data['account_id'] ?? null, (bool) ($data['send'] ?? false), self::actor($request));

        return response()->json(['data' => $link->toApi()], 201);
    }

    public function send(string $link, PaymentLinks $links): JsonResponse
    {
        $model = $links->find($link);
        if (! $links->send($model)) {
            throw Problem::conflict('window-closed', 'The customer\'s 24-hour window is closed: share the link from the chat once they write.');
        }

        return response()->json(['data' => $model->refresh()->toApi()]);
    }

    public function cancel(Request $request, string $link, PaymentLinks $links): JsonResponse
    {
        return response()->json(['data' => $links->cancel($link, self::actor($request))->toApi()]);
    }

    public function refund(Request $request, string $link, PaymentLinks $links): JsonResponse
    {
        $data = $request->validate(['amount' => ['sometimes', 'nullable', 'integer', 'min:1']]);

        return response()->json(['data' => $links->refund($link, isset($data['amount']) ? (int) $data['amount'] : null, (string) self::actor($request))->toApi()]);
    }

    public function settings(): JsonResponse
    {
        return response()->json(['data' => PaymentsSettings::current()->toApi()]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'prepaid' => ['sometimes', 'array:enabled,on_confirm,discount_type,discount_value'],
            'prepaid.enabled' => ['sometimes', 'boolean'],
            'prepaid.on_confirm' => ['sometimes', 'boolean'],
            'prepaid.discount_type' => ['sometimes', 'in:percent,fixed'],
            // percent: basis points (500 = 5%), at most 50%; fixed: minor units
            'prepaid.discount_value' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
            'link_hours' => ['sometimes', 'integer', 'between:1,168'],
            'language' => ['sometimes', 'in:ar,en'],
        ]);
        $settings = PaymentsSettings::current();
        foreach (['enabled' => 'prepaid_enabled', 'on_confirm' => 'prepaid_on_confirm', 'discount_type' => 'prepaid_discount_type', 'discount_value' => 'prepaid_discount_value'] as $key => $column) {
            if (array_key_exists($key, $data['prepaid'] ?? [])) {
                $settings->{$column} = $data['prepaid'][$key];
            }
        }
        foreach (['link_hours', 'language'] as $key) {
            if (array_key_exists($key, $data)) {
                $settings->{$key} = $data[$key];
            }
        }
        if ($settings->prepaid_discount_type === 'percent' && $settings->prepaid_discount_value > 5000) {
            throw Problem::invalid(['prepaid.discount_value' => ['A percent discount is in basis points, at most 5000 (50%).']]);
        }
        $settings->save();

        return response()->json(['data' => $settings->toApi()]);
    }

    private static function actor(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
