<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardDirectory;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Platform\Application\Alerts\AlertSources;
use Modules\Platform\Application\Alerts\WebhookBacklogSource;
use Modules\Platform\Application\PlatformAlerts;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Application\CreateOrganization;
use Modules\Workspaces\Application\CreateWorkspace;

/*
 * The webhook backlog alert reads every shard (ADR 0015) and keeps its state on the catalog only. Standalone,
 * useSecondShard() creates the second database (its rows are committed: removed afterwards); in CI's two-shard suite it
 * is configured already.
 */
beforeEach(function (): void {
    $this->shard2 = useSecondShard();
    Notification::fake();
    Http::fake();
    config(['trik.alerts.webhook_url' => null]);
    app()->instance(AlertSources::class, new AlertSources([app(WebhookBacklogSource::class)]));
    $this->shardsBefore = config('shards.shards');
});

afterEach(function (): void {
    config(['shards.shards' => $this->shardsBefore]);
    app(TenantContext::class)->forget();
    if (! secondShardIsConfigured()) {
        DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
    }
    leaveSecondShard();
});

/** A workspace on $shard with a number and one waiting delivery, $secondsAgo old. */
function oasWaiting(int $shard, int $secondsAgo): string
{
    config(['shards.placement' => $shard]);
    $owner = User::factory()->create();
    $ws = app(CreateWorkspace::class)->handle('Store '.$shard, $owner->id, app(CreateOrganization::class)->handle('Org '.$shard, $owner->id)->id)->id;
    expect(app(ShardDirectory::class)->of($ws))->toBe($shard);
    app(TenantContext::class)->run($ws, function () use ($ws, $shard, $secondsAgo): void {
        $number = app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-OAS-'.$shard, ['api_key' => 'k']);
        assert($number instanceof WhatsAppNumber);
        DB::table('whatsapp_webhook_events')->insert([
            'id' => (string) Str::uuid7(), 'workspace_id' => $ws, 'number_id' => $number->id, 'provider' => 'fake',
            'payload' => '{}', 'attempts' => 0, 'created_at' => now()->subSeconds($secondsAgo),
        ]);
    });

    return $ws;
}

it('adds up the backlog of every shard, keeping its state on the catalog only', function (): void {
    oasWaiting(1, 30);
    oasWaiting(2, 700);

    expect(Artisan::call('platform:watch'))->toBe(0);

    $row = Catalog::table('platform_alerts')->where('key', 'webhooks.backlog')->first();
    $reading = json_decode($row->last_reading, true);
    expect($row->state)->toBe('alert')
        ->and($reading['pending'])->toBe(2)
        ->and($reading['oldest_seconds'])->toBeGreaterThanOrEqual(700)
        ->and($reading['shards'])->toBeGreaterThanOrEqual(2)
        ->and($this->shard2->table('platform_alerts')->count())->toBe(0);
    expect(collect(app(PlatformAlerts::class)->snapshot())->firstWhere('key', 'webhooks.backlog'))->toMatchArray(['state' => 'alert', 'readable' => true]);
});

it('is unknown, not ok, when one shard can\'t be read', function (): void {
    oasWaiting(2, 30);
    config(['database.connections.oa_down' => [...config('database.connections.pgsql'), 'port' => 1, 'read' => null, 'write' => null],
        'shards.shards' => [...config('shards.shards'), 99 => ['app' => 'oa_down', 'owner' => 'oa_down']]]);

    expect(Artisan::call('platform:watch'))->toBe(0);

    expect(collect(app(PlatformAlerts::class)->snapshot())->firstWhere('key', 'webhooks.backlog'))
        ->toMatchArray(['state' => 'unknown', 'readable' => false, 'reading' => null]);
});
