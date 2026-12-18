<?php

declare(strict_types=1);

namespace Modules\Ai\Application;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Ai\Application\Exceptions\AiBudgetReached;
use Modules\Ai\Domain\Pricing;
use Modules\Ai\Infrastructure\Models\AiSettings;

/**
 * AI usage and the monthly budget (hard stop). Every model call is metered in ai_usage (one upsert per call: calls,
 * tokens, audio seconds and cost per workspace, UTC month and feature). Before a call, the month's spend is compared
 * with the budget (the workspace's own, else AI_DEFAULT_MONTHLY_BUDGET_MICROS): at or past it, no call is made.
 *
 * Calls running at once: each call first takes a hold of its worst-case cost (reserve(), under a per-workspace advisory
 * lock), and the check counts the month's spend plus every live hold. The hold goes away in the same transaction that
 * meters the call (record()), or when the call fails (release()); a crashed worker's hold expires by itself. So however
 * many workers run, a month ends at most one call's cost over the budget.
 */
final class AiMeter
{
    public const array FEATURES = ['assist', 'translate', 'transcribe', 'agent', 'summary', 'knowledge'];

    public function __construct(private readonly TenantContext $tenant) {}

    public function budget(): int
    {
        $own = AiSettings::query()->value('monthly_budget_micros');

        return is_numeric($own) ? (int) $own : (int) config('ai.default_monthly_budget_micros', 20_000_000);
    }

    public function spent(): int
    {
        return (int) DB::table('ai_usage')->where('month', self::currentMonth())->sum('cost_micros');
    }

    /** What calls in flight hold (micros): their worst-case cost until they are metered. */
    public function held(): int
    {
        return (int) DB::table('ai_budget_holds')->where('expires_at', '>', now())->sum('micros');
    }

    /** @throws AiBudgetReached */
    public function assertWithinBudget(): void
    {
        $budget = $this->budget();
        $spent = $this->spent() + $this->held();
        if ($spent >= $budget) {
            throw new AiBudgetReached($spent, $budget);
        }
    }

    /**
     * Holds a call's worst-case cost before it is made, or refuses it at the budget. One workspace's reservations are
     * taken one at a time (a transaction-scoped advisory lock, held for a few statements, never during the call).
     *
     * @return string the hold's id, for record() or release()
     *
     * @throws AiBudgetReached
     */
    public function reserve(int $micros): string
    {
        $ws = $this->tenant->require();

        return DB::transaction(function () use ($ws, $micros): string {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['ai-budget:'.$ws]);
            $budget = $this->budget();
            $spent = $this->spent() + $this->held();
            if ($spent >= $budget) {
                throw new AiBudgetReached($spent, $budget);
            }
            $id = (string) Str::uuid7();
            DB::table('ai_budget_holds')->insert([
                'id' => $id, 'workspace_id' => $ws, 'micros' => max(0, $micros),
                'expires_at' => now()->addSeconds(max(120, 2 * (int) config('ai.anthropic.timeout', 60) + 60)),
            ]);
            // expired holds of crashed workers: a few at a time, on the way
            DB::statement('delete from ai_budget_holds where id in (select id from ai_budget_holds where workspace_id = ? and expires_at < now() limit 50)', [$ws]);

            return $id;
        });
    }

    /** The call failed before it cost anything: its hold goes. */
    public function release(string $holdId): void
    {
        DB::table('ai_budget_holds')->where('id', $holdId)->delete();
    }

    /** Records one call and returns its cost (micros); its hold (reserve()) goes in the same transaction. */
    public function record(string $feature, int $inputTokens, int $outputTokens, int $audioSeconds = 0, ?string $holdId = null): int
    {
        $cost = Pricing::tokens($inputTokens, $outputTokens, (int) config('ai.prices.input_per_million'), (int) config('ai.prices.output_per_million'))
            + Pricing::audio($audioSeconds, (int) config('ai.prices.audio_per_minute'));
        DB::transaction(fn () => $this->meter($feature, $inputTokens, $outputTokens, $audioSeconds, $cost, $holdId));

        return $cost;
    }

    private function meter(string $feature, int $inputTokens, int $outputTokens, int $audioSeconds, int $cost, ?string $holdId): void
    {
        if ($holdId !== null) {
            $this->release($holdId);
        }
        DB::statement(<<<'SQL'
            insert into ai_usage (workspace_id, month, feature, calls, input_tokens, output_tokens, audio_seconds, cost_micros, updated_at)
            values (?, ?, ?, 1, ?, ?, ?, ?, now())
            on conflict (workspace_id, month, feature) do update set
                calls = ai_usage.calls + 1,
                input_tokens = ai_usage.input_tokens + excluded.input_tokens,
                output_tokens = ai_usage.output_tokens + excluded.output_tokens,
                audio_seconds = ai_usage.audio_seconds + excluded.audio_seconds,
                cost_micros = ai_usage.cost_micros + excluded.cost_micros,
                updated_at = now()
            SQL, [$this->tenant->require(), self::currentMonth(), $feature, $inputTokens, $outputTokens, $audioSeconds, $cost]);
    }

    /**
     * The month so far, by feature, and the budget.
     *
     * @return array{month: string, budget_micros: int, spent_micros: int, remaining_micros: int, budget_reached: bool, by_feature: list<array{feature: string, calls: int, input_tokens: int, output_tokens: int, audio_seconds: int, cost_micros: int}>}
     */
    public function summary(): array
    {
        $rows = DB::table('ai_usage')->where('month', self::currentMonth())->orderBy('feature')->get();
        $by = [];
        $spent = 0;
        foreach ($rows as $r) {
            $spent += (int) $r->cost_micros;
            $by[] = ['feature' => (string) $r->feature, 'calls' => (int) $r->calls, 'input_tokens' => (int) $r->input_tokens,
                'output_tokens' => (int) $r->output_tokens, 'audio_seconds' => (int) $r->audio_seconds, 'cost_micros' => (int) $r->cost_micros];
        }
        $budget = $this->budget();

        return ['month' => substr(self::currentMonth(), 0, 7), 'budget_micros' => $budget, 'spent_micros' => $spent,
            'remaining_micros' => max(0, $budget - $spent), 'budget_reached' => $spent >= $budget, 'by_feature' => $by];
    }

    private static function currentMonth(): string
    {
        return now()->utc()->startOfMonth()->toDateString();
    }
}
