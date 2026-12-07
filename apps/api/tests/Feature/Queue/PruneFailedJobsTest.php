<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Failed jobs are kept 14 days and pruned daily. The prune runs on the app connection (the restricted role), so this
 * checks the role may delete them, not only that the command is listed.
 */
it('prunes failed jobs older than 14 days every day, as the app role', function (): void {
    $row = fn (int $daysAgo): array => ['uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default',
        'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subDays($daysAgo)];
    DB::table('failed_jobs')->insert([$row(15), $row(13)]);

    $events = collect(app(Schedule::class)->events())->filter(fn ($e): bool => str_contains((string) $e->command, 'queue:prune-failed'));
    expect($events)->toHaveCount(1)
        ->and((string) $events->first()->command)->toContain('--hours=336')
        ->and($events->first()->expression)->toBe('20 3 * * *');

    $this->artisan('queue:prune-failed', ['--hours' => 336])->assertSuccessful();

    expect(DB::table('failed_jobs')->count())->toBe(1);
});
