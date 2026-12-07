<?php

declare(strict_types=1);

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Against a real synchronous replica (ADR 0015): the CI replica job and `make replica-test` set DB_READ_HOST. Skipped
 * otherwise. Fixtures are committed (the replica only ever sees committed data) and removed afterwards.
 */
beforeEach(function (): void {
    if (! hasRealReplica()) {
        $this->markTestSkipped('No read replica configured (DB_READ_HOST).');
    }
    $this->default = DB::getDefaultConnection();
});

afterEach(function (): void {
    if (isset($this->default)) {
        app(TenantContext::class)->forget();
        DB::setDefaultConnection($this->default);
        DB::purge('split');
        DB::purge('owner_split');
    }
});

it('reads from a hot standby, and writes to the primary', function (): void {
    $c = splitConnection('split');

    expect($c->selectOne('select pg_is_in_recovery() as standby')->standby)->toBeTrue()
        ->and($c->selectFromWriteConnection('select pg_is_in_recovery() as standby')[0]->standby)->toBeFalse();
});

it('never reads a stale row: every committed write is on the replica when the commit returns', function (): void {
    $c = splitConnection('owner_split', 'owner'); // the table owner: may create the scratch table
    $c->statement('create table if not exists replica_probe (id bigint primary key, v text not null)');
    $c->statement('truncate replica_probe');

    $stale = 0;
    try {
        for ($i = 1; $i <= 500; $i++) {
            $v = bin2hex(random_bytes(4));
            $c->insert('insert into replica_probe (id, v) values (?, ?)', [$i, $v]);   // primary, committed
            $c->update('update replica_probe set v = ? where id = ?', [$v.'!', $i]);  // and changed again
            $seen = $c->selectOne('select v from replica_probe where id = ?', [$i]);   // replica, immediately
            $stale += ($seen?->v === $v.'!') ? 0 : 1;
        }
        expect($c->selectOne('select pg_is_in_recovery() as standby')->standby)->toBeTrue()
            ->and($stale)->toBe(0);
    } finally {
        $c->statement('drop table if exists replica_probe');
    }
});

it('applies row-level security on the replica: one workspace sees only its rows', function (): void {
    $o = DB::connection('owner');
    $ids = ['org' => (string) Str::uuid7(), 'a' => (string) Str::uuid7(), 'b' => (string) Str::uuid7()];
    $o->table('workspaces_organizations')->insert(['id' => $ids['org'], 'name' => 'Replica', 'created_at' => now(), 'updated_at' => now()]);
    foreach (['a', 'b'] as $k) {
        $o->table('workspaces')->insert(['id' => $ids[$k], 'organization_id' => $ids['org'], 'name' => "Replica {$k}", 'slug' => 'replica-'.$ids[$k], 'created_at' => now(), 'updated_at' => now()]);
        $o->table('contacts_contacts')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $ids[$k], 'phone' => '20101234567'.($k === 'a' ? '1' : '2'), 'created_at' => now(), 'updated_at' => now()]);
    }

    try {
        $c = splitConnection('split');
        DB::setDefaultConnection('split');
        $ctx = app(TenantContext::class);
        $count = fn (): object => $c->selectOne('select count(*) as n, bool_and(workspace_id = ?::uuid) as mine, pg_is_in_recovery() as standby from contacts_contacts', [$ids['a']]);

        expect($count()->n)->toBe(0); // no workspace: nothing

        $ctx->set($ids['a']);
        $a = $count();
        expect([$a->n, $a->mine, $a->standby])->toBe([1, true, true]);

        $ctx->runReadOnly([$ids['a'], $ids['b']], fn () => expect($c->selectOne('select count(*) as n from contacts_contacts')->n)->toBe(2));
    } finally {
        $o->table('workspaces')->whereIn('id', [$ids['a'], $ids['b']])->delete(); // cascades
        $o->table('workspaces_organizations')->where('id', $ids['org'])->delete();
    }
});
