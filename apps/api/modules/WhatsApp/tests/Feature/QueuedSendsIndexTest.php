<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * The index on what waits to be sent (2026_12_31_002101) when the connection is lost in the middle of a build: PostgreSQL leaves an
 * index that is not valid, and Laravel sends the statement once more on a new connection.
 */
it('never takes a half-built index for a finished one, and builds it at the next run', function (): void {
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_31_002101_index_whatsapp_broadcast_sends_queued.php';
    $owner = DB::connection('owner'); // not in the test's transaction: an index can't be built concurrently in one
    $half = 'whatsapp_broadcast_sends_default_waiting_idx';
    $invalid = fn (): array => array_column($owner->select("select i.indexrelid::regclass::text as name from pg_index i where i.indexrelid::regclass::text like 'whatsapp_broadcast_sends%waiting_idx' and not i.indisvalid"), 'name');
    $lost = false;
    $owner->beforeExecuting(function (string $sql) use ($owner, $half, &$lost): void {
        if (! $lost && str_starts_with($sql, "create index concurrently \"{$half}\"")) {
            $lost = true;
            $owner->getPdo()->exec("create index \"{$half}\" on whatsapp_broadcast_sends_default (broadcast_id, id) where status = 'queued'");
            $owner->getPdo()->exec("update pg_index set indisvalid = false where indexrelid = '{$half}'::regclass");
        }
    });

    DB::usingConnection('owner', function () use ($migration, $invalid, $half): void {
        $migration->down();
        try {
            expect(fn () => $migration->up())->toThrow(QueryException::class, 'already exists')
                ->and($invalid())->toContain($half);
        } finally {
            $migration->up(); // also what puts the index back for the tests after this one
        }
    });

    expect($lost)->toBeTrue()->and($invalid())->toBe([])
        ->and($owner->scalar("select count(*) from pg_inherits where inhparent = 'whatsapp_broadcast_sends_waiting_idx'::regclass"))
        ->toBe($owner->scalar("select count(*) from pg_inherits where inhparent = 'whatsapp_broadcast_sends'::regclass"));
});
