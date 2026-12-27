<?php

declare(strict_types=1);

use App\Support\Authorization\PermissionRegistry;
use App\Support\Database\TrikPostgresConnection;
use App\Support\Features\Features;
use App\Support\Features\Registry;
use App\Support\Maintenance\Maintenance;
use App\Support\Realtime\CentrifugoRealtime;
use App\Support\Realtime\Live;
use App\Support\Realtime\LiveChannels;
use App\Support\Realtime\NullRealtime;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use App\Support\Workspaces\WorkspaceStatus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
 * "This changed" (Live): told after the commit, twice at most in two seconds, and only to those who may know.
 */
beforeEach(function (): void {
    Cache::flush();
    $this->rt = new RecordingRealtime;
    app()->instance(Realtime::class, $this->rt);
    $this->ws = (string) Str::uuid7();
});

/** @return list<array{0: string, 1: string, 2: int|null}> channel, area, again */
function told(RecordingRealtime $rt): array
{
    return array_map(fn (array $m): array => [$m['channel'], $m['data']['area'], $m['data']['again'] ?? null], $rt->live);
}

it('says what changed after the commit, once, and nothing after a rollback', function (): void {
    DB::transaction(function (): void {
        Live::changed($this->ws, 'features');
        DB::transaction(fn () => Live::changed($this->ws, 'features'));
        expect($this->rt->live)->toBe([]);
    });
    expect($this->rt->live)->toBe([['channel' => 'workspace:'.$this->ws, 'data' => ['type' => 'changed', 'area' => 'features']]]);

    try {
        DB::transaction(function (): void {
            Live::changed($this->ws, 'workspace');
            throw new RuntimeException('no');
        });
    } catch (RuntimeException) {
    }
    expect($this->rt->live)->toHaveCount(1);
    Live::changed($this->ws, 'workspace'); // the rolled back one took nobody's turn
    expect(told($this->rt)[1])->toBe(['workspace:'.$this->ws, 'workspace', null]);
});

it('makes two messages of a burst, the second for a last look, whatever the number of workers', function (): void {
    foreach (range(1, 50) as $i) {
        Live::changed($this->ws, 'features');
        if ($i % 10 === 0) {
            app()->forgetInstance(Live::class); // another worker: only the cache is shared
        }
    }
    expect(told($this->rt))->toBe([['workspace:'.$this->ws, 'features', null], ['workspace:'.$this->ws, 'features', 2100]]);

    // another workspace, and another area, have a turn of their own
    Live::changed($other = (string) Str::uuid7(), 'features');
    Live::changed($this->ws, 'workspace');
    expect(array_slice(told($this->rt), 2))->toBe([['workspace:'.$other, 'features', null], ['workspace:'.$this->ws, 'workspace', null]]);
});

it('tells the next change at once when the burst is over', function (): void {
    Live::changed($this->ws, 'features');
    Live::changed($this->ws, 'features');
    app()->forgetInstance(Live::class);
    $this->travel(Live::WINDOW_SECONDS + 1)->seconds();
    Live::changed($this->ws, 'features');
    expect(told($this->rt))->toHaveCount(3)->and(told($this->rt)[2][2])->toBeNull();
});

it('tells every change while the cache is away', function (): void {
    Cache::shouldReceive('add')->andThrow(new RuntimeException('Redis is away'));
    Live::changed($this->ws, 'features');
    Live::changed($this->ws, 'features');
    expect($this->rt->live)->toHaveCount(2);
});

it('costs nothing where real time is not set up', function (): void {
    app()->instance(Realtime::class, new NullRealtime);
    Cache::shouldReceive('add')->never();
    Live::changed($this->ws, 'features');
    Live::everyone('notices');
    expect($this->rt->live)->toBe([]);
});

it('tells who it concerns: one workspace, one person, or everyone', function (): void {
    Features::invalidate($this->ws);
    WorkspaceStatus::invalidate($this->ws);
    Registry::invalidate();
    Maintenance::invalidate();
    Live::person($this->ws, 'support');
    expect(told($this->rt))->toBe([
        ['workspace:'.$this->ws, 'features', null], ['workspace:'.$this->ws, 'workspace', null],
        [Live::EVERYONE, 'features', null], [Live::EVERYONE, 'notices', null], ['user:'.$this->ws, 'support', null],
    ])->and($this->rt->live[2]['data']['spread'])->toBe(Live::SPREAD_MS);
});

it('keeps an area with permissions on a channel of its own', function (): void {
    config(['live.areas.campaigns' => ['campaigns.campaigns.view']]);
    expect(Live::channel($this->ws, 'campaigns'))->toBe("workspace:{$this->ws}:campaigns")
        ->and(Live::channel($this->ws, 'features'))->toBe("workspace:{$this->ws}")
        ->and(Live::channel($this->ws))->toBe("workspace:{$this->ws}");
});

it('names only permissions that exist', function (): void {
    expect(config('live.areas'))->toHaveKeys(['notices', 'features', 'workspace']);
    foreach ((array) config('live.areas') as $area => $permissions) {
        foreach ($permissions ?? [] as $permission) {
            expect(app(PermissionRegistry::class)->has($permission))->toBeTrue("{$area}: {$permission}");
        }
    }
});

it('does not wait for a Centrifugo that is away again and again', function (): void {
    $calls = 0;
    Http::fake(function () use (&$calls): never {
        $calls++;
        throw new ConnectionException('refused');
    });
    $rt = new CentrifugoRealtime('http://centrifugo:8000/api', 'k');
    foreach (range(1, 5) as $_) {
        $rt->publish([['channel' => 'user:x', 'data' => ['type' => 'ping']]]);
    }
    expect($calls)->toBe(1);
});

describe('a write tells its area by itself', function (): void {
    it('reads the tables off a statement', function (string $sql, array $tables): void {
        expect(TrikPostgresConnection::written($sql))->toBe($tables);
    })->with([
        ['insert into "orders_orders" ("id") values (?)', ['orders_orders']],
        ["\n  update only commerce_stores set backfill = ?", ['commerce_stores']],
        ['delete from "contacts_tasks" where "id" = ?', ['contacts_tasks']],
        ['with n as (insert into contacts_contacts (id) values (?) on conflict do nothing returning id), u as (update orders_orders set a = 1 returning id) select * from n', ['contacts_contacts', 'orders_orders']],
        ['select * from orders_orders for update skip locked', []],
        ['select set_config(?, ?, false)', []],
        // it says itself what it tells
        ['with /* live: commerce_stores, orders_items */ v as (update whatsapp_numbers set a = 1 returning id) select * from v', ['commerce_stores', 'orders_items']],
        ['with /* live: */ v as (update whatsapp_numbers set a = 1 returning id) select * from v', []],
        // a customer's words are bindings, and what is inside a statement is not its table
        ["insert into inbox_notes (body) values ('update orders_orders set x')", ['inbox_notes']],
    ]);

    it('on every way this connection runs one', function (): void {
        // a new way to run a statement (one that keeps its plan, one that copies rows) that doesn't tell would leave lists standing still
        $class = new ReflectionClass(TrikPostgresConnection::class);
        $lines = (array) file((string) $class->getFileName());
        $ways = array_filter($class->getMethods(), fn (ReflectionMethod $m): bool => $m->getDeclaringClass()->getName() === TrikPostgresConnection::class
            && preg_match('/\$this->run\(|parent::(select|statement|affectingStatement)\(/', implode('', array_slice($lines, (int) $m->getStartLine() - 1, (int) $m->getEndLine() - (int) $m->getStartLine() + 1))) === 1);
        expect(array_map(fn (ReflectionMethod $m): string => $m->getName(), $ways))->toContain('select', 'statement', 'affectingStatement');
        foreach ($ways as $m) {
            expect(implode('', array_slice($lines, (int) $m->getStartLine() - 1, (int) $m->getEndLine() - (int) $m->getStartLine() + 1)))->toContain('Live::wrote(self::written(');
        }
    });

    it('whatever wrote it, after the commit and only for its workspace', function (): void {
        $mine = ownerWithWorkspace();
        $this->rt->live = [];
        inWs($mine['workspace'], function (): void {
            DB::transaction(function (): void {
                DB::table('commerce_collections')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => app(TenantContext::class)->id(), 'name' => 'Summer']);
                expect($this->rt->live)->toBe([]);
            });
            DB::table('commerce_collections')->where('name', 'nobody')->delete(); // nothing changed
        });
        expect(told($this->rt))->toBe([["workspace:{$mine['workspace']}:catalog", 'catalog', null]]);

        // system work outside a workspace, and a table that tells nothing
        DB::table('platform_whats_new')->count();
        inWs($mine['workspace'], fn () => DB::table('media_usage')->insertOrIgnore(['workspace_id' => $mine['workspace']]));
        expect($this->rt->live)->toHaveCount(1);
    });

    it('says nothing when a screen only reads, whatever the read writes down', function (): void {
        $mine = ownerWithWorkspace();
        Route::middleware(['auth:sanctum', 'workspace'])->get('v1/test/reads', fn () => DB::table('commerce_collections')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => app(TenantContext::class)->id(), 'name' => 'Kept']));
        Route::middleware(['auth:sanctum', 'workspace'])->post('v1/test/writes', fn () => DB::table('commerce_collections')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => app(TenantContext::class)->id(), 'name' => 'Made']));
        $this->rt->live = [];
        inboxAs($mine['headers'])->getJson('/v1/test/reads')->assertOk(); // else every screen would read again, and that read the next
        expect($this->rt->live)->toBe([]);
        inboxAs($mine['headers'])->postJson('/v1/test/writes')->assertOk();
        expect(told($this->rt))->toBe([["workspace:{$mine['workspace']}:catalog", 'catalog', null]]);

        foreach (['workspace/setup', 'crm/segments', 'whatsapp/numbers', 'orders/board', 'team/agents', 'inbox/conversations', 'auth/me'] as $page) {
            inboxAs($mine['headers'])->getJson("/v1/{$page}")->assertOk();
        }
        expect($this->rt->live)->toHaveCount(1);
    });

    it('two messages for ten thousand orders, not ten thousand', function (): void {
        $mine = ownerWithWorkspace();
        $this->rt->live = [];
        inWs($mine['workspace'], function (): void {
            foreach (range(1, 300) as $i) {
                DB::table('contacts_contacts')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => app(TenantContext::class)->id(), 'phone' => '2010000'.str_pad((string) $i, 5, '0', STR_PAD_LEFT)]);
            }
        });
        expect(array_filter(told($this->rt), fn (array $m): bool => $m[1] === 'contacts'))->toHaveCount(2);
    });
});

it('gives a role that sees one half of the inbox channel its half', function (): void {
    $of = fn (string $type): array => array_column(LiveChannels::withCopies([['channel' => 'inbox:w1', 'data' => ['type' => $type]]]), 'channel');
    expect($of('order.updated'))->toBe(['inbox:w1', 'orders:w1'])
        ->and($of('conversation.updated'))->toBe(['inbox:w1', 'inbox:w1:chats'])
        ->and($of('presence.updated'))->toBe(['inbox:w1', 'inbox:w1:chats'])
        ->and($of('something.new'))->toBe(['inbox:w1', 'inbox:w1:chats']) // never to the half that doesn't belong here
        ->and($of('agent.status_changed'))->toBe(['inbox:w1', 'orders:w1', 'inbox:w1:chats'])
        ->and(array_column(LiveChannels::withCopies([['channel' => 'user:u1', 'data' => ['type' => 'order.updated']]]), 'channel'))->toBe(['user:u1']);
});
