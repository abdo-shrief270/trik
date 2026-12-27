<?php

declare(strict_types=1);

namespace Tests;

use App\Support\Realtime\CentrifugoRealtime;
use App\Support\Realtime\NullRealtime;
use App\Support\Realtime\Realtime;
use App\Support\Sharding\Shards;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Tests never reach real providers (Meta, 360dialog, couriers…): fake every call.
        Http::preventStrayRequests();
        // Nor Centrifugo, whatever .env says: tests that check live updates bind a recorder (RecordingRealtime).
        $this->app->instance(Realtime::class, new NullRealtime);
        CentrifugoRealtime::awake();
    }

    /**
     * Every database's app connection runs in the test's transaction (ADR 0015): the catalog and each shard. Not
     * config('database.default'): activating a workspace changes it to the workspace's shard.
     *
     * @return list<string>
     */
    protected function connectionsToTransact(): array
    {
        return $this->app->make(Shards::class)->appConnections();
    }

    /** Fresh migrations on the catalog (migrateFreshUsing), then on every shard with a database of its own. */
    protected function migrateDatabases(): void
    {
        $this->artisan('migrate:fresh', $this->migrateFreshUsing());

        foreach ($this->app->make(Shards::class)->ownerConnections() as $owner) {
            if ($owner !== 'owner') {
                $this->artisan('migrate:fresh', ['--database' => $owner, '--drop-views' => true, '--drop-types' => true, '--seed' => false]);
            }
        }
    }

    /**
     * Migrations run on the owner connection (the app connection is the restricted role).
     * Keeps the owner pointed at the same database as the app, including parallel runs.
     *
     * @return array<string, mixed>
     */
    protected function migrateFreshUsing(): array
    {
        config(['database.connections.owner.database' => config('database.connections.pgsql.database')]);
        DB::purge('owner');

        return [
            '--database' => 'owner',
            '--drop-views' => true,
            '--drop-types' => true,
            '--seed' => false,
        ];
    }
}
