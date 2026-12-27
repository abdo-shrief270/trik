<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Http\Middleware\EnsureFeatureEnabled;
use App\Support\Billing\BillingGate;
use App\Support\Contacts\BlockedNumbers;
use App\Support\Database\Kept;
use App\Support\Http\Problem;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Campaigns\Domain\QuietHours;
use Modules\Confirmation\Application\Jobs\AdvanceRun;
use Modules\Confirmation\Domain\ReplyAction;
use Modules\Confirmation\Domain\RunStatus;
use Modules\Confirmation\Infrastructure\Models\Attempt;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;
use Modules\Inbox\Application\ConversationReader;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderChangeRequests;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Application\OrderTimeline;
use Modules\Orders\Domain\CancelReason;
use Modules\Orders\Domain\OrderStatus;
use Modules\WhatsApp\Application\MessageHistory;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Application\OutgoingMessages;
use Modules\WhatsApp\Application\SendMessage;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Application\WorkspaceLocale;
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
    /** Why an order needs a call when a person asked for it (not an unanswered message). */
    public const string TEAM_REQUEST = 'team_request';

    /** A message the shop has no number for is tried again this often, so it goes out soon after one is connected. */
    public const int NO_NUMBER_RETRY_MINUTES = 30;

    /** Why a message failed (BroadcastFailures::CAUSES) when it is about this customer's number, not the shop's. */
    private const array CUSTOMER_CAUSES = ['not_on_whatsapp', 'opted_out', 'marketing_limit', 'window_closed', 'blocked'];

    /** How long a message may still be on its way (the send job's own retries take up to 45 minutes) before the ladder goes on without it. */
    public const int SENDING_MINUTES = 60;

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

        // the plan's bundle is used and the seller chose to cap or block extra orders (#147): a person handles it
        $workspaceId = app(TenantContext::class)->id();
        if ($workspaceId !== null && app(BillingGate::class)->confirmationBlocked($workspaceId, $orderId)) {
            OrderTimeline::add($orderId, 'confirmation_skipped', null, ['reason' => 'plan_limit']);

            return null;
        }

        $run = ConfirmationRun::query()->firstOrCreate(['order_id' => $orderId], [
            'status' => RunStatus::Pending,
            'next_action_at' => now(),
            'customer_phone' => $order->customerPhone, // a text from them stops the ladder (#194)
        ]);

        if ($run->wasRecentlyCreated) {
            AdvanceRun::dispatch($run->id)->afterCommit();
        }

        return $run;
    }

    /**
     * Does whatever is due on a run: the first message, a reminder, or the escalation.
     *
     * @param  bool  $waitForSending  false in the System Lab, whose clock moves faster than the queue
     */
    public function advance(string $runId, bool $waitForSending = true): void
    {
        DB::transaction(function () use ($runId, $waitForSending): void {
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

            if (! $first && $waitForSending && ($wait = $this->stillSending($run, $settings)) !== null) {
                $run->fill(['next_action_at' => $wait])->save();

                return;
            }

            if ($run->outcome === 'no_number' && ! $settings->isActive()) {
                $this->escalate($run, $order, 'no_number'); // confirmations were turned off while it waited for a number

                return;
            }

            if ($first) {
                // before anything goes out: the duplicate and fake checks (#198), then the risk action (#190)
                $person = app(OrderChecks::class)->atStart($order);
                $action = $person === null ? app(RiskActions::class)->apply($order, scoreNow: true) : null;
                if ($person !== null || $action === 'hold' || $action === 'call') {
                    $this->escalate($run, $order, $person ?? 'risk_'.$action);

                    return;
                }
            }

            if ($first || $run->reminders_sent < $settings->max_reminders) {
                // no reminder in the seller's quiet hours (#194), nor a first message that waited for a number
                if ((! $first || $run->outcome === 'no_number') && ($later = $this->quietUntil($settings)) !== null) {
                    $run->fill(['next_action_at' => $later])->save();

                    return;
                }
                $failed = $this->sendTemplate($run, $order, $settings, $first);
                if ($failed === 'no_number' && ($retry = $this->retryWithoutNumber($run, $order, $settings)) !== null) {
                    $run->fill(['next_action_at' => $retry])->save();
                } elseif ($failed !== null) {
                    $this->escalate($run, $order, $failed);
                }
            } else {
                $this->escalate($run, $order, $this->reachedCustomer($run) ? 'no_reply' : 'send_failed');
            }
        });
    }

    /**
     * An order needs a person outside a run (a deposit nobody paid, a change request's words, an address that could not be
     * read): "needs a call" on the board and a call in the queue (#193).
     */
    public function needsPerson(OrderSnapshot $order, string $reason, ?string $actorId = null): void
    {
        $this->manage->markNeedsCall($order->id, $reason, $actorId);
        app(CallQueue::class)->enqueue($this->orders->find($order->id) ?? $order, $reason);
        $message = [['channel' => 'inbox:'.app(TenantContext::class)->require(), 'data' => [
            'type' => 'confirmation.escalated', 'order_id' => $order->id, 'contact_id' => $order->contactId, 'reason' => $reason,
        ]]];
        DB::afterCommit(fn () => $this->realtime->publish($message));
    }

    /**
     * Paying the deposit confirmed the order (Payments' DepositConfirmedOrder): the shop's "confirmed" reply, as after a
     * Confirm tap. Payment may come a day after the customer last wrote, so only inside the 24-hour window, from the
     * number they wrote to; outside it nothing goes out. A message that can't go out never undoes the payment.
     */
    public function confirmedByDeposit(string $orderId): void
    {
        $this->thank($orderId);
    }

    /** The shop's "confirmed" reply to an order's customer, outside a run's own answer: only inside the 24-hour window. */
    private function thank(string $orderId): void
    {
        $text = trim((string) ConfirmationSettings::current()->confirmed_reply);
        $order = $text === '' ? null : $this->orders->find($orderId);
        if ($order !== null) {
            $this->say($order, $text);
        }
    }

    /**
     * The customer said yes to something that may be sold out (#199): what is true, and that a person answers.
     *
     * @param  list<array{title: string, variant: string|null, quantity: int}>  $missing
     */
    public function checkingStock(OrderSnapshot $order, array $missing): void
    {
        $language = ConfirmationSettings::current()->customerLanguage();
        $items = implode($language === 'en' ? ', ' : '، ', array_map(fn (array $l): string => $l['title'].($l['variant'] === null ? '' : ' ('.$l['variant'].')'), $missing));
        $this->say($order, trans('confirmation::stock.checking', ['number' => $order->number, 'items' => mb_substr($items, 0, 500)], $language));
    }

    /** Only inside the 24-hour window, from the number the customer wrote to; a message that can't go out changes nothing. */
    private function say(OrderSnapshot $order, string $text): void
    {
        $window = app(ConversationReader::class)->windowForContact($order->contactId);
        if (! $window['open'] || $window['number_id'] === null || ! $this->numbers->isActive($window['number_id'])) {
            return;
        }
        try {
            $this->send->fromNumber($window['number_id'], PhoneNumber::fromString($order->customerPhone), new TextMessage($text));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The customer confirmed from the shop's thank-you page (ShopperCodes checked the code, the words and the phone): the
     * same as tapping Confirm on the message, which may not have gone out yet, or never will (confirmations are off).
     */
    public function confirmedInShop(string $orderId, string $fromPhone, string $numberId): void
    {
        $order = $this->orders->find($orderId);
        if ($order === null || ! $order->isCod() || ! $order->status->isPendingConfirmation()) {
            return; // paid already, or settled: nothing to confirm
        }
        $run = ConfirmationRun::query()->where('order_id', $orderId)->lockForUpdate()->first();
        if ($run !== null) {
            if ($run->number_id === null) {
                $run->fill(['number_id' => $numberId])->save(); // the thanks go out from the number they wrote to
            }
            if ($run->status === RunStatus::Pending) {
                app(OrderChecks::class)->atStart($order); // they were faster than the run's first step: a duplicate the seller holds is held
            }
            $this->reply($run->id, ReplyAction::Confirm, $fromPhone, 'thank_you_page');

            return;
        }
        OrderTimeline::add($orderId, 'confirmation_reply', null, ['action' => ReplyAction::Confirm->value, 'via' => 'thank_you_page']);
        if (OrderTimeline::has($orderId, 'confirmation_skipped')) {
            $this->needsPerson($order, 'customer_replied'); // left to a person when it arrived (the plan's limit, a blocked customer): still is

            return;
        }
        try {
            $result = app(ConfirmOrder::class)->byCustomer($orderId);
        } catch (Problem $e) {
            $this->needsPerson($order, $e->problemCode);

            return;
        }
        if ($result === 'confirmed') {
            $this->thank($orderId);
        }
    }

    /** Nobody paid the deposit in time (Payments' DepositExpired): a person calls. */
    public function depositExpired(string $orderId): void
    {
        $order = $this->orders->find($orderId);
        if ($order !== null && $order->status->isPendingConfirmation()) {
            DB::transaction(fn () => $this->needsPerson($order, 'deposit_expired'));
        }
    }

    /**
     * The customer wrote while the ladder waited for a button (#194, `stop_on_reply`): no more reminders, a person
     * answers (and calls if needed).
     */
    public function customerAnswered(string $runId): void
    {
        DB::transaction(function () use ($runId): void {
            $run = ConfirmationRun::query()->lockForUpdate()->find($runId);
            $order = $run === null ? null : $this->orders->find($run->order_id);
            if ($run === null || $order === null || $run->status !== RunStatus::Sent || ! $order->status->isPendingConfirmation()) {
                return;
            }
            $this->escalate($run, $order, 'customer_replied');
        });
    }

    /**
     * The run's last message failed for good (#194, #198; the send job's own retries are over).
     *  - The customer's number is the trouble (not on WhatsApp, opted out, blocked…): a person calls now, reminders would
     *    fail too. One not on WhatsApp (131026) is flagged, and gets an SMS when the seller wants one.
     *  - Anything else is the shop's own trouble (its number, account, template, Meta itself) and hits every order at
     *    once: the ladder goes on, its reminder is the next try, and only an order it never reaches goes to a person
     *    (`send_failed`), when an unanswered one would. An outage that ends in time costs nobody a call.
     */
    public function sendFailed(string $runId, string $messageId): void
    {
        DB::transaction(function () use ($runId, $messageId): void {
            $run = ConfirmationRun::query()->lockForUpdate()->find($runId);
            $order = $run === null ? null : $this->orders->find($run->order_id);
            if ($run === null || $order === null || $run->last_message_id !== $messageId || ! in_array($run->status, [RunStatus::Pending, RunStatus::Sent], true)
                || ! $order->status->isPendingConfirmation()) {
                return;
            }
            $cause = app(MessageHistory::class)->failureCause($messageId);
            if (! in_array($cause, self::CUSTOMER_CAUSES, true)) {
                OrderTimeline::add($order->id, 'confirmation_failed', null, ['reason' => 'send_failed', 'message_id' => $messageId]);

                return;
            }
            if ($cause === 'not_on_whatsapp') {
                app(OrderChecks::class)->notOnWhatsApp($order);
            }
            $this->escalate($run, $order, $cause === 'not_on_whatsapp' ? 'not_on_whatsapp' : 'send_failed');
        });
    }

    /**
     * Customers' texts of a webhook batch (in the drain's transaction, set-based: one indexed query): runs still waiting
     * for a button whose customer wrote get a job each, after commit. Phones whose words another flow took (an address,
     * a change request) are left out.
     *
     * @param  list<array{message_id: string, phone: string, type: string}>  $inbound
     * @param  list<string>  $taken
     */
    public function routeCustomerTexts(array $inbound, array $taken): void
    {
        $phones = array_values(array_diff(array_unique(array_column(array_filter($inbound, fn (array $m): bool => $m['type'] === 'text'), 'phone')), $taken));
        if ($phones === [] || ! EnsureFeatureEnabled::enabled('confirmation_ladder', app(TenantContext::class)->id())) {
            return;
        }
        $runs = array_column(Kept::select("select id, customer_phone from confirmation_runs where workspace_id = ? and status = 'sent' and customer_phone = any(?::text[])",
            [app(TenantContext::class)->require(), Kept::array($phones)]), 'customer_phone', 'id');
        if ($runs === [] || ! (bool) ConfirmationSettings::current()->section('ladder')['stop_on_reply']) {
            return;
        }
        $messages = array_column($inbound, 'message_id', 'phone'); // the customer's last one in the batch
        foreach ($runs as $id => $phone) {
            Jobs\CustomerAnswered::dispatch((string) $id, (string) $phone, $messages[(string) $phone] ?? null)->afterCommit();
        }
    }

    /**
     * A customer pressed a button on the template. Only the order's own customer counts.
     *
     * @param  string|null  $via  where they said it when it wasn't the button (`thank_you_page`), for the timeline
     */
    public function reply(string $runId, ReplyAction $action, string $fromPhone, ?string $via = null, ?int $sentAt = null): void
    {
        DB::transaction(function () use ($runId, $action, $fromPhone, $via, $sentAt): void {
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

            if ($action->isUpsell()) {
                app(Upsell::class)->reply($run, $order, $action); // the add-on offered after Confirm (#188)

                return;
            }

            if (! $run->status->isOpen() && ! in_array($run->status, [RunStatus::Escalated, RunStatus::AwaitingChange], true)) {
                return; // already settled (or waiting for the address): a second tap does nothing
            }
            if ($action->isChangeOption() && $run->status !== RunStatus::AwaitingChange) {
                return; // an option from an old menu
            }

            if ($sentAt !== null) {
                if ($run->answered_at !== null && $sentAt < $run->answered_at->getTimestamp()) {
                    Log::info('confirmation reply older than the last answer ignored', ['run' => $runId, 'action' => $action->value]);

                    return; // WhatsApp delivered it late: it must not undo what the customer answered after it
                }
                $run->answered_at = Carbon::createFromTimestamp($sentAt);
                $run->save();
            }

            OrderTimeline::add($order->id, 'confirmation_reply', null, ['action' => $action->value, ...($via === null ? [] : ['via' => $via])]);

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
            // customer for it right here, the window is open (#108); a person only if that is off or fails. Nothing is
            // asked while the order is on hold
            if ($action === ReplyAction::Confirm && ! $order->held && $order->needsAddress() && ConfirmationSettings::current()->address_capture) {
                try {
                    app(AddressCapture::class)->requestFromConfirmation($run, $order);
                } catch (Problem $e) {
                    $this->escalate($run, $order, $e->problemCode);

                    return;
                }
                $run->fill(['status' => RunStatus::AwaitingAddress, 'outcome' => 'address_requested', 'next_action_at' => null])->save();

                return;
            }

            if ($action === ReplyAction::Confirm) {
                if ($this->confirm($run, $order)) {
                    app(Upsell::class)->offer($run, $order); // one add-on, right after the thanks (#188)
                }

                return;
            }

            // closed first, so the "order settled" listener that the move triggers finds nothing open
            $this->close($run, RunStatus::Resolved, 'cancelled');
            try {
                $this->manage->moveById($order->id, OrderStatus::Cancelled, null, 'whatsapp', null, CancelReason::CustomerCancelled);
            } catch (Problem $e) {
                $this->escalate($run, $order, $e->problemCode); // it moved on meanwhile: a person takes it from here

                return;
            }
            $this->acknowledge($run, $order, ConfirmationSettings::current()->cancelled_reply);
        });
    }

    /**
     * The run's customer said yes: ConfirmOrder's checks, then the thanks. True when the order is confirmed. A refusal
     * (the address, a hold, a deposit that can't be asked for) goes to a person with its code.
     */
    private function confirm(ConfirmationRun $run, OrderSnapshot $order, bool $addressChanged = false): bool
    {
        try {
            $result = app(ConfirmOrder::class)->byCustomer($order->id, addressChanged: $addressChanged);
        } catch (Problem $e) {
            $this->escalate($run->refresh(), $order, $e->problemCode);

            return false;
        }
        $run->refresh(); // ConfirmOrder closed it, or handed it to a person
        if ($result !== 'confirmed') {
            return false;
        }
        $this->acknowledge($run, $order, ConfirmationSettings::current()->confirmed_reply);

        return true;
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
            if ($order->needsCallReason === 'out_of_stock') { // they said yes in the shop, before any message
                $this->manage->acceptStock($orderId);
            }
            $this->start($orderId);

            return 'started';
        }

        return DB::transaction(function () use ($run, $order, $settings): string {
            /** @var ConfirmationRun $run */
            $run = ConfirmationRun::query()->lockForUpdate()->findOrFail($run->id);
            $stopped = in_array($run->status, [RunStatus::Escalated, RunStatus::Failed], true); // failed: a run v1.7.0 gave up on
            if ((! $run->status->isOpen() && ! $stopped) || $this->numberOf($run, $settings) === null) {
                return 'skipped'; // no number to send from: the order stays where it is
            }
            if ($stopped) {
                if ($run->outcome === 'out_of_stock') {
                    $this->manage->acceptStock($order->id); // the team knows, and asks again on purpose: the next yes counts
                }
                $this->manage->clearNeedsCall($order->id);
                app(CallQueue::class)->close($order->id, 'reminded');
            }
            $failed = $this->sendTemplate($run, $order, $settings, first: $run->messages_sent === 0);
            if ($failed !== null) {
                $this->escalate($run, $order, $failed);
            }

            return $failed === null ? 'sent' : 'skipped';
        });
    }

    /**
     * The team puts an order in the call queue (bulk "add to call queue" on the board): its reminders stop and a person
     * calls, as after an unanswered ladder. `skipped` when it no longer waits for confirmation or has a call already.
     *
     * @return 'queued'|'skipped'
     */
    public function callNow(string $orderId, ?string $actorId): string
    {
        return DB::transaction(function () use ($orderId, $actorId): string {
            $run = ConfirmationRun::query()->where('order_id', $orderId)->lockForUpdate()->first();
            $order = $this->orders->find($orderId);
            if ($order === null || ! $order->status->isPendingConfirmation() || app(CallQueue::class)->isOpen($orderId)) {
                return 'skipped';
            }
            if ($run !== null && $run->status->isOpen()) {
                $this->escalate($run, $order, self::TEAM_REQUEST, $actorId);
            } else {
                $this->needsPerson($order, self::TEAM_REQUEST, $actorId);
            }

            return 'queued';
        });
    }

    /**
     * The open orders whose first message waits for a WhatsApp number (disconnected, or none yet): they go out by
     * themselves when one is back. At most $limit.
     *
     * @return list<string> order ids
     */
    public function waitingForNumber(int $limit = 5000): array
    {
        return array_values(ConfirmationRun::query()->where('status', RunStatus::Pending)->where('outcome', 'no_number')->orderBy('next_action_at')->limit($limit)
            ->pluck('order_id')->map(fn (mixed $id): string => (string) $id)->all());
    }

    /** The team (or the store) settled the order: stop reminding, stop waiting for an address. */
    public function settled(string $orderId): void
    {
        DB::transaction(function () use ($orderId): void {
            app(AddressCapture::class)->cancelForOrder($orderId, 'settled_elsewhere'); // the request before the run, as a reply locks them
            $run = ConfirmationRun::query()->where('order_id', $orderId)->lockForUpdate()->first();

            if ($run !== null && ($run->status->isOpen() || in_array($run->status, [RunStatus::AwaitingAddress, RunStatus::AwaitingChange], true))) {
                $this->close($run, RunStatus::Resolved, 'settled_elsewhere');
            }
            app(CallQueue::class)->close($orderId); // nobody needs to call any more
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
     * The customer who tapped Confirm sent a good address (AddressCapture, inside its transaction): the same checks as a
     * Confirm on a good address (ConfirmOrder), with the order scored again first. True when they heard back (confirmed,
     * or asked for the deposit); false when the run was not waiting for it, or a person has the order now.
     */
    public function confirmAfterAddress(ConfirmationRun $run, OrderSnapshot $order): bool
    {
        if ($run->status !== RunStatus::AwaitingAddress) {
            return false;
        }

        return $this->confirm($run, $order, addressChanged: true) || $run->outcome === 'deposit_requested';
    }

    /** Asks again with the confirmation template, not as a reminder (a change applied outside the window, #111). */
    public function resend(ConfirmationRun $run, OrderSnapshot $order): void
    {
        $failed = $this->sendTemplate($run, $order, ConfirmationSettings::current(), first: false, reminder: false);
        if ($failed !== null) {
            $this->escalate($run, $order, $failed);
        }
    }

    /** A person takes the order now (ConfirmOrder: a hold, a call): its run stops when it has one. */
    public function handOver(?ConfirmationRun $run, OrderSnapshot $order, string $reason): void
    {
        $run === null ? $this->needsPerson($order, $reason) : $this->escalate($run, $order, $reason);
    }

    /** The address could not be captured (AddressCapture): a person calls. */
    public function escalateRun(ConfirmationRun $run, OrderSnapshot $order, string $reason): void
    {
        $this->escalate($run, $order, $reason);
    }

    /** @return 'no_number'|'send_failed'|null why nothing was sent (the caller decides what follows), or null */
    private function sendTemplate(ConfirmationRun $run, OrderSnapshot $order, ConfirmationSettings $settings, bool $first, bool $reminder = true): ?string
    {
        $numberId = $this->numberOf($run, $settings);
        if ($numberId === null) {
            return 'no_number';
        }

        $reminder = $reminder && ! $first;
        $template = $reminder ? ($settings->reminder_template_name ?? $settings->template_name) : $settings->template_name;

        try {
            $message = $this->send->fromNumber($numberId, PhoneNumber::fromString($order->customerPhone), new TemplateMessage(
                (string) $template,
                $settings->template_language,
                self::components($run->id, $order, $settings->template_language),
            ));
        } catch (Throwable $e) {
            report($e);
            OrderTimeline::add($order->id, 'confirmation_failed', null, ['reason' => 'send_failed']);

            return 'send_failed';
        }

        if ($first && $order->status === OrderStatus::New) { // it may wait for a deposit the team asked for already
            $this->manage->moveById($order->id, OrderStatus::Confirming, null, 'whatsapp');
        }

        $reminders = $run->reminders_sent + ($reminder ? 1 : 0);
        $run->fill([
            'status' => RunStatus::Sent,
            'outcome' => null,
            'resolved_at' => null,
            'number_id' => $numberId,
            'messages_sent' => $run->messages_sent + 1,
            'reminders_sent' => $reminders,
            'last_message_id' => $message->id,
            'next_action_at' => now()->addMinutes($reminders < $settings->max_reminders ? $settings->reminder_after_minutes : $settings->escalate_after_minutes),
        ])->save();

        // the ladder's log with the message's estimated cost (#194); what Meta bills follows from its status webhook
        app(Attempts::class)->log($order->id, 'whatsapp', $first ? 'first' : ($reminder ? 'reminder' : 'reask'), [
            'run_id' => $run->id, 'message_id' => $message->id, 'cost_micros' => app(Attempts::class)->templateCost($order->customerPhone),
        ]);
        OrderTimeline::add($order->id, $first ? 'confirmation_sent' : ($reminder ? 'confirmation_reminder' : 'confirmation_reask'), null, [
            'message_id' => $message->id, 'template' => $template, 'attempt' => $run->messages_sent,
        ]);

        return null;
    }

    /**
     * No number to send from (disconnected, or none yet): when to try again, or null when it is time for a person. That is when an unanswered order would get one, so a number that is down for an hour doesn't put
     * every new order in the call queue; never later than an order may still be asked (`max_order_age_hours`).
     */
    private function retryWithoutNumber(ConfirmationRun $run, OrderSnapshot $order, ConfirmationSettings $settings): ?Carbon
    {
        if ($run->outcome !== 'no_number') { // once, not at every try
            $run->outcome = 'no_number';
            OrderTimeline::add($order->id, 'confirmation_failed', null, ['reason' => 'no_number']);
        }
        $minutes = min($settings->reminder_after_minutes * $settings->max_reminders + $settings->escalate_after_minutes, (int) config('trik.confirmation.max_order_age_hours', 48) * 60);
        $until = ($run->created_at ?? now())->copy()->addMinutes($minutes);
        $next = now()->addMinutes(self::NO_NUMBER_RETRY_MINUTES);

        return $until->isPast() ? null : $next->min($until);
    }

    /**
     * The run's last message is still on its way (the send job tries again for up to 45 minutes), or went out much later
     * than it was asked for: when to look again, so no reminder or call overtakes it. Null when the step is due.
     */
    private function stillSending(ConfirmationRun $run, ConfirmationSettings $settings): ?Carbon
    {
        $m = $run->last_message_id === null ? null : app(MessageHistory::class)->sending($run->last_message_id);
        if ($m === null) {
            return null;
        }
        if ($m['sent_at'] === null) {
            return $m['queued'] && $m['at']->gt(now()->subMinutes(self::SENDING_MINUTES)) ? now()->addMinutes(10) : null;
        }
        if ($m['sent_at']->lt($m['at']->copy()->addMinutes(5))) {
            return null; // as usual: within seconds
        }
        $due = $m['sent_at']->copy()->addMinutes($run->reminders_sent < $settings->max_reminders ? $settings->reminder_after_minutes : $settings->escalate_after_minutes);

        return $due->isFuture() ? $due : null;
    }

    /** Did any of the run's messages get past WhatsApp? Its log (#194) names them all; an older run knows its last one. */
    private function reachedCustomer(ConfirmationRun $run): bool
    {
        $ids = Attempt::query()->where('order_id', $run->order_id)->where('channel', 'whatsapp')->whereNotNull('message_id')->pluck('message_id')->all();
        $ids = array_values(array_unique(array_map(strval(...), array_filter([...$ids, $run->last_message_id]))));

        // more messages than the log knows (sent before it, or a session message): the customer got something
        return $run->messages_sent > count($ids) || app(MessageHistory::class)->anySent($ids);
    }

    private function escalate(ConfirmationRun $run, OrderSnapshot $order, string $reason, ?string $actorId = null): void
    {
        $this->close($run, RunStatus::Escalated, $reason);
        OrderTimeline::add($order->id, 'confirmation_escalated', $actorId, ['reason' => $reason]);
        $this->manage->markNeedsCall($order->id, $reason, $actorId); // the "needs a call" column on the board
        app(CallQueue::class)->enqueue($this->orders->find($order->id) ?? $order, $reason); // and the agents' call queue (#193)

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

    /** When the seller's quiet hours (#194) hold a reminder back: the moment they end, or null to send now. */
    private function quietUntil(ConfirmationSettings $settings): ?Carbon
    {
        $range = $settings->section('ladder')['quiet_hours'] ?? null;
        $ws = app(TenantContext::class)->require();
        if (! is_string($range) || ! EnsureFeatureEnabled::enabled('confirmation_ladder', $ws)) {
            return null;
        }
        $quiet = QuietHours::parse($range, app(WorkspaceLocale::class)->timezone($ws));
        $now = CarbonImmutable::now();

        return $quiet->isQuiet($now) ? Carbon::instance($quiet->nextAllowed($now))->utc() : null; // saved as UTC (a local time would shift)
    }

    /** The number this run writes from: the one it started with, while it is connected; else null. */
    private function numberOf(ConfirmationRun $run, ConfirmationSettings $settings): ?string
    {
        if ($run->number_id === null) {
            return $this->numberFor($settings);
        }

        return $this->numbers->isActive($run->number_id) ? $run->number_id : null;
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
     * three quick-reply buttons in this order: Confirm, Change, Cancel. The amount and the stand-in name follow the
     * template's language.
     *
     * Values come from stores as typed (a name on two lines, an order number padded with spaces): cleaned the way
     * WhatsApp accepts them (OutgoingMessages::cleanTemplateText), or Meta fails the message with 132018.
     *
     * @return list<array<string, mixed>>
     */
    public static function components(string $runId, OrderSnapshot $order, string $language = 'ar'): array
    {
        $lang = str_starts_with($language, 'ar') ? 'ar' : 'en';
        $amount = WorkspaceLocale::money($order->amountDue(), $order->currency, $lang); // three digits for KWD and the like
        $name = OutgoingMessages::cleanTemplateText($order->customerName ?? '');

        return [
            ['type' => 'body', 'parameters' => [
                ['type' => 'text', 'text' => $name !== '' ? $name : ($lang === 'ar' ? 'عميلنا' : 'there')],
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
