<?php

declare(strict_types=1);

use App\Support\Sharding\OnCatalog;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/*
 * Every table has one home (ADR 0015, config/shards.php): the catalog, or the workspaces' shards. A new table must be
 * placed in one of the lists, and a model must agree with its table's home, or its rows would land in the wrong
 * database once there are two.
 */
it('places every table in the schema in exactly one home', function (): void {
    $tables = collect(DB::select("select tablename from pg_tables where schemaname = 'public'"))
        ->pluck('tablename')
        ->reject(fn (string $t): bool => preg_match('/_(p\d{6}|default)$/', $t) === 1) // monthly partitions
        ->sort()->values()->all();
    $catalog = config('shards.catalog_tables');
    $shard = config('shards.shard_tables');

    expect(array_values(array_diff($tables, $catalog, $shard)))->toBe([]) // unplaced: add it to config/shards.php
        ->and(array_values(array_diff([...$catalog, ...$shard], $tables)))->toBe([]) // listed, but no such table
        ->and(array_values(array_intersect($catalog, $shard)))->toBe([])
        ->and(array_values(array_diff(config('shards.mirrored_tables'), $catalog)))->toBe([]);
});

it('pins catalog models to the catalog, and lets shard models follow the active workspace', function (): void {
    $root = dirname(__DIR__, 3);
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/modules', FilesystemIterator::SKIP_DOTS));
    $wrong = [];
    $checked = 0;

    foreach ($files as $file) {
        $path = $file->getPathname();
        if (! str_contains($path, '/src/Infrastructure/Models/') || ! str_ends_with($path, '.php')) {
            continue;
        }
        preg_match('/namespace ([^;]+);/', (string) file_get_contents($path), $ns);
        $class = $ns[1].'\\'.basename($path, '.php');
        if (! class_exists($class) || ! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
            continue;
        }
        $model = new $class;
        $traits = class_uses_recursive($class);
        $home = in_array($model->getTable(), config('shards.catalog_tables'), true) ? 'catalog'
            : (in_array($model->getTable(), config('shards.shard_tables'), true) ? 'shard' : 'unplaced');
        $checked++;

        $ok = match ($home) {
            'catalog' => isset($traits[OnCatalog::class]),
            'shard' => ! isset($traits[OnCatalog::class]) && isset($traits[BelongsToWorkspace::class]),
            default => false,
        };
        if (! $ok) {
            $wrong[] = "{$class} ({$model->getTable()}, {$home})";
        }
    }

    expect($checked)->toBeGreaterThan(25)->and($wrong)->toBe([]);
});
