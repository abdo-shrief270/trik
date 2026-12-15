<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Limits\AccountLimits;
use App\Support\Limits\Limit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\WhatsApp\Domain\MessagingTier;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * How many broadcast messages a workspace may queue in one day, and how many it has today.
 *
 * - **The limit:** the per-workspace override staff set in Trik HQ (#424), else the daily broadcast limit of the
 *   workspace's plan (Starter 10,000 · Growth 50,000 · Pro 250,000, edited in HQ → Plans; where billing is on), else
 *   the default (`trik.limits.broadcast_daily_cap.default`, 50,000). Then the lower of that and the number's Meta
 *   messaging tier where it is known (tierLimit(): stored by the number health check, #54).
 * - **The day:** midnight to midnight in the workspace's time zone (its settings, default Africa/Cairo), counted by
 *   when the sends were queued (`whatsapp_broadcast_sends.created_at`, index (workspace_id, created_at)).
 *
 * Stateless (Octane).
 */
final class DailyBroadcastLimit
{
    public function __construct(private readonly AccountLimits $limits, private readonly WorkspaceLocale $locale) {}

    /**
     * @return array{limit: int, source: 'override'|'plan'|'default'|'meta_tier', plan: string|null}
     */
    public function of(string $workspaceId, ?string $numberId = null): array
    {
        $base = $this->limits->explain(Limit::BroadcastDailyCap, $workspaceId);
        $tier = $numberId !== null ? $this->tierLimit($numberId) : null;
        if ($tier !== null && $tier < $base['value']) {
            return ['limit' => $tier, 'source' => 'meta_tier', 'plan' => $base['plan']];
        }

        return ['limit' => $base['value'], 'source' => $base['source'], 'plan' => $base['plan']];
    }

    /**
     * The number's Meta messaging tier (unique customers a day in business-initiated conversations: 250, 1K, 10K, 100K,
     * unlimited), as the number health check stores it (#54: Meta's number info and `phone_number_quality_update`
     * webhooks). Config `whatsapp.tier_limits` (number id => messages a day) overrides it for a number; an unlimited or
     * unknown tier (360dialog reports none until a webhook tells us) sets no limit. Read in the active workspace.
     */
    public function tierLimit(string $numberId): ?int
    {
        $tier = ((array) config('whatsapp.tier_limits', []))[$numberId] ?? null;
        if (is_numeric($tier)) {
            return max(0, (int) $tier);
        }

        $stored = WhatsAppNumber::query()->whereKey($numberId)->value('messaging_tier');

        return MessagingTier::limit(is_string($stored) ? $stored : null);
    }

    /** The start of the workspace's day containing $at (default now), as a UTC instant. */
    public function dayStart(string $workspaceId, ?CarbonImmutable $at = null): CarbonImmutable
    {
        return ($at ?? CarbonImmutable::now())->setTimezone($this->locale->timezone($workspaceId))->startOfDay()->utc();
    }

    /**
     * The start of the workspace's next day after $at (default now), as a UTC instant. The day is added before its start
     * is taken: on the day clocks go forward at midnight (Cairo, end of April) that day starts at 01:00, and the next one
     * at 00:00 again, not 01:00.
     */
    public function nextDayStart(string $workspaceId, ?CarbonImmutable $at = null): CarbonImmutable
    {
        return ($at ?? CarbonImmutable::now())->setTimezone($this->locale->timezone($workspaceId))->addDay()->startOfDay()->utc();
    }

    public function timezone(string $workspaceId): string
    {
        return $this->locale->timezone($workspaceId);
    }

    /** Broadcast sends the workspace queued today (its day), in the active workspace. */
    public function usedToday(string $workspaceId): int
    {
        return DB::table('whatsapp_broadcast_sends')->where('workspace_id', $workspaceId)
            ->where('created_at', '>=', $this->dayStart($workspaceId))->count();
    }

    /**
     * Today's use against the limit, for the active workspace.
     *
     * @return array{cap: int, used: int, remaining: int, source: 'override'|'plan'|'default'|'meta_tier', plan: string|null, timezone: string, resets_at: string}
     */
    public function usage(string $workspaceId, ?string $numberId = null): array
    {
        $limit = $this->of($workspaceId, $numberId);
        $used = $this->usedToday($workspaceId);

        return [
            'cap' => $limit['limit'],
            'used' => $used,
            'remaining' => max(0, $limit['limit'] - $used),
            'source' => $limit['source'],
            'plan' => $limit['plan'],
            'timezone' => $this->timezone($workspaceId),
            'resets_at' => $this->nextDayStart($workspaceId)->toIso8601String(),
        ];
    }

    /**
     * In the caller's transaction: takes the workspace's broadcast lock (until the transaction ends: one broadcast is
     * queued at a time per workspace, so two can't both fit) and returns today's use. Queue at most `remaining` then.
     *
     * @return array{cap: int, used: int, remaining: int, source: 'override'|'plan'|'default'|'meta_tier', plan: string|null, timezone: string, resets_at: string}
     */
    public function reserve(string $workspaceId, ?string $numberId = null): array
    {
        self::lock($workspaceId);

        return $this->usage($workspaceId, $numberId);
    }

    /** The workspace's broadcast lock (a transaction-scoped advisory lock; taking it twice in one transaction is fine). */
    public static function lock(string $workspaceId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['broadcast-cap:'.$workspaceId]);
    }
}
