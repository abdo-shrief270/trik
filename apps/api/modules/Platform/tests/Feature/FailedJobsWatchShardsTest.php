<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardDirectory;
use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Platform\Application\FailedJobsWatch;
use Modules\Platform\Application\PlatformAlerts;
use Modules\Workspaces\Application\CreateOrganization;
use Modules\Workspaces\Application\CreateWorkspace;

/*
 * failed_jobs and platform_alerts live on the catalog (ADR 0015), whichever shard a job ran on and whichever workspace
 * is active when the watch runs. Standalone, useSecondShard() creates the second database (its copies are removed
 * afterwards); in CI's two-shard suite it is configured already.
 */
beforeEach(function (): void {
    $this->shard2 = useSecondShard();
    Notification::fake();
    Http::fake();
    config(['trik.alerts.webhook_url' => null]);
});

afterEach(function (): void {
    app(TenantContext::class)->forget();
    if (! secondShardIsConfigured()) {
        DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
    }
    leaveSecondShard();
});

it('builds the failed_at index, valid, on every database', function (): void {
    foreach (app(Shards::class)->ownerConnections() as $connection) {
        $index = DB::connection($connection)->selectOne(
            "select i.indisvalid as valid, pg_get_indexdef(i.indexrelid) as def from pg_index i where i.indexrelid = to_regclass('public.failed_jobs_failed_at_index')",
        );
        expect($index)->not->toBeNull("no index on {$connection}")
            ->and($index->valid)->toBeTrue()
            ->and($index->def)->toContain('(failed_at)')->toContain('INCLUDE (queue)');
    }
    expect(count(app(Shards::class)->ownerConnections()))->toBeGreaterThanOrEqual(2);
});

it('counts a failure while a shard-2 workspace is active, and keeps its state on the catalog only', function (): void {
    config(['shards.placement' => 2]);
    $owner = User::factory()->create();
    $ws = app(CreateWorkspace::class)->handle('Mona Store', $owner->id, app(CreateOrganization::class)->handle('Mona', $owner->id)->id)->id;
    expect(app(ShardDirectory::class)->of($ws))->toBe(2);
    Catalog::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default',
        'payload' => json_encode(['displayName' => 'App\\Jobs\\X', 'workspace_id' => $ws]), 'exception' => 'x', 'failed_at' => now()]);

    $run = app(TenantContext::class)->run($ws, fn (): array => app(FailedJobsWatch::class)->run());

    expect($run['reading']->lastFiveMinutes)->toBe(1)
        ->and(Catalog::table('platform_alerts')->orderBy('key')->pluck('key')->all())->toBe([PlatformAlerts::RATE, PlatformAlerts::TOTAL])
        ->and($this->shard2->table('platform_alerts')->count())->toBe(0);
});
