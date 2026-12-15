<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Support\Contacts\BlockedNumbers;
use App\Support\Http\Problem;
use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Confirmation\Application\Jobs\AdvanceRun;
use Modules\Confirmation\Domain\ReplyAction;
use Modules\Confirmation\Domain\RunStatus;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderChangeRequests;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Application\OrderTimeline;
use Modules\Orders\Domain\CancelReason;
use Modules\Orders\Domain\OrderStatus;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Application\OutgoingMessages;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Throwable;

/**
 * Confirms COD orders over WhatsApp (#106):
 *  1. a new COD order starts a run and the template goes out within seconds;
 *  2. a button reply (Confirm / Change / Cancel) settles the order, idempotently;
 *  3. no reply: reminders after the seller's delay, then escalation to a person ("needs a call").
 * Every step goes on the order's timeline. All methods run inside the order's workspace.
 */
final class ConfirmationEngine
{
    public function __construct(
        private readonly OrderReader $orders,
        private readonly ManageOrder $manage,
        private readonly SendMessage $send,
        private readonly NumberDirectory $numbers,
        private readonly Realtime $realtime,
    ) {}

    /** A new order arrived: start a run if the engine is on and the order is COD and unconfirmed. */
    public function start(string $orderId): ?ConfirmationRun
    {
        $settings = ConfirmationSettings::current();
        $order = $this->orders->find($orderId);

        if ($order === null || ! $settings->isActive() || ! $order->isCod() || $order->status !== OrderStatus::New) {
            return null;
        }

        // An order placed long ago (a store backfill, a late import) is not asked about out of the blue:
        // the customer would get "confirm your order" for something they bought weeks ago.
        $maxAge = (int) config('trik.confirmation.max_order_age_hours', 48);
        if ($order->placedAt !== null && $order->placedAt < now()->subHours($maxAge)) {
            return null;
        }

        // a blocked customer (#72) is not asked over WhatsApp: the order waits for a person (noted on its timeline)
        if (app(BlockedNumbers::class)->isBlocked($order->customerPhone)) {
            OrderTimeline::add($orderId, 'confirmation_skipped', null, ['reason' => 'contact_blocked']);

            return null;
        }

        $run = ConfirmationRun::query()->firstOrCreate(['order_id' => $orderId], [
            'status' => RunStatus::Pending,
            'next_action_at' => now(),
        ]);

        if ($run->wasRecentlyCreated) {
            AdvanceRun::dispatch($run->id)->afterCommit();
        }

        return $run;
    }

    /** Does whatever is due on a run: the first message, a reminder, or the escalation. */
    public function advance(string $runId): void
    {
        DB::transaction(function () use ($runId): void {
            /** @var ConfirmationRun|null $run */
            $run = ConfirmationRun::query()->lockForUpdate()->find($runId);

            $waitingForChange = $run?->status === RunStatus::AwaitingChange;
            if ($run === null || (! $run->status->isOpen() && ! $waitingForChange) || ($run->next_action_at !== null && $run->next_action_at->isFuture())) {
                return; // settled meanwhile, or not due (a duplicate job)
            }

            $order = $this->orders->find($run->order_id);
            if ($order === null || ! $order->status->isPendingConfirmation()) {
                $this->close($run, RunStatus::Resolved, 'settled_elsewhere');

                return;
            }

            if ($waitingForChange) {
                app(ChangeFlow::class)->expire($run, $order); // the customer didn't say what to change (#111)

                return;
            }

            $settings = ConfirmationSettings::current();
            $first = $run->status === RunStatus::Pending;

            if ($first || $run->reminders_sent < $settings->max_reminders) {
                $this->sendTemplate($run, $order, $settings, $first);
            } else {
                $this->escalate($run, $order, 'no_reply');
            }
        });
    }

    /** A customer pressed a button on the template. Only the order's own customer counts. */
    public function reply(string $runId, ReplyAction $action, string $fromPhone): void
    {
        DB::transaction(function () use ($runId, $action, $fromPhone): void {
            /** @var ConfirmationRun|null $run */
            $run = ConfirmationRun::query()->lockForUpdate()->find($runId);
            $order = $run === null ? null : $this->orders->find($run->order_id);

            if ($run === null || $order === null) {
                return;
            }

            if ($order->customerPhone !== $fromPhone) {
                Log::warning('confirmation reply from a different number ignored', ['run' => $runId]);

                return;
            }

            if (! $run->status->isOpen() && ! in_array($run->status, [RunStatus::Escalated, RunStatus::AwaitingChange], true)) {
                return; // already settled (or waiting for the address): a second tap does nothing
            }
            if ($action->isChangeOption() && $run->status !== RunStatus::AwaitingChange) {
                return; // an option from an old menu
            }

            OrderTimeline::add($order->id, 'confirmation_reply', null, ['action' => $action->value]);

            if ($action === ReplyAction::Change) {
                // what to change (#111): a menu, or straight to a person when that is off
                if (! app(ChangeFlow::class)->offer($run, $order)) {
                    $this->escalate($run, $order, 'change_requested');
                    $this->acknowledge($run, $order, ConfirmationSettings::current()->change_reply);
                }

                return;
            }

            if ($action->isChangeOption()) {
                app(ChangeFlow::class)->choose($run, $order, $action);

                return;
            }

            if ($run->status === RunStatus::AwaitingChange) {
                app(OrderChangeRequests::class)->cancelForOrder($order->id, 'customer_'.$action->value); // they decided after all
            }

            // Confirm on an order whose address needs a fix (flagged, missing, or a low confidence, #110): ask the
            // customer for it right here, the window is open (#108); a person only if that is off or fails
            if ($action === ReplyAction::Confirm && $order->needsAddress() && ConfirmationSettings::current()->address_capture) {
                try {
                    app(AddressCapture::class)->requestFromConfirmation($run, $order);
                } catch (Problem $e) {
                    $this->escalate($run, $order, $e->problemCode);

                    return;
                }
                $run->fill(['status' => RunStatus::AwaitingAddress, 'outcome' => 'address_requested', 'next_action_at' => null])->save();

                return;
            }

            $to = $action === ReplyAction::Confirm ? OrderStatus::Confirmed : OrderStatus::Cancelled;
            // closed first, so the "order settled" listener that the move triggers finds nothing open
            $this->close($run, RunStatus::Resolved, $action === ReplyAction::Confirm ? 'confirmed' : 'cancelled');

            try {
                $this->manage->moveById($order->id, $to, null, 'whatsapp', null, $action === ReplyAction::Cancel ? CancelReason::CustomerCancelled : null);
            } catch (Problem $e) {
                // e.g. the address is flagged for a fix: a person takes it from here
                $this->escalate($run, $order, $e->problemCode);

                return;
            }

            $settings = ConfirmationSettings::current();
            $this->acknowledge($run, $order, $action === ReplyAction::Confirm ? $settings->confirmed_reply : $settings->cancelled_reply);
        });
    }

    /**
     * The team asks for another message now (bulk "remind" on the board): a reminder on an open or
     * escalated run, or the first message when the order has none yet.
     *
     * @return 'sent'|'started'|'skipped'
     */
    public function remindNow(string $orderId): string
    {
        $order = $this->orders->find($orderId);
        $settings = ConfirmationSettings::current();

        if ($order === null || ! $order->status->isPendingConfirmation() || ! $order->isCod() || ! $settings->isActive()) {
            return 'skipped';
        }

        $run = ConfirmationRun::query()->where('order_id', $orderId)->first();
        if ($run === null) {
            $this->start($orderId);

            return 'started';
        }

        return DB::transaction(function () use ($run, $order, $settings): string {
            /** @var ConfirmationRun $run */
            $run = ConfirmationRun::query()->lockForUpdate()->findOrFail($run->id);
            if (! $run->status->isOpen() && $run->status !== RunStatus::Escalated) {
                return 'skipped';
            }
            if ($run->status === RunStatus::Escalated) {
                $this->manage->clearNeedsCall($order->id);
            }
            $this->sendTemplate($run, $order, $settings, first: $run->status === RunStatus::Pending);

            return $run->status === RunStatus::Sent ? 'sent' : 'skipped';
        });
    }

    /** The team (or the store) settled the order: stop reminding, stop waiting for an address. */
    public function settled(string $orderId): void
    {
        DB::transaction(function () use ($orderId): void {
            $run = ConfirmationRun::query()->where('order_id', $orderId)->lockForUpdate()->first();

            if ($run !== null && ($run->status->isOpen() || in_array($run->status, [RunStatus::AwaitingAddress, RunStatus::AwaitingChange], true))) {
                $this->close($run, RunStatus::Resolved, 'settled_elsewhere');
            }
            app(AddressCapture::class)->cancelForOrder($orderId, 'settled_elsewhere');
        });
    }

    /**
     * A person fixed the address while we were waiting for the customer's: stop waiting. If the customer had tapped
     * Confirm, the order goes to "needs a call" for that person to confirm it with the address they entered.
     */
    public function addressFixedByPerson(string $orderId): void
    {
        DB::transaction(function () use ($orderId): void {
            if (app(AddressCapture::class)->cancelForOrder($orderId, 'fixed_by_agent') === null) {
                return;
            }
            $run = ConfirmationRun::query()->where('order_id', $orderId)->lockForUpdate()->first();
            $order = $this->orders->find($orderId);
            if ($run !== null && $order !== null && $run->status === RunStatus::AwaitingAddress) {
                $this->escalate($run, $order, 'address_fixed');
            }
        });
    }

    /**
     * The customer who tapped Confirm sent a good address (AddressCapture, inside its transaction): confirm the order
     * and thank them. False when the run was not waiting for it, or the order can't be confirmed (escalated then).
     */
    public function confirmAfterAddress(ConfirmationRun $run, OrderSnapshot $order): bool
    {
        if ($run->status !== RunStatus::AwaitingAddress) {
            return false;
        }
        $this->close($run, RunStatus::Resolved, 'confirmed');
        try {
            $this->manage->moveById($order->id, OrderStatus::Confirmed, null, 'whatsapp');
        } catch (Problem $e) {
            $this->escalate($run, $order, $e->problemCode);

            return false;
        }
        $this->acknowledge($run, $order, ConfirmationSettings::current()->confirmed_reply);

        return true;
    }

    /** Asks again with the confirmation template, not as a reminder (a change applied outside the window, #111). */
    public function resend(ConfirmationRun $run, OrderSnapshot $order): void
    {
        $this->sendTemplate($run, $order, ConfirmationSettings::current(), first: false, reminder: false);
    }

    /** The address could not be captured (AddressCapture): a person calls. */
    public function escalateRun(ConfirmationRun $run, OrderSnapshot $order, string $reason): void
    {
        $this->escalate($run, $order, $reason);
    }

    private function sendTemplate(ConfirmationRun $run, OrderSnapshot $order, ConfirmationSettings $settings, bool $first, bool $reminder = true): void
    {
        $numberId = $run->number_id ?? $this->numberFor($settings);

        if ($numberId === null) {
            $this->close($run, RunStatus::Failed, 'no_number');
            OrderTimeline::add($order->id, 'confirmation_failed', null, ['reason' => 'no_number']);

            return;
        }

        $reminder = $reminder && ! $first;
        $template = $reminder ? ($settings->reminder_template_name ?? $settings->template_name) : $settings->template_name;

        try {
            $message = $this->send->fromNumber($numberId, PhoneNumber::fromString($order->customerPhone), new TemplateMessage(
                (string) $template,
                $settings->template_language,
                self::components($run->id, $order),
            ));
        } catch (Throwable $e) {
            report($e);
            $this->close($run, RunStatus::Failed, 'send_failed');
            OrderTimeline::add($order->id, 'confirmation_failed', null, ['reason' => 'send_failed']);

            return;
        }

        if ($first) {
            $this->manage->moveById($order->id, OrderStatus::Confirming, null, 'whatsapp');
        }

        $reminders = $run->reminders_sent + ($reminder ? 1 : 0);
        $run->fill([
            'status' => RunStatus::Sent,
            'number_id' => $numberId,
            'messages_sent' => $run->messages_sent + 1,
            'reminders_sent' => $reminders,
            'last_message_id' => $message->id,
            'next_action_at' => now()->addMinutes($reminders < $settings->max_reminders ? $settings->reminder_after_minutes : $settings->escalate_after_minutes),
        ])->save();

        // the message's cost follows from its status webhook (pricing), keyed by message_id
        OrderTimeline::add($order->id, $first ? 'confirmation_sent' : ($reminder ? 'confirmation_reminder' : 'confirmation_reask'), null, [
            'message_id' => $message->id, 'template' => $template, 'attempt' => $run->messages_sent,
        ]);
    }

    private function escalate(ConfirmationRun $run, OrderSnapshot $order, string $reason): void
    {
        $this->close($run, RunStatus::Escalated, $reason);
        OrderTimeline::add($order->id, 'confirmation_escalated', null, ['reason' => $reason]);
        $this->manage->markNeedsCall($order->id, $reason); // the "needs a call" column on the board

        $message = [['channel' => 'inbox:'.$run->workspace_id, 'data' => [
            'type' => 'confirmation.escalated', 'order_id' => $order->id, 'contact_id' => $order->contactId, 'reason' => $reason,
        ]]];
        DB::afterCommit(fn () => $this->realtime->publish($message));
    }

    private function close(ConfirmationRun $run, RunStatus $status, string $outcome): void
    {
        $run->fill(['status' => $status, 'outcome' => $outcome, 'next_action_at' => null, 'resolved_at' => now()])->save();
    }

    /** A short reply after a button press (the customer just wrote, so the 24-hour window is open). */
    private function acknowledge(ConfirmationRun $run, OrderSnapshot $order, ?string $text): void
    {
        if ($text === null || trim($text) === '' || $run->number_id === null || ! $this->numbers->isActive($run->number_id)) {
            return;
        }

        $this->send->fromNumber($run->number_id, PhoneNumber::fromString($order->customerPhone), new TextMessage($text));
    }

    private function numberFor(ConfirmationSettings $settings): ?string
    {
        if ($settings->number_id !== null && $this->numbers->isActive($settings->number_id)) {
            return $settings->number_id;
        }

        return $this->numbers->defaultNumberId();
    }

    /**
     * Template parameters: {{1}} customer name, {{2}} order number, {{3}} amount to pay on delivery;
     * three quick-reply buttons in this order: Confirm, Change, Cancel.
     *
     * Values come from stores as typed (a name on two lines, an order number padded with spaces): cleaned the way
     * WhatsApp accepts them (OutgoingMessages::cleanTemplateText), or Meta fails the message with 132018.
     *
     * @return list<array<string, mixed>>
     */
    public static function components(string $runId, OrderSnapshot $order): array
    {
        $amount = number_format($order->total / 100, $order->total % 100 === 0 ? 0 : 2).' '.($order->currency === 'EGP' ? 'ج.م' : $order->currency);
        $name = OutgoingMessages::cleanTemplateText($order->customerName ?? '');

        return [
            ['type' => 'body', 'parameters' => [
                ['type' => 'text', 'text' => $name !== '' ? $name : 'عميلنا'],
                ['type' => 'text', 'text' => OutgoingMessages::cleanTemplateText($order->number)],
                ['type' => 'text', 'text' => OutgoingMessages::cleanTemplateText($amount)],
            ]],
            ...array_map(fn (int $i, ReplyAction $a): array => [
                'type' => 'button', 'sub_type' => 'quick_reply', 'index' => (string) $i,
                'parameters' => [['type' => 'payload', 'payload' => $a->payload($runId)]],
            ], [0, 1, 2], [ReplyAction::Confirm, ReplyAction::Change, ReplyAction::Cancel]),
        ];
    }
}
