<?php

declare(strict_types=1);

use App\Support\Sharding\ShardDirectory;
use App\Support\Sharding\Shards;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Application\TombstoneKeyMissing;
use Modules\Contacts\Application\TombstoneKeys;
use Modules\Contacts\Domain\ConsentStatus;
use Modules\Contacts\Domain\TombstoneToken;

/*
 * Review follow-ups of the "do not message" tombstones (#588, #589): a new chat racing an erasure's commit, the re-key
 * command's set-based batches, and the message for a key that isn't base64. The first two need rows another session can
 * see: they are committed (through their own sessions, or the owner connections the command uses), fenced by a slug
 * prefix, and removed before and after.
 */

/** Removes the committed fixtures of these tests (workspaces cascade to their contacts, consents and tombstones). */
function tfuClear(string $prefix): void
{
    foreach (app(Shards::class)->ownerConnections() as $connection) {
        $db = DB::connection($connection);
        $db->table('workspaces')->whereIn('id', $db->table('workspaces')->where('slug', 'like', $prefix.'%')->pluck('id')->all())->delete();
        $db->table('workspaces_organizations')->where('name', $prefix)->delete();
    }
}

/** A committed workspace, on every database (the catalog and each shard keep a copy). */
function tfuWorkspace(string $prefix): string
{
    $ws = (string) Str::uuid7();
    $org = (string) Str::uuid7();
    foreach (app(Shards::class)->ownerConnections() as $connection) {
        DB::connection($connection)->table('workspaces_organizations')->insert(['id' => $org, 'name' => $prefix, 'created_at' => now(), 'updated_at' => now()]);
        DB::connection($connection)->table('workspaces')->insert(['id' => $ws, 'organization_id' => $org, 'name' => 'Follow-ups', 'slug' => $prefix.$ws, 'created_at' => now(), 'updated_at' => now()]);
    }

    return $ws;
}

/**
 * An autocommit session of an owner connection's database, outside Laravel's connections (and so outside any
 * transaction a test or an earlier test left open on them): what it writes is committed at once.
 */
function tfuPdo(string $connection): PDO
{
    $c = config("database.connections.{$connection}");
    $host = is_array($c['host']) ? $c['host'][0] : $c['host'];
    $pdo = new PDO("pgsql:host={$host};port={$c['port']};dbname={$c['database']}", (string) $c['username'], (string) $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("set lock_timeout = '20s'");

    return $pdo;
}

/**
 * The text of every index condition in a statement's plan, with sequential scans, hash and merge joins off: the columns
 * the statement can find through an index (a column compared with another type than its own is not among them).
 *
 * @param  array<int, mixed>  $bindings
 */
function tfuIndexCondNames(Connection $db, string $sql, array $bindings): string
{
    return (string) $db->transaction(function () use ($db, $sql, $bindings): string {
        $db->statement('set local enable_seqscan = off');
        $db->statement('set local enable_hashjoin = off');
        $db->statement('set local enable_mergejoin = off');
        $plan = (string) $db->selectOne('explain (format json) '.$sql, $bindings)->{'QUERY PLAN'};
        preg_match_all('/"(?:Index Cond|Recheck Cond)":\s*"([^"]*)"/', $plan, $m);

        return implode(' ', $m[1]);
    });
}

it('looks up the tombstones of a contact insert through the primary key, not by reading the workspace\'s (#588)', function (): void {
    // contacts_tombstone_hits() runs on every contact the webhook drain creates: its lookup must reach phone_hash
    // through the index (char(64) compared as text can't), whatever the size of the workspace's tombstones
    $src = (string) DB::selectOne("select prosrc from pg_proc where proname = 'contacts_tombstone_hits'")->prosrc;
    expect(preg_match('/return query\s+(select .+?);/is', $src, $m))->toBe(1);
    $query = str_replace('p_hashes', '?::text[]', $m[1]);
    $ws = ownerWithWorkspace()['workspace'];

    $conds = inWs($ws, fn () => tfuIndexCondNames(shardOf($ws), $query, ['{'.str_repeat('a', 64).'}']));
    expect($conds)->toContain('phone_hash');
});

it('gives the opt-out back to a contact a new chat creates while an erasure of that number commits (#588)', function (): void {
    // The fixtures are committed through sessions of their own (tfuPdo), fenced by a slug prefix and removed before and
    // after; every wait is bounded (lock timeouts, a read timeout), so a regression fails instead of hanging.
    $prefix = 'tomb-race-';
    $clear = function () use ($prefix): void {
        foreach (app(Shards::class)->ownerConnections() as $connection) {
            $pdo = tfuPdo($connection);
            $pdo->prepare('delete from workspaces where slug like ?')->execute([$prefix.'%']);
            $pdo->prepare('delete from workspaces_organizations where name = ?')->execute([$prefix]);
        }
    };
    $clear();
    // removed once the test's transaction is rolled back: the contact this test writes (uncommitted, in that
    // transaction) holds a key-share lock on the workspace row, so deleting it any earlier would wait for this test
    (fn () => $this->beforeApplicationDestroyed($clear))->call($this);
    $ws = (string) Str::uuid7();
    $org = (string) Str::uuid7();
    foreach (app(Shards::class)->ownerConnections() as $connection) {
        $pdo = tfuPdo($connection);
        $pdo->prepare('insert into workspaces_organizations (id, name, created_at, updated_at) values (?, ?, now(), now())')->execute([$org, $prefix]);
        $pdo->prepare('insert into workspaces (id, organization_id, name, slug, created_at, updated_at) values (?, ?, ?, ?, now(), now())')->execute([$ws, $org, 'Follow-ups', $prefix.$ws]);
    }
    $phone = '201055556666';
    $owner = app(Shards::class)->owner(app(ShardDirectory::class)->of($ws));
    $process = null;
    $pipes = [];
    try {
        tfuPdo($owner)->prepare('insert into contacts_contacts (id, workspace_id, phone, name, created_at, updated_at) values (?, ?, ?, ?, now(), now())')
            ->execute([(string) Str::uuid7(), $ws, $phone, 'Mona']);
        $hash = TombstoneToken::seal($ws, $phone, TombstoneKeys::current());

        // Another session plays the erasure: the contact locked and deleted, its tombstone written, then a commit a
        // few seconds later. The new chat's insert runs meanwhile: it waits for the erasure and creates the contact again.
        $config = config("database.connections.{$owner}");
        $host = is_array($config['host']) ? $config['host'][0] : $config['host'];
        $erasure = <<<'PHP'
            $pdo = new PDO(getenv('TFU_DSN'), getenv('TFU_USER'), getenv('TFU_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec("set lock_timeout = '20s'");
            $pdo->beginTransaction();
            $pdo->prepare('select id from contacts_contacts where workspace_id = ? and phone = ? for update')->execute([getenv('TFU_WS'), getenv('TFU_PHONE')]);
            $pdo->prepare('delete from contacts_contacts where workspace_id = ? and phone = ?')->execute([getenv('TFU_WS'), getenv('TFU_PHONE')]);
            $pdo->prepare("insert into contacts_optout_tombstones (workspace_id, phone_hash, channel, purpose, source, opted_out_on) values (?, ?, 'whatsapp', 'marketing', 'stop_word', current_date)")
                ->execute([getenv('TFU_WS'), getenv('TFU_HASH')]);
            echo "locked\n";
            sleep(3);
            $pdo->commit();
            echo "committed\n";
            PHP;
        $process = proc_open([PHP_BINARY, '-r', $erasure], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [
            'TFU_DSN' => "pgsql:host={$host};port={$config['port']};dbname={$config['database']}",
            'TFU_USER' => (string) $config['username'], 'TFU_PASSWORD' => (string) $config['password'],
            'TFU_WS' => $ws, 'TFU_PHONE' => $phone, 'TFU_HASH' => $hash,
        ]);
        expect($process)->not->toBeFalse();
        fclose($pipes[0]);
        stream_set_timeout($pipes[1], 30);
        $line = fgets($pipes[1]);
        expect($line)->toBe("locked\n", 'the erasure session: '.stream_get_contents($pipes[2]));

        shardOf($ws)->statement("set local lock_timeout = '20s'");
        $id = inWs($ws, fn () => app(ContactDirectory::class)->resolve([$phone => 'Mona'])[$phone]);

        expect(fgets($pipes[1]))->toBe("committed\n");

        // created again (the erasure deleted the old row), and opted out as the tombstone says
        expect(inWs($ws, fn () => DB::table('contacts_contacts')->where('phone', $phone)->value('id')))->toBe($id)
            ->and(inWs($ws, fn () => app(ContactConsents::class)->current($id))['marketing']->status)->toBe(ConsentStatus::Revoked);
    } finally {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
});

it('re-keys a batch of tombstones with one insert and one delete, not two statements per row (#589)', function (): void {
    $prefix = 'tomb-setrekey-';
    tfuClear($prefix);
    $ws = tfuWorkspace($prefix);
    try {
        $old = 'base64:'.base64_encode(random_bytes(32));
        $new = 'base64:'.base64_encode(random_bytes(32));
        config(['contacts.tombstones.key' => $old]);
        $kOld = TombstoneKeys::current();
        config(['contacts.tombstones.key' => $new, 'contacts.tombstones.previous_keys' => [$old]]);
        $kNew = TombstoneKeys::current();
        $phones = ['201011110001', '201011110002', '201011110003', '201011110004', '201011110005'];
        $owners = app(Shards::class)->shardOwners();
        foreach ($owners as $connection) {
            DB::connection($connection)->table('contacts_optout_tombstones')->insert(array_map(fn (string $p): array => [
                'workspace_id' => $ws, 'phone_hash' => TombstoneToken::seal($ws, $p, $kOld), 'channel' => 'whatsapp', 'purpose' => 'marketing',
                'source' => 'stop_word', 'opted_out_on' => '2026-12-10',
            ], $phones));
        }

        $writes = 0;
        $deletes = [];
        DB::listen(function (QueryExecuted $q) use (&$writes, &$deletes): void {
            if (preg_match('/^\s*(insert into|delete from)\s+"?contacts_optout_tombstones"?/i', $q->sql) === 1) {
                $writes++;
            }
            if (preg_match('/^\s*delete from\s+"?contacts_optout_tombstones"?/i', $q->sql) === 1) {
                $deletes[] = [$q->connectionName, $q->sql, $q->bindings];
            }
        });
        expect(Artisan::call('trik:tombstones:rekey'))->toBe(0);

        // one batch per shard database: an insert and a delete each (it was ten statements for five rows)
        expect($writes)->toBe(2 * count($owners));
        foreach ($owners as $connection) {
            $hashes = DB::connection($connection)->table('contacts_optout_tombstones')->where('workspace_id', $ws)->orderBy('phone_hash')->pluck('phone_hash')->all();
            $expected = array_map(fn (string $p): string => TombstoneToken::seal($ws, $p, $kNew), $phones);
            sort($expected);
            expect($hashes)->toBe($expected, "shard {$connection}");
        }
        // the batch's delete finds each row through the primary key (phone_hash compared as char(64), as the column;
        // compared as text it read the whole table once per batch)
        expect($deletes)->not->toBeEmpty();
        foreach ($deletes as [$connection, $sql, $bindings]) {
            expect(tfuIndexCondNames(DB::connection($connection), $sql, $bindings))->toContain('phone_hash');
        }
        // each moved row keeps its day and source
        expect(DB::connection($owners[0])->table('contacts_optout_tombstones')->where('workspace_id', $ws)->distinct()->pluck('opted_out_on')->map(fn ($d): string => substr((string) $d, 0, 10))->all())
            ->toBe(['2026-12-10']);
    } finally {
        tfuClear($prefix);
    }
});

it('says a TOMBSTONE_KEY that is not base64 is not base64, not that it is too short (#589)', function (): void {
    config(['contacts.tombstones.key' => 'base64:not*valid*base64!!']);
    expect(fn () => TombstoneKeys::current())->toThrow(TombstoneKeyMissing::class, 'not valid base64')
        ->and(TombstoneKeys::status())->key_usable->toBeFalse()->key_error->toBe('not-base64');

    config(['contacts.tombstones.key' => 'base64:'.base64_encode('sixteen-bytes!!!')]);
    expect(fn () => TombstoneKeys::current())->toThrow(TombstoneKeyMissing::class, 'shorter than 32 bytes')
        ->and(TombstoneKeys::status())->key_error->toBe('too-short');

    // a previous key that isn't base64 is skipped and counted, like a short one
    config(['contacts.tombstones.key' => 'base64:'.base64_encode(random_bytes(32)), 'contacts.tombstones.previous_keys' => ['base64:%%%']]);
    expect(TombstoneKeys::previous())->toBe([])
        ->and(TombstoneKeys::status())->previous_invalid->toBe(1)->key_error->toBeNull();
});
