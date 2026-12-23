<?php

declare(strict_types=1);

namespace Modules\Payments\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Application\OrderTimeline;
use Modules\Payments\Application\Contracts\DepositEvent;
use Modules\Payments\Application\Contracts\GatewayCapability;
use Modules\Payments\Application\Contracts\GatewayEvent;
use Modules\Payments\Application\Contracts\GatewayRequestFailed;
use Modules\Payments\Application\Contracts\LinkRequest;
use Modules\Payments\Application\Contracts\UnsupportedByGateway;
use Modules\Payments\Infrastructure\Models\PaymentLink;
use Modules\Payments\Infrastructure\Models\PaymentsSettings;
use Modules\Workspaces\Application\AuditLog;

/**
 * Payment links on the seller's own gateway account (#215, ADR 0005): the whole amount due, the prepaid offer with its
 * discount (#189), or a deposit (#191). The gateway's signed webhook (or Trik's fake page) reports what happened; each
 * event is applied once (`payments_events`), and a payment counts only for the link's own account, amount and currency.
 * A paid link updates the order: the discount comes off the total, what was paid off the cash to collect, and an
 * order with nothing left to collect becomes prepaid. Runs inside the workspace.
 */
final class PaymentLinks
{
    public function __construct(
        private readonly GatewayAccounts $accounts,
        private readonly OrderReader $orders,
        private readonly ManageOrder $manage,
        private readonly LinkMessages $messages,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
    ) {}

    /**
     * A link for what the order still owes: `order` (all of it) or `prepaid` (less the seller's prepaid discount).
     * 409 when the order is paid, closed or shipped, or the offer is off; one open link per order and purpose.
     *
     * @param  'order'|'prepaid'  $purpose
     */
    public function create(string $orderId, string $purpose, ?string $accountId, bool $send, ?string $actorId): PaymentLink
    {
        $order = $this->orders->find($orderId) ?? throw Problem::notFound();
        if (! ManageOrder::editable($order->status)) {
            throw Problem::conflict('order-not-payable', 'This order has shipped or was closed.');
        }
        if ($order->paymentMethod !== 'cod' || $order->codAmount <= 0) {
            throw Problem::conflict('nothing-to-pay', 'This order has nothing left to pay.');
        }
        $settings = PaymentsSettings::current();
        $discount = 0;
        if ($purpose === 'prepaid') {
            if (! $settings->prepaid_enabled) {
                throw Problem::conflict('prepaid-off', 'Turn on the prepaid offer in the payment settings first.');
            }
            $discount = $settings->discountOn($order->codAmount);
        }
        $link = $this->open($order, $purpose, $accountId, $order->codAmount - $discount, $discount, null, $actorId, $settings->link_hours);
        $this->audit->workspace($link->workspace_id, 'payments.link_created', $actorId, null, [
            'link_id' => $link->id, 'order_id' => $order->id, 'purpose' => $purpose, 'amount' => $link->amount, 'discount' => $discount,
        ]);
        if ($send) {
            $this->send($link, $order);
        }

        return $link->refresh();
    }

    /** A deposit's link on the default gateway account (Deposits, when the workspace connected one). */
    public function forDeposit(OrderSnapshot $order, string $depositId, int $amount, int $hours, ?string $actorId): PaymentLink
    {
        return $this->open($order, 'deposit', null, $amount, 0, $depositId, $actorId, $hours);
    }

    /** Sends an open link to the customer in chat (inside the 24-hour window). */
    public function send(PaymentLink $link, ?OrderSnapshot $order = null): bool
    {
        $order ??= $this->orders->find($link->order_id) ?? throw Problem::notFound();
        if ($link->status !== 'open') {
            throw Problem::conflict('link-not-open', 'This link can no longer be paid.');
        }
        $sent = $this->messages->tell($link, $order);
        if ($sent === null) {
            return false;
        }
        $link->forceFill(['sent_message_id' => $sent])->save();
        OrderTimeline::add($link->order_id, 'payment_link_sent', null, ['link_id' => $link->id, 'purpose' => $link->purpose]);

        return true;
    }

    public function cancel(string $id, ?string $actorId): PaymentLink
    {
        return DB::transaction(function () use ($id, $actorId): PaymentLink {
            $link = $this->lock($id);
            if ($link->status !== 'open' || $link->purpose === 'deposit') {
                throw Problem::conflict('link-not-open', 'Only an open order or prepaid link can be cancelled (a deposit follows its deposit).');
            }
            $link->forceFill(['status' => 'cancelled'])->save();
            OrderTimeline::add($link->order_id, 'payment_link_cancelled', $actorId, ['link_id' => $link->id]);

            return $link;
        });
    }

    /**
     * Refunds a paid link (all, or part where the gateway can) through the seller's gateway. 409 `gateway-unsupported`,
     * `not-refundable`; 502 `gateway-unavailable`.
     */
    public function refund(string $id, ?int $amount, string $actorId): PaymentLink
    {
        // one refund of a link at a time: two at once (a double click, a retry) would both pass the check below and the
        // gateway would pay back twice. 409 `refund-in-progress` for the second.
        $lock = Cache::lock('payments:refund:'.$this->tenant->require().':'.$id, 60);
        if (! $lock->get()) {
            throw Problem::conflict('refund-in-progress', 'A refund of this link is under way. Try again in a minute.');
        }
        try {
            return $this->refundOnce($id, $amount, $actorId);
        } finally {
            $lock->release();
        }
    }

    private function refundOnce(string $id, ?int $amount, string $actorId): PaymentLink
    {
        $link = $this->find($id);
        $left = (int) $link->paid_amount - $link->refunded_amount;
        if (! in_array($link->status, ['paid', 'refunded'], true) || $link->transaction_id === null || $left <= 0) {
            throw Problem::conflict('not-refundable', 'Only a paid link with something left can be refunded.');
        }
        $amount ??= $left;
        if ($amount < 1 || $amount > $left) {
            throw Problem::invalid(['amount' => ["At most {$left} (what was paid less earlier refunds)."]]);
        }
        [$gateway, $account] = $this->accounts->resolve($link->account_id ?? throw Problem::conflict('gateway-unavailable', 'This link\'s gateway account was disconnected.'));
        $caps = $gateway->capabilities();
        if (! in_array(GatewayCapability::Refunds, $caps, true) || ($amount < $left && ! in_array(GatewayCapability::PartialRefunds, $caps, true))) {
            throw Problem::conflict('gateway-unsupported', 'This gateway takes no such refund through its API. Refund it from its dashboard.');
        }
        try {
            $reference = $gateway->refund($account, $link->transaction_id, $amount, $link->currency);
        } catch (UnsupportedByGateway) {
            throw Problem::conflict('gateway-unsupported', 'This gateway takes no refunds through its API. Refund it from its dashboard.');
        } catch (GatewayRequestFailed $e) {
            throw $e->unreachable ? Problem::make(502, 'gateway-unavailable', 'The gateway did not answer. Try again in a few minutes.')
                : Problem::unprocessable('refund-refused', 'The gateway refused the refund: '.$e->getMessage());
        }

        $before = $link->refunded_amount;

        return DB::transaction(function () use ($id, $amount, $before, $reference, $actorId): PaymentLink {
            $link = $this->lock($id);
            // Totals, never sums: refunds of a link run one at a time, so after this one the total is what was refunded
            // before it plus this amount. The gateway's own (cumulative) webhook for it may already have landed while the
            // gateway answered (Paymob calls back during the request): the larger total counts, once.
            $refunded = min((int) $link->paid_amount, max($link->refunded_amount, $before + $amount));
            $link->forceFill(['refunded_amount' => $refunded, 'status' => $refunded >= (int) $link->paid_amount ? 'refunded' : 'paid'])->save();
            OrderTimeline::add($link->order_id, 'payment_refunded', $actorId, ['link_id' => $link->id, 'amount' => $amount, 'reference' => $reference]);
            $this->audit->workspace($link->workspace_id, 'payments.link_refunded', $actorId, null, ['link_id' => $link->id, 'amount' => $amount, 'reference' => $reference]);

            return $link;
        });
    }

    /**
     * A gateway event for a link of this workspace, through the account it arrived on. Applied once per event key.
     *
     * @return string what happened: paid, failed, refunded, duplicate, unknown, wrong_account, amount_mismatch, ignored
     */
    public function event(string $accountId, string $provider, GatewayEvent $event): string
    {
        $deposit = null;
        $outcome = DB::transaction(function () use ($accountId, $provider, $event, &$deposit): string {
            $link = Str::isUuid($event->linkId) ? PaymentLink::query()->lockForUpdate()->find($event->linkId) : null;
            $outcome = match (true) {
                $link === null => 'unknown',
                $link->account_id !== $accountId || $link->provider !== $provider => 'wrong_account',
                default => null,
            };
            $first = DB::table('payments_events')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'workspace_id' => $this->tenant->require(), 'link_id' => $outcome === null ? $link?->id : null,
                'provider' => $provider, 'event_key' => mb_substr($event->eventKey, 0, 160), 'type' => $event->type,
                'amount' => $event->amount, 'currency' => $event->currency, 'outcome' => $outcome ?? 'pending', 'created_at' => now(),
            ]) === 1;
            if (! $first) {
                return 'duplicate';
            }
            if ($outcome !== null || $link === null) {
                return $this->outcome($provider, $event, (string) $outcome);
            }
            $outcome = match ($event->type) {
                GatewayEvent::PAID => $this->paid($link, $event, $deposit),
                GatewayEvent::REFUNDED => $this->refunded($link, $event),
                default => $this->failed($link),
            };

            return $this->outcome($provider, $event, $outcome);
        });
        if ($deposit !== null) {
            // the deposit (and its order) follow, through Deposits' own rules (amount checked there too)
            app(Deposits::class)->gatewayEvent($deposit[0], new DepositEvent($deposit[1], true, $deposit[2], $deposit[3], $deposit[4]));
        }

        return $outcome;
    }

    /**
     * The order's links, newest first.
     *
     * @return list<PaymentLink>
     */
    public function forOrder(string $orderId): array
    {
        return array_values(PaymentLink::query()->where('order_id', $orderId)->orderByDesc('created_at')->limit(50)->get()->all());
    }

    public function find(string $id): PaymentLink
    {
        return (Str::isUuid($id) ? PaymentLink::query()->find($id) : null) ?? throw Problem::notFound();
    }

    /** The tick: an open link past its time can't be paid any more (a deposit's link follows its deposit). */
    public function expire(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $link = PaymentLink::query()->lockForUpdate()->find($id);
            if ($link !== null && $link->status === 'open' && $link->purpose !== 'deposit' && ! $link->expires_at->isFuture()) {
                $link->forceFill(['status' => 'expired'])->save();
                OrderTimeline::add($link->order_id, 'payment_link_expired', null, ['link_id' => $link->id]);
            }
        });
    }

    /** The order was cancelled: its open links close. */
    public function cancelForOrder(string $orderId): void
    {
        PaymentLink::query()->where('order_id', $orderId)->where('status', 'open')->update(['status' => 'cancelled', 'updated_at' => now()]);
    }

    private function open(OrderSnapshot $order, string $purpose, ?string $accountId, int $amount, int $discount, ?string $depositId, ?string $actorId, int $hours): PaymentLink
    {
        [$gateway, $account, $model] = $this->accounts->resolve($accountId);
        $id = (string) Str::uuid7();
        $token = PaymentPage::token($id);
        $expires = new DateTimeImmutable('+'.max(1, min(168, $hours)).' hours');
        $link = DB::transaction(function () use ($order, $purpose, $model, $amount, $discount, $depositId, $actorId, $id, $token, $expires): PaymentLink {
            // one open link for the order's amount at a time (the whole amount or the prepaid offer): with both open the
            // customer could pay twice
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['payments-link:'.$order->id]);
            if ($purpose !== 'deposit' && PaymentLink::query()->where('order_id', $order->id)->where('status', 'open')
                ->whereIn('purpose', ['order', 'prepaid'])->exists()) {
                throw Problem::conflict('link-open', 'This order already has an open payment link. Cancel it first.');
            }
            try {
                $link = (new PaymentLink)->forceFill([
                    'id' => $id, 'order_id' => $order->id, 'account_id' => $model->id, 'provider' => $model->provider, 'purpose' => $purpose,
                    'deposit_id' => $depositId, 'amount' => $amount, 'discount' => $discount, 'currency' => $order->currency,
                    'status' => 'open', 'token_hash' => hash('sha256', $token), 'expires_at' => $expires, 'created_by' => $actorId,
                ]);
                $link->save();

                return $link;
            } catch (UniqueConstraintViolationException) {
                throw Problem::conflict('link-open', 'This order already has an open link of this kind. Cancel it first.');
            }
        });
        // the gateway is called outside any transaction; a refusal cancels the link again
        try {
            $created = $gateway->createLink($account, new LinkRequest($link->id, $amount, $order->currency,
                "Order {$order->number}", (string) $order->customerName, $order->customerPhone, $expires, $model->webhookUrl(), $token));
        } catch (GatewayRequestFailed $e) {
            $link->forceFill(['status' => 'cancelled'])->save();
            throw $e->unreachable ? Problem::make(502, 'gateway-unavailable', 'The gateway did not answer. Try again in a few minutes.')
                : Problem::unprocessable('gateway-refused', 'The gateway refused the link: '.$e->getMessage());
        }
        $link->forceFill(['reference' => mb_substr($created->reference, 0, 128), 'url' => $created->url])->save();
        OrderTimeline::add($order->id, 'payment_link_created', $actorId, ['link_id' => $link->id, 'purpose' => $purpose, 'amount' => $amount, 'discount' => $discount]);

        return $link;
    }

    /** @param array{0: string, 1: string, 2: string|null, 3: int|null, 4: string|null}|null $deposit */
    private function paid(PaymentLink $link, GatewayEvent $event, ?array &$deposit): string
    {
        if (in_array($link->status, ['paid', 'refunded'], true)) {
            return 'ignored'; // paid already
        }
        if ($link->status === 'cancelled') {
            // a payment the customer made on a page the seller had cancelled: the money moved, so the team must see it
            // and refund it from the gateway
            OrderTimeline::add($link->order_id, 'payment_on_closed_link', null, ['link_id' => $link->id, 'amount' => $event->amount, 'transaction_id' => $event->transactionId]);
            Log::warning('payment on a cancelled payment link', ['link' => $link->id]);

            return 'ignored';
        }
        // a payment counts only with the link's own amount and currency (a gateway event without them never does)
        if ($event->amount !== $link->amount || $event->currency === null || strtoupper($event->currency) !== $link->currency) {
            OrderTimeline::add($link->order_id, 'payment_mismatch', null, ['link_id' => $link->id, 'amount' => $event->amount, 'currency' => $event->currency]);
            Log::warning('payment link paid with another amount or currency', ['link' => $link->id]);

            return 'amount_mismatch';
        }
        $link->forceFill(['status' => 'paid', 'paid_amount' => $link->amount, 'paid_at' => now(), 'transaction_id' => $event->transactionId])->save();
        if ($link->purpose === 'deposit' && $link->deposit_id !== null) {
            $deposit = [$link->provider, $link->deposit_id, $link->reference, $link->amount, $link->currency];
        } else {
            $this->manage->paidOnline($link->order_id, $link->amount, $link->discount, $link->id);
        }

        return 'paid';
    }

    private function refunded(PaymentLink $link, GatewayEvent $event): string
    {
        if (! in_array($link->status, ['paid', 'refunded'], true)) {
            return 'ignored';
        }
        // A gateway reports the TOTAL refunded so far (Paymob's refunded_amount_cents is cumulative; no amount means all of
        // it), never this refund alone. The larger total counts: a repeated or late callback, an older total arriving
        // after a newer one, and the webhook for a refund made through Trik all leave it as it is (never added twice).
        $before = $link->refunded_amount;
        $refunded = min((int) $link->paid_amount, max($before, $event->amount ?? (int) $link->paid_amount));
        if ($refunded <= $before) {
            return 'ignored'; // already counted
        }
        $link->forceFill(['refunded_amount' => $refunded, 'status' => $refunded >= (int) $link->paid_amount ? 'refunded' : 'paid'])->save();
        OrderTimeline::add($link->order_id, 'payment_refunded', null, ['link_id' => $link->id, 'amount' => $refunded - $before, 'total' => $refunded, 'via' => 'gateway']);

        return 'refunded';
    }

    private function failed(PaymentLink $link): string
    {
        // the customer can try again on the same page while it is open
        OrderTimeline::add($link->order_id, 'payment_failed', null, ['link_id' => $link->id]);

        return 'failed';
    }

    private function outcome(string $provider, GatewayEvent $event, string $outcome): string
    {
        DB::table('payments_events')->where('provider', $provider)->where('event_key', mb_substr($event->eventKey, 0, 160))->update(['outcome' => $outcome]);

        return $outcome;
    }

    private function lock(string $id): PaymentLink
    {
        return (Str::isUuid($id) ? PaymentLink::query()->lockForUpdate()->find($id) : null) ?? throw Problem::notFound();
    }
}
