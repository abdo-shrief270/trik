<?php

declare(strict_types=1);

namespace Modules\Payments\Application;

use App\Http\Middleware\EnsureFeatureEnabled;
use App\Support\Events\EventPublisher;
use App\Support\Events\Outbox\Outbox;
use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Sharding\ShardRouter;
use App\Support\Tenancy\TenantContext;
use App\Support\Workspaces\WorkspaceStatus;
use Illuminate\Database\Connection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Confirmation\Application\ConfirmOrder;
use Modules\Media\Application\MediaLibrary;
use Modules\Media\Domain\MediaKind;
use Modules\Media\Domain\MediaStatus;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Application\OrderTimeline;
use Modules\Payments\Application\Contracts\DepositEvent;
use Modules\Payments\Application\Events\DepositConfirmedOrder;
use Modules\Payments\Application\Events\DepositExpired;
use Modules\Payments\Application\Events\DepositPaid;
use Modules\Payments\Domain\DepositStatus;
use Modules\Payments\Infrastructure\Models\Account;
use Modules\Payments\Infrastructure\Models\Deposit;
use Modules\Payments\Infrastructure\Models\PaymentLink;
use Modules\Workspaces\Application\AuditLog;

/**
 * Deposits for risky cash-on-delivery orders (#191, #192). The confirmation engine (or an agent) asks for one; the order
 * waits in `awaiting_deposit` and can't be confirmed until it is paid (a gateway's link, or an agent with the transfer's
 * proof) or waived by a person. A paid deposit comes off the cash-on-delivery amount. Trik never holds the money
 * (ADR 0005): links are on the seller's own gateway, manual transfers go to the seller's own account.
 *
 * Every method runs inside the order's workspace, except the gateway's event (found by its route first).
 */
final class Deposits
{
    public function __construct(
        private readonly OrderReader $orders,
        private readonly ManageOrder $manage,
        private readonly DepositGateways $gateways,
        private readonly DepositMessages $messages,
        private readonly TenantContext $tenant,
        private readonly EventPublisher $events,
        private readonly AuditLog $audit,
        private readonly ShardRouter $router,
        private readonly Outbox $outbox,
        private readonly MediaLibrary $media,
    ) {}

    /**
     * Asks the customer for a deposit and tells them in chat when the 24-hour window is open.
     *
     * @param  'link'|'manual'  $method
     * @param  'whatsapp'|'call'|'agent'  $channel  who asked: the engine after a WhatsApp Confirm, a call, or an agent
     * @return array{0: array<string, mixed>, 1: 'sent'|'skipped'} the deposit (API shape) and whether the customer was told
     */
    public function request(OrderSnapshot $order, int $amount, string $method, ?string $instructions, int $expiryHours, ?string $actorId, string $channel = 'agent', string $language = 'ar'): array
    {
        if (! $order->status->isPendingConfirmation()) {
            throw Problem::conflict('order-not-pending', 'This order is no longer waiting for confirmation.');
        }
        if (! $order->isCod() || $order->codAmount <= 0) {
            throw Problem::conflict('not-cod', 'Only a cash-on-delivery order can take a deposit.');
        }
        // with `payment_links` and a connected gateway account (#205), the link is on the seller's own account
        $ws = $this->tenant->require();
        $viaAccount = $method === 'link' && EnsureFeatureEnabled::enabled('payment_links', $ws)
            && Account::query()->where('status', 'active')->where('is_default', true)->exists();
        $gateway = $method === 'link' && ! $viaAccount ? $this->gateways->forLinks($ws) : null;
        if ($method === 'link' && ! $viaAccount && $gateway === null) {
            throw Problem::conflict('links-unavailable', 'No payment gateway takes deposit links here yet. Ask for a manual transfer instead.');
        }
        // the link is made first, outside the transaction (a call to the gateway), with the deposit's id as its reference
        $depositId = (string) Str::uuid7();
        $link = $viaAccount ? app(PaymentLinks::class)->forDeposit($order, $depositId, max(1, min($amount, $order->codAmount)), $expiryHours, $actorId) : null;

        try {
            $deposit = DB::transaction(function () use ($order, $amount, $method, $instructions, $expiryHours, $actorId, $channel, $language, $gateway, $depositId, $link): Deposit {
                if (Deposit::query()->where('order_id', $order->id)->where('status', DepositStatus::Requested)->lockForUpdate()->exists()) {
                    throw Problem::conflict('deposit-open', 'This order already waits for a deposit.');
                }
                $amount = max(1, min($amount, $order->codAmount));
                $deposit = (new Deposit)->forceFill(['id' => $depositId])->fill([
                    'order_id' => $order->id,
                    'customer_phone' => $order->customerPhone,
                    'amount' => $amount,
                    'currency' => $order->currency,
                    'method' => $method,
                    'status' => DepositStatus::Requested,
                    'instructions' => $method === 'manual' ? $instructions : null,
                    'language' => $language === 'en' ? 'en' : 'ar',
                    'expires_at' => now()->addHours($expiryHours),
                    'requested_by' => $actorId,
                ]);
                $deposit->save();
                if ($link !== null) {
                    $deposit->forceFill(['gateway' => $link->provider, 'reference' => $link->reference, 'link_url' => $link->url,
                        'account_id' => $link->account_id, 'link_id' => $link->id])->save();
                } elseif ($gateway !== null) {
                    $token = Str::random(40);
                    $link = $gateway->link($deposit->id, $token, $amount, $order->currency, "Deposit for order {$order->number}");
                    $deposit->fill(['gateway' => $gateway->name(), 'reference' => $link->reference, 'link_url' => $link->url, 'link_token_hash' => hash('sha256', $token)])->save();
                }
                $this->manage->requireDeposit($order->id, $amount, $actorId, $channel);

                return $deposit;
            });
        } catch (\Throwable $e) {
            if ($link !== null) {
                $link->forceFill(['status' => 'cancelled'])->save(); // the deposit wasn't made: nobody may pay its link
            }
            throw $e;
        }

        $message = $this->messages->tell($deposit, $order);
        OrderTimeline::add($order->id, 'deposit_message', null, ['deposit_id' => $deposit->id, 'result' => $message['result'], 'message_id' => $message['message_id']]);

        return [$deposit->toApi($message['result']), $message['result']];
    }

    /**
     * The order's latest deposit (API shape).
     *
     * @return array<string, mixed>|null
     */
    public function latest(string $orderId): ?array
    {
        return Deposit::query()->where('order_id', $orderId)->orderByDesc('created_at')->orderByDesc('id')->first()?->toApi();
    }

    /**
     * An agent saw the transfer (InstaPay, a wallet, a bank, #192): its proof image is kept, the cash-on-delivery amount
     * goes down by what was paid, and the order is confirmed when that was all it waited for. A deposit that expired
     * can still be received (the transfer came late). 409 `deposit-not-open`.
     *
     * @return array{0: array<string, mixed>, 1: bool} the deposit (API shape), and whether the order was confirmed
     */
    public function markReceived(string $orderId, string $via, ?int $amount, UploadedFile $proof, ?string $note, string $actorId): array
    {
        // more than the order costs would wipe out the cash on delivery for nothing: a typo, or a way round the deposit
        $order = $this->orders->find($orderId);
        if ($amount !== null && $order !== null && $amount > $order->total) {
            throw Problem::invalid(['amount' => ['The amount received can\'t be more than the order\'s total.']]);
        }
        $disk = (string) config('payments.proof_disk', 'local');
        $stored = null;
        // the bytes decide, not the name or the browser's word: a JPEG, PNG or WebP image, nothing else
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file((string) $proof->getRealPath());
        $ext = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw Problem::invalid(['proof' => ['The proof must be a photo or screenshot (JPEG, PNG or WebP).']]),
        };

        try {
            $deposit = DB::transaction(function () use ($orderId, $via, $amount, $proof, $note, $actorId, &$disk, $mime, $ext, &$stored): Deposit {
                $deposit = $this->openForUpdate($orderId);
                $mediaId = null;
                if (Features::enabled('media', $deposit->workspace_id)) {
                    // on the media storage (#94): private, scanned before anyone sees it, counted in the workspace's usage
                    $file = $this->media->storeUpload($proof, MediaLibrary::PURPOSE_DEPOSIT_PROOF, $actorId, MediaKind::Image,
                        ['image/jpeg', 'image/png', 'image/webp'], (int) config('payments.proof_max_kb', 5120) * 1024);
                    ['disk' => $disk, 'path' => $path] = $this->media->location($file->id);
                    $mediaId = $file->id;
                } else {
                    $path = "deposits/{$deposit->workspace_id}/{$deposit->id}.{$ext}";
                    $stream = fopen((string) $proof->getRealPath(), 'r');
                    Storage::disk($disk)->put($path, $stream === false ? '' : $stream);
                }
                $stored = $path;
                $paid = $amount ?? $deposit->amount;
                $deposit->fill([
                    'status' => DepositStatus::Paid, 'paid_at' => now(), 'received_via' => $via, 'received_amount' => $paid, 'received_by' => $actorId,
                    'proof_disk' => $disk, 'proof_path' => $path, 'proof_mime' => $mime, 'proof_media_id' => $mediaId, 'note' => $note,
                ])->save();
                $this->closeLink($deposit);

                return $deposit;
            });
        } catch (\Throwable $e) {
            if ($stored !== null) {
                Storage::disk($disk)->delete($stored); // nothing was recorded: no orphan proof
            }
            throw $e;
        }

        $this->manage->depositPaid($orderId, (int) $deposit->received_amount, $actorId);
        $confirmed = app(ConfirmOrder::class)->afterDeposit($orderId, $actorId, 'agent'); // app(): it asks for deposits itself
        if ($confirmed) {
            $this->events->publish(new DepositConfirmedOrder($deposit->workspace_id, $orderId, $deposit->id));
        }
        $this->audit->workspace($deposit->workspace_id, 'orders.deposit_received', $actorId, null, [
            'order_id' => $orderId, 'deposit_id' => $deposit->id, 'via' => $via, 'amount' => $deposit->received_amount,
        ]);

        return [$deposit->toApi(), $confirmed];
    }

    /**
     * Settled without its payment link: the link can't be paid any more. A payment already on its way at the gateway is on
     * the timeline (`payment_on_closed_link`), so the team gives it back.
     */
    private function closeLink(Deposit $deposit): void
    {
        PaymentLink::query()->where('deposit_id', $deposit->id)->where('status', 'open')->update(['status' => 'cancelled', 'updated_at' => now()]);
    }

    /**
     * A person waives the deposit: the order can be confirmed without it. 409 `deposit-not-open`.
     *
     * @return array<string, mixed> the deposit (API shape)
     */
    public function waive(string $orderId, string $reason, string $actorId): array
    {
        $deposit = DB::transaction(function () use ($orderId, $reason, $actorId): Deposit {
            $deposit = $this->openForUpdate($orderId);
            $deposit->fill(['status' => DepositStatus::Waived, 'waived_by' => $actorId, 'waive_reason' => $reason])->save();
            $this->closeLink($deposit);
            $this->manage->depositWaived($orderId, $actorId, $reason);

            return $deposit;
        });
        $this->audit->workspace($deposit->workspace_id, 'orders.deposit_waived', $actorId, null, ['order_id' => $orderId, 'deposit_id' => $deposit->id, 'reason' => $reason]);

        return $deposit->toApi();
    }

    /**
     * A gateway says a deposit was paid (or failed), before any workspace is known: the deposit's id finds its workspace
     * (a narrow definer function on each shard). A paid deposit confirms the order when it was all it waited for. The
     * amount and currency, when the gateway says them, must match. True when the event changed something.
     */
    public function gatewayEvent(string $gateway, DepositEvent $event): bool
    {
        $route = Str::isUuid($event->depositId) ? $this->route(null, $event->depositId) : null;
        if ($route === null) {
            return false;
        }

        return $this->tenant->run($route['workspace_id'], function () use ($gateway, $event, $route): bool {
            $paid = null;
            $deposit = DB::transaction(function () use ($gateway, $event, $route, &$paid): ?Deposit {
                $deposit = Deposit::query()->lockForUpdate()->find($route['deposit_id']);
                if ($deposit === null || $deposit->gateway !== $gateway || ! in_array($deposit->status, [DepositStatus::Requested, DepositStatus::Expired], true)) {
                    return null; // unknown, another gateway's, or already settled: a redelivery does nothing
                }
                if (! $event->paid) {
                    OrderTimeline::add($deposit->order_id, 'deposit_failed', null, ['deposit_id' => $deposit->id, 'gateway' => $gateway]);

                    return null;
                }
                if (($event->amount !== null && $event->amount !== $deposit->amount) || ($event->currency !== null && $event->currency !== $deposit->currency)) {
                    Log::warning('deposit paid with another amount ignored', ['deposit' => $deposit->id]);

                    return null;
                }
                $deposit->fill(['status' => DepositStatus::Paid, 'paid_at' => now(), 'received_via' => 'link', 'received_amount' => $deposit->amount,
                    'reference' => $event->reference ?? $deposit->reference])->save();
                // deposit.paid.v1 (#29), with the change; only the gateways the contract knows
                if (DepositPaid::inContract($gateway)) {
                    $paid = new DepositPaid($deposit->workspace_id, $deposit->order_id, $deposit->id, $gateway, $deposit->amount, $deposit->currency, $deposit->reference);
                    $this->outbox->record($paid);
                }

                return $deposit;
            });
            if ($deposit === null) {
                return false;
            }
            if ($paid !== null) {
                $this->events->publish($paid);
            }
            $this->manage->depositPaid($deposit->order_id, $deposit->amount, null);
            if (app(ConfirmOrder::class)->afterDeposit($deposit->order_id, null, 'whatsapp')) {
                $this->events->publish(new DepositConfirmedOrder($deposit->workspace_id, $deposit->order_id, $deposit->id));
            }

            return true;
        });
    }

    /**
     * The fake page's link token (#191): the open deposit it pays, with its workspace, or null.
     *
     * @return array{workspace_id: string, deposit_id: string}|null
     */
    public function byToken(string $token): ?array
    {
        return strlen($token) === 40 && ctype_alnum($token) ? $this->route(hash('sha256', $token), null) : null;
    }

    /**
     * What customers paid as deposits in [$from, $to), per currency (through a link or a transfer the team recorded).
     *
     * @return list<array{amount: int, currency: string, orders: int}>
     */
    public function collected(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $rows = DB::select(
            'select currency, sum(coalesce(received_amount, amount))::bigint as amount, count(distinct order_id) as orders from payments_deposits'
            ." where workspace_id = ?::uuid and status = 'paid' and paid_at >= ? and paid_at < ? group by currency order by 2 desc, currency",
            [$this->tenant->require(), $from->format(DATE_ATOM), $to->format(DATE_ATOM)],
        );

        return array_values(array_map(fn (object $r): array => [
            'amount' => (int) ($r->amount ?? 0), 'currency' => trim((string) ($r->currency ?? '')), 'orders' => (int) ($r->orders ?? 0),
        ], $rows));
    }

    /** The order closed (confirmed without it, cancelled): an open deposit is no longer asked for. */
    public function cancelForOrder(string $orderId): void
    {
        Deposit::query()->where('order_id', $orderId)->where('status', DepositStatus::Requested)->update(['status' => DepositStatus::Cancelled, 'updated_at' => now()]);
    }

    /** Nobody paid in time (the minute tick): the deposit expires and the order goes to a person (DepositExpired). */
    public function expire(string $depositId): bool
    {
        $deposit = DB::transaction(function () use ($depositId): ?Deposit {
            $deposit = Deposit::query()->lockForUpdate()->find($depositId);
            if ($deposit === null || $deposit->status !== DepositStatus::Requested || $deposit->expires_at === null || $deposit->expires_at->isFuture()) {
                return null;
            }
            $deposit->fill(['status' => DepositStatus::Expired])->save();
            OrderTimeline::add($deposit->order_id, 'deposit_expired', null, ['deposit_id' => $deposit->id]);

            return $deposit;
        });
        if ($deposit === null) {
            return false;
        }
        $this->events->publish(new DepositExpired($deposit->workspace_id, $deposit->order_id, $deposit->id));

        return true;
    }

    /** One reminder at half the time, inside the 24-hour window only (a free-form message). */
    public function remind(string $depositId): void
    {
        // claimed under the row lock first: a retry or an overlapping tick never sends a second reminder
        $deposit = DB::transaction(function () use ($depositId): ?Deposit {
            $deposit = Deposit::query()->lockForUpdate()->find($depositId);
            if ($deposit === null || $deposit->status !== DepositStatus::Requested || $deposit->reminded_at !== null) {
                return null;
            }
            $deposit->fill(['reminded_at' => now()])->save();

            return $deposit;
        });
        if ($deposit === null) {
            return;
        }
        $order = $this->orders->find($deposit->order_id);
        if ($order !== null) {
            $message = $this->messages->tell($deposit, $order, reminder: true);
            OrderTimeline::add($order->id, 'deposit_reminder', null, ['deposit_id' => $deposit->id, 'result' => $message['result'], 'message_id' => $message['message_id']]);
        }
    }

    /**
     * The latest deposit's proof. One on the media storage (#94) is shown only once its virus scan says clean (409
     * `media-not-ready` while it runs; `media-quarantined` or `media-scan-failed` after); older proofs are read from
     * where they were kept.
     *
     * @return array{disk: string, path: string, mime: string}|null
     */
    public function proof(string $orderId): ?array
    {
        $deposit = Deposit::query()->where('order_id', $orderId)->whereNotNull('proof_path')->orderByDesc('created_at')->first();
        if ($deposit === null) {
            return null;
        }
        if ($deposit->proof_media_id !== null) {
            $file = $this->media->find($deposit->proof_media_id);
            match ($file?->status) {
                MediaStatus::Clean => null,
                MediaStatus::Pending => throw Problem::conflict('media-not-ready', 'The proof is still being checked for viruses. Try again in a few seconds.'),
                MediaStatus::Infected => throw Problem::conflict('media-quarantined', 'A virus was found in this proof: it is kept apart and never shown.'),
                MediaStatus::Failed => throw Problem::conflict('media-scan-failed', 'The proof could not be checked for viruses, so it is not shown.'),
                default => throw Problem::notFound(),
            };
            $where = $this->media->location($deposit->proof_media_id);

            return ['disk' => $where['disk'], 'path' => $where['path'], 'mime' => (string) $deposit->proof_mime];
        }

        return ['disk' => (string) $deposit->proof_disk, 'path' => (string) $deposit->proof_path, 'mime' => (string) $deposit->proof_mime];
    }

    private function openForUpdate(string $orderId): Deposit
    {
        $deposit = Deposit::query()->where('order_id', $orderId)->orderByDesc('created_at')->orderByDesc('id')->lockForUpdate()->first();
        if ($deposit === null || ! in_array($deposit->status, [DepositStatus::Requested, DepositStatus::Expired], true)) {
            throw Problem::conflict('deposit-not-open', 'This order has no deposit waiting to be paid.');
        }

        return $deposit;
    }

    /** @return array{workspace_id: string, deposit_id: string}|null */
    private function route(?string $tokenHash, ?string $id): ?array
    {
        $row = $this->router->first('payments.deposit:'.($tokenHash ?? $id), fn (Connection $db): mixed => $db->selectOne(
            'select workspace_id, deposit_id from payments_deposit_route(?, ?::uuid)', [$tokenHash, $id],
        ));
        $r = is_object($row) ? array_map(fn (mixed $v): string => is_scalar($v) ? (string) $v : '', get_object_vars($row)) : [];
        if (($r['workspace_id'] ?? '') === '' || WorkspaceStatus::suspended($r['workspace_id'])) {
            return null;
        }

        return ['workspace_id' => $r['workspace_id'], 'deposit_id' => (string) ($r['deposit_id'] ?? '')];
    }
}
