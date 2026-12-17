<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Privacy\PersonalDataMask;

/**
 * An order as the public API (#284) and webhooks (#285) show it: one shape for both. The customer's phone is masked
 * unless the caller may see it (a key's `contacts.pii` scope, PersonalDataMask). Money in integer piastres.
 */
final class PublicOrder
{
    /** @return array<string, mixed> */
    public static function present(OrderSnapshot $o, ?bool $reveal = null): array
    {
        $reveal ??= PersonalDataMask::reveals();

        return [
            'id' => $o->id, 'number' => $o->number, 'status' => $o->status->value, 'source' => $o->source, 'external_id' => $o->externalId,
            'payment_method' => $o->paymentMethod, 'total' => $o->total, 'cod_amount' => $o->codAmount, 'currency' => $o->currency,
            'customer' => ['contact_id' => $o->contactId, 'name' => $o->customerName, 'phone' => PersonalDataMask::phone($o->customerPhone, $reveal)],
            'address' => (object) array_filter($o->address, fn (?string $v): bool => $v !== null),
            'address_needs_fix' => $o->addressNeedsFix, 'held' => $o->held, 'risk_score' => $o->riskScore, 'deposit_status' => $o->depositStatus,
            'delivery_status' => $o->deliveryStatus?->value, 'courier' => $o->courier, 'tracking_number' => $o->trackingNumber, 'tracking_url' => $o->trackingUrl,
            'tracking_token' => OrderTracking::token($o->id),
            'placed_at' => $o->placedAt?->format(DATE_ATOM), 'delivered_at' => $o->deliveredAt?->format(DATE_ATOM),
        ];
    }
}
