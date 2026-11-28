<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure;

use Illuminate\Support\Facades\DB;

/**
 * Keeps the platform audit log append-only for the app role (ADR 0013 §7). Default privileges give `trik_app`
 * update and delete on every new table, partitions included, so this runs after every partition is created
 * (migration, `platform:maintain`): select and insert only, on the parent and on each partition.
 */
final class AuditLockdown
{
    public static function apply(?string $connection = null): void
    {
        $role = (string) config('database.connections.pgsql.role', 'trik_app');
        if ($role === '' || preg_match('/^[a-z_][a-z0-9_]*$/', $role) !== 1) {
            return;
        }

        $db = DB::connection($connection);
        $tables = $db->select("select c.relname from pg_class c join pg_namespace n on n.oid = c.relnamespace
            where n.nspname = 'public' and c.relkind in ('r', 'p') and (c.relname = 'platform_audit_events' or c.relname like 'platform\\_audit\\_events\\_%')");

        foreach ($tables as $t) {
            $name = (string) $t->relname;
            $db->statement("revoke update, delete, truncate on \"{$name}\" from \"{$role}\"");
            $db->statement("grant select, insert on \"{$name}\" to \"{$role}\"");
        }
    }
}
