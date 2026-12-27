<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\JobRetryRequested;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\RedisQueue;
use Illuminate\Queue\Worker;
use RuntimeException;

/**
 * Campaigns wait behind everything else, on the same workers. Each campaign has a queue of its own (`campaigns:<workspace>:
 * <campaign>`), and a worker of `--queue=default` looks there when nothing is due on its own queues:
 *
 *  - **Customers first.** A run that has the worker asks turnOver() between two messages: after SLICE_SECONDS it ends as
 *    soon as something else waits (as many runs as jobs wait), and goes on until its own time is up when nothing does. So a customer's message waits
 *    for one slice at most, and a campaign alone on the server is as fast as the workers are.
 *  - **Sellers share.** The next slice is for the seller who was served least recently, and of theirs the campaign that
 *    was, whatever the number of jobs, messages or campaigns.
 *  - **Campaigns never stop.** Where the workers' own queues are never empty, each worker still gives campaigns a slice every
 *    STARVED_SECONDS: one run of a second, or as many short ones as fit in it.
 *  - **Jobs that take minutes** (LongQueue) come before campaigns and after everything else.
 *  - **A slow WhatsApp keeps no worker.** A run that makes way leaves its calls open in the process and waits for none of them (BroadcastRun).
 *
 * Nothing on the server has to know: the workers' command stays `--queue=default`, and more workers serve both. With another
 * driver than Redis (`sync` in tests) campaign jobs stay on `whatsapp.queue`, as before. The list of campaign queues is a sorted
 * set beside them (score: when last served); one that was lost is written again by the campaigns' tick (SendBroadcast::resume).
 * A singleton: what it remembers belongs to the worker process, never to a workspace.
 */
final class CampaignQueue
{
    public const string PREFIX = 'campaigns:';

    /** A run keeps the worker this long whoever waits: starting one costs some 20 ms. */
    public const float SLICE_SECONDS = 1.0;

    public const float STARVED_SECONDS = 10.0;

    private const string LANES = 'campaign-queues';

    /** @var list<string> the queues this worker serves; empty outside a worker */
    private array $serves = [];

    /** The campaign queue this worker took its job from, or null. */
    private ?string $lane = null;

    /** When this worker last looked at the campaigns (hrtime, seconds). */
    private ?float $looked = null;

    /** Until then (hrtime, seconds) campaigns come first on this worker: the slice they get where the rest never ends. */
    private float $slice = 0.0;

    public function __construct(private readonly QueueManager $queues, private readonly ?LongQueue $longJobs = null) {}

    /** Called once per process (AppServiceProvider). The services are resolved when they are needed, never kept. */
    public static function register(Dispatcher $events): void
    {
        Worker::popUsing('default', static fn (Closure $pop, string $queue): ?Job => app(self::class)->next($pop, $queue));

        // after the push: next() forgets a queue only when it is empty
        $events->listen(JobQueued::class, static function (JobQueued $e): void {
            if (str_starts_with((string) $e->queue, self::PREFIX)) {
                app(self::class)->open((string) $e->queue);
            }
        });
        // `queue:retry` pushes without that event: the job comes back on the workers' own queue and goes on from there
        $events->listen(JobRetryRequested::class, static function (JobRetryRequested $e): void {
            if (str_starts_with((string) ($e->job->queue ?? ''), self::PREFIX)) {
                $e->job->queue = (string) config('whatsapp.queue', 'default');
            }
        });
    }

    /** The queue for a job of this campaign, in the active workspace. */
    public static function of(string $campaignId): string
    {
        $workspace = app(TenantContext::class)->id();

        return $workspace !== null && config('queue.connections.'.config('queue.default').'.driver') === 'redis'
            ? self::PREFIX.$workspace.':'.$campaignId
            : (string) config('whatsapp.queue', 'default');
    }

    /** Is this process a worker, which looks here before each job? */
    public function inWorker(): bool
    {
        return $this->serves !== [];
    }

    /** @param Closure(string, int=): ?Job $pop */
    public function next(Closure $pop, string $queue): ?Job
    {
        $this->serves = explode(',', $queue);
        $this->lane = null;
        $campaigns = in_array((string) config('whatsapp.queue', 'default'), $this->serves, true);
        $now = hrtime(true) / 1e9;
        $this->looked ??= $now;

        if ($campaigns && $now - $this->looked >= self::STARVED_SECONDS) {
            $this->slice = $now + self::SLICE_SECONDS;
        }
        if ($campaigns && $now < $this->slice && ($job = $this->campaign($pop)) !== null) {
            return $job;
        }
        $long = $this->longJobs ?? app(LongQueue::class);
        if ($campaigns && ($job = $long->overdue($pop)) !== null) {
            return $job;
        }
        foreach ($this->serves as $index => $name) {
            if (($job = $pop($name, $index)) !== null) {
                return $job;
            }
        }

        return $campaigns ? ($long->take($pop) ?? $this->campaign($pop)) : null;
    }

    /**
     * Should this run of a campaign's job end, so that somebody else gets the worker? True after $budget seconds, and
     * after SLICE_SECONDS when something is due on the worker's own queues or for another campaign.
     *
     * @param  int  $started  hrtime(true)
     */
    public function turnOver(int $started, float $budget): bool
    {
        $ran = (hrtime(true) - $started) / 1e9;

        return $ran >= $budget || ($ran >= self::SLICE_SECONDS && $this->othersWait());
    }

    /** @return array{pending: int, delayed: int, reserved: int} the jobs of all campaigns */
    public function sizes(): array
    {
        $sizes = (array) $this->run(<<<'LUA'
            local n = {0, 0, 0}
            for _, lane in ipairs(redis.call('zrange', KEYS[1], 0, -1)) do
                local queue = prefix .. 'queues:' .. lane
                n[1] = n[1] + redis.call('llen', queue)
                n[2] = n[2] + redis.call('zcard', queue .. ':delayed')
                n[3] = n[3] + redis.call('zcard', queue .. ':reserved')
            end
            return n
            LUA, []);

        return ['pending' => (int) ($sizes[0] ?? 0), 'delayed' => (int) ($sizes[1] ?? 0), 'reserved' => (int) ($sizes[2] ?? 0)];
    }

    /** A new campaign's first turn is its seller's next one. */
    private function open(string $lane): void
    {
        $this->run("return redis.call('zadd', KEYS[1], 'NX', 0, ARGV[3])", [$lane]);
    }

    /** @param Closure(string, int=): ?Job $pop */
    private function campaign(Closure $pop): ?Job
    {
        $this->looked = hrtime(true) / 1e9;

        foreach (range(1, 3) as $_) { // another worker may take the job in between
            $lane = $this->run(<<<'LUA'
                local lanes = redis.call('zrange', KEYS[1], 0, -1, 'WITHSCORES')
                local served, best, least = {}, false, nil
                for i = 1, #lanes, 2 do
                    local seller, at = string.match(lanes[i], '^campaigns:([^:]*)'), tonumber(lanes[i + 1])
                    if not served[seller] or at > served[seller] then served[seller] = at end
                end
                for i = 1, #lanes, 2 do -- least recently served first
                    local seller = string.match(lanes[i], '^campaigns:([^:]*)')
                    if (not best or served[seller] < least) then
                        if due(lanes[i]) then
                            best, least = lanes[i], served[seller]
                        else
                            local queue = prefix .. 'queues:' .. lanes[i]
                            if redis.call('exists', queue, queue .. ':delayed', queue .. ':reserved') == 0 then redis.call('zrem', KEYS[1], lanes[i]) end
                        end
                    end
                end
                if not best then return '' end
                redis.call('zadd', KEYS[1], ARGV[3], best)
                return best
                LUA, [(string) (int) (microtime(true) * 1000)]);
            if (! is_string($lane) || $lane === '') {
                break;
            }
            if (($job = $pop($lane)) !== null) {
                $this->lane = $lane;

                return $job;
            }
        }

        return null;
    }

    /**
     * Is something due that nobody has made way for? One job that waits needs one worker: those that made way in the last
     * slice are counted, so the others go on sending.
     */
    private function othersWait(): bool
    {
        return $this->serves !== [] && (int) $this->run(<<<'LUA'
            local made, waiting = tonumber(redis.call('get', KEYS[2]) or 0), 0
            for i = 5, #ARGV do
                waiting = waiting + math.max(redis.call('llen', prefix .. 'queues:' .. ARGV[i]), due(ARGV[i]) and 1 or 0)
            end
            for _, lane in ipairs(waiting > made and {} or redis.call('zrange', KEYS[1], 0, -1)) do
                if lane ~= ARGV[3] and due(lane) then waiting = waiting + 1 end
                if waiting > made then break end
            end
            if waiting <= made then return 0 end
            if redis.call('incr', KEYS[2]) == 1 then redis.call('pexpire', KEYS[2], ARGV[4]) end
            return 1
            LUA, [$this->lane ?? '', (int) (self::SLICE_SECONDS * 1000), ...$this->serves]) === 1;
    }

    /**
     * One step, atomic, on the queue's Redis. KEYS: the campaigns' queues, how many workers made way in the last slice.
     *
     * @param  list<int|string>  $args  ARGV[3] and on
     */
    private function run(string $script, array $args): mixed
    {
        $queue = $this->queues->connection();
        if (! $queue instanceof RedisQueue) {
            return 0;
        }
        $result = $queue->getConnection()->command('eval', [<<<'LUA'
            local prefix = string.sub(KEYS[1], 1, #KEYS[1] - #ARGV[1])
            local now = tonumber(ARGV[2])
            local function due(name) -- as RedisQueue::pop(): a job that waits, one whose delay is over, one whose worker was killed long ago
                local queue = prefix .. 'queues:' .. name
                if redis.call('llen', queue) > 0 then return true end
                for _, set in ipairs({':delayed', ':reserved'}) do
                    local first = redis.call('zrange', queue .. set, 0, 0, 'WITHSCORES')
                    if first[2] and tonumber(first[2]) <= now then return true end
                end
                return false
            end
            LUA."\n".$script, [self::LANES, self::LANES.':way', self::LANES, now()->getTimestamp(), ...$args], 2]);
        if ($result === false || $result === null) {
            throw new RuntimeException('The campaigns\' queues could not be read in Redis.');
        }

        return $result;
    }
}
