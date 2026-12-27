<?php

declare(strict_types=1);

use Modules\Platform\Domain\PlatformRole;

/*
 * A new table is a new list somewhere, or a new number, and a screen that shows it must not stand still until a reload. So
 * config/live.php says for every table which area it belongs to (a write to it tells the open screens by itself), or null, with why.
 */
it('says for every table what its changes tell the open screens', function (): void {
    $all = [...config('shards.catalog_tables'), ...config('shards.shard_tables')];
    $live = config('live.tables');

    expect(array_values(array_diff($all, array_keys($live))))->toBe([], 'Say in config/live.php which area these tables belong to, or null and why')
        ->and(array_values(array_diff(array_keys($live), $all)))->toBe([], 'These tables are not in config/shards.php');
});

it('names only areas that exist, and every area is told by something', function (): void {
    $areas = array_keys(config('live.areas'));
    $told = array_unique(array_filter(config('live.tables')));
    expect(array_values(array_diff($told, $areas)))->toBe([])
        // told by code: Maintenance, Announcements, Features
        ->and(array_values(array_diff($areas, $told)))->toBe(['notices', 'features']);
});

it('says the same for Trik HQ', function (): void {
    $areas = config('live.hq.areas');
    $told = config('live.hq.tables');
    expect(array_diff(array_keys($told), config('shards.catalog_tables'), config('shards.shard_tables')))->toBe([])
        ->and(array_diff($told, array_keys($areas)))->toBe([])
        ->and(array_values(array_diff(array_keys($areas), $told)))->toBe(['health', 'audit']) // told when a state changes (PlatformAlerts, ScheduleRecorder), and for actions only (PlatformAudit)
        ->and(array_diff(array_merge(...array_values($areas)), array_keys(PlatformRole::PERMISSIONS)))->toBe([]);
});
