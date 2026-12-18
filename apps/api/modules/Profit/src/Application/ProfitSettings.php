<?php

declare(strict_types=1);

namespace Modules\Profit\Application;

use Illuminate\Support\Facades\DB;
use Modules\Profit\Domain\CostSettings;
use Modules\Workspaces\Application\WorkspaceLocale;

/** The seller's cost assumptions (#220), one row per workspace. Changing them recomputes the recent days' profit. */
final class ProfitSettings
{
    public const array FIELDS = ['shipping_cost', 'return_cost', 'cod_fee_bps', 'cod_fee_fixed', 'payment_fee_bps', 'include_message_costs'];

    public function __construct(private readonly WorkspaceLocale $locale, private readonly Recompute $recompute) {}

    public function get(string $workspaceId): CostSettings
    {
        $r = DB::table('profit_settings')->where('workspace_id', $workspaceId)->first();
        $int = fn (string $k): ?int => $r === null || ! is_numeric($r->{$k} ?? null) ? null : (int) $r->{$k};

        return new CostSettings(
            shippingCost: $int('shipping_cost'),
            returnCost: $int('return_cost'),
            codFeeBps: $int('cod_fee_bps'),
            codFeeFixed: $int('cod_fee_fixed'),
            paymentFeeBps: $int('payment_fee_bps'),
            includeMessageCosts: $r === null || (bool) $r->include_message_costs,
        );
    }

    /** @return array<string, mixed> */
    public function present(string $workspaceId): array
    {
        $s = $this->get($workspaceId);

        return [
            'currency' => $this->locale->get($workspaceId)['currency'],
            'shipping_cost' => $s->shippingCost,
            'return_cost' => $s->returnCost,
            'cod_fee_bps' => $s->codFeeBps,
            'cod_fee_fixed' => $s->codFeeFixed,
            'payment_fee_bps' => $s->paymentFeeBps,
            'include_message_costs' => $s->includeMessageCosts,
        ];
    }

    /**
     * @param  array<string, int|bool|null>  $changes  some of FIELDS
     * @return array<string, mixed>
     */
    public function update(string $workspaceId, array $changes, ?string $userId): array
    {
        $changes = array_intersect_key($changes, array_flip(self::FIELDS));
        DB::table('profit_settings')->upsert(
            [['workspace_id' => $workspaceId, ...$changes, 'updated_by' => $userId, 'updated_at' => now()]],
            ['workspace_id'],
            [...array_keys($changes), 'updated_by', 'updated_at'],
        );
        $this->recompute->recent($workspaceId);

        return $this->present($workspaceId);
    }
}
