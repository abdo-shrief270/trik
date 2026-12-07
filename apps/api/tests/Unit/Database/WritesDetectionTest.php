<?php

declare(strict_types=1);

use App\Support\Database\TrikPostgresConnection;

/*
 * A select() whose SQL writes or locks must run on the primary (ADR 0015). Guessing "write" when unsure is safe (the
 * primary answers every query); guessing "read" for a write is not (a replica refuses it, or locks the wrong server).
 */
it('sends SQL that writes or locks to the primary', function (string $sql): void {
    expect(TrikPostgresConnection::writes($sql))->toBeTrue();
})->with([
    'insert … returning' => ['insert into whatsapp_inbound_keys (a) values (?) on conflict do nothing returning a'],
    'update … returning' => ["  UPDATE orders_orders set status = 'x' returning id"],
    'delete … returning' => ['delete from t where id = ? returning id'],
    'merge' => ['merge into t using s on t.id = s.id when matched then update set a = 1'],
    'a CTE that writes' => ["with moved as (\n  update t set a = 1 returning id\n) select * from moved"],
    'for update' => ['select * from confirmation_runs where id = ? for update'],
    'for no key update' => ['select id from t for no key update skip locked'],
    'for share' => ['select id from t FOR SHARE'],
    'for key share' => ['select id from t for key share'],
    'advisory lock' => ['select pg_advisory_xact_lock(hashtextextended(?, 0))'],
    'try advisory lock' => ['select pg_try_advisory_lock(42)'],
    'nextval' => ["select nextval('orders_seq')"],
    'setval' => ["select setval('orders_seq', 10)"],
    'call' => ['call refresh_things()'],
]);

it('keeps plain reads on the replica', function (string $sql): void {
    expect(TrikPostgresConnection::writes($sql))->toBeFalse();
})->with([
    'a select' => ['select * from orders_orders where workspace_id = ?'],
    'updated_at and deleted_at columns' => ['select updated_at, deleted_at from t order by updated_at desc'],
    'a table named updates' => ['select * from updates'],
    'a read-only CTE' => ['with recent as (select id from t) select * from recent'],
    'exists' => ["select exists (select 1 from pg_extension where extname = 'pg_stat_statements')"],
    'an admin function' => ['select admin_pg_activity()'],
]);
