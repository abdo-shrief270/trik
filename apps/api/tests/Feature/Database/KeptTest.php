<?php

declare(strict_types=1);

use App\Support\Database\Kept;
use App\Support\Database\TrikPostgresConnection;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Statements that keep their plan (App\Support\Database\Kept), and a session that is told its workspace only when that changed. On a connection of
 * its own: the tests' runs in a transaction, where a session promises nothing.
 */

beforeEach(function (): void {
    // the primary alone: with a replica, what a test asks about the session would be answered by the replica's
    config(['database.connections.kept' => array_diff_key(config('database.connections.'.DB::getDefaultConnection()), array_flip(['read', 'write', 'sticky']))]);
    $this->db = DB::connection('kept');
    assert($this->db instanceof TrikPostgresConnection);
    $this->prepared = fn (): array => array_column($this->db->select('select name, statement from pg_prepared_statements'), 'statement', 'name');
    $this->said = [];
    $this->db->listen(function ($query): void {
        if (str_contains($query->sql, 'set_config')) {
            $this->said[] = $query->bindings[1];
        }
    });
    $this->workspace = fn (): string => (string) $this->db->scalar("select current_setting('app.workspace_id', true)");
});
afterEach(fn () => DB::purge('kept'));

describe('a kept statement', function (): void {
    it('is prepared once, whatever its values; others are not prepared at all', function (): void {
        foreach ([1, 2, 3] as $n) {
            expect(Kept::select('select ?::int + 1 as n', [$n], $this->db)[0]->n)->toBe($n + 1)
                ->and($this->db->select('select ?::int + 2 as n', [$n])[0]->n)->toBe($n + 2);
        }
        expect(($this->prepared)())->toHaveCount(1)->each->toContain('+ 1');
    });

    it('takes lists as one value, whatever is in them', function (): void {
        $words = ['plain', 'a "quote"', 'back\\slash', 'a,comma {and} braces', '', 'null', 'عربي', "two\nlines", null];
        expect(Kept::select('select w from unnest(?::text[]) as u (w)', [Kept::array(["one\0two", 'three'])], $this->db))->toEqual([(object) ['w' => 'onetwo'], (object) ['w' => 'three']])->and(array_column(Kept::select('select w from unnest(?::text[]) with ordinality as u (w, n) order by n', [Kept::array($words)], $this->db), 'w'))->toBe($words)
            ->and(Kept::select('select w from unnest(?::text[]) as u (w)', [Kept::array([])], $this->db))->toBe([]);
    });

    it('says how many rows it changed', function (): void {
        $this->db->statement('create temporary table kept_rows (n int)');
        expect(Kept::affect('insert into kept_rows select * from generate_series(1, ?::int)', [3], $this->db))->toBe(3)
            ->and(Kept::affect('delete from kept_rows where n > ?', [1], $this->db))->toBe(2);
    });

    it('is prepared again when a migration changed what it returns', function (): void {
        $this->db->statement('create temporary table kept_rows (n int)');
        $this->db->statement('insert into kept_rows values (7)');
        $read = fn (): mixed => Kept::select('select n from kept_rows', [], $this->db)[0]->n;
        expect($read())->toBe(7);
        $this->db->statement('alter table kept_rows alter n type text');
        expect($read())->toBe('7');

        // in a transaction, with two statements that read the column: that try is lost, the next is good for both
        $both = fn (): array => [$read(), Kept::select('select max(n) as n from kept_rows', [], $this->db)[0]->n];
        $both();
        $this->db->statement('alter table kept_rows alter n type bigint using n::bigint');
        expect(fn () => $this->db->transaction($both))->toThrow(QueryException::class)
            ->and($this->db->transaction($both))->toBe([7, 7])
            ->and(($this->prepared)())->toHaveCount(2); // nothing is left behind in the session
    });

    it('is as good as new after an error in it', function (): void {
        $divide = fn (int $by): int => Kept::select('select 6 / ?::int as n', [$by], $this->db)[0]->n;
        expect($divide(2))->toBe(3)->and(fn () => $divide(0))->toThrow(QueryException::class)->and($divide(3))->toBe(2)
            ->and(($this->prepared)())->toHaveCount(1);
    });

    it('gets a new plan after half a minute, when the tables may look different', function (): void {
        Kept::select('select 1 as n', [], $this->db);
        $first = array_keys(($this->prepared)());
        Kept::select('select 1 as n', [], $this->db);
        expect(array_keys(($this->prepared)()))->toBe($first);
        (function (): void {
            foreach ($this->kept as $sql => $k) {
                $this->kept[$sql][1] -= 31_000_000_000;
            }
        })->call($this->db);
        Kept::select('select 1 as n', [], $this->db);
        expect(($this->prepared)())->toHaveCount(1)->and(array_keys(($this->prepared)()))->not->toBe($first);
    });

    it('has a plan of its own for each workspace when asked, and drops the ones used longest ago', function (): void {
        foreach (['a', 'b', 'a'] as $workspace) {
            Kept::selectFor($workspace, 'select 1 as n', [], $this->db);
        }
        expect(($this->prepared)())->toHaveCount(2);
        foreach (range(1, 120) as $i) {
            Kept::selectFor("shop {$i}", 'select 1 as n', [], $this->db);
            Kept::select('select 2 as n', [], $this->db); // used all the time: never dropped
        }
        $prepared = ($this->prepared)();
        expect($prepared)->toHaveCount(100)->and(array_keys($prepared, 'select 2 as n', true))->toHaveCount(1);
    });

    it('doesn\'t hold a closed session open, and works on the next one', function (): void {
        $pid = Kept::select('select pg_backend_pid() as pid', [], $this->db)[0]->pid;
        $this->db->disconnect();
        $gone = function () use ($pid): bool {
            DB::select('select pg_stat_clear_snapshot()'); // in the test's transaction every look repeats the first one, and that may come before the session is gone

            return DB::scalar('select count(*) from pg_stat_activity where pid = ?', [$pid]) === 0;
        };
        for ($i = 0; $i < 200 && ! $gone(); $i++) {
            usleep(10_000);
        }
        expect($gone())->toBeTrue();
        expect(Kept::select('select pg_backend_pid() as pid', [], $this->db)[0]->pid)->not->toBe($pid);
    });
});

describe('the session\'s workspace', function (): void {
    beforeEach(function (): void {
        [$this->a, $this->b] = [(string) Str::uuid7(), (string) Str::uuid7()];
        // what the context tells each connection that carries it
        $this->tell = function (string $id): void {
            $db = $this->db;
            (fn () => $this->applyBindings($db, $this->bindingsFor($id, [$id])))->call(app(TenantContext::class));
        };
    });

    it('is told once, and again when it changed', function (): void {
        ($this->tell)($this->a);
        ($this->tell)($this->a);
        expect($this->said)->toBe([$this->a])->and(($this->workspace)())->toBe($this->a);
        ($this->tell)($this->b);
        ($this->tell)($this->a);
        expect($this->said)->toBe([$this->a, $this->b, $this->a])->and(($this->workspace)())->toBe($this->a);
    });

    it('is told again after a transaction that set it, whether it was committed or rolled back', function (): void {
        ($this->tell)($this->a);
        rescue(fn () => $this->db->transaction(function (): void {
            ($this->tell)($this->b);
            expect(($this->workspace)())->toBe($this->b);

            throw new RuntimeException('no');
        }), report: false);
        expect(($this->workspace)())->toBe($this->a); // PostgreSQL took it back
        ($this->tell)($this->b);
        expect(($this->workspace)())->toBe($this->b)->and($this->said)->toBe([$this->a, $this->b, $this->b]);

        $this->db->transaction(fn () => ($this->tell)($this->a));
        ($this->tell)($this->a);
        expect(($this->workspace)())->toBe($this->a)->and($this->said)->toBe([$this->a, $this->b, $this->b, $this->a, $this->a]);
    });

    it('is told again when something went wrong while it was told', function (): void {
        ($this->tell)($this->a);
        $fails = true;
        $this->db->listen(function ($query) use (&$fails): void {
            if ($fails && str_contains($query->sql, 'set_config')) {
                throw new RuntimeException('a listener of the queries');
            }
        });
        // in a transaction the session stays (outside of one it is given up, and with it what is known about it)
        $this->db->transaction(function () use (&$fails): void {
            expect(fn () => ($this->tell)($this->b))->toThrow(RuntimeException::class)->and(($this->workspace)())->toBe($this->b);
            $fails = false;
            ($this->tell)($this->a); // not "it has that already"
            expect(($this->workspace)())->toBe($this->a);
        });
    });

    it('is told again to a session that opened while PostgreSQL was coming back', function (string $why): void {
        ($this->tell)($this->a);
        $door = (object) ['away' => 2, 'why' => $why];
        app()->bind('db.connector.pgsql', fn (): PostgresConnector => new class($door) extends PostgresConnector
        {
            public function __construct(private readonly stdClass $door) {}

            public function connect(array $config): PDO
            {
                return $this->door->away-- > 0 ? throw new PDOException('SQLSTATE[08006] [7] '.$this->door->why) : parent::connect($config);
            }
        });
        $this->db->disconnect(); // its session is gone
        expect(fn () => ($this->tell)($this->a))->toThrow(PDOException::class);
        for ($tries = 0; $door->away > 0; $tries++) {
            expect($tries)->toBeLessThan(5)->and(fn () => ($this->workspace)())->toThrow(PDOException::class);
        }
        expect(($this->workspace)())->toBe(''); // whoever asked next opened it, and nobody has told this one
        ($this->tell)($this->a);
        expect(($this->workspace)())->toBe($this->a);
    })->with([
        'connection to server failed: Connection refused', 'FATAL:  the database system is starting up', 'FATAL:  the database system is shutting down', 'FATAL:  the database system is in recovery mode',
    ]);

    it('is told each time where a replica reads: there are two sessions to keep in step', function (): void {
        $split = splitConnection('kept_split');
        try {
            $split->select('select 1');
            $split->nowHolds([TenantContext::SETTING, $this->a, TenantContext::READ_SETTING, $this->a]);
            expect($split->holds([TenantContext::SETTING, $this->a, TenantContext::READ_SETTING, $this->a]))->toBeFalse();
        } finally {
            DB::purge('kept_split');
        }
    });

    it('is told again to a new session, and to one that was only pretended to', function (): void {
        ($this->tell)($this->a);
        $this->db->disconnect();
        ($this->tell)($this->a);
        expect(($this->workspace)())->toBe($this->a);
        $this->db->pretend(fn () => ($this->tell)($this->b));
        expect(($this->workspace)())->toBe($this->a);
        ($this->tell)($this->b);
        expect(($this->workspace)())->toBe($this->b);
    });
});
