<?php

declare(strict_types=1);

namespace App\Support\Webhooks;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Whose turn it is in one run of a workspace's webhooks (DeliverWebhooks, DeliverStoreWebhooks):
 *
 *  - **One worker at a time per address**, so that it gets its events in the order they happened. The lock outlives the lease of a
 *    delivery (LEASE_SECONDS): when a worker is killed in the middle of a call, nothing goes to that address before that one can go again.
 *  - **An address that is away rests** for REST_SECONDS with everything that waits for it, also what happens meanwhile.
 *  - **One that is slow to answer comes last** in a run: with a long line it would keep the others waiting for hours.
 *  - **A run is short** (RUN_SECONDS and the call in hand): a fresh job goes on, behind whatever else waits for the workers.
 */
final readonly class AddressTurns
{
    /** Longer than a job lives: workers stop it after 60 seconds. */
    public const int LEASE_SECONDS = 70;

    public const int REST_SECONDS = 60;

    private const int LOCK_SECONDS = self::LEASE_SECONDS + 5;

    /** Somebody looks at an address again within this: a lock runs out, or a rest ends, and the sweep comes every minute. */
    private const int BACK_SECONDS = 180;

    private const float RUN_SECONDS = 10.0;

    private const float SLOW_SECONDS = 1.0;

    /** @param string $name of the drain; $column holds the address of a delivery */
    public function __construct(private string $name, private string $column) {}

    /**
     * @template T of Model
     *
     * @param  Closure(): Builder<T>  $due  the deliveries that are due
     * @param  Closure(string): void  $send  sends the address its next one
     * @return bool is there more for a fresh job?
     */
    public function run(int $most, Closure $due, Closure $send): bool
    {
        $skip = []; // they rest, or another worker is sending to them: it looks for more after each delivery
        $slow = [];
        $until = hrtime(true) / 1e9 + self::RUN_SECONDS;
        for ($sent = 0; $sent < $most && hrtime(true) / 1e9 < $until;) {
            $next = fn (array $not): mixed => $due()->whereNotIn($this->column, $not)->orderBy('next_attempt_at')->orderBy('id')->value($this->column);
            $address = $next([...$skip, ...$slow]) ?? ($slow === [] ? null : $next($skip));
            if (! is_string($address)) {
                return false;
            }
            $lock = Cache::lock("{$this->name}:sending:{$address}", self::LOCK_SECONDS);
            if (! $lock->get()) {
                $skip[] = $address;

                continue;
            }
            if (Cache::has($this->restKey($address))) { // asked with the lock: the worker before may just have said so
                $lock->release();
                $skip[] = $address;

                continue;
            }
            $started = hrtime(true);
            try {
                $send($address);
            } finally {
                $lock->release();
            }
            if ((hrtime(true) - $started) / 1e9 >= self::SLOW_SECONDS) {
                $slow[] = $address;
            }
            $sent++;
        }

        return true;
    }

    /**
     * The one that happened first (its `id` is the time) of those that are due for this address. One that comes back, because it failed or
     * its worker was killed, became due after newer ones that wait: so the last ones to become due are asked, too. Not all of them are
     * sorted by `id`: with 20,000 waiting that took 50 ms for each.
     *
     * @template T of Model
     *
     * @param  Closure(): Builder<T>  $due
     */
    public function first(Closure $due, string $address): ?string
    {
        $mine = fn (): Builder => $due()->where($this->column, $address);
        $ids = array_filter([
            $mine()->orderBy('next_attempt_at')->orderBy('id')->value('id'),
            $mine()->where('next_attempt_at', '>=', now()->subSeconds(self::BACK_SECONDS))->orderByRaw('id::text')->value('id'), // as text: not along the primary key
        ], is_string(...));

        return $ids === [] ? null : min($ids);
    }

    public function rest(string $address): void
    {
        Cache::put($this->restKey($address), 1, self::REST_SECONDS);
    }

    /** Somebody at the address asks for something now. */
    public function wake(string $address): void
    {
        Cache::forget($this->restKey($address));
    }

    private function restKey(string $address): string
    {
        return "{$this->name}:resting:{$address}";
    }
}
