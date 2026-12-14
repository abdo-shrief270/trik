<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Encryption\EncryptedColumns;
use App\Support\Sharding\Shards;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Connection;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;

/**
 * APP_KEY rotation (#362, docs/runbooks/app-key-rotation.md): rewrites every encrypted column (EncryptedColumns) that
 * APP_KEY alone can't decrypt but one of APP_PREVIOUS_KEYS can, so the previous key can then be removed.
 *
 *  - Owner connections, query builder only (no Eloquent events, no `updated_at` change): the catalog's tables on the
 *    catalog, the shard tables on each shard's database (ADR 0015).
 *  - Keyset batches by primary key; each batch is one transaction on its database. A value is written only if its
 *    column still holds the ciphertext that was read (compare-and-set, column by column), so a concurrent write by
 *    the app is never undone, and one to another column of the row doesn't leave this one on the old key.
 *  - Idempotent and resumable: a value APP_KEY already decrypts is left alone, so a second run changes nothing and a
 *    killed run is finished by running it again.
 *  - A value no key decrypts is reported (table, column, id), left as it is, and the command exits non-zero.
 *  - Prints counts and ids only, never a value (decrypted or not).
 */
final class ReencryptSecrets extends Command
{
    protected $signature = 'trik:keys:reencrypt
        {--batch=500 : Rows per batch (one transaction each)}
        {--dry-run : Count what would change; write nothing}
        {--shard=* : Only these databases: "catalog" and/or shard ids (default: all)}
        {--table=* : Only these tables (default: every table in EncryptedColumns)}';

    protected $description = 'Re-encrypt encrypted columns written with a previous APP_KEY (APP_PREVIOUS_KEYS) with APP_KEY';

    /** How many unreadable values are listed one by one (all of them are counted). */
    private const LISTED = 200;

    public function handle(Shards $shards): int
    {
        $batch = filter_var($this->option('batch'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
        if ($batch === false) {
            $this->components->error('--batch must be a number from 1 to 10000.');

            return self::INVALID;
        }
        $targets = $this->targets($shards);
        if ($targets === null) {
            return self::INVALID;
        }

        /** @var Encrypter $keyring APP_KEY, then APP_PREVIOUS_KEYS */
        $keyring = app('encrypter');
        $current = new Encrypter($keyring->getKey(), (string) config('app.cipher'));
        $dry = (bool) $this->option('dry-run');
        if ($keyring->getPreviousKeys() === []) {
            $this->components->warn('APP_PREVIOUS_KEYS is empty: nothing can be re-encrypted, only checked against APP_KEY.');
        }

        $rows = [];
        $unreadable = [];
        $lost = 0;
        foreach ($targets as [$connection, $table]) {
            $counts = $this->reencrypt(DB::connection($connection), $table, $batch, $dry, $current, $keyring, $unreadable);
            $rows[] = [$connection, $table, $counts['values'], $counts['current'], $counts['rotated'], $counts['changed'], $counts['unreadable']];
            $lost += $counts['unreadable'];
        }

        $this->table(['Database', 'Table', 'Values', 'Already current', $dry ? 'Would re-encrypt' : 'Re-encrypted', 'Changed meanwhile', 'Unreadable'], $rows);

        if ($lost > 0) {
            $this->components->error("{$lost} value(s) no key can decrypt: left as they are.");
            foreach ($unreadable as $where) {
                $this->line("  {$where}");
            }
            if ($lost > count($unreadable)) {
                $this->line('  … and '.($lost - count($unreadable)).' more');
            }

            return self::FAILURE;
        }

        $this->components->info($dry ? 'Dry run: nothing was written.' : 'Every encrypted value now reads with APP_KEY alone (values changed meanwhile were written with it).');

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $unreadable  "<connection> <table>.<column> <id>", appended to (the first LISTED only)
     * @return array{values: int, current: int, rotated: int, changed: int, unreadable: int}
     */
    private function reencrypt(Connection $db, string $table, int $batch, bool $dry, Encrypter $current, Encrypter $keyring, array &$unreadable): array
    {
        $pk = EncryptedColumns::primaryKey($table);
        $columns = EncryptedColumns::columns($table);
        $counts = ['values' => 0, 'current' => 0, 'rotated' => 0, 'changed' => 0, 'unreadable' => 0];
        $after = null;

        do {
            $page = $db->table($table)
                ->select([$pk, ...$columns])
                ->where(function ($q) use ($columns): void {
                    foreach ($columns as $column) {
                        $q->orWhereNotNull($column);
                    }
                })
                ->when($after !== null, fn ($q) => $q->where($pk, '>', $after))
                ->orderBy($pk)
                ->limit($batch)
                ->get();

            $writes = []; // id => [column => [read, rewritten]]
            foreach ($page as $row) {
                $id = (string) $row->{$pk};
                foreach ($columns as $column) {
                    $value = $row->{$column};
                    if ($value === null) {
                        continue;
                    }
                    $counts['values']++;
                    if ($this->decrypts($current, (string) $value) !== null) {
                        $counts['current']++;

                        continue;
                    }
                    $plain = $this->decrypts($keyring, (string) $value);
                    if ($plain === null) {
                        $counts['unreadable']++;
                        if (count($unreadable) < self::LISTED) {
                            $unreadable[] = "{$db->getName()} {$table}.{$column} {$id}";
                        }

                        continue;
                    }
                    $writes[$id][$column] = [(string) $value, $current->encrypt($plain, false)];
                }
            }

            if ($dry) {
                $counts['rotated'] += array_sum(array_map('count', $writes));
            } elseif ($writes !== []) {
                $db->transaction(function () use ($db, $table, $pk, $writes, &$counts): void {
                    foreach ($writes as $id => $values) {
                        // column by column: the app writing another column of the row meanwhile (e.g. new recovery
                        // codes) must not hold back this one, which would stay on the old key
                        foreach ($values as $column => [$read, $rewritten]) {
                            $updated = $db->table($table)->where($pk, $id)->where($column, $read)->update([$column => $rewritten]);
                            $counts[$updated === 1 ? 'rotated' : 'changed']++;
                        }
                    }
                });
            }

            $after = $page->isEmpty() ? null : (string) $page->last()->{$pk};
        } while ($page->count() === $batch);

        return $counts;
    }

    private function decrypts(Encrypter $encrypter, string $value): ?string
    {
        try {
            $plain = $encrypter->decrypt($value, false);

            return is_string($plain) ? $plain : null;
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * The (connection, table) pairs to visit, each table on its home's databases.
     *
     * @return list<array{0: string, 1: string}>|null null when an option is wrong
     */
    private function targets(Shards $shards): ?array
    {
        /** @var list<string> $tables */
        $tables = (array) $this->option('table');
        /** @var list<string> $only */
        $only = (array) $this->option('shard');

        if (($unknown = array_diff($tables, EncryptedColumns::tables())) !== []) {
            $this->components->error('Not an encrypted table: '.implode(', ', $unknown).'. Known: '.implode(', ', EncryptedColumns::tables()).'.');

            return null;
        }
        foreach ($only as $shard) {
            if ($shard !== 'catalog' && ! (ctype_digit($shard) && $shards->exists((int) $shard))) {
                $this->components->error("Unknown --shard {$shard}: \"catalog\" or one of the shard ids (".implode(', ', $shards->ids()).').');

                return null;
            }
        }

        $catalog = $only === [] || in_array('catalog', $only, true) ? [$shards->catalogOwner()] : [];
        $ids = $only === [] ? $shards->ids() : array_map('intval', array_filter($only, 'ctype_digit'));
        $shardOwners = array_values(array_unique(array_map($shards->owner(...), $ids)));

        $targets = [];
        foreach ($tables === [] ? EncryptedColumns::tables() : $tables as $table) {
            $home = EncryptedColumns::home($table);
            if ($home === null) {
                $this->components->error("{$table} has no home in config/shards.php.");

                return null;
            }
            foreach ($home === 'catalog' ? $catalog : $shardOwners as $connection) {
                $targets[] = [$connection, $table];
            }
        }

        return $targets;
    }
}
