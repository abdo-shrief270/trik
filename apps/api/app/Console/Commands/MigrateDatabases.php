<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Sharding\Shards;
use Illuminate\Console\Command;

/**
 * Migrates every database (ADR 0015): the catalog, then each shard, as their owners. Every database has the same
 * schema (a table's rows live in its home: config/shards.php). One database: exactly `migrate --database=owner`.
 * Stops at the first failure: the databases already migrated stay migrated (migrations keep the previous release
 * working), and the next run continues from there.
 */
final class MigrateDatabases extends Command
{
    protected $signature = 'trik:migrate {--force : Run in production} {--pretend : Print the SQL instead of running it}';

    protected $description = 'Run the migrations on the catalog and on every shard';

    public function handle(Shards $shards): int
    {
        foreach ($shards->ownerConnections() as $connection) {
            $this->components->info("Migrating {$connection}");
            $code = $this->call('migrate', [
                '--database' => $connection,
                '--force' => (bool) $this->option('force'),
                '--pretend' => (bool) $this->option('pretend'),
                '--no-interaction' => true,
            ]);
            if ($code !== self::SUCCESS) {
                $this->components->error("Migrations failed on {$connection}: the remaining databases were not migrated.");

                return $code;
            }
        }

        return self::SUCCESS;
    }
}
