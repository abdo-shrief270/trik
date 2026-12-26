<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Queue\Turns;
use Illuminate\Cache\RedisStore;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\Exceptions\NumberTaken;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Who takes a number's messages (ProcessWebhookEvents): one worker at a time, from before it reads a batch until the
 * batch's events are published. A killed worker frees the number at once, a slow one keeps it. Two parts:
 *
 *  - **An advisory lock of the worker's PostgreSQL session**, on the shard that has the number. It ends with the
 *    session, so with the process, after the open transaction is rolled back or committed, and never before. No time runs out.
 *  - **A note in Redis,** for what the session can't know. While a batch is being stored it isn't needed: without its
 *    session a worker can't commit. After the commit it is: a worker that only lost its connection (PostgreSQL started
 *    again, a failover) lives on and publishes. So the note says `publishing` before the commit and is renewed on the way;
 *    who finds one takes the number over after SILENT_SECONDS without a sign. publishing() fails, and with it the
 *    commit, when the number was taken over.
 *
 * The note is also the lock of v1.12.0 and before, which knows no other: under its name and for its time (SECONDS), so the
 * two releases respect each other during a deploy and after a rollback. A note that isn't ours is waited out.
 *
 * It needs sessions: behind a pooler that shares them between transactions neither this nor the tenancy works (ADR 0015).
 * With another cache store than Redis the note is a plain lock: it runs out after SECONDS when its worker was killed.
 */
final class NumberLock
{
    /** Longer than any job lives (60 s). */
    public const int SECONDS = 75;

    /** One reaction (a job queued, a query) takes milliseconds. Only counts for a worker that lost its database session. */
    public const int SILENT_SECONDS = 5;

    private const string OURS = 'session:';

    /** @var array<string, true> held by this process: PostgreSQL gives a session the same lock twice */
    private static array $held = [];

    /** hrtime(true): a clock that is set back must not keep alive() quiet */
    private int $signed;

    private function __construct(private readonly string $numberId, private readonly string $token, private readonly Connection $db, private PDO $session)
    {
        $this->signed = hrtime(true);
    }

    public static function name(string $numberId): string
    {
        return 'whatsapp-drain:'.$numberId;
    }

    /** Null when another worker has it. Must run inside the number's workspace. Always release() it. */
    public static function take(string $numberId): ?self
    {
        if (isset(self::$held[$numberId])) {
            return null;
        }
        $db = DB::connection();
        if (! self::lockSession($db, $numberId)) {
            return null;
        }
        $lock = new self($numberId, self::OURS.Str::random(20), $db, $db->getPdo());
        self::$held[$numberId] = true;
        try {
            $before = $lock->write();
        } catch (Throwable $e) {
            $lock->release();

            throw $e;
        }
        if ($before === null) {
            $lock->release();

            return null;
        }
        if ($before !== '') {
            // what the dead worker kept back for its batch would wait for its hold otherwise
            app(Turns::class)->releaseGroup(self::name($numberId));
            if ($before === 'publishing') {
                Log::warning('A worker died while it published what a batch of messages sets off: some of it may be missing.', ['number_id' => $numberId]);
            }
        }

        return $lock;
    }

    /**
     * First in each transaction that takes deliveries. Laravel opens a new session by itself when the old one is gone, and
     * the lock went with it: who takes the number now would skip the rows this worker locks (SKIP LOCKED) and store the
     * later ones first. So it is taken again from the start, or left to who has it.
     */
    public function reading(): void
    {
        if ($this->db->getPdo() !== $this->session) {
            throw new NumberTaken;
        }
    }

    /** Before the commit of a batch: from now on others respect this worker also without its session. */
    public function publishing(): void
    {
        $this->reading();
        if (! $this->sign()) {
            throw new NumberTaken;
        }
    }

    /** While the events are published, after each: this worker lives. Never fails: what is stored must be published. */
    public function alive(): void
    {
        if (hrtime(true) - $this->signed < 1_000_000_000) {
            return;
        }
        rescue(function (): void {
            $this->sign();
            if ($this->db->getPdo() !== $this->session && self::lockSession($this->db, $this->numberId)) {
                $this->session = $this->db->getPdo(); // a listener opened a new one: the lock belongs in it
            }
        });
    }

    public function release(): void
    {
        try {
            $this->erase();
        } finally {
            unset(self::$held[$this->numberId]);
            if ($this->db->getRawPdo() === $this->session) { // another one never had it, or lost it with the old
                try {
                    // on this very session (Laravel would open a new one for it), and in one round trip instead of a prepared statement's
                    $this->session->exec('select pg_advisory_unlock(hashtextextended('.$this->session->quote(self::name($this->numberId)).', 0))');
                } catch (Throwable) {
                    $this->db->disconnect(); // if the session lives on, the lock does, too: end it
                }
            }
        }
    }

    private static function lockSession(Connection $db, string $numberId): bool
    {
        return (bool) $db->scalar('select pg_try_advisory_lock(hashtextextended(?, 0))', [self::name($numberId)]);
    }

    /** @return string|null null: somebody has the number; '': nobody had it; else what the dead worker was doing */
    private function write(): ?string
    {
        if (! self::redis() instanceof RedisStore) {
            return Cache::lock(self::name($this->numberId), self::SECONDS, $this->token)->get() ? '' : null;
        }
        $before = $this->run(<<<'LUA'
            local note, before = redis.call('get', KEYS[1]), ''
            if note then
                if string.sub(note, 1, #ARGV[3]) ~= ARGV[3] then return 'taken' end
                before = string.match(note, ':(%a+)$')
                if before == 'publishing' and tonumber(ARGV[2]) - redis.call('pttl', KEYS[1]) < tonumber(ARGV[4]) then return 'taken' end
            end
            redis.call('set', KEYS[1], ARGV[1] .. ':storing', 'PX', ARGV[2])
            return before
            LUA, [self::OURS, self::SILENT_SECONDS * 1000]);

        return $before === 'taken' ? null : $before;
    }

    private function sign(): bool
    {
        $this->signed = hrtime(true);
        if (! self::redis() instanceof RedisStore) {
            return true; // nobody takes a plain lock over
        }

        return $this->run(<<<'LUA'
            local note = redis.call('get', KEYS[1])
            if not note or string.sub(note, 1, #ARGV[1]) ~= ARGV[1] then return 'lost' end
            redis.call('set', KEYS[1], ARGV[1] .. ':publishing', 'PX', ARGV[2])
            return 'kept'
            LUA) === 'kept';
    }

    private function erase(): void
    {
        if (! self::redis() instanceof RedisStore) {
            Cache::restoreLock(self::name($this->numberId), $this->token)->release();

            return;
        }
        $this->run(<<<'LUA'
            local note = redis.call('get', KEYS[1])
            if note and string.sub(note, 1, #ARGV[1]) == ARGV[1] then redis.call('del', KEYS[1]) end
            return ''
            LUA);
    }

    /** @param list<int|string> $more ARGV[3] and on, after this worker's token and the note's time */
    private function run(string $script, array $more = []): string
    {
        $store = self::redis();
        assert($store instanceof RedisStore);
        $answer = $store->lockConnection()->command('eval', [$script, [$store->getPrefix().self::name($this->numberId), $this->token, self::SECONDS * 1000, ...$more], 1]);

        return is_string($answer) ? $answer : throw new RuntimeException('The note of a WhatsApp number could not be read or changed in Redis.');
    }

    private static function redis(): mixed
    {
        return Cache::getStore();
    }
}
