<?php

declare(strict_types=1);

use App\Support\Database\TrikPostgresConnection;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Read/write routing (ADR 0015) on a connection with its own read connection: a real replica in the replica CI job,
 * a second session on the same server otherwise. The tenant settings row-level security reads must reach the read
 * connection too, or every replica read would see nothing.
 */
beforeEach(function (): void {
    $this->default = DB::getDefaultConnection();
    $this->split = splitConnection('split');
});

afterEach(function (): void {
    app(TenantContext::class)->forget();
    DB::setDefaultConnection($this->default);
    DB::purge('split');
});

it('uses its own connection for reads', function (): void {
    expect($this->split)->toBeInstanceOf(TrikPostgresConnection::class)
        ->and($this->split->hasReadReplica())->toBeTrue()
        ->and($this->split->selectOne('select pg_backend_pid() as pid')->pid)
        ->not->toBe($this->split->selectFromWriteConnection('select pg_backend_pid() as pid')[0]->pid)
        ->and($this->split->selectOne('select current_user as u')->u)->toBe('trik_app'); // the restricted role there too
});

it('routes plain selects to the replica, and writes and locks to the primary', function (): void {
    $types = [];
    DB::listen(function (QueryExecuted $q) use (&$types): void {
        if ($q->connectionName === 'split') {
            $types[] = $q->readWriteType;
        }
    });

    // a temporary table exists only in the primary's session: a write sent to the replica would fail, not only miscount
    $this->split->statement('create temporary table rw_probe (id int primary key, n int)');
    $this->split->select('select 1');
    $this->split->select('insert into rw_probe (id, n) values (1, 0) returning id');
    $this->split->select('with c as (update rw_probe set n = n + 1 returning n) select n from c');
    $this->split->select('select pg_advisory_lock(424242)');
    $this->split->select('select pg_advisory_unlock(424242)');
    $this->split->select('select n from rw_probe where id = 1 for update');

    expect($types)->toBe(['write', 'read', 'write', 'write', 'write', 'write', 'write']);
});

it('keeps every query of a transaction on the primary', function (): void {
    $writer = $this->split->selectFromWriteConnection('select pg_backend_pid() as pid')[0]->pid;

    $inside = $this->split->transaction(fn () => $this->split->selectOne('select pg_backend_pid() as pid')->pid);

    expect($inside)->toBe($writer);
});

it('gives the read connection the active workspace, whenever it opens and whenever it changes', function (): void {
    DB::setDefaultConnection('split');
    if (secondShardIsConfigured()) {
        config(['shards.shards.1.app' => 'split']); // two shards: the active workspace's shard (1: unknown ids) carries the settings
    }
    $ctx = app(TenantContext::class);
    [$a, $b, $c] = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
    $settings = fn (): array => (array) $this->split->selectOne("select current_setting('app.workspace_id', true) as id, current_setting('app.workspace_ids', true) as ids");

    // set before the read connection exists: it gets the settings when it opens
    $ctx->set($a);
    expect($settings())->toBe(['id' => $a, 'ids' => $a]);

    // changed while it is open
    $ctx->set($b);
    expect($settings())->toBe(['id' => $b, 'ids' => $b]);

    // read-only across workspaces (organization views)
    $ctx->runReadOnly([$b, $c], fn () => expect($settings())->toBe(['id' => '', 'ids' => "{$b},{$c}"]));
    expect($settings())->toBe(['id' => $b, 'ids' => $b]);

    // cleared
    $ctx->forget();
    expect($settings())->toBe(['id' => '', 'ids' => '']);
});

it('gives a reconnected read connection the active workspace', function (): void {
    DB::setDefaultConnection('split');
    if (secondShardIsConfigured()) {
        config(['shards.shards.1.app' => 'split']); // two shards: the active workspace's shard (1: unknown ids) carries the settings
    }
    $ws = (string) Str::uuid7();
    app(TenantContext::class)->set($ws);
    $this->split->select('select 1'); // opens the read connection

    DB::reconnect('split');

    expect($this->split->selectOne("select current_setting('app.workspace_ids', true) as ids")->ids)->toBe($ws);
});
