<?php

declare(strict_types=1);

use App\Support\Realtime\Live;
use App\Support\Realtime\Realtime;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Modules\Platform\Application\PlatformAlerts;
use Modules\Platform\Application\PlatformAudit;
use Modules\Platform\Domain\AlertLevel;
use Modules\Platform\Domain\PlatformRole;
use Modules\Platform\Infrastructure\Models\AuditEvent;
use Tests\TestCase;

require_once __DIR__.'/../PlatformHelpers.php';

/*
 * HQ hears of the machines when an alert or a task goes from one state to another, not each minute that the watch writes its reading; and an open
 * screen that reads them again by itself is one view in the audit log.
 */
beforeEach(function (): void {
    $this->realtime = new RecordingRealtime;
    app()->instance(Realtime::class, $this->realtime);
});

/** What HQ's area `health` was told since the last call (each time as if seconds had passed). */
function healthNews(): int
{
    $told = count(array_filter(test()->realtime->live, fn (array $m): bool => $m['channel'] === 'workspace:hq:health'));
    test()->realtime->live = [];
    Cache::flush();
    app()->forgetInstance(Live::class);

    return $told;
}

it('tells HQ when an alert changes its state, not for the watch\'s reading of every minute', function (): void {
    $check = fn (AlertLevel $level, int $n): AlertLevel => app(PlatformAlerts::class)->check('queue.lag.default', fn (): AlertLevel => $level, ['seconds' => $n], 3600, 0, fn (): ?string => null);
    $check(AlertLevel::Ok, 1);
    expect(healthNews())->toBe(1); // the first reading of a signal
    foreach ([2, 3, 4] as $n) {
        $check(AlertLevel::Ok, $n);
    }
    expect(healthNews())->toBe(0);

    foreach ([AlertLevel::Warn, AlertLevel::Alert, AlertLevel::Ok] as $level) {
        $check($level, 90);
        expect(healthNews())->toBe(1);
        $check($level, 91);
        expect(healthNews())->toBe(0);
    }

    // a source that can't be read is a state as well, on its way in and out
    app(PlatformAlerts::class)->unknown('queue.lag.default', new RuntimeException('no Redis'));
    expect(healthNews())->toBe(1);
    app(PlatformAlerts::class)->unknown('queue.lag.default', new RuntimeException('no Redis'));
    expect(healthNews())->toBe(0);
    $check(AlertLevel::Ok, 5);
    expect(healthNews())->toBe(1);
});

it('tells HQ when a scheduled task fails or works again, not for every run', function (): void {
    $task = app(Schedule::class)->command('platform:probe')->everyMinute();
    $run = function (int $exit) use ($task): int {
        $task->exitCode = $exit;
        event(new ScheduledTaskFinished($task, 0.1));

        return healthNews();
    };
    expect([$run(0), $run(0), $run(1), $run(1), $run(0), $run(0)])->toBe([0, 0, 1, 0, 1, 0]);
});

it('counts an open Health or Operations screen as one view every 15 minutes, for each session', function (): void {
    /** @var TestCase $this */
    $rows = fn (string $route): int => AuditEvent::query()->where('action', 'request')->get()->filter(fn (AuditEvent $e): bool => ($e->data['route'] ?? null) === $route)->count();
    $one = paSignIn(paUser(PlatformRole::Engineer));
    $two = paSignIn(paUser(PlatformRole::Admin));
    foreach (range(1, 4) as $_) {
        paAs($one)->getJson('/v1/admin/health')->assertOk();
        paAs($one)->getJson('/v1/admin/operations')->assertOk();
    }
    expect([$rows('platform.health'), $rows('platform.operations')])->toBe([1, 1]);
    paAs($two)->getJson('/v1/admin/health')->assertOk();
    expect($rows('platform.health'))->toBe(2);
    // the same session in another browser, or by somebody else behind Cloudflare Access, is another reader
    foreach ([['User-Agent' => 'Other'], [PlatformAudit::ON_BEHALF_HEADER => 'somebody@trik.test']] as $i => $as) {
        paAs($two)->withHeaders($as)->getJson('/v1/admin/health')->assertOk();
        expect($rows('platform.health'))->toBe(3 + $i);
    }

    $this->travel(16)->minutes();
    paAs($one)->getJson('/v1/admin/health')->assertOk();
    expect($rows('platform.health'))->toBe(5);

    // everything else is a row each time: another page, and a refusal
    foreach (range(1, 2) as $_) {
        paAs($one)->getJson('/v1/admin/me')->assertOk();
    }
    $support = paSignIn(paUser(PlatformRole::Support));
    foreach (range(1, 2) as $_) {
        paAs($support)->getJson('/v1/admin/health')->assertForbidden();
    }
    expect($rows('platform.me'))->toBe(2)->and($rows('platform.health'))->toBe(7);
});
