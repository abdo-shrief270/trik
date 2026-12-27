<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Dispatcher;

use Illuminate\Support\Facades\DB;
use Modules\WhatsApp\Application\SendRate;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * A number's clock and pauses in the database (`whatsapp_number_pace`), once it has been handed to the Go dispatcher
 * (ADR 0017): everyone who sends from the number takes the next free moment here, in PHP and in Go, so the two never pass
 * Meta's rate together, also after the switch is off again. In PostgreSQL rather than Redis: the dispatcher's
 * database role may only touch this row, while a Redis password would open the queues and the sessions to it.
 * A number without a row isn't shared with anybody: SendRate and its limiter in Redis, as before. Stateless (Octane).
 */
final class NumberPace
{
    /** Of Meta's rate: requests that leave evenly don't arrive evenly, and a throttle costs more than the rest. */
    public const int PERCENT = 95;

    public static function perSecond(WhatsAppNumber $number): int
    {
        return max(1, min(10_000, intdiv(SendRate::messagesPerSecond($number) * self::PERCENT, 100)));
    }

    /**
     * Gives the number its row, or its new rate. The first moment is a second away: what PHP sent by the limiter in
     * Redis until now counts for that long.
     */
    public static function share(WhatsAppNumber $number): void
    {
        DB::statement(
            "insert into whatsapp_number_pace (number_id, workspace_id, per_second, next_at) values (?, ?, ?, clock_timestamp() + interval '1 second')"
            .' on conflict (number_id) do update set per_second = excluded.per_second, updated_at = now() where whatsapp_number_pace.per_second <> excluded.per_second',
            [$number->id, $number->workspace_id, self::perSecond($number)],
        );
    }

    /**
     * The number's next $count moments, taken: seconds until the first (`wait`) and from one to the next (`gap`), or how long it is paused
     * (`cooling`; nothing taken). Nothing is taken either when the first is more than $within seconds away.
     *
     * @return array{wait: float, gap: float, cooling: int}|null null: the number isn't shared with the dispatcher
     */
    public static function take(string $numberId, int $count = 1, float $within = 3600.0): ?array
    {
        $row = DB::selectOne(
            'update whatsapp_number_pace set next_at = case when cool_until > clock_timestamp() or next_at > clock_timestamp() + make_interval(secs => ?) then next_at else greatest(next_at, clock_timestamp()) + make_interval(secs => ?::double precision / per_second) end'
            .' where number_id = ? returning greatest(0, extract(epoch from old.next_at - clock_timestamp())) as wait, greatest(0, ceil(extract(epoch from cool_until - clock_timestamp()))) as cooling, new.next_at = old.next_at as refused, 1.0 / per_second as gap',
            [$within, $count, $numberId],
        );

        return $row === null ? null : ['wait' => $row->refused ? max((float) $row->wait, $within + 0.001) : (float) $row->wait, 'gap' => (float) $row->gap, 'cooling' => (int) $row->cooling];
    }

    /** Seconds the number is paused for: after a throttle; with $campaigns also while the provider is failing. */
    public static function pausedFor(string $numberId, bool $campaigns = false): int
    {
        $row = DB::selectOne(
            'select greatest(0, ceil(extract(epoch from cool_until - clock_timestamp()))) as cooling, greatest(0, ceil(extract(epoch from hold_until - clock_timestamp()))) as held from whatsapp_number_pace where number_id = ?',
            [$numberId],
        );

        return $row === null ? 0 : max((int) $row->cooling, $campaigns ? (int) $row->held : 0);
    }

    /** PHP was throttled: the dispatcher stops too. Never shortens a longer pause. */
    public static function pause(string $numberId, int $seconds): void
    {
        DB::update(
            'update whatsapp_number_pace set cool_until = greatest(cool_until, clock_timestamp() + make_interval(secs => ?)), updated_at = now() where number_id = ?',
            [$seconds, $numberId],
        );
    }
}
