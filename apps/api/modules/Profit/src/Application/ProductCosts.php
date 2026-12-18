<?php

declare(strict_types=1);

namespace Modules\Profit\Application;

use App\Support\Http\CursorPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Profit\Domain\CsvTable;
use Modules\Profit\Domain\ProductCostCsv;
use Modules\Profit\Infrastructure\Models\ProductCost;

/**
 * Product costs per SKU with the day they take effect (#221). An order is costed with each SKU's row in effect on the
 * day it was placed (an as-of lookup, not a copy on the order): a cost entered today for an old order's SKU fills in
 * that order only if dated back; a new price for the future never touches past orders. Saving a cost recomputes the
 * days from its date (bounded, queued).
 */
final class ProductCosts
{
    public function __construct(private readonly Recompute $recompute) {}

    public function page(Request $request, ?string $sku): JsonResponse
    {
        $query = ProductCost::query()->orderByDesc('id');
        if ($sku !== null && $sku !== '') {
            $query->where('sku', $sku);
        }
        $page = $query->cursorPaginate(CursorPage::perPage($request), ['*'], cursor: CursorPage::cursor($request, ['id' => 'uuid']));

        return CursorPage::response($page, fn (ProductCost $c): array => self::present($c));
    }

    /** @return array<string, mixed> */
    public function add(string $workspaceId, string $sku, int $cost, string $currency, string $from, ?string $note, ?string $userId): array
    {
        $row = DB::transaction(function () use ($sku, $cost, $currency, $from, $note, $userId): ProductCost {
            ProductCost::query()->where('sku', $sku)->where('effective_from', $from)->delete();

            return ProductCost::query()->create(['sku' => $sku, 'cost' => $cost, 'currency' => $currency, 'effective_from' => $from, 'note' => $note, 'source' => 'manual', 'created_by' => $userId]);
        });
        $this->recompute->since($workspaceId, $from);

        return self::present($row);
    }

    public function delete(string $workspaceId, string $id): bool
    {
        $row = ProductCost::query()->find($id);
        if ($row === null) {
            return false;
        }
        $from = $row->effective_from->toDateString();
        $row->delete();
        $this->recompute->since($workspaceId, $from);

        return true;
    }

    /**
     * Imports a spreadsheet: every valid row is saved (a row for an existing SKU and day replaces it), the rest reported.
     *
     * @return array{rows: int, saved: int, rejected: int, errors: list<array{line: int, column: string|null, reason: string}>}
     */
    public function import(string $workspaceId, string $contents, string $currency, string $today, ?string $userId): array
    {
        $parsed = ProductCostCsv::parse(CsvTable::read($contents), $currency, $today);
        $now = now();
        $earliest = null;
        DB::transaction(function () use ($parsed, $workspaceId, $userId, $now, &$earliest): void {
            foreach (array_chunk($parsed['costs'], 500) as $chunk) {
                DB::table('profit_product_costs')->upsert(array_map(fn (array $c): array => [
                    'id' => (string) Str::uuid7(), 'workspace_id' => $workspaceId, 'sku' => $c['sku'], 'cost' => $c['cost'],
                    'currency' => $c['currency'], 'effective_from' => $c['effective_from'], 'source' => 'csv',
                    'created_by' => $userId, 'created_at' => $now,
                ], $chunk), ['workspace_id', 'sku', 'effective_from'], ['cost', 'currency', 'source', 'created_by', 'created_at']);
            }
            foreach ($parsed['costs'] as $c) {
                $earliest = $earliest === null || $c['effective_from'] < $earliest ? $c['effective_from'] : $earliest;
            }
        });
        if ($earliest !== null) {
            $this->recompute->since($workspaceId, $earliest);
        }

        return ['rows' => $parsed['rows'], 'saved' => count($parsed['costs']), 'rejected' => $parsed['rejected'], 'errors' => $parsed['errors']];
    }

    /**
     * The cost of each SKU in effect on a day (as of), in its own currency. One query.
     *
     * @param  list<string>  $skus
     * @return array<string, array{cost: int, currency: string}>
     */
    public function asOf(array $skus, string $day): array
    {
        if ($skus === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk(array_values(array_unique($skus)), 5000) as $chunk) {
            foreach (DB::select(
                'select distinct on (sku) sku, cost, currency from profit_product_costs
                 where sku = any(?::varchar[]) and effective_from <= ?::date order by sku, effective_from desc',
                [self::pgArray($chunk), $day],
            ) as $r) {
                $out[(string) $r->sku] = ['cost' => (int) $r->cost, 'currency' => trim((string) $r->currency)];
            }
        }

        return $out;
    }

    /** @param list<string> $values */
    private static function pgArray(array $values): string
    {
        return '{'.implode(',', array_map(fn (string $v): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"', $values)).'}';
    }

    /** @return array<string, mixed> */
    public static function present(ProductCost $c): array
    {
        return [
            'id' => $c->id, 'sku' => $c->sku, 'cost' => $c->cost, 'currency' => trim($c->currency),
            'effective_from' => $c->effective_from->toDateString(), 'note' => $c->note, 'source' => $c->source,
            'created_at' => $c->created_at->utc()->toIso8601String(),
        ];
    }
}
