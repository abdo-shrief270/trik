<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Billing\BillingGate;
use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * How many numbers a workspace may connect (#267): its plan's `numbers` where billing is on (#554; 402
 * `plan-number-limit`), and in any case Trik's ceiling `whatsapp.max_numbers` (409 `number-limit`). Test numbers (#268)
 * and System Lab numbers don't count. Checked under a per-workspace lock in the connecting transaction, so two
 * connections at once can't both take the last place. Stateless (Octane).
 */
final class NumberLimits
{
    public function __construct(private readonly BillingGate $billing) {}

    /** @return array{used: int, limit: int, plan: string|null, source: 'plan'|'ceiling'} */
    public function usage(string $workspaceId): array
    {
        $used = WhatsAppNumber::query()->where('status', 'active')->where('is_test', false)->where('provider', '!=', 'lab')->count();
        $ceiling = max(1, (int) config('whatsapp.max_numbers', 20));
        $plan = $this->billing->planNumbers($workspaceId);

        if ($plan !== null && $plan['limit'] < $ceiling) {
            return ['used' => $used, 'limit' => max(0, $plan['limit']), 'plan' => $plan['plan'], 'source' => 'plan'];
        }

        return ['used' => $used, 'limit' => $ceiling, 'plan' => $plan['plan'] ?? null, 'source' => 'ceiling'];
    }

    /** In the caller's transaction, before a number becomes active: refuses one more over the limit. */
    public function reserve(string $workspaceId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['whatsapp-numbers:'.$workspaceId]);
        $this->check($workspaceId);
    }

    /** Refuses when the workspace has no room for one more number (also before a signup starts). */
    public function check(string $workspaceId): void
    {
        $u = $this->usage($workspaceId);
        if ($u['used'] < $u['limit']) {
            return;
        }

        throw $u['source'] === 'plan'
            ? Problem::make(402, 'plan-number-limit', "Your plan includes {$u['limit']} WhatsApp number(s). Upgrade to connect another.", ['limit' => $u['limit'], 'plan' => $u['plan']])
            : Problem::make(409, 'number-limit', "A workspace can have up to {$u['limit']} WhatsApp numbers.", ['limit' => $u['limit']]);
    }
}
