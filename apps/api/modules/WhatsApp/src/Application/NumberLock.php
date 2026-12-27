<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Database\Kept;
use Illuminate\Cache\RedisStore;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\Exceptions\NumberTaken;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Who takes a number's messages (ProcessWebhookEvents): one worker at a time, from before it reads a batch until what the
 * batch sets off is queued. A killed worker frees the number at once, a slow one keeps it.
 *
 * **It is an advisory lock of the worker's PostgreSQL session**, on the shard that has the number. It ends with the
 * session, so with the process, after the open transaction is rolled back or committed, and never before. No time runs out.
 * A worker that only lost its connection (PostgreSQL started again, a failover) can't commit any more; and what it had to
 * queue after its last commit is stored with the batch (Reactions), so the next worker queues it first, and nobody twice.
 *
 * **Beside it a note in Redis**: the lock of v1.12.0 and before, which knows no other, under its name and for its time (SECONDS). So
 * the releases respect each other during a deploy and after a rollback; a note that isn't ours is waited out. It also tells
 * a worker before its commit that the number was taken over meanwhile (committing()).
 *
 * It needs sessions: behind a pooler that shares them between transactions neither this nor the tenancy works (ADR 0015).
 * With another cache store than Redis the note is a plain lock: it runs out after SECONDS when its worker was killed.
 */
final class NumberLock
{
    /** Longer than any job lives (60 s). */
    public const int SECONDS = 75;

    /**
     * A note that says `publishing` is from the first version of this lock: its worker queues after its commit what isn't stored
     * anywhere, so without a session it still counts, until it gave no sign for this long.
     */
    public const int SILENT_SECONDS = 5;

    private const string OURS = 'session:';

    /** @var array<string, true> held by this process: PostgreSQL gives a session the same lock twice */
    private static array $held = [];

    private function __construct(private readonly string $numberId, private readonly string $token, private readonly Connection $db, private readonly PDO $session) {}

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
            $mine = $lock->write();
        } catch (Throwable $e) {
            $lock->release();

            throw $e;
        }
        if (! $mine) {
            $lock->release();

            return null;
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

    /** Last in each of these transactions: is the number still this worker's? */
    public function committing(): void
    {
        $this->reading();
        if (! $this->sign()) {
            throw new NumberTaken;
        }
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
        return (bool) (Kept::select('select pg_try_advisory_lock(hashtextextended(?, 0)) as mine', [self::name($numberId)], $db)[0]->mine ?? false);
    }

    /** False when somebody else has the number: a worker of the release before, or one that gave signs lately. */
    private function write(): bool
    {
        if (! self::redis() instanceof RedisStore) {
            return Cache::lock(self::name($this->numberId), self::SECONDS, $this->token)->get();
        }

        return $this->run(<<<'LUA'
            local note = redis.call('get', KEYS[1])
            if note then
                if string.sub(note, 1, #ARGV[3]) ~= ARGV[3] then return 'taken' end
                if string.match(note, ':(%a+)$') == 'publishing' and tonumber(ARGV[2]) - redis.call('pttl', KEYS[1]) < tonumber(ARGV[4]) then return 'taken' end
            end
            redis.call('set', KEYS[1], ARGV[1] .. ':storing', 'PX', ARGV[2])
            return 'mine'
            LUA, [self::OURS, self::SILENT_SECONDS * 1000]) === 'mine';
    }

    private function sign(): bool
    {
        if (! self::redis() instanceof RedisStore) {
            return true; // nobody takes a plain lock over
        }

        return $this->run(<<<'LUA'
            local note = redis.call('get', KEYS[1])
            if not note or string.sub(note, 1, #ARGV[1]) ~= ARGV[1] then return 'lost' end
            redis.call('pexpire', KEYS[1], ARGV[2])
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
