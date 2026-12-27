<?php

declare(strict_types=1);

use App\Support\Tenancy\StartWithoutWorkspace;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Laravel\Octane\Events\RequestReceived;

/*
 * PostgreSQL goes away or starts again while a workspace is active, and whoever works in it goes on (a job that tries again, a loop that
 * catches): the next session has to have the workspace too. Without it row-level security lets its reads find nothing and its writes match no
 * row, and nothing says so. On a connection of its own, outside the test's transaction.
 */
beforeEach(function (): void {
    $this->ws = (string) Str::uuid7();
    // two shards: the active workspace's (1: unknown ids) carries the settings
    $this->first = config('shards.shards.1.app');
    secondShardIsConfigured() && config(['shards.shards.1.app' => 'away']);
    $this->default = DB::getDefaultConnection();
    $this->connect = function (array $more = []): Connection {
        config(['database.connections.away' => [...array_diff_key(config('database.connections.pgsql'), ['read' => 1, 'write' => 1, 'sticky' => 1]), ...$more]]);
        DB::purge('away');
        DB::setDefaultConnection('away');

        return DB::connection('away');
    };
    $this->has = fn (Connection $c): ?string => $c->scalar("select current_setting('app.workspace_id', true)");
    $this->proxy = null;
});
afterEach(function (): void {
    $this->proxy === null || proc_terminate($this->proxy, SIGKILL);
    DB::setDefaultConnection($this->default);
    config(['shards.shards.1.app' => $this->first]); // RefreshDatabase ends its transactions on the shards that are configured now
    DB::purge('away');
    app(TenantContext::class)->forget();
});

const STARTING = 'SQLSTATE[08006] [7] connection to server failed: FATAL:  the database system is starting up';

it('gives the workspace to the session that is opened once the database is back', function (): void {
    $proxy = function (string $port = '0'): string {
        $process = proc_open([PHP_BINARY, base_path('tests/Fixtures/db-proxy.php'), config('database.connections.pgsql.host').':'.config('database.connections.pgsql.port'), $port], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        expect($process)->not->toBeFalse();
        $this->proxy = $process;

        return trim((string) strrchr(trim((string) fgets($pipes[1])), ':'), ':');
    };
    $port = $proxy();
    $c = ($this->connect)(['host' => '127.0.0.1', 'port' => $port]);
    inWs($this->ws, function () use ($c, $proxy, $port): void {
        expect(($this->has)($c))->toBe($this->ws);
        proc_terminate($this->proxy, SIGKILL);
        proc_close($this->proxy);
        expect(fn () => $c->select('select 1'))->toThrow(QueryException::class);
        $proxy($port);
        expect(($this->has)($c))->toBe($this->ws);
    });
});

it('leaves no workspace active when it couldn\'t be set, and the next one gets its session', function (): void {
    $c = ($this->connect)();
    $open = $c->getRawPdo();
    $c->setPdo(fn (): PDO => throw new PDOException(STARTING)); // not one of the errors after which Laravel connects again
    expect(fn () => app(TenantContext::class)->set($this->ws))->toThrow(QueryException::class);
    $c->getRawPdo() === null || $c->setPdo($open);
    expect(app(TenantContext::class)->isActive())->toBeFalse()->and((string) ($this->has)($c))->toBe('');
    inWs($this->ws, fn () => expect(($this->has)($c))->toBe($this->ws));
});

it('gives it to a connection whose first session failed on the way back', function (): void {
    $c = ($this->connect)();
    $open = $c->getRawPdo();
    app(TenantContext::class)->set($this->ws);
    expect(fn () => inWs((string) Str::uuid7(), function () use ($c): void {
        $c->setPdo(fn (): PDO => throw new PDOException(STARTING));
    }))->toThrow(QueryException::class);
    $c->getRawPdo() === null || $c->setPdo($open);
    expect(app(TenantContext::class)->id())->toBe($this->ws)->and(($this->has)($c))->toBe($this->ws);
});

it('gives it to a replica\'s session, or that session isn\'t used', function (): void {
    $c = splitConnection('away');
    DB::setDefaultConnection('away');
    inWs($this->ws, function () use ($c): void {
        ($this->has)($c);
        $config = config('database.connections.pgsql');
        $c->setReadPdo(fn (): PDO => new class("pgsql:host={$config['host']};port={$config['port']};dbname={$config['database']}", $config['username'], $config['password']) extends PDO
        {
            private int $away = 1;

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                return $this->away-- > 0 ? throw new PDOException(STARTING) : parent::prepare($query, $options);
            }
        });
        expect(fn () => ($this->has)($c))->toThrow(PDOException::class)->and(($this->has)($c))->toBe($this->ws);
    });
});

it('tells the other databases also when one is away', function (): void {
    $c = ($this->connect)();
    $catalog = DB::connection($this->default);
    $away = 0;
    $c->beforeExecuting(function (string $sql) use (&$away): void {
        if (str_contains($sql, 'set_config') && $away-- > 0) {
            throw new RuntimeException(STARTING);
        }
    });
    inWs($this->ws, function () use ($c, $catalog, &$away): void {
        expect(function () use (&$away): void {
            inWs((string) Str::uuid7(), function () use (&$away): void {
                $away = 1; // on the way back
            });
        })->toThrow(RuntimeException::class)
            ->and(($this->has)($catalog))->toBe($this->ws)->and(($this->has)($c))->toBe($this->ws);
    });
});

it('goes back to the workspace that was active when another one couldn\'t be set', function (): void {
    $other = (string) Str::uuid7();
    $away = 0;
    DB::beforeExecuting(function (string $sql) use (&$away): void {
        if (str_contains($sql, 'set_config') && $away-- > 0) {
            throw new RuntimeException(STARTING);
        }
    });
    inWs($this->ws, function () use ($other, &$away): void {
        foreach ([fn () => inWs($other, fn (): bool => true), fn () => app(TenantContext::class)->runReadOnly([$other], fn (): bool => true)] as $try) {
            $away = 1;
            expect($try)->toThrow(RuntimeException::class)->and(app(TenantContext::class)->id())->toBe($this->ws);
        }
    });
    expect(app(TenantContext::class)->id())->toBeNull();
});

it('brings a replica\'s session back, too, after an error in a transaction', function (): void {
    $c = splitConnection('away');
    DB::setDefaultConnection('away');
    inWs($this->ws, function () use ($c): void {
        ($this->has)($c);
        expect(fn () => $c->transaction(fn () => inWs((string) Str::uuid7(), fn () => $c->statement('select 1/0'))))->toThrow(QueryException::class)
            ->and(($this->has)($c))->toBe($this->ws)
            ->and($c->selectOne("select current_setting('app.workspace_id', true) as w", [], false)->w)->toBe($this->ws);
    });
});

it('doesn\'t go on in another workspace inside a transaction, when it was not PostgreSQL that failed', function (): void {
    $c = ($this->connect)();
    $away = 0;
    $c->beforeExecuting(function (string $sql) use (&$away): void {
        if (str_contains($sql, 'set_config') && $away-- > 0) {
            throw new RuntimeException(STARTING);
        }
    });
    inWs($this->ws, function () use ($c, &$away): void {
        $c->transaction(function () use ($c, &$away): void {
            expect(function () use (&$away): void {
                inWs((string) Str::uuid7(), function () use (&$away): void {
                    $away = 1; // on the way back
                });
            })->toThrow(RuntimeException::class)->and(($this->has)($c))->toBe($this->ws);
        });
    });
});

it('starts every request without a workspace, and says so when the one before left one', function (): void {
    Exceptions::fake();
    $start = fn () => (new StartWithoutWorkspace)->handle(new RequestReceived(app(), app(), request()));
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    $start();
    expect($queries)->toBe(0);
    Exceptions::assertNothingReported();

    app(TenantContext::class)->set($this->ws);
    $start();
    expect(app(TenantContext::class)->isActive())->toBeFalse()->and((string) DB::scalar("select current_setting('app.workspace_id', true)"))->toBe('')
        ->and(config('octane.listeners.'.RequestReceived::class))->toContain(StartWithoutWorkspace::class);
    Exceptions::assertReportedCount(1);
});
