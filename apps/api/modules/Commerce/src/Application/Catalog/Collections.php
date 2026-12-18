<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Catalog;

use App\Support\Http\Problem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Modules\Commerce\Infrastructure\Models\Collection;
use Modules\Commerce\Infrastructure\Models\Product;

/**
 * Collections (#213): a name and up to 30 products in order (WhatsApp's catalogue list takes 30; without a Meta
 * catalogue the first 10 in stock go as a list). Built-in and synced products can be mixed.
 */
final class Collections
{
    public const MAX_PRODUCTS = 30;

    public const MAX_COLLECTIONS = 200;

    /** @return array<string, list<mixed>> */
    public static function rules(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'min:1', 'max:60'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'product_ids' => [$req, 'list', 'max:'.self::MAX_PRODUCTS],
            'product_ids.*' => ['uuid', 'distinct'],
        ];
    }

    /** @param array<string, mixed> $data */
    public function create(array $data, ?string $actorId): Collection
    {
        if (Collection::query()->count() >= self::MAX_COLLECTIONS) {
            throw Problem::conflict('collection-limit', 'A workspace has at most '.self::MAX_COLLECTIONS.' collections.');
        }

        return $this->save(new Collection(['created_by' => $actorId]), $data);
    }

    /** @param array<string, mixed> $data */
    public function update(string $id, array $data): Collection
    {
        return $this->save(Collection::query()->findOrFail($id), $data);
    }

    public function delete(string $id): void
    {
        Collection::query()->findOrFail($id)->delete();
    }

    /** @param array<string, mixed> $data */
    private function save(Collection $collection, array $data): Collection
    {
        try {
            return DB::transaction(function () use ($collection, $data): Collection {
                if (array_key_exists('name', $data)) {
                    $collection->name = trim((string) $data['name']);
                }
                if (array_key_exists('description', $data)) {
                    $collection->description = $data['description'] === null ? null : (string) $data['description'];
                }
                $collection->save();
                if (array_key_exists('product_ids', $data)) {
                    /** @var list<string> $ids */
                    $ids = array_values(array_map('strval', (array) $data['product_ids']));
                    $known = Product::query()->whereIn('id', $ids)->where('status', '<>', 'deleted')->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();
                    $missing = array_values(array_diff($ids, $known));
                    if ($missing !== []) {
                        throw Problem::invalid(['product_ids' => ['Some of these products are not in your catalogue.']]);
                    }
                    DB::table('commerce_collection_products')->where('collection_id', $collection->id)->delete();
                    $rows = [];
                    foreach ($ids as $i => $id) {
                        $rows[] = ['workspace_id' => $collection->workspace_id, 'collection_id' => $collection->id, 'product_id' => $id, 'position' => $i];
                    }
                    if ($rows !== []) {
                        DB::table('commerce_collection_products')->insert($rows);
                    }
                    $collection->touch();
                }

                return $collection;
            });
        } catch (UniqueConstraintViolationException) {
            throw Problem::invalid(['name' => ['Another collection already has this name.']]);
        }
    }
}
