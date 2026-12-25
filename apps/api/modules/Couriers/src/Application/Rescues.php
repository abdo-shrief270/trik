<?php

declare(strict_types=1);

namespace Modules\Couriers\Application;

use App\Support\Cache\Generational;
use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Addresses\Application\AddressNormaliser;
use Modules\Addresses\Application\CustomerAddressReader;
use Modules\Addresses\Domain\Address;
use Modules\Campaigns\Application\CampaignClock;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Couriers\Application\Jobs\HandleRescueAddress;
use Modules\Couriers\Application\Jobs\SendRescue;
use Modules\Couriers\Domain\RescueAnswer;
use Modules\Couriers\Domain\RescueStatus;
use Modules\Couriers\Infrastructure\Models\CouriersSettings;
use Modules\Couriers\Infrastructure\Models\Rescue;
use Modules\Couriers\Infrastructure\Models\Shipment;
use Modules\Inbox\Application\ConversationReader;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Application\OrderTimeline;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\Orders\Domain\OrderStatus;
use Modules\WhatsApp\Application\MessageHistory;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Application\NumberTemplates;
use Modules\WhatsApp\Application\OutgoingMessages;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Domain\Messages\ButtonsMessage;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Application\WorkspaceLocale;
use Throwable;

/**
 * Delivery rescue (#196). When the courier reports a failed attempt, the customer is asked at once (after quiet hours)
 * to pick a new day or correct the address, once per attempt:
 *  - inside the 24-hour window a session message with three buttons (tomorrow, another day, correct the address); outside
 *    it the seller's utility template `rescue_template_name` with the same three quick-reply buttons; otherwise skipped
 *    (`window_closed`). A customer who revoked utility consent is skipped (`opted_out`).
 *  - a day → the courier gets it (`reschedule`, through the provider interface); the address → the customer's next
 *    message is read by the address normaliser; a good one fixes the order's address and goes to the courier
 *    (`updateAddress`). A courier that can't take it, or an unclear address, goes to the team (`needs_agent`,
 *    `delivery_rescue.needs_agent` on `inbox:{workspace}`).
 *  - no answer within `rescue_answer_hours`: expired. The shipment moving on (delivered, returned) closes it.
 * Behind the `couriers` flag and the seller's `rescue.enabled` setting. All methods run inside the workspace.
 */
final class Rescues
{
    /** Generational name: "this workspace has rescues waiting for an address" (the inbound path asks it, no query on a hit). */
    public const AWAITING = 'couriers.rescue-awaiting';

    public function __construct(
        private readonly OrderReader $orders,
        private readonly ManageOrder $manage,
        private readonly Shipments $shipments,
        private readonly SendMessage $send,
        private readonly NumberDirectory $numbers,
        private readonly NumberTemplates $templates,
        private readonly ConversationReader $conversations,
        private readonly ContactConsents $consents,
        private readonly CampaignClock $clock,
        private readonly CustomerAddressReader $reader,
        private readonly MessageHistory $messages,
        private readonly Realtime $realtime,
        private readonly TenantContext $tenant,
    ) {}

    /** A failed attempt on a delivery: the rescue for that attempt, sent now or when quiet hours end. */
    public function start(string $shipmentId, int $attempt): void
    {
        $ws = $this->tenant->require();
        $settings = CouriersSettings::current();
        if (! Features::enabled('couriers', $ws) || ! $settings->rescue_enabled) {
            return;
        }
        $shipment = Shipment::query()->find($shipmentId);
        if ($shipment === null || $shipment->kind !== 'delivery' || $shipment->isFinal()) {
            return;
        }
        $order = $this->orders->find($shipment->order_id);
        if ($order === null || $order->status === OrderStatus::Cancelled) {
            return; // told it was cancelled: never asked when to deliver it
        }
        $now = CarbonImmutable::now();
        $quiet = $this->clock->quietHours();
        $due = $quiet->isQuiet($now) ? CarbonImmutable::instance($quiet->nextAllowed($now))->utc() : $now;
        $id = (string) Str::uuid7();
        $created = DB::transaction(function () use ($id, $ws, $shipment, $attempt, $order, $due): bool {
            // an earlier attempt's rescue nobody answered is over: this one replaces it
            Rescue::query()->where('shipment_id', $shipment->id)->where('attempt', '<', $attempt)
                ->whereIn('status', [RescueStatus::Scheduled, RescueStatus::Sent, RescueStatus::AwaitingAddress])
                ->update(['status' => RescueStatus::Closed, 'reason' => 'next_attempt', 'updated_at' => now()]);

            return DB::table('couriers_rescues')->insertOrIgnore([
                'id' => $id, 'workspace_id' => $ws, 'order_id' => $order->id, 'shipment_id' => $shipment->id, 'attempt' => max(1, $attempt),
                'status' => RescueStatus::Scheduled->value, 'customer_phone' => $order->customerPhone, 'due_at' => $due,
                'created_at' => now(), 'updated_at' => now(),
            ]) === 1;
        });
        if ($created && ! $due->isFuture()) {
            SendRescue::dispatch($id);
        }
    }

    /** Sends a scheduled rescue whose time came (now, or the tick after quiet hours). */
    public function send(string $rescueId): void
    {
        DB::transaction(function () use ($rescueId): void {
            /** @var Rescue|null $rescue */
            $rescue = Rescue::query()->lockForUpdate()->find($rescueId);
            if ($rescue === null || $rescue->status !== RescueStatus::Scheduled || $rescue->due_at?->isFuture()) {
                return;
            }
            $settings = CouriersSettings::current();
            $order = $this->orders->find($rescue->order_id);
            $shipment = Shipment::query()->find($rescue->shipment_id);
            if ($order === null || $shipment === null || $shipment->isFinal() || ! $settings->rescue_enabled) {
                $this->finish($rescue, RescueStatus::Closed, 'moved_on');

                return;
            }
            if ($order->status === OrderStatus::Cancelled) {
                $this->finish($rescue, RescueStatus::Closed, 'order_cancelled'); // cancelled during quiet hours

                return;
            }
            if (! $this->consents->mayReceive($order->contactId, ConsentPurpose::Utility)) {
                $this->finish($rescue, RescueStatus::Skipped, 'opted_out');

                return;
            }
            $language = $settings->customerLanguage();
            $buttons = [
                RescueAnswer::payload('tomorrow', $rescue->id) => trans('couriers::rescue.buttons.tomorrow', [], $language),
                RescueAnswer::payload('later', $rescue->id) => trans('couriers::rescue.buttons.later', [], $language),
                RescueAnswer::payload('addr', $rescue->id) => trans('couriers::rescue.buttons.address', [], $language),
            ];
            $session = new ButtonsMessage(trans('couriers::rescue.ask', ['name' => self::name($order, $language), 'number' => $order->number], $language), $buttons);
            $template = $settings->rescue_template_name === null ? null : new TemplateMessage($settings->rescue_template_name, $settings->language, [
                ['type' => 'body', 'parameters' => [
                    ['type' => 'text', 'text' => self::name($order, $language)],
                    ['type' => 'text', 'text' => OutgoingMessages::cleanTemplateText($order->number)],
                ]],
                ...array_map(fn (int $i, string $payload): array => [
                    'type' => 'button', 'sub_type' => 'quick_reply', 'index' => (string) $i, 'parameters' => [['type' => 'payload', 'payload' => $payload]],
                ], [0, 1, 2], array_keys($buttons)),
            ]);

            $window = $this->conversations->windowForContact($order->contactId);
            $numberId = $this->activeNumber($settings->number_id, $window['number_id']);
            if ($numberId === null) {
                $this->finish($rescue, RescueStatus::Skipped, 'no_number');

                return;
            }
            if ($window['open'] && $numberId === $window['number_id']) {
                [$channel, $message] = ['session', $session];
            } elseif ($template !== null) {
                try {
                    $this->templates->ensureSendable($numberId, $template, ['utility']);
                } catch (Problem $e) {
                    $this->finish($rescue, RescueStatus::Skipped, $e->problemCode);

                    return;
                }
                [$channel, $message] = ['template', $template];
            } else {
                $this->finish($rescue, RescueStatus::Skipped, 'window_closed');

                return;
            }
            $sent = $this->deliver($numberId, $order, $message);
            if ($sent === null) {
                $this->finish($rescue, RescueStatus::Skipped, 'send_failed');

                return;
            }
            $rescue->fill(['status' => RescueStatus::Sent, 'channel' => $channel, 'number_id' => $numberId, 'message_id' => $sent,
                'expires_at' => now()->addHours(self::answerHours())])->save();
            OrderTimeline::add($order->id, 'delivery_rescue_sent', null, ['attempt' => $rescue->attempt, 'channel' => $channel, 'message_id' => $sent]);
        });
    }

    /** The customer tapped a rescue button. Only the order's own customer counts. */
    public function answer(string $rescueId, string $choice, string $fromPhone, ?int $sentAt = null): void
    {
        $chosen = null;
        $at = $sentAt === null ? now() : Carbon::createFromTimestamp($sentAt); // when the customer pressed it
        DB::transaction(function () use ($rescueId, $choice, $fromPhone, $sentAt, $at, &$chosen): void {
            /** @var Rescue|null $rescue */
            $rescue = Rescue::query()->lockForUpdate()->find($rescueId);
            if ($rescue === null || ! in_array($rescue->status, [RescueStatus::Sent, RescueStatus::AwaitingAddress], true)) {
                return;
            }
            if ($rescue->customer_phone !== $fromPhone) {
                Log::warning('delivery rescue answer from a different number ignored', ['rescue' => $rescueId]);

                return;
            }
            if ($sentAt !== null && $rescue->answered_at !== null && $sentAt < $rescue->answered_at->getTimestamp()) {
                Log::info('delivery rescue answer older than the last one ignored', ['rescue' => $rescueId]);

                return; // WhatsApp delivered it late: it must not undo what they answered after it
            }
            $order = $this->orders->find($rescue->order_id);
            if ($order === null) {
                return;
            }
            $language = CouriersSettings::current()->customerLanguage();
            $today = CarbonImmutable::now($this->timezone())->startOfDay();
            if ($choice === 'later') {
                $days = [];
                for ($i = 2; $i < 2 + max(1, min(3, CouriersSettings::current()->rescue_days)); $i++) {
                    $day = $today->addDays($i);
                    $days[RescueAnswer::payload('d'.$day->format('Ymd'), $rescue->id)] = self::dayLabel($day, $language);
                }
                $this->reply($rescue, $order, new ButtonsMessage(trans('couriers::rescue.pick_day', [], $language), $days));

                return;
            }
            if ($choice === 'addr') {
                $rescue->fill(['status' => RescueStatus::AwaitingAddress, 'answer' => 'address', 'answered_at' => $at,
                    'expires_at' => now()->addHours(self::answerHours())])->save();
                self::awaitingChanged($rescue->workspace_id);
                $prompt = $this->reply($rescue, $order, new TextMessage(trans('couriers::rescue.ask_address', ['number' => $order->number], $language)));
                $rescue->forceFill(['address_prompt_id' => $prompt])->save();

                return;
            }
            $day = $choice === 'tomorrow' ? $today->addDay() : CarbonImmutable::createFromFormat('Ymd', substr($choice, 1), $this->timezone());
            if (! $day instanceof CarbonImmutable || $day->startOfDay()->lte($today) || $day->startOfDay()->gt($today->addDays(5))) {
                return; // an old or forged day
            }
            $rescue->fill(['answer' => 'date', 'chosen_date' => $day->toDateString(), 'answered_at' => $at])->save();
            $chosen = [$rescue, $order, $day->startOfDay(), $language];
        });
        if ($chosen === null) {
            return;
        }
        // the courier is called after the answer is kept (outside the row lock): its failure hands the rescue to a person
        [$rescue, $order, $day, $language] = $chosen;
        try {
            $this->shipments->reschedule($order->id, $day->toDateTimeImmutable(), null, 'whatsapp');
        } catch (Problem $e) {
            $this->needsAgent($rescue, $e->problemCode);

            return;
        }
        DB::transaction(function () use ($rescue, $order, $day, $language): void {
            $rescue->refresh()->fill(['status' => RescueStatus::Rescheduled, 'courier_result' => 'ok'])->save();
            $this->reply($rescue, $order, new TextMessage(trans('couriers::rescue.rescheduled', ['day' => self::dayLabel($day, $language)], $language)));
        });
    }

    /**
     * Customers who wrote while a rescue waits for their address (MessagesLogged, in the batch's transaction): one
     * Generational read (no query on a hit), and one indexed query only when the workspace has such a rescue.
     *
     * @param  list<array{message_id: string, phone: string}>  $inbound
     */
    public function routeAddressReplies(string $workspaceId, array $inbound): void
    {
        if ($inbound === [] || ! Generational::remember(self::AWAITING, $workspaceId, 600,
            fn (): bool => Rescue::query()->where('status', RescueStatus::AwaitingAddress)->exists())) {
            return;
        }
        // one rescue per phone: the newest (oldest first, so the last one keyed by a phone wins); the job moves the reply
        // to another of the customer's rescues when it quotes that one's message (addressReply)
        $waiting = Rescue::query()->where('status', RescueStatus::AwaitingAddress)
            ->whereIn('customer_phone', array_values(array_unique(array_column($inbound, 'phone'))))
            ->orderBy('created_at')->orderBy('id')->pluck('id', 'customer_phone');
        foreach ($inbound as $m) {
            $rescueId = $waiting[$m['phone']] ?? null;
            if ($rescueId !== null) {
                HandleRescueAddress::dispatch((string) $rescueId, $m['message_id'], $m['phone'])->afterCommit();
            }
        }
    }

    /**
     * The customer wrote the corrected address: good enough → the order and the courier get it; else a person. With two
     * rescues waiting for the same customer's address (two parcels), a reply quoting one's message (the rescue's question,
     * or its request for the address) goes to that one; an unquoted reply to the newest (the listener's choice).
     */
    public function addressReply(string $rescueId, string $messageId): void
    {
        $content = $this->messages->inboundContent($messageId);
        if ($content === null || ($content['text'] === null && $content['location'] === null)) {
            return;
        }
        $rescueId = $this->quotedRescue($messageId, $content['from']) ?? $rescueId;
        $read = null;
        DB::transaction(function () use ($rescueId, $content, &$read): void {
            /** @var Rescue|null $rescue */
            $rescue = Rescue::query()->lockForUpdate()->find($rescueId);
            if ($rescue === null || $rescue->status !== RescueStatus::AwaitingAddress || $content['from'] !== $rescue->customer_phone) {
                return;
            }
            $order = $this->orders->find($rescue->order_id);
            if ($order === null) {
                return;
            }
            $said = trim(implode(' ، ', array_filter([$content['text'], $content['location']['name'] ?? null, $content['location']['address'] ?? null])));
            $text = mb_substr($said, 0, 1000);
            // Egypt's governorates, or the customer's Gulf country's regions (#296); the store's region as the fallback
            $address = $this->reader->read($text, $order->address, $order->customerPhone, $content['location']);
            $rescue->fill(['address_text' => $text === '' ? null : $text])->save();
            self::awaitingChanged($rescue->workspace_id);
            if (! $address->isGood(AddressNormaliser::lowBelow())) {
                $rescue->fill(['status' => RescueStatus::NeedsAgent, 'courier_result' => 'address_unclear'])->save();
                OrderTimeline::add($order->id, 'delivery_rescue_needs_agent', null, ['reason' => 'address_unclear']);
                $this->notifyTeam($rescue, 'address_unclear');

                return;
            }
            $this->manage->captureAddress($order->id, $address);
            $read = [$rescue, $order];
        });
        if ($read === null) {
            return;
        }
        [$rescue, $order] = $read;
        try {
            $this->shipments->pushAddress($order->id, null, 'whatsapp');
        } catch (Problem $e) {
            $this->needsAgent($rescue, $e->problemCode);

            return;
        }
        DB::transaction(function () use ($rescue, $order): void {
            $rescue->refresh()->fill(['status' => RescueStatus::AddressUpdated, 'courier_result' => 'ok'])->save();
            $language = CouriersSettings::current()->customerLanguage();
            $this->reply($rescue, $order, new TextMessage(trans('couriers::rescue.address_updated', [], $language)));
        });
    }

    /** The tick: rescues nobody answered in time. */
    public function expire(string $rescueId): void
    {
        DB::transaction(function () use ($rescueId): void {
            $rescue = Rescue::query()->lockForUpdate()->find($rescueId);
            if ($rescue === null || ! in_array($rescue->status, [RescueStatus::Sent, RescueStatus::AwaitingAddress], true) || $rescue->expires_at?->isFuture()) {
                return;
            }
            if ($rescue->status === RescueStatus::AwaitingAddress) {
                self::awaitingChanged($rescue->workspace_id);
            }
            $this->finish($rescue, RescueStatus::Expired, 'no_answer');
        });
    }

    /** The shipment moved on (out again, delivered, returned): its open rescue is over. In the tracking transaction. */
    public function closeOpen(string $shipmentId, DeliveryStatus $status): void
    {
        if (! in_array($status, [DeliveryStatus::Delivered, DeliveryStatus::Returned], true)) {
            return; // out for delivery again: the customer's answer may still help the next round
        }
        $closed = Rescue::query()->where('shipment_id', $shipmentId)
            ->whereIn('status', [RescueStatus::Scheduled, RescueStatus::Sent, RescueStatus::AwaitingAddress])
            ->update(['status' => RescueStatus::Closed, 'reason' => $status->value, 'updated_at' => now()]);
        if ($closed > 0) {
            self::awaitingChanged($this->tenant->require());
        }
    }

    /**
     * A person gave the courier the new day or the address (the order page): what waited for them is done, and leaves the
     * "needs you" list. Rescues still waiting for the customer stay as they are.
     */
    public function doneByHand(string $shipmentId, RescueStatus $status, ?string $date = null): void
    {
        Rescue::query()->where('shipment_id', $shipmentId)->where('status', RescueStatus::NeedsAgent)
            ->update(['status' => $status, 'reason' => 'by_hand', 'courier_result' => 'ok', ...($date !== null ? ['chosen_date' => $date] : []), 'updated_at' => now()]);
    }

    /** @return list<Rescue> newest first */
    public function forOrder(string $orderId): array
    {
        return array_values(Rescue::query()->where('order_id', $orderId)->orderByDesc('created_at')->limit(20)->get()->all());
    }

    /** The customer's rescue waiting for an address whose message this reply quotes, if any. */
    private function quotedRescue(string $messageId, string $phone): ?string
    {
        $quoted = $this->messages->quotedMessageId($messageId);
        if ($quoted === null) {
            return null;
        }
        $id = Rescue::query()->where('status', RescueStatus::AwaitingAddress)->where('customer_phone', $phone)
            ->where(fn ($q) => $q->where('message_id', $quoted)->orWhere('address_prompt_id', $quoted))
            ->orderByDesc('created_at')->value('id');

        return is_string($id) ? $id : null;
    }

    private function needsAgent(Rescue $rescue, string $why): void
    {
        DB::transaction(function () use ($rescue, $why): void {
            $rescue->refresh()->fill(['status' => RescueStatus::NeedsAgent, 'courier_result' => mb_substr($why, 0, 64)])->save();
            OrderTimeline::add($rescue->order_id, 'delivery_rescue_needs_agent', null, ['reason' => $why]);
            $this->notifyTeam($rescue, $why);
        });
    }

    private function notifyTeam(Rescue $rescue, string $why): void
    {
        $message = [['channel' => 'inbox:'.$rescue->workspace_id, 'data' => [
            'type' => 'delivery_rescue.needs_agent', 'order_id' => $rescue->order_id, 'rescue_id' => $rescue->id, 'reason' => $why,
        ]]];
        DB::afterCommit(fn () => $this->realtime->publish($message));
    }

    private function finish(Rescue $rescue, RescueStatus $status, string $reason): void
    {
        $rescue->fill(['status' => $status, 'reason' => $reason])->save();
        OrderTimeline::add($rescue->order_id, 'delivery_rescue_'.$status->value, null, ['attempt' => $rescue->attempt, 'reason' => $reason]);
    }

    /** A follow-up in the conversation the customer just answered in (their window is open): the message id, if sent. */
    private function reply(Rescue $rescue, OrderSnapshot $order, OutgoingMessage $message): ?string
    {
        $numberId = $this->activeNumber($rescue->number_id, $this->conversations->windowForContact($order->contactId)['number_id']);

        return $numberId === null ? null : $this->deliver($numberId, $order, $message);
    }

    private function deliver(string $numberId, OrderSnapshot $order, OutgoingMessage $message): ?string
    {
        try {
            return $this->send->fromNumber($numberId, PhoneNumber::fromString($order->customerPhone), $message)->id;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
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

    private function timezone(): string
    {
        return app(WorkspaceLocale::class)->timezone($this->tenant->require());
    }

    /** "الخميس 18/12" / "Thursday 18/12": Western digits in both languages, at most 20 characters (a button). */
    private static function dayLabel(CarbonImmutable $day, string $language): string
    {
        $names = $language === 'en'
            ? ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday']
            : ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];

        return $names[$day->dayOfWeek].' '.$day->format('j/n');
    }

    /**
     * The set of rescues waiting for an address changed: a new generation now and again once the shard's transaction
     * commits (Generational's own second bump follows the catalog's transaction, which a shard write may not be in).
     */
    private static function awaitingChanged(string $workspaceId): void
    {
        Generational::invalidate(self::AWAITING, $workspaceId);
        DB::afterCommit(static function () use ($workspaceId): void {
            try {
                Generational::bump(self::AWAITING, $workspaceId);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    private static function answerHours(): int
    {
        return max(1, (int) config('trik.couriers.rescue_answer_hours', 12));
    }

    private static function name(OrderSnapshot $order, string $language): string
    {
        $name = OutgoingMessages::cleanTemplateText($order->customerName ?? '');

        return $name !== '' ? $name : ($language === 'en' ? 'there' : 'عميلنا');
    }
}
