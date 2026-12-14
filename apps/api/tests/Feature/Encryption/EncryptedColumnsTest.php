<?php

declare(strict_types=1);

use App\Support\Encryption\EncryptedAtRest;
use App\Support\Encryption\EncryptedColumns;
use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/*
 * APP_KEY rotation (#362) re-encrypts the columns listed in EncryptedColumns: one a model encrypts but the list misses
 * would become unreadable once the previous key is removed. Scans every model, like ShardHomesTest.
 */
it('lists every encrypted model column, and those models fail closed (EncryptedAtRest)', function (): void {
    $root = dirname(__DIR__, 3);
    $found = [];
    $withoutTrait = [];
    foreach (['modules', 'app'] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$dir}", FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = $file->getPathname();
            if (! str_ends_with($path, '.php') || str_contains($path, '/tests/') || str_contains($path, '/database/')) {
                continue;
            }
            $source = (string) file_get_contents($path);
            if (! str_contains($source, 'extends Model') && ! str_contains($source, 'extends Authenticatable')) {
                continue;
            }
            preg_match('/namespace ([^;]+);/', $source, $ns);
            $class = ($ns[1] ?? '').'\\'.basename($path, '.php');
            if (! class_exists($class) || ! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }
            $model = new $class;
            foreach ($model->getCasts() as $column => $cast) {
                if (is_string($cast) && (str_starts_with($cast, 'encrypted') || str_starts_with($cast, AsEncryptedArrayObject::class) || str_starts_with($cast, AsEncryptedCollection::class))) {
                    $found[$model->getTable()][$column] = $cast;
                    if (! isset(class_uses_recursive($class)[EncryptedAtRest::class])) {
                        $withoutTrait[] = $class;
                    }
                }
            }
        }
    }
    $sorted = function (array $tables): array {
        ksort($tables);

        return array_map(function (array $columns): array {
            ksort($columns);

            return $columns;
        }, $tables);
    };

    expect($sorted($found))->toBe($sorted(EncryptedColumns::all())) // add the column to App\Support\Encryption\EncryptedColumns
        ->and(array_values(array_unique($withoutTrait)))->toBe([]);
});

it('places every listed table and finds its columns in the schema', function (): void {
    foreach (EncryptedColumns::tables() as $table) {
        expect(EncryptedColumns::home($table))->not->toBeNull()
            ->and(Schema::hasColumns($table, [EncryptedColumns::primaryKey($table), ...EncryptedColumns::columns($table)]))->toBeTrue();
    }
});
