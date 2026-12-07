<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Authorization\PermissionGate;
use App\Support\Authorization\PermissionRegistry;
use App\Support\Database\ReadConnectionEstablished;
use App\Support\Database\TrikPostgresConnection;
use App\Support\Events\EventPublisher;
use App\Support\Events\LaravelEventPublisher;
use App\Support\Privacy\PersonalDataRegistry;
use App\Support\Realtime\CentrifugoRealtime;
use App\Support\Realtime\NullRealtime;
use App\Support\Realtime\Realtime;
use App\Support\Sharding\ShardDirectory;
use App\Support\Sharding\ShardRouter;
use App\Support\Sharding\Shards;
use App\Support\Tenancy\QueueTenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Every PostgreSQL connection: writes and locks never reach a replica, and a replica gets the tenant settings.
        Connection::resolverFor('pgsql', fn ($pdo, string $database, string $prefix, array $config) => new TrikPostgresConnection($pdo, $database, $prefix, $config));
        $this->app->singleton(Shards::class);
        $this->app->singleton(ShardDirectory::class);
        $this->app->singleton(ShardRouter::class);
        $this->app->singleton(TenantContext::class);
        $this->app->singleton(QueueTenancy::class);
        $this->app->bind(EventPublisher::class, LaravelEventPublisher::class);
        $this->app->singleton(Realtime::class, function (): Realtime {
            $url = config('services.centrifugo.url');

            return is_string($url) && $url !== ''
                ? new CentrifugoRealtime($url, (string) config('services.centrifugo.api_key'))
                : new NullRealtime;
        });
        $this->app->singleton(PermissionRegistry::class);
        $this->app->singleton(PersonalDataRegistry::class);
        $this->app->scoped(PermissionGate::class);
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());
        Model::automaticallyEagerLoadRelationships();

        $this->bootDatabaseRole();

        // app(), not $this->app: under Octane each request runs in its own container copy, and the
        // per-request (scoped) gate must come from it, or memoised grants would leak across requests.
        Gate::before(fn (?Authenticatable $user, string $ability) => app(PermissionGate::class)->before($user, $ability));

        $this->app->make(QueueTenancy::class)->register($this->app->make('queue'), $this->app->make('events'));

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(20)->by((string) $request->ip()));
        RateLimiter::for('health', fn (Request $request) => Limit::perMinute(60)->by((string) $request->ip()));
    }

    /**
     * The restricted role is applied at connect time through server_options (see config/database.php).
     * If a workspace was activated before the connection opened, apply it now: to the primary when the connection
     * opens, and to the read replica when that opens (later, on its first read). app(), not $this->app (Octane).
     */
    private function bootDatabaseRole(): void
    {
        // Which connections carry the workspace: the catalog's and the active shard's (ADR 0015), or the default one.
        Event::listen(function (ConnectionEstablished $event): void {
            $context = app(TenantContext::class);

            if ($context->isActive() && $context->carries((string) $event->connection->getName())) {
                $context->apply($event->connection);
            }
        });

        Event::listen(function (ReadConnectionEstablished $event): void {
            $context = app(TenantContext::class);

            if ($context->isActive() && $context->carries((string) $event->connection->getName())) {
                $context->applyToPdo($event->pdo);
            }
        });
    }
}
