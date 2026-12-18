<?php

declare(strict_types=1);

namespace Modules\Couriers\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Couriers\Domain\ScoreCard;
use Modules\Couriers\Infrastructure\Models\Account;
use Modules\Couriers\Infrastructure\Models\Suggestion;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderTimeline;
use Modules\Workspaces\Application\AuditLog;

/**
 * Courier suggestion (#204): for each order, the seller's connected courier that did best in the order's area, else its
 * governorate, else everywhere, on the seller's own history (CourierScorecard::forPlace, `suggest_window_days`). A
 * courier is compared at a level only with at least `suggest_min_shipments` finished deliveries there; without enough
 * history the default account is suggested (`basis: default`). The seller accepts it (books without choosing, or with
 * the suggested courier) or overrides it (another courier): the decision is kept, and an override is logged on the
 * order's timeline and in the audit log with its reason. Runs inside the workspace.
 */
final class Suggestions
{
    public function __construct(
        private readonly CourierScorecard $scorecard,
        private readonly OrderReader $orders,
        private readonly CourierProviders $providers,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
    ) {}

    /** The order's suggestion: computed and kept until the seller decides; the decided one as it was. */
    public function forOrder(string $orderId): Suggestion
    {
        $order = $this->orders->find($orderId) ?? throw Problem::notFound();
        $kept = Suggestion::query()->where('order_id', $orderId)->first();
        if ($kept !== null && $kept->decided_at !== null) {
            return $kept;
        }
        [$suggested, $basis, $candidates] = $this->compute($order->address['governorate'] ?? null, $order->address['area'] ?? null);
        $values = [
            'suggested_account_id' => $suggested?->id,
            'suggested_provider' => $suggested?->provider,
            'basis' => $basis,
            'candidates' => $candidates,
        ];
        if ($kept === null) {
            DB::table('couriers_suggestions')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'workspace_id' => $this->tenant->require(), 'order_id' => $orderId,
                ...$values, 'candidates' => json_encode($candidates), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return Suggestion::query()->where('order_id', $orderId)->firstOrFail();
        }
        $kept->fill($values)->save();

        return $kept;
    }

    /** The seller booked with this courier: accepted, or an override (logged). Once per order. */
    public function decide(string $orderId, ?string $accountId, string $provider, ?string $actorId, ?string $reason): void
    {
        $suggestion = $this->forOrder($orderId);
        if ($suggestion->decided_at !== null) {
            return;
        }
        $overridden = $suggestion->suggested_provider !== null && $suggestion->suggested_provider !== $provider;
        $suggestion->fill([
            'chosen_account_id' => $accountId,
            'chosen_provider' => $provider,
            'overridden' => $overridden,
            'override_reason' => $overridden && $reason !== null ? mb_substr($reason, 0, 255) : null,
            'decided_by' => $actorId,
            'decided_at' => now(),
        ])->save();
        if ($overridden) {
            OrderTimeline::add($orderId, 'courier_suggestion_overridden', $actorId, [
                'suggested' => $suggestion->suggested_provider, 'chosen' => $provider, 'reason' => $suggestion->override_reason,
            ]);
            $this->audit->workspace($suggestion->workspace_id, 'couriers.suggestion_overridden', $actorId, null, [
                'order_id' => $orderId, 'suggested' => $suggestion->suggested_provider, 'chosen' => $provider, 'reason' => $suggestion->override_reason,
            ]);
        }
    }

    /**
     * How often the seller overrode suggestions, and how the overrides turned out, per courier pair, for a period.
     *
     * @return array{decided: int, overridden: int, override_rate: float|null}
     */
    public function overrideStats(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $row = DB::selectOne(
            'select count(*) as decided, count(*) filter (where overridden) as overridden from couriers_suggestions where workspace_id = ? and decided_at >= ? and decided_at < ?',
            [$this->tenant->require(), $from, $to],
        );
        $r = is_object($row) ? get_object_vars($row) : [];

        return ['decided' => (int) ($r['decided'] ?? 0), 'overridden' => (int) ($r['overridden'] ?? 0),
            'override_rate' => ScoreCard::rate((int) ($r['overridden'] ?? 0), (int) ($r['decided'] ?? 0))];
    }

    /** @return array{0: Account|null, 1: string, 2: list<array<string, mixed>>} */
    private function compute(?string $governorate, ?string $area): array
    {
        $accounts = array_values(array_filter(
            Account::query()->where('status', 'active')->orderByDesc('is_default')->orderBy('created_at')->get()->all(),
            fn (Account $a): bool => $this->providers->forWorkspace($a->workspace_id, $a->provider) !== null,
        ));
        if ($accounts === []) {
            return [null, 'none', []];
        }
        $min = max(1, (int) config('trik.couriers.suggest_min_shipments', 20));
        $stats = $this->scorecard->forPlace($governorate, $area, now()->subDays(max(7, (int) config('trik.couriers.suggest_window_days', 180))));

        // the most specific level where at least one connected courier has enough history
        $level = null;
        foreach (['area', 'governorate', 'overall'] as $candidate) {
            foreach ($accounts as $a) {
                if (($stats[$a->provider][$candidate]['finished'] ?? 0) >= $min) {
                    $level = $candidate;
                    break 2;
                }
            }
        }

        $candidates = [];
        foreach ($accounts as $a) {
            $s = $level === null ? null : ($stats[$a->provider][$level] ?? null);
            $enough = $s !== null && $s['finished'] >= $min;
            $rate = $s === null ? null : ScoreCard::rate($s['delivered'], $s['finished']);
            $candidates[] = [
                'account_id' => $a->id,
                'provider' => $a->provider,
                'label' => $a->label,
                'is_default' => $a->is_default,
                'level' => $level,
                'finished' => $s['finished'] ?? 0,
                'delivery_rate' => $rate,
                'refusal_rate' => $s === null ? null : ScoreCard::rate($s['refused'], $s['finished']),
                'avg_days_to_deliver' => $s['avg_days'] ?? null,
                'avg_settlement_days' => $s['settlement_days'] ?? null,
                'score' => $enough && $rate !== null ? ScoreCard::score($rate, $s['avg_days'], $s['settlement_days']) : null,
            ];
        }
        // compared ones first by score; then the default; then the order they were connected in
        usort($candidates, fn (array $x, array $y): int => [$y['score'] !== null, $y['score'] ?? 0, $y['is_default']] <=> [$x['score'] !== null, $x['score'] ?? 0, $x['is_default']]);
        $best = $candidates[0];
        $suggested = array_values(array_filter($accounts, fn (Account $a): bool => $a->id === $best['account_id']))[0];

        return [$suggested, $best['score'] !== null && $level !== null ? $level : 'default', $candidates];
    }
}
