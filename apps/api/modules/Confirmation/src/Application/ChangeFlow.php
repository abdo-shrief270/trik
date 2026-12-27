<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Modules\Confirmation\Domain\ReplyAction;
use Modules\Confirmation\Domain\RunStatus;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;
use Modules\Inbox\Application\ConversationReader;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderChangeRequests;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Application\OrderTimeline;
use Modules\WhatsApp\Application\MessageHistory;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Domain\Messages\ButtonsMessage;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Editing an order in chat (#111), the customer's side. After Change on the confirmation template:
 *  1. a session message (the customer just tapped, the window is open) offers what to change: the address, the items,
 *     or something else (`trik:c1:change_*:<run>` buttons); the run waits (`awaiting_change`);
 *  2. the address → the address capture (#108); once read, the customer is asked to confirm the order again;
 *  3. items or something else → a change request (Orders) collects the customer's next message, then a person
 *     approves it (applying the new items in one call) or rejects it;
 *  4. after approval the customer gets the new summary: with Confirm / Change / Cancel while the order still waits for
 *     confirmation (the confirmation template outside the window), or as a plain message once it is confirmed.
 * No answer to the menu by the escalation delay → a person (`change_no_reply`). All methods run inside the workspace.
 */
final class ChangeFlow
{
    public function __construct(
        private readonly OrderReader $orders,
        private readonly ManageOrder $manage,
        private readonly OrderChangeRequests $changes,
        private readonly SendMessage $send,
        private readonly NumberDirectory $numbers,
        private readonly ConversationReader $conversations,
        private readonly MessageHistory $messages,
    ) {}

    /** The customer tapped Change (inside the engine's transaction). False when the menu is off or can't go out. */
    public function offer(ConfirmationRun $run, OrderSnapshot $order): bool
    {
        $settings = ConfirmationSettings::current();
        if (! $settings->change_options || $run->number_id === null || ! $this->numbers->isActive($run->number_id)) {
            return false;
        }
        $language = $settings->customerLanguage();
        $buttons = [];
        foreach ([ReplyAction::ChangeAddress, ReplyAction::ChangeItems, ReplyAction::ChangeOther] as $option) {
            $buttons[$option->payload($run->id)] = trans("confirmation::change.buttons.{$option->value}", [], $language);
        }
        $sent = $this->say($run, $order, new ButtonsMessage(trans('confirmation::change.menu', ['number' => $order->number], $language), $buttons));
        $run->fill(['status' => RunStatus::AwaitingChange, 'outcome' => 'change_menu', 'next_action_at' => now()->addMinutes($settings->escalate_after_minutes)])->save();
        OrderTimeline::add($order->id, 'change_menu_sent', null, ['message_id' => $sent]);

        return true;
    }

    /** The customer chose what to change (inside the engine's transaction). */
    public function choose(ConfirmationRun $run, OrderSnapshot $order, ReplyAction $option): void
    {
        $settings = ConfirmationSettings::current();
        $language = $settings->customerLanguage();

        if ($option === ReplyAction::ChangeAddress) {
            try {
                app(AddressCapture::class)->requestFromConfirmation($run, $order, 'change');
            } catch (Problem $e) {
                $this->engine()->escalateRun($run, $order, $e->problemCode);

                return;
            }
            $run->fill(['status' => RunStatus::AwaitingAddress, 'outcome' => 'address_change', 'next_action_at' => null])->save();

            return;
        }

        $kind = $option === ReplyAction::ChangeItems ? 'items' : 'other';
        $this->changes->openFromCustomer($order->id, $kind, $order->customerPhone, $run->id, $run->number_id);
        $this->say($run, $order, new TextMessage(trans("confirmation::change.ask_{$kind}", [], $language)));
        $run->fill(['status' => RunStatus::AwaitingChange, 'outcome' => 'change_'.$kind, 'next_action_at' => now()->addMinutes($settings->escalate_after_minutes)])->save();
    }

    /**
     * Inbound texts of a webhook batch (in the drain's transaction, set-based: one query whatever the batch): those
     * from customers whose change request waits for their words get a job each, after commit.
     *
     * @param  list<array{message_id: string, phone: string, type: string}>  $inbound
     * @return list<string> the phones whose words were taken
     */
    public static function routeReplies(array $inbound): array
    {
        $texts = array_values(array_filter($inbound, fn (array $m): bool => $m['type'] === 'text'));
        if ($texts === []) {
            return [];
        }
        $waiting = OrderChangeRequests::collectingFor(array_values(array_unique(array_column($texts, 'phone'))));
        foreach ($texts as $m) {
            if (isset($waiting[$m['phone']])) {
                Jobs\HandleChangeReply::dispatch($waiting[$m['phone']], $m['message_id'], $m['phone'])->afterCommit();
            }
        }

        return array_values(array_map('strval', array_keys($waiting)));
    }

    /** The customer wrote what they want changed: a person reviews it (needs a call), and the customer hears so. */
    public function reply(string $requestId, string $messageId): void
    {
        $content = $this->messages->inboundContent($messageId);
        if ($content === null || $content['text'] === null) {
            return;
        }

        DB::transaction(function () use ($requestId, $messageId, $content): void {
            $request = $this->changes->recordCustomerText($requestId, (string) $content['text'], $messageId, (string) $content['from']);
            $order = $request === null ? null : $this->orders->find($request->order_id);
            if ($request === null || $order === null) {
                return;
            }
            $run = $request->run_id === null ? null : ConfirmationRun::query()->lockForUpdate()->find($request->run_id);
            if ($run !== null && $run->status === RunStatus::AwaitingChange) {
                $this->engine()->escalateRun($run, $order, 'change_requested'); // the board's "needs a call"
            } else {
                $this->engine()->needsPerson($order, 'change_requested');
            }
            if ($run !== null) {
                $this->say($run, $order, new TextMessage(trans('confirmation::change.received', [], ConfirmationSettings::current()->customerLanguage())));
            }
        });
    }

    /** No answer to the menu, or no details, in time (the minute tick): a person takes it. */
    public function expire(ConfirmationRun $run, OrderSnapshot $order): void
    {
        $this->changes->cancelForOrder($order->id, 'no_reply');
        $this->engine()->escalateRun($run, $order, 'change_no_reply');
    }

    /**
     * The customer's new address was read (AddressCapture, inside its transaction): ask them to confirm the order
     * again, with the address and the amount, and wait for the answer as after the template.
     */
    public function afterAddress(ConfirmationRun $run, OrderSnapshot $order, string $line): bool
    {
        if ($run->status !== RunStatus::AwaitingAddress) {
            return false;
        }
        $settings = ConfirmationSettings::current();
        $language = $settings->customerLanguage();
        $this->ask($run, $order, trans('confirmation::change.address_updated', [
            'line' => $line, 'number' => $order->number, 'amount' => WorkspaceLocale::money($order->amountDue(), $order->currency, $language),
        ], $language), $settings);

        return true;
    }

    /**
     * A person approved the customer's change (Orders' OrderChangeDecided): tell the customer. While the order waits
     * for confirmation, ask again with the new total (Confirm / Change / Cancel; the template outside the window); once
     * confirmed, a plain summary inside the window. Outside the window with nothing to send, the timeline says so.
     */
    public function approved(string $orderId, ?string $actorId): void
    {
        DB::transaction(function () use ($orderId, $actorId): void {
            $order = $this->orders->find($orderId);
            if ($order === null) {
                return;
            }
            $settings = ConfirmationSettings::current();
            $language = $settings->customerLanguage();
            $run = ConfirmationRun::query()->where('order_id', $orderId)->lockForUpdate()->first();
            $window = $this->conversations->windowForContact($order->contactId);
            $numberId = $this->activeNumber($run?->number_id, $window['number_id'], $settings->number_id);
            $inWindow = $numberId !== null && $window['open'] && $numberId === $window['number_id'];
            $summary = trans('confirmation::change.updated', [
                'number' => $order->number,
                'items' => implode("\n", array_map(fn (array $i): string => '• '.$i['quantity'].' × '.$i['title'].($i['variant'] !== null ? ' ('.$i['variant'].')' : ''), $this->orders->items($orderId))),
                'amount' => WorkspaceLocale::money($order->amountDue(), $order->currency, $language),
            ], $language);

            $reask = $run !== null && $order->status->isPendingConfirmation() && $settings->isActive()
                && in_array($run->status, [RunStatus::Escalated, RunStatus::AwaitingChange, RunStatus::Sent], true);
            if ($reask && $run !== null) {
                $this->manage->clearNeedsCall($orderId);
                if ($inWindow) {
                    $run->number_id = $numberId;
                    $this->ask($run, $order, $summary."\n".trans('confirmation::change.confirm_question', [], $language), $settings, $actorId);
                } else {
                    $this->engine()->resend($run, $order); // the template, again, with the new total
                }

                return;
            }

            if (! $inWindow || $numberId === null) {
                OrderTimeline::add($orderId, 'change_notice_skipped', $actorId, ['reason' => 'window_closed']);

                return;
            }
            $sent = $this->send->fromNumber($numberId, PhoneNumber::fromString($order->customerPhone), new TextMessage($summary), sentBy: $actorId);
            OrderTimeline::add($orderId, 'change_notice_sent', $actorId, ['message_id' => $sent->id, 'channel' => 'session']);
        });
    }

    /** Confirm / Change / Cancel under $body (a session message), and wait for the answer like after the template. */
    private function ask(ConfirmationRun $run, OrderSnapshot $order, string $body, ConfirmationSettings $settings, ?string $actorId = null): void
    {
        $language = $settings->customerLanguage();
        $buttons = [];
        foreach ([ReplyAction::Confirm, ReplyAction::Change, ReplyAction::Cancel] as $action) {
            $buttons[$action->payload($run->id)] = trans("confirmation::change.buttons.{$action->value}", [], $language);
        }
        $sent = $this->say($run, $order, new ButtonsMessage(mb_substr($body, 0, 1024), $buttons), $actorId);
        $run->fill([
            'status' => RunStatus::Sent, 'outcome' => null, 'resolved_at' => null,
            'messages_sent' => $run->messages_sent + 1,
            'next_action_at' => now()->addMinutes($run->reminders_sent < $settings->max_reminders ? $settings->reminder_after_minutes : $settings->escalate_after_minutes),
        ])->save();
        OrderTimeline::add($order->id, 'confirmation_reask', $actorId, ['message_id' => $sent]);
    }

    /** A session message from the run's number; the message id, or null when the number is gone. */
    private function say(ConfirmationRun $run, OrderSnapshot $order, OutgoingMessage $message, ?string $actorId = null): ?string
    {
        if ($run->number_id === null || ! $this->numbers->isActive($run->number_id)) {
            return null;
        }

        return $this->send->fromNumber($run->number_id, PhoneNumber::fromString($order->customerPhone), $message, sentBy: $actorId)->id;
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

    private function engine(): ConfirmationEngine
    {
        return app(ConfirmationEngine::class);
    }
}
