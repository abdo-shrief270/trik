<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Orders\Application\OrderReader;
use Modules\WhatsApp\Application\ContactBroadcasts;

/**
 * Attribution (#129), last touch: a new order goes to the customer's newest touch in the `channels.attribution_days`
 * (7) days before it was placed: a conversation from a chat link, a Click-to-WhatsApp ad, a click on a campaign's
 * personal link, or a campaign message WhatsApp sent them. Written once per order (an order edited later keeps it);
 * delivered revenue is read from the order when reported (OrderOutcomes), so it follows the order's status.
 */
final class Attribution
{
    public function __construct(
        private readonly OrderReader $orders,
        private readonly ContactDirectory $contacts,
        private readonly ContactBroadcasts $broadcasts,
        private readonly TenantContext $tenant,
    ) {}

    public static function windowDays(): int
    {
        return max(1, (int) config('channels.attribution_days', 7));
    }

    public function attribute(string $orderId): void
    {
        $order = $this->orders->find($orderId);
        if ($order === null) {
            return;
        }
        $placed = CarbonImmutable::instance($order->placedAt ?? now())->utc();
        $from = $placed->subDays(self::windowDays());

        // the workspace named, not left to row-level security alone
        $touch = DB::selectOne(
            'select kind, chat_link_id, campaign_id, ad, at from channels_touches where workspace_id = ?::uuid and contact_id = ? and at between ?::timestamptz and ?::timestamptz order by at desc limit 1',
            [$this->tenant->require(), $order->contactId, $from->format('Y-m-d H:i:s.uP'), $placed->format('Y-m-d H:i:s.uP')],
        );
        $candidate = $touch === null ? null : [
            'kind' => (string) $touch->kind,
            'chat_link_id' => $touch->chat_link_id,
            'campaign_id' => $touch->campaign_id,
            'ad_source_id' => $touch->ad === null ? null : (json_decode((string) $touch->ad, true)['source_id'] ?? null),
            'at' => CarbonImmutable::parse((string) $touch->at)->utc(),
        ];

        $phone = $this->contacts->find([$order->contactId])[$order->contactId]['phone'] ?? null;
        $message = $phone === null ? null : $this->broadcasts->lastSentTo($phone, $from, $placed);
        if ($message !== null && ($candidate === null || $message['at'] > $candidate['at'])) {
            $candidate = ['kind' => 'campaign_message', 'chat_link_id' => null, 'campaign_id' => $message['broadcast_id'], 'ad_source_id' => null, 'at' => $message['at']];
        }
        if ($candidate === null) {
            return;
        }

        DB::table('channels_attributions')->insertOrIgnore([
            'order_id' => $order->id,
            'workspace_id' => $this->tenant->require(),
            'contact_id' => $order->contactId,
            'kind' => $candidate['kind'],
            'chat_link_id' => $candidate['chat_link_id'],
            'campaign_id' => $candidate['campaign_id'],
            'ad_source_id' => is_string($candidate['ad_source_id']) ? $candidate['ad_source_id'] : null,
            'touched_at' => $candidate['at'],
            'placed_at' => $placed,
            'created_at' => now(),
        ]);
    }
}
