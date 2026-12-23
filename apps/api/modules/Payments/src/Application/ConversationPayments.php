<?php

declare(strict_types=1);

namespace Modules\Payments\Application;

use App\Support\Features\Features;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Orders\Application\OrderGroups;

/**
 * The payment requests a customer got, for their conversation (W1): payment links (#215) and deposits (#191), with the
 * state they are in now. Never the link itself, its token or the gateway's references. A deposit paid through a link of
 * the seller's own account is one request, not two (its link says which deposit it is for).
 */
final class ConversationPayments
{
    public const int LIMIT = 100;

    public function __construct(private readonly TenantContext $tenant, private readonly OrderGroups $orders) {}

    /**
     * Asked after `$from` and not after `$to` (null: open), newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function forContact(string $contactId, ?string $from, ?string $to): array
    {
        $ws = $this->tenant->require();
        $out = [];
        if (Features::enabled('payment_links', $ws)) {
            foreach ($this->asked('payments_links', $contactId, $from, $to)
                ->get(['id', 'order_id', 'purpose', 'provider', 'amount', 'currency', 'status', 'sent_message_id', 'expires_at', 'paid_at', 'created_at']) as $r) {
                $out[] = $this->shape($r, 'link', (string) $r->purpose, (string) $r->provider, $r->sent_message_id === null ? null : (string) $r->sent_message_id);
            }
        }
        if (Features::enabled('deposits', $ws)) {
            foreach ($this->asked('payments_deposits', $contactId, $from, $to)->whereNull('link_id')
                ->get(['id', 'order_id', 'method', 'gateway', 'amount', 'currency', 'status', 'expires_at', 'paid_at', 'created_at']) as $r) {
                $out[] = $this->shape($r, $r->method === 'link' ? 'link' : 'transfer', 'deposit', $r->gateway === null ? null : (string) $r->gateway, null);
            }
        }
        usort($out, fn (array $a, array $b): int => [$b['at'], $b['id']] <=> [$a['at'], $a['id']]);

        return array_slice($out, 0, self::LIMIT);
    }

    private function asked(string $table, string $contactId, ?string $from, ?string $to): Builder
    {
        return DB::table($table)->where('workspace_id', $this->tenant->require())->whereIn('order_id', $this->orders->idsForContact($contactId))
            ->when($from !== null, fn (Builder $q) => $q->where('created_at', '>', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('created_at', '<=', $to))
            ->orderByDesc('created_at')->limit(self::LIMIT);
    }

    /** @return array<string, mixed> */
    private function shape(\stdClass $r, string $method, string $purpose, ?string $provider, ?string $messageId): array
    {
        $at = fn (mixed $v): ?string => $v === null ? null : CarbonImmutable::parse((string) $v)->utc()->toIso8601String();
        $expired = in_array($r->status, ['open', 'requested'], true) && $r->expires_at !== null && CarbonImmutable::parse((string) $r->expires_at)->isPast();

        return [
            'id' => (string) $r->id,
            'order_id' => (string) $r->order_id,
            'method' => $method,
            'purpose' => $purpose,
            'provider' => $provider,
            'amount' => ['amount' => (int) $r->amount, 'currency' => trim((string) $r->currency)],
            // one vocabulary for both: open, paid, failed, expired, cancelled, refunded, waived
            'status' => $expired ? 'expired' : ($r->status === 'requested' ? 'open' : (string) $r->status),
            'message_id' => $messageId,
            'expires_at' => $at($r->expires_at),
            'paid_at' => $at($r->paid_at),
            'at' => (string) $at($r->created_at),
        ];
    }
}
