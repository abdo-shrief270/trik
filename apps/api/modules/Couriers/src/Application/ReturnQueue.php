<?php

declare(strict_types=1);

namespace Modules\Couriers\Application;

use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Modules\Couriers\Domain\ReturnReason;
use Modules\Couriers\Domain\ReturnStatus;
use Modules\Couriers\Infrastructure\Models\ReturnRequest;
use Modules\Orders\Application\OrderCouriers;

/**
 * The returns queue's filters and counts (W9): `status` (one, or `open` for every return not settled yet), `kind`,
 * `reason` and `courier` (the one that delivered the order). Runs inside the workspace, which each query names too.
 */
final class ReturnQueue
{
    private const array FACETS = ['status' => 'status', 'kind' => 'kind', 'reason' => 'reason_code'];

    public function __construct(private readonly TenantContext $tenant, private readonly OrderCouriers $couriers) {}

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::in(['open', ...ReturnStatus::values()])],
            'kind' => ['sometimes', Rule::in(['return', 'exchange'])],
            'reason' => ['sometimes', Rule::in(ReturnReason::values())],
            'courier' => ['sometimes', 'string', 'max:60', 'regex:/^\P{Cc}+$/u'],
        ];
    }

    /**
     * @param  array<string, string>  $filters  validated
     * @param  string|null  $except  leave this one out (a facet is counted without its own filter)
     * @return Builder<ReturnRequest>
     */
    public function filtered(array $filters, ?string $except = null): Builder
    {
        unset($filters[$except ?? '']);
        $status = $filters['status'] ?? null;

        return ReturnRequest::query()->where('workspace_id', $this->tenant->require())
            ->when($status === 'open', fn (Builder $q) => $q->whereNotIn('status', Returns::closed()))
            ->when($status !== null && $status !== 'open', fn (Builder $q) => $q->where('status', $status))
            ->when(isset($filters['kind']), fn (Builder $q) => $q->where('kind', $filters['kind']))
            ->when(isset($filters['reason']), fn (Builder $q) => $q->where('reason_code', $filters['reason']))
            ->when(isset($filters['courier']), fn (Builder $q) => $q->whereIn('order_id', $this->couriers->orderIds($filters['courier'])));
    }

    /**
     * @param  array<string, string>  $filters
     * @return array{open: int, status: array<string, int>, kind: array<string, int>, reason: array<string, int>, courier: list<array{courier: string, count: int}>}
     */
    public function counts(array $filters): array
    {
        $counts = [
            'status' => array_fill_keys(ReturnStatus::values(), 0),
            'kind' => ['return' => 0, 'exchange' => 0],
            'reason' => array_fill_keys(ReturnReason::values(), 0),
        ];
        foreach (self::FACETS as $facet => $column) {
            foreach ($this->filtered($filters, $facet)->toBase()->select($column)->selectRaw('count(*) as n')->groupBy($column)->get() as $row) {
                $counts[$facet][(string) $row->{$column}] = (int) $row->n;
            }
        }

        return [
            'open' => array_sum(array_diff_key($counts['status'], array_flip(Returns::closed()))),
            ...$counts,
            'courier' => $this->couriers->counts($this->filtered($filters, 'courier')->toBase()->select('order_id')),
        ];
    }
}
