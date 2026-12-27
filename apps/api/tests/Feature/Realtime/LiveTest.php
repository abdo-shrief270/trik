<?php

declare(strict_types=1);

use App\Support\Authorization\PermissionRegistry;
use App\Support\Features\Features;
use App\Support\Features\Registry;
use App\Support\Maintenance\Maintenance;
use App\Support\Realtime\CentrifugoRealtime;
use App\Support\Realtime\Live;
use App\Support\Realtime\NullRealtime;
use App\Support\Realtime\Realtime;
use App\Support\Workspaces\WorkspaceStatus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
