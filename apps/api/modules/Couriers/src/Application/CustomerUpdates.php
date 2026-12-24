<?php

declare(strict_types=1);

namespace Modules\Couriers\Application;

use App\Support\Http\Problem;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Couriers\Application\Jobs\SendShippingUpdate;
use Modules\Couriers\Domain\MessageStatus;
use Modules\Couriers\Domain\ReviewRating;
use Modules\Couriers\Infrastructure\Models\CouriersSettings;
use Modules\Couriers\Infrastructure\Models\OrderMessage;
use Modules\Inbox\Application\ConversationReader;
use Modules\Orders\Application\Events\OrderDeliveryChanged;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Application\OrderTimeline;
use Modules\Orders\Application\OrderTracking;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\Orders\Domain\OrderStatus;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Application\NumberTemplates;
use Modules\WhatsApp\Application\OutgoingMessages;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Domain\Messages\ButtonsMessage;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Throwable;

/**
 * What the customer hears about the delivery (#113) and the review request after it (#114).
 *
 * Delivery updates: on each delivery status the seller turned on (out for delivery and delivered by default), once per
 * (order, status). Inside the 24-hour window a session message (Arabic or English, with the tracking link); outside
 * it the seller's approved utility template for that status, else nothing (recorded as skipped, `window_closed`).
 *
 * Review request: `review_delay_hours` after delivery (24 by default), once per order, only while the order is still
 * delivered. Three answers (good / okay / bad); every answer gets the same thanks, with the review link when the seller
 * set one (no "review gating": unhappy customers are not kept from the link), and a bad one goes to the team
 * (`review.unhappy` in real time).
 *
 * Both respect the customer's consent (utility: everyone but those who opted out; a review template Meta approved as
 * marketing needs marketing consent), skip orders placed more than `max_order_age_days` ago, and send through
 * SendMessage, so System Lab workspaces stay behind the lab fence. All methods run inside the order's workspace.
 */
final class CustomerUpdates
{
    public function __construct(
        private readonly OrderReader $orders,
        private readonly SendMessage $send,
        private readonly NumberDirectory $numbers,
        private readonly NumberTemplates $templates,
        private readonly ConversationReader $conversations,
        private readonly ContactConsents $consents,
        private readonly Realtime $realtime,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * Orders' OrderDeliveryChanged: queue the update, schedule the review request after delivery. A courier reporting on
     * a cancelled order (delivered after all, say) is the seller's to sort out: the customer, told it was cancelled, gets
     * no update and no review request; the order's timeline gets `delivery_on_cancelled_order`.
     */
    public function deliveryChanged(OrderDeliveryChanged $event): void
    {
        $settings = CouriersSettings::current();
        if ($this->orders->find($event->orderId)?->status === OrderStatus::Cancelled) {
            OrderTimeline::add($event->orderId, 'delivery_on_cancelled_order', null, ['status' => $event->status->value, 'by' => $event->by]);
            if ($settings->notifies($event->status)) {
                DB::transaction(function () use ($event): void {
                    $row = $this->claim($event->orderId, $event->status->value);
                    if ($row !== null) {
                        $this->skip($row, 'order_cancelled');
                    }
                });
            }

            return;
        }
        if ($settings->notifies($event->status)) {
            SendShippingUpdate::dispatch($event->orderId, $event->status->value)->afterCommit();
        }
        if ($event->status === DeliveryStatus::Delivered && $settings->review_enabled) {
            DB::table('couriers_order_messages')->insertOrIgnore([
                'id' => (string) Str::uuid7(),
                'workspace_id' => $this->tenant->require(),
                'order_id' => $event->orderId,
                'kind' => 'review',
                'status' => MessageStatus::Scheduled->value,
                'due_at' => now()->addHours($settings->review_delay_hours),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function sendUpdate(string $orderId, DeliveryStatus $status): void
    {
        $settings = CouriersSettings::current();
        $order = $this->orders->find($orderId);
        if ($order === null || ! $settings->notifies($status) || self::tooOld($order)) {
            return;
        }

        DB::transaction(function () use ($order, $status, $settings): void {
            $row = $this->claim($order->id, $status->value);
            if ($row === null) {
                return; // already sent (or skipped) for this status: once per (order, status)
            }
            if ($order->status === OrderStatus::Cancelled) {
                $this->skip($row, 'order_cancelled'); // cancelled after the update was queued

                return;
            }
            $language = $settings->customerLanguage();
            // the seller chooses: the courier's own page (or the number), or Trik's (/track/<token>) while those are on
            $tracking = ($settings->tracking_link === 'trik' ? OrderTracking::pageUrl($order->id) : null) ?? $order->trackingUrl ?? $order->trackingNumber;
            $text = trans("couriers::updates.{$status->value}", ['name' => self::name($order, $language), 'number' => $order->number], $language)
                .($tracking !== null && ! in_array($status, [DeliveryStatus::Delivered, DeliveryStatus::Returned], true)
                    ? "\n".trans('couriers::updates.track', ['link' => $tracking], $language) : '');
            $templateName = $settings->templateFor($status);
            $template = $templateName === null ? null : new TemplateMessage($templateName, $settings->language, [['type' => 'body', 'parameters' => [
                ['type' => 'text', 'text' => self::name($order, $language)],
                ['type' => 'text', 'text' => OutgoingMessages::cleanTemplateText($order->number)],
                // delivered / returned: name and order number; the others also the tracking link (or number)
                ...(in_array($status, [DeliveryStatus::Delivered, DeliveryStatus::Returned], true) ? [] : [['type' => 'text', 'text' => OutgoingMessages::cleanTemplateText($tracking ?? '-')]]),
            ]]]);

            $this->deliver($row, $order, $settings, new TextMessage($text), $template, marketingAllowed: false);
        });
    }

    /** A review request whose time came (the tick). */
    public function sendReview(string $messageId): void
    {
        DB::transaction(function () use ($messageId): void {
            /** @var OrderMessage|null $row */
            $row = OrderMessage::query()->lockForUpdate()->find($messageId);
            if ($row === null || $row->kind !== 'review' || $row->status !== MessageStatus::Scheduled || $row->due_at?->isFuture()) {
                return;
            }
            $settings = CouriersSettings::current();
            $order = $this->orders->find($row->order_id);
            if (! $settings->review_enabled) {
                $this->skip($row, 'disabled');

                return;
            }
            if ($order === null || $order->status !== OrderStatus::Delivered || self::tooOld($order)) {
                $this->skip($row, 'not_delivered'); // returned meanwhile, or too old

                return;
            }
            $language = $settings->customerLanguage();
            $buttons = [];
            foreach (ReviewRating::cases() as $rating) {
                $buttons[$rating->payload($row->id)] = trans("couriers::review.buttons.{$rating->value}", [], $language);
            }
            $session = new ButtonsMessage(trans('couriers::review.ask', ['name' => self::name($order, $language), 'number' => $order->number], $language), $buttons);
            $template = $settings->review_template_name === null ? null : new TemplateMessage($settings->review_template_name, $settings->language, [
                ['type' => 'body', 'parameters' => [
                    ['type' => 'text', 'text' => self::name($order, $language)],
                    ['type' => 'text', 'text' => OutgoingMessages::cleanTemplateText($order->number)],
                ]],
                // three quick-reply buttons in this order: good, okay, bad
                ...array_map(fn (int $i, ReviewRating $r): array => [
                    'type' => 'button', 'sub_type' => 'quick_reply', 'index' => (string) $i,
                    'parameters' => [['type' => 'payload', 'payload' => $r->payload($row->id)]],
                ], [0, 1, 2], ReviewRating::cases()),
            ]);

            $this->deliver($row, $order, $settings, $session, $template, marketingAllowed: true);
        });
    }

    /** The customer tapped an answer on the review request. Only the order's own customer counts, once. */
    public function reviewAnswered(string $messageId, ReviewRating $rating, string $fromPhone): void
    {
        DB::transaction(function () use ($messageId, $rating, $fromPhone): void {
            /** @var OrderMessage|null $row */
            $row = OrderMessage::query()->lockForUpdate()->find($messageId);
            $order = $row === null ? null : $this->orders->find($row->order_id);
            if ($row === null || $order === null || $row->kind !== 'review' || $row->status !== MessageStatus::Sent) {
                return;
            }
            if ($order->customerPhone !== $fromPhone) {
                Log::warning('review answer from a different number ignored', ['message' => $messageId]);

                return;
            }
            $row->fill(['status' => MessageStatus::Answered, 'rating' => $rating, 'answered_at' => now()])->save();
            OrderTimeline::add($order->id, 'review_answered', null, ['rating' => $rating->value]);

            $settings = CouriersSettings::current();
            $language = $settings->customerLanguage();
            $text = trans("couriers::review.thanks.{$rating->value}", [], $language)
                .($settings->review_link !== null ? "\n".trans('couriers::review.link', ['link' => $settings->review_link], $language) : '');
            if ($row->number_id !== null && $this->numbers->isActive($row->number_id)) {
                $this->send->fromNumber($row->number_id, PhoneNumber::fromString($order->customerPhone), new TextMessage($text));
            }

            if ($rating === ReviewRating::Bad) {
                // an unhappy customer goes to the team before it becomes a public complaint
                $message = [['channel' => 'inbox:'.$row->workspace_id, 'data' => [
                    'type' => 'review.unhappy', 'order_id' => $order->id, 'contact_id' => $order->contactId,
                ]]];
                DB::afterCommit(fn () => $this->realtime->publish($message));
            }
        });
    }

    /** @return list<OrderMessage> oldest first */
    public function forOrder(string $orderId): array
    {
        return array_values(OrderMessage::query()->where('order_id', $orderId)->orderBy('created_at')->orderBy('id')->get()->all());
    }

    /**
     * Sends $row's message: a session message inside the window, the template outside it. Skipped (and recorded) when
     * there is no number, the window is closed and there is no template, or (review requests only) the customer opted
     * out. A shipping update is about the customer's own order, not a broadcast: a STOP doesn't stop it (#127).
     */
    private function deliver(OrderMessage $row, OrderSnapshot $order, CouriersSettings $settings, OutgoingMessage $session, ?TemplateMessage $template, bool $marketingAllowed): void
    {
        if ($row->kind === 'review' && ! $this->consents->mayReceive($order->contactId, ConsentPurpose::Utility)) {
            $this->skip($row, 'opted_out');

            return;
        }
        $window = $this->conversations->windowForContact($order->contactId);
        $numberId = $this->activeNumber($settings->number_id, $window['number_id']);
        if ($numberId === null) {
            $this->skip($row, 'no_number');

            return;
        }

        // the window is per business number: a session message only from the number the customer wrote to
        if ($window['open'] && $numberId === $window['number_id']) {
            [$channel, $message] = ['session', $session];
        } elseif ($template !== null) {
            try {
                $this->templates->ensureSendable($numberId, $template, ['utility']);
            } catch (Problem $e) {
                $category = $e->extra['template']['category'] ?? null;
                if (! ($marketingAllowed && $e->problemCode === 'template-category-not-allowed' && $category === 'marketing')) {
                    $this->skip($row, $e->problemCode);

                    return;
                }
                // Meta approved the review template as marketing: only customers who opted in to marketing get it
                if (! $this->consents->mayReceive($order->contactId, ConsentPurpose::Marketing)) {
                    $this->skip($row, 'no_marketing_consent');

                    return;
                }
            }
            [$channel, $message] = ['template', $template];
        } else {
            $this->skip($row, 'window_closed');

            return;
        }

        try {
            $sent = $this->send->fromNumber($numberId, PhoneNumber::fromString($order->customerPhone), $message);
        } catch (Throwable $e) {
            report($e);
            $row->fill(['status' => MessageStatus::Failed, 'reason' => 'send_failed', 'number_id' => $numberId])->save();

            return;
        }
        $row->fill(['status' => MessageStatus::Sent, 'channel' => $channel, 'number_id' => $numberId, 'message_id' => $sent->id, 'reason' => null])->save();
        OrderTimeline::add($order->id, $row->kind === 'review' ? 'review_requested' : 'shipping_update_sent', null, [
            'kind' => $row->kind, 'channel' => $channel, 'message_id' => $sent->id,
        ]);
    }

    /** The row for (order, kind), created now; null when one already exists (sent, skipped or failed before). */
    private function claim(string $orderId, string $kind): ?OrderMessage
    {
        $id = (string) Str::uuid7();
        $created = DB::table('couriers_order_messages')->insertOrIgnore([
            'id' => $id,
            'workspace_id' => $this->tenant->require(),
            'order_id' => $orderId,
            'kind' => $kind,
            'status' => MessageStatus::Skipped->value, // until it is sent
            'reason' => 'sending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $created === 0 ? null : OrderMessage::query()->lockForUpdate()->find($id);
    }

    private function skip(OrderMessage $row, string $reason): void
    {
        $row->fill(['status' => MessageStatus::Skipped, 'reason' => $reason])->save();
        OrderTimeline::add($row->order_id, $row->kind === 'review' ? 'review_skipped' : 'shipping_update_skipped', null, ['kind' => $row->kind, 'reason' => $reason]);
    }

    private function activeNumber(?string ...$candidates): ?string
    {
        foreach ($candidates as $id) {
            if ($id !== null && $this->numbers->isActive($id)) {
                return $id;
            }
        }

        return $this->numbers->defaultNumberId();
    }

    private static function tooOld(OrderSnapshot $order): bool
    {
        return $order->placedAt !== null && $order->placedAt < now()->subDays(max(1, (int) config('trik.couriers.max_order_age_days', 30)));
    }

    private static function name(OrderSnapshot $order, string $language): string
    {
        $name = OutgoingMessages::cleanTemplateText($order->customerName ?? '');

        return $name !== '' ? $name : ($language === 'en' ? 'there' : 'عميلنا');
    }
}
