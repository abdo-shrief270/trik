<?php

declare(strict_types=1);

namespace App\Support\Features;

use App\Support\Sharding\Catalog;

/**
 * Keeps the feature state read from the cache for the rest of the request (or job), so resolving many features is one
 * cached read (FLAGS.md, "Must hold"). It lives in a scoped binding: Octane and the queue worker drop it between
 * requests and jobs. An entry is kept at most two seconds of real time (a long console command still sees a change
 * soon), and this process's own changes drop it at once (invalidate()).
 */
final class Memo
{
    private const float LIFETIME = 2.0;

    /** A command that walks every workspace keeps only the last ones. */
    private const int MOST = 200;

    /** @var array<string, array{0: float, 1: mixed}> */
    private array $entries = [];

    /** Bumped by every forget: a value loaded while a change happened in this process is not kept. */
    private int $epoch = 0;

    public static function epoch(): int
    {
        return self::instance()->epoch;
    }

    public static function get(string $key): mixed
    {
        $memo = self::instance();
        $entry = $memo->entries[$key] ?? null;
        if ($entry === null) {
            return null;
        }
        if (microtime(true) - $entry[0] > self::LIFETIME) {
            unset($memo->entries[$key]);

            return null;
        }

        return $entry[1];
    }

    /** Keeps the value unless something was forgotten since $epoch (read before loading it). */
    public static function put(string $key, mixed $value, int $epoch): void
    {
        $memo = self::instance();
        if ($memo->epoch === $epoch) {
            if (count($memo->entries) >= self::MOST) {
                $memo->entries = [];
            }
            $memo->entries[$key] = [microtime(true), $value];
        }
    }

    public static function forget(string $key): void
    {
        $memo = self::instance();
        unset($memo->entries[$key]);
        $memo->epoch++;
    }

    /**
     * Forgets now, and again when the catalog transaction around this change commits or rolls back (a read inside the
     * transaction may have kept a value that never happened).
     */
    public static function forgetAround(string $key): void
    {
        self::forget($key);
        $catalog = Catalog::connection()->getName();
        $transaction = app('db.transactions')->callbackApplicableTransactions()
            ->last(static fn ($t): bool => $t->connection === $catalog);
        if ($transaction !== null) {
            $again = static fn () => self::forget($key);
            $transaction->addCallback($again);
            $transaction->addCallbackForRollback($again);
        }
    }

    public static function flush(): void
    {
        $memo = self::instance();
        $memo->entries = [];
        $memo->epoch++;
    }

    private static function instance(): self
    {
        /** @var self */
        return app(self::class);
    }
}
