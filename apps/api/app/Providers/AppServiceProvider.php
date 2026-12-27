<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Authorization\PermissionGate;
use App\Support\Authorization\PermissionRegistry;
use App\Support\BotCheck\BotCheck;
use App\Support\BotCheck\TurnstileBotCheck;
use App\Support\Cache\Durable;
use App\Support\Contacts\ContactMergeSteps;
use App\Support\Database\ReadConnectionEstablished;
use App\Support\Database\TrikPostgresConnection;
use App\Support\Events\EventPublisher;
use App\Support\Events\LaravelEventPublisher;
use App\Support\Events\Outbox\LogTransport;
use App\Support\Events\Outbox\NullTransport;
use App\Support\Events\Outbox\OutboxTransport;
use App\Support\Events\Outbox\RedpandaTransport;
use App\Support\Features\Memo as FeatureMemo;
use App\Support\Features\NoPlans;
use App\Support\Features\WorkspacePlans;
use App\Support\Observability\TraceContext;
use App\Support\Observability\Tracing;
use App\Support\Privacy\PersonalDataRegistry;
use App\Support\Queue\BatchJobs;
use App\Support\Queue\CampaignQueue;
use App\Support\Queue\RecoveringRedisConnector;
use App\Support\Queue\Turns;
use App\Support\Queue\WorkerSession;
use App\Support\Realtime\CentrifugoRealtime;
use App\Support\Realtime\NullRealtime;
use App\Support\Realtime\Realtime;
use App\Support\Sharding\ShardDirectory;
use App\Support\Sharding\ShardRouter;
use App\Support\Sharding\Shards;
use App\Support\Tenancy\QueueTenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Http\Request;
use Illuminate\Queue\Console\RestartCommand;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Queue\Worker;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Throwable;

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
        $this->app->singleton(CampaignQueue::class);
        $this->app->singleton(WorkerSession::class);
        $this->app->singleton(BatchJobs::class);
        $this->app->scoped(Turns::class);
        $this->app->bind(EventPublisher::class, LaravelEventPublisher::class);
        // bot protection on sign-up and password reset (#364); tests bind FakeBotCheck
        $this->app->bind(BotCheck::class, TurnstileBotCheck::class);
        // where the outbox relay sends contract events (#29): the log until Redpanda is deployed
        $this->app->bind(OutboxTransport::class, fn (): OutboxTransport => match ((string) config('trik.outbox.transport', 'log')) {
            'redpanda' => new RedpandaTransport,
            'null' => new NullTransport,
            default => new LogTransport,
        });
        $this->app->singleton(Realtime::class, function (): Realtime {
            $url = config('services.centrifugo.url');

            return is_string($url) && $url !== ''
                ? new CentrifugoRealtime($url, (string) config('services.centrifugo.api_key'))
                : new NullRealtime;
        });
        $this->app->singleton(PermissionRegistry::class);
        $this->app->singleton(PersonalDataRegistry::class);
        $this->app->singleton(ContactMergeSteps::class);
        $this->app->scoped(PermissionGate::class);
        // feature flags v2: the state read from the cache, kept for the rest of the request or job (scoped: Octane-safe);
        // the plan a workspace is on (the Billing module binds its own; without it nobody is on a plan)
        $this->app->scoped(FeatureMemo::class);
        $this->app->bind(WorkspacePlans::class, NoPlans::class);
        // the request's or job's trace (#31): scoped, so each one starts empty under Octane and in queue workers
        $this->app->scoped(TraceContext::class);
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());
        Model::automaticallyEagerLoadRelationships();

        $this->bootDatabaseRole();
        $this->bootQueueSignals();
        // queued jobs continue the trace of what queued them (#31)
        Tracing::listen($this->app->make('events'));

        // app(), not $this->app: under Octane each request runs in its own container copy, and the
        // per-request (scoped) gate must come from it, or memoised grants would leak across requests.
        Gate::before(fn (?Authenticatable $user, string $ability) => app(PermissionGate::class)->before($user, $ability));

        $this->app->make(QueueTenancy::class)->register($this->app->make('queue'), $this->app->make('events'));
        Turns::register($this->app->make('queue'), $this->app->make('events'));
        CampaignQueue::register($this->app->make('events'));
        $this->app->make('queue')->addConnector('redis', fn (): RecoveringRedisConnector => new RecoveringRedisConnector(app('redis')));
        WorkerSession::register($this->app->make('events'));

        RateLimiter::for('api', function (Request $request): Limit {
            $person = $request->user()?->getAuthIdentifier();

            return $person !== null
                ? Limit::perMinute((int) config('trik.api.rate_per_minute'))->by('user:'.$person)
                : Limit::perMinute((int) config('trik.api.guest_rate_per_minute'))->by('ip:'.$request->ip());
        });
        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(20)->by((string) $request->ip()));
        RateLimiter::for('health', fn (Request $request) => Limit::perMinute(60)->by((string) $request->ip()));
    }

    /**
     * Queue workers never depend on the evictable cache instance (#361): unreachable, it would crash every worker on
     * its next loop; evicted, a lost `illuminate:queue:restart` would restart them all.
     *  - The restart signal (`queue:restart`) and the worker's per-job crash and exception counters use the durable
     *    store. Laravel builds `WorkCommand` and `RestartCommand` with `cache.store` (the default store); `extend()`
     *    rebuilds them with the durable one, and an extender outlives the deferred provider registering them later.
     *  - Pause polling is off. `QueueManager` keeps pause flags on the default store with no way to point it
     *    elsewhere, and the worker would read them on every loop. Trik never pauses queues: stop the worker
     *    containers instead (`docker compose stop worker lab-worker`). `queue:pause` fails without writing a flag
     *    (Laravel refuses while `$pausable` is off), and `php artisan queue:pause|resume` say why.
     */
    private function bootQueueSignals(): void
    {
        $this->app->extend(WorkCommand::class, fn (WorkCommand $command, Application $app): WorkCommand => new WorkCommand($app->make('queue.worker'), Durable::store()));
        $this->app->extend(RestartCommand::class, fn (RestartCommand $command): RestartCommand => new RestartCommand(Durable::store()));

        Worker::$pausable = false;

        Event::listen(function (CommandStarting $event): void {
            if (in_array($event->command, ['queue:pause', 'queue:resume'], true)) {
                $event->output->writeln('<error>Queue pausing is off in Trik: workers never read the pause flags. Stop the worker containers instead (docker compose stop worker lab-worker).</error>');
            }
        });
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
                try {
                    $context->apply($event->connection);
                } catch (Throwable $e) {
                    // the database is still away. Kept, this connection would open for the next statement without being announced again: a
                    // session without its workspace, whose writes match no row and say nothing
                    $event->connection->disconnect();

                    throw $e;
                }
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
