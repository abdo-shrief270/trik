<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Features\Features;
use App\Support\Http\CommaList;
use App\Support\Http\Problem;
use App\Support\Risk\RiskThreshold;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Modules\Orders\Domain\RiskBand;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * The confirmation board's filters (#107, W3), shared by the board and its export: `owner` (me, unassigned, a person),
 * `governorate` (OrderRegions, several), the order's value, `min_risk` or `risk` (bands relative to the seller's own limit, several),
 * and when it was placed: `placed` (PlacedWithin), or a bare date (`2026-12-22`) is that whole day in the shop's time zone, as in the orders list; a
 * date with a time is that moment.
 */
final class BoardFilters
{
    public function __construct(private readonly TenantContext $tenant, private readonly RiskThreshold $threshold, private readonly WorkspaceLocale $locale) {}

    /**
     * @param  string  $prefix  where the filters are in a JSON body (a saved view's `filters.`)
     * @return array<string, mixed> validation rules
     */
    public static function rules(string $prefix = ''): array
    {
        return [
            'owner' => CommaList::rules(fn (string $v): bool => in_array($v, ['me', 'unassigned'], true) || Str::isUuid($v), '"me", "unassigned" or a user id', 1),
            'governorate' => OrderRegions::rules(), // governorates and Gulf regions (#296)
            'min_total' => ['sometimes', 'integer', 'min:0'],
            'max_total' => ['sometimes', 'integer', 'min:0'],
            'min_risk' => ['sometimes', 'integer', 'between:0,100'],
            'risk' => CommaList::rules(fn (string $v): bool => RiskBand::tryFrom($v) !== null, 'values from: '.implode(', ', RiskBand::values())),
            'placed' => OrderListFilters::placedRules($prefix),
            'placed_from' => ['sometimes', 'date'],
            'placed_to' => ['sometimes', 'date'],
        ];
    }

    /**
     * The validated request as plain filters, `me` as the person's id and the band as scores.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function normalize(array $data, ?string $userId): array
    {
        $owner = (string) ($data['owner'] ?? '');
        $filters = array_filter([
            'owner' => $owner === 'me' ? $userId : ($owner === '' ? null : $owner),
            'governorate' => CommaList::values($data['governorate'] ?? null) ?: null,
            'min_total' => $data['min_total'] ?? null,
            'max_total' => $data['max_total'] ?? null,
            'min_risk' => $data['min_risk'] ?? null,
            'placed_from' => isset($data['placed_from']) ? ($this->day((string) $data['placed_from']) ?? Carbon::parse((string) $data['placed_from']))->utc()->toDateTimeString() : null,
            'placed_to' => isset($data['placed_to']) && $this->day((string) $data['placed_to']) === null ? Carbon::parse((string) $data['placed_to'])->utc()->toDateTimeString() : null,
            'placed_before' => isset($data['placed_to']) ? $this->day((string) $data['placed_to'])?->addDay()->startOfDay()->utc()->toDateTimeString() : null,
        ], fn (mixed $v): bool => $v !== null && $v !== '');
        if (isset($data['placed'])) {
            [$filters['placed_from'], $filters['placed_before']] = array_map(fn (CarbonImmutable $at): string => $at->toDateTimeString(),
                OrderListFilters::placed((string) $data['placed'], $this->locale->timezone($this->tenant->require())));
        }
        if (isset($data['risk'])) {
            if (! Features::enabled('risk', $this->tenant->require())) {
                throw Problem::invalid(['risk' => ['The refusal risk score is not on for this workspace.']]);
            }
            $high = $this->threshold->high();
            $filters['risk'] = array_map(fn (string $band): array => RiskBand::from($band)->range($high), CommaList::values($data['risk']));
        }

        return $filters;
    }

    /**
     * @param  Builder<Order>  $q
     * @param  array<string, mixed>  $filters  normalized
     * @return Builder<Order>
     */
    public function apply(Builder $q, array $filters): Builder
    {
        $bands = is_array($filters['risk'] ?? null) ? array_values($filters['risk']) : [];
        if ($bands !== [] && ! is_array($bands[0])) {
            $bands = [$bands]; // an export asked for before the filter took several bands: one range, not a list of them
        }

        return $q
            ->when(($filters['owner'] ?? null) === 'unassigned', fn ($q) => $q->whereNull('owner_id'))
            ->when(Str::isUuid($filters['owner'] ?? null), fn ($q) => $q->where('owner_id', $filters['owner']))
            ->when(isset($filters['governorate']), fn ($q) => OrderRegions::apply($q, $filters['governorate']))
            ->when(isset($filters['min_total']), fn ($q) => $q->where('total', '>=', (int) $filters['min_total']))
            ->when(isset($filters['max_total']), fn ($q) => $q->where('total', '<=', (int) $filters['max_total']))
            ->when(isset($filters['min_risk']), fn ($q) => $q->where('risk_score', '>=', (int) $filters['min_risk']))
            ->when($bands !== [], fn ($q) => $q->where(function (Builder $any) use ($bands): void {
                foreach ($bands as [$from, $to]) {
                    $any->orWhere(fn (Builder $band) => $band->whereNotNull('risk_score')->when($from !== null, fn ($b) => $b->where('risk_score', '>=', $from))
                        ->when($to !== null, fn ($b) => $b->where('risk_score', '<', $to)));
                }
            }))
            ->when(isset($filters['placed_from']), fn ($q) => $q->where('placed_at', '>=', $filters['placed_from']))
            ->when(isset($filters['placed_to']), fn ($q) => $q->where('placed_at', '<=', $filters['placed_to']))
            ->when(isset($filters['placed_before']), fn ($q) => $q->where('placed_at', '<', $filters['placed_before']));
    }

    /** The start of a bare date in the shop's time zone; null for a date with a time. */
    private function day(string $value): ?Carbon
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? Carbon::parse($value, $this->locale->timezone($this->tenant->require()))->startOfDay() : null;
    }
}
