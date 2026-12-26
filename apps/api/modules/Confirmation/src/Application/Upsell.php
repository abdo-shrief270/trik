<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Http\Middleware\EnsureFeatureEnabled;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Confirmation\Domain\ReplyAction;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;
use Modules\Confirmation\Infrastructure\Models\Upsell as UpsellOffer;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Application\OrderTimeline;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Domain\Messages\ButtonsMessage;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Application\WorkspaceLocale;
use Throwable;

/**
 * Upsell at confirmation (#188): right after the customer confirms on WhatsApp (the 24-hour window is open: they just
 * tapped), one add-on from the seller's offers, with Add / No thanks buttons. Add puts it on the same order (Orders'
 * change path: totals again, `items_edited_at` so a store update keeps it), and is written to the store with the order's
 * items (Commerce); until the store has it the offer says `store_synced: false`.
 * One offer per order, never twice. Behind `upsell` and the seller's `upsell.enabled`.
 */
final class Upsell
{
    public function __construct(
        private readonly OrderReader $orders,
        private readonly ManageOrder $manage,
        private readonly SendMessage $send,
        private readonly NumberDirectory $numbers,
        private readonly Attempts $attempts,
        private readonly TenantContext $tenant,
    ) {}

    /** After a WhatsApp Confirm (inside the engine's transaction): offer the first add-on the order doesn't have yet. */
    public function offer(ConfirmationRun $run, OrderSnapshot $order): void
    {
        $settings = ConfirmationSettings::current();
        $upsell = $settings->section('upsell');
        if (! $upsell['enabled'] || ! EnsureFeatureEnabled::enabled('upsell', $this->tenant->require()) || $run->number_id === null || ! $this->numbers->isActive($run->number_id)) {
            return;
        }
        if (UpsellOffer::query()->where('order_id', $order->id)->exists()) {
            return;
        }
        $have = array_map(fn (array $i): string => mb_strtolower((string) ($i['sku'] ?? $i['title'])), $this->orders->items($order->id));
        $offer = null;
        foreach ((array) $upsell['offers'] as $o) {
            if (is_array($o) && is_string($o['title'] ?? null) && ! in_array(mb_strtolower((string) ($o['sku'] ?? $o['title'])), $have, true)) {
                $offer = $o;
                break;
            }
        }
        if ($offer === null) {
            return;
        }
        $language = $settings->customerLanguage();
        $price = (int) ($offer['price'] ?? 0);
        $body = trans('confirmation::upsell.offer', ['title' => $offer['title'], 'price' => WorkspaceLocale::money($price, $order->currency, $language)], $language);
        $buttons = [
            ReplyAction::UpsellAdd->payload($run->id) => trans('confirmation::upsell.add', [], $language),
            ReplyAction::UpsellNo->payload($run->id) => trans('confirmation::upsell.no', [], $language),
        ];
        $messageId = $this->say($run, $order, new ButtonsMessage($body, $buttons));
        if ($messageId === null) {
            return;
        }
        UpsellOffer::query()->create([
            'order_id' => $order->id, 'run_id' => $run->id, 'status' => 'offered', 'title' => mb_substr((string) $offer['title'], 0, 60),
            'sku' => is_string($offer['sku'] ?? null) ? $offer['sku'] : null, 'price' => $price, 'currency' => $order->currency,
            'message_id' => $messageId, 'offered_at' => now(),
        ]);
        $this->attempts->log($order->id, 'whatsapp', 'upsell', ['run_id' => $run->id, 'message_id' => $messageId, 'cost_micros' => 0]);
        OrderTimeline::add($order->id, 'upsell_offered', null, ['title' => $offer['title'], 'price' => $price, 'message_id' => $messageId]);
    }

    /** The customer tapped Add or No thanks (only the order's own customer; a second tap does nothing). */
    public function reply(ConfirmationRun $run, OrderSnapshot $order, ReplyAction $action): void
    {
        DB::transaction(function () use ($run, $order, $action): void {
            $offer = UpsellOffer::query()->where('order_id', $order->id)->where('run_id', $run->id)->lockForUpdate()->first();
            if ($offer === null || $offer->status !== 'offered') {
                return;
            }
            $language = ConfirmationSettings::current()->customerLanguage();
            if ($action === ReplyAction::UpsellNo) {
                $offer->fill(['status' => 'declined', 'decided_at' => now()])->save();
                OrderTimeline::add($order->id, 'upsell_declined', null, ['title' => $offer->title]);

                return;
            }
            try {
                $this->manage->addItem($order->id, new OrderItemInput($offer->title, 1, $offer->price, $offer->sku), ['upsell_id' => $offer->id]);
            } catch (Throwable $e) {
                // shipped or closed meanwhile: nothing changes, a person explains
                $offer->fill(['status' => 'failed', 'decided_at' => now()])->save();
                OrderTimeline::add($order->id, 'upsell_failed', null, ['title' => $offer->title, 'reason' => $e instanceof Problem ? $e->problemCode : 'error']);
                $this->say($run, $order, new TextMessage(trans('confirmation::upsell.failed', [], $language)));

                return;
            }
            // not in the store yet: Commerce writes it there after this commits, then storeHasItems()
            $synced = $order->source === null || $order->source === 'chat' ? null : false;
            $offer->fill(['status' => 'accepted', 'decided_at' => now(), 'store_synced' => $synced])->save();
            OrderTimeline::add($order->id, 'upsell_accepted', null, ['title' => $offer->title, 'price' => $offer->price, 'store_synced' => $synced]);
            $this->say($run, $order, new TextMessage(trans('confirmation::upsell.added', ['title' => $offer->title], $language)));
        });
    }

    /** The store has the order's items as they are in Trik, the add-on with them. */
    public function storeHasItems(string $orderId): void
    {
        UpsellOffer::query()->where('order_id', $orderId)->where('status', 'accepted')->where('store_synced', false)->update(['store_synced' => true]);
    }

    private function say(ConfirmationRun $run, OrderSnapshot $order, OutgoingMessage $message): ?string
    {
        if ($run->number_id === null || ! $this->numbers->isActive($run->number_id)) {
            return null;
        }
        try {
            return $this->send->fromNumber($run->number_id, PhoneNumber::fromString($order->customerPhone), $message)->id;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
