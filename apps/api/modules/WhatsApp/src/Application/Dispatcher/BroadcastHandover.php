<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Dispatcher;

use App\Support\Contacts\BlockedNumbers;
use App\Support\Events\Outbox\RedpandaProxy;
use App\Support\Features\Features;
use App\Support\Messaging\PersonalLinks;
use App\Support\Queue\CampaignQueue;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\WhatsApp\Application\BroadcastCounters;
use Modules\WhatsApp\Application\Jobs\DrainBroadcast;
use Modules\WhatsApp\Application\SendRate;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Throwable;

/**
 * Hands a broadcast's sends to the Go dispatcher (ADR 0017) instead of sending them here, where `go_dispatcher` is on
 * (off by default; HQ › Features or FEATURE_GO_DISPATCHER picks workspaces). A run, by a drain job:
 *  - keeps the broadcast's oldest queued sends with the dispatcher, `whatsapp.dispatch_window_seconds` of them: it leases the ones nobody holds,
 *    fails those to blocked customers (#72), adds the personal links (#128) and writes the records to Redpanda;
 *  - comes back every few seconds while something is queued: for the next ones, for retries whose wait is over, and to
 *    give up the sends in doubt.
 * A failed write hands its leases back. That is safe also when the record did arrive: a send belongs to a record only
 * while it still has the very lease the record names.
 *
 * Switching off: the next run sends here again (as many drains as ever: wasPlanned()), what the dispatcher still holds is finished by it, and both take their
 * moments from NumberPace. Switching on: the same the other way round. Stateless (Octane).
 */
final class BroadcastHandover
{
    public const string FEATURE = 'go_dispatcher';

    private const int COME_BACK_SECONDS = 5;

    private const int PUBLISH_AGAIN_SECONDS = 15;

    /** Sends leased by one statement. */
    private const int CLAIM = 2000;

    /** One request to the proxy holds this much at most. */
    private const int REQUEST_BYTES = 800_000;

    private const array PROVIDERS = [Provider::MetaCloud, Provider::Dialog360];

    public function __construct(private readonly BlockedNumbers $blocked, private readonly TenantContext $tenant) {}

    /** Is this number's sending the dispatcher's? The fake and lab providers and test numbers always stay in PHP. */
    public static function takes(WhatsAppNumber $number): bool
    {
        return in_array($number->provider, self::PROVIDERS, true) && ! $number->is_test
            && RedpandaProxy::configured() && Features::enabled(self::FEATURE, (string) $number->workspace_id);
    }

    /**
     * Where a broadcast's job waits. A plan takes a moment and the dispatcher needs the next one within its window, so it goes with
     * everything else; sending keeps a worker for long, and waits behind the rest (CampaignQueue).
     */
    public static function queue(bool $plans, string $broadcastId): string
    {
        return $plans ? (string) config('whatsapp.queue', 'default') : CampaignQueue::of($broadcastId);
    }

    /**
     * Was this broadcast planned here until now? Asked once by a run that sends: planning takes one job, sending as many
     * as whatsapp.broadcast_drains, so that run wakes the others.
     */
    public static function wasPlanned(string $broadcastId): bool
    {
        return Cache::pull(self::key($broadcastId)) !== null;
    }

    private static function key(string $broadcastId): string
    {
        return 'whatsapp-handed-over:'.$broadcastId;
    }

    /** @return int|null seconds until the next run; null: nothing of the broadcast is queued any more */
    public function run(WhatsAppNumber $number, string $broadcastId, TemplateMessage $template): ?int
    {
        NumberPace::share($number);
        Cache::put(self::key($broadcastId), 1, 3600);
        $paused = max(SendRate::coolingFor($number->id), NumberPace::pausedFor($number->id, campaigns: true));
        $window = NumberPace::perSecond($number) * max(1, min(120, (int) config('whatsapp.dispatch_window_seconds', 20)));
        $this->failInDoubt($broadcastId, $window);
        if ($paused > 0) {
            return $this->anyQueued($broadcastId) ? $paused : null;
        }

        $personal = str_contains((string) json_encode($template->components), PersonalLinks::MARKER) ? app(PersonalLinks::class) : null;
        $components = $personal === null ? null : fn (string $phone): array => $personal->personalise($template->components, $phone);
        $until = hrtime(true) + DrainBroadcast::RUN_SECONDS * 1_000_000_000;
        do {
            [$claimed, $lease] = $this->claim($broadcastId, $window);
            $sends = $this->withoutBlocked($broadcastId, $claimed, $lease);
            $records = SendBatch::records($number->workspace_id, $this->tenant->shard() ?? 1, $number->id, $broadcastId, $lease, $template, $sends, $components);
            if (! $this->publish($number, $records, $lease)) {
                return self::PUBLISH_AGAIN_SECONDS;
            }
        } while (count($claimed) === self::CLAIM && hrtime(true) < $until);

        return $claimed !== [] || $this->anyQueued($broadcastId) ? self::COME_BACK_SECONDS : null;
    }

    /**
     * Leases the sends nobody holds among the broadcast's $window oldest queued ones. The lease is the claim's name:
     * no other claim has the same microsecond for a send. One in doubt (attempted, no outcome) is never taken.
     *
     * @return array{list<object{id: string, created_at: string, contact_phone: string}>, string}
     */
    private function claim(string $broadcastId, int $window): array
    {
        /** @var list<object{id: string, created_at: string, contact_phone: string, lease: string}> $rows */
        $rows = DB::select(
            "with lease as materialized (select clock_timestamp() + make_interval(secs => ?) as until), oldest as (select id, created_at from whatsapp_broadcast_sends where broadcast_id = ? and status = 'queued' order by id limit ?),"
            .' free as (select s.id, s.created_at from whatsapp_broadcast_sends s join oldest o on o.id = s.id and o.created_at = s.created_at'
            ." where s.status = 'queued' and (s.lease_until is null or s.lease_until < now()) and not (s.attempts > 0 and s.error is null) order by s.id limit ? for update of s skip locked)"
            .' update whatsapp_broadcast_sends t set lease_until = lease.until from free, lease where t.id = free.id and t.created_at = free.created_at'
            ." returning t.id, to_json(t.created_at) #>> '{}' as created_at, t.contact_phone, to_json(t.lease_until) #>> '{}' as lease",
            [DrainBroadcast::LEASE_SECONDS, $broadcastId, $window, self::CLAIM],
        );
        usort($rows, fn (object $a, object $b): int => strcmp($a->id, $b->id));

        return [$rows, $rows[0]->lease ?? ''];
    }

    /**
     * @param  list<object{id: string, created_at: string, contact_phone: string}>  $sends
     * @return list<object{id: string, created_at: string, contact_phone: string}>
     */
    private function withoutBlocked(string $broadcastId, array $sends, string $lease): array
    {
        $blocked = $sends === [] ? [] : array_flip($this->blocked->blockedAmong(array_map(fn (object $s): string => $s->contact_phone, $sends)));
        if ($blocked === []) {
            return $sends;
        }
        $out = array_values(array_filter($sends, fn (object $s): bool => isset($blocked[$s->contact_phone])));
        BroadcastCounters::moving($broadcastId, 'queued', 'failed', fn (): int => $this->write("status = 'failed', failed_at = now(), error = ?::jsonb, updated_at = now()", [json_encode(DrainBroadcast::BLOCKED)], $out, $lease));

        return array_values(array_filter($sends, fn (object $s): bool => ! isset($blocked[$s->contact_phone])));
    }

    /** @param list<array{key: string, value: array<string, mixed>, sends: list<object{id: string, created_at: string, contact_phone: string}>, bytes: int}> $records */
    private function publish(WhatsAppNumber $number, array $records, string $lease): bool
    {
        while ($records !== []) {
            $request = [];
            $bytes = 0;
            while ($records !== [] && ($request === [] || $bytes + $records[0]['bytes'] <= self::REQUEST_BYTES)) {
                $bytes += $records[0]['bytes'];
                $request[] = array_shift($records);
            }
            try {
                RedpandaProxy::produce(RedpandaProxy::topic(SendBatch::TOPIC), array_map(fn (array $r): array => ['key' => $r['key'], 'value' => $r['value']], $request));
            } catch (Throwable $e) {
                $left = array_merge(...array_map(fn (array $r): array => $r['sends'], [...$request, ...$records]));
                $this->write('', [], $left, $lease);
                Log::warning('whatsapp.dispatcher.publish_failed', ['number_id' => $number->id, 'sends' => count($left), 'exception' => $e::class]);

                return false;
            }
        }

        return true;
    }

    /**
     * Ends the lease of these sends (and sets $set), only where they still have it.
     *
     * @param  list<mixed>  $bindings
     * @param  list<object{id: string, created_at: string, contact_phone: string}>  $sends
     */
    private function write(string $set, array $bindings, array $sends, string $lease): int
    {
        $times = array_map(fn (object $s): string => $s->created_at, $sends);
        if ($times === []) {
            return 0;
        }

        return DB::update(
            'update whatsapp_broadcast_sends set lease_until = null'.($set === '' ? '' : ', '.$set)." where id = any(?::uuid[]) and created_at between ? and ? and status = 'queued' and lease_until = ?::timestamptz",
            [...$bindings, '{'.implode(',', array_map(fn (object $s): string => $s->id, $sends)).'}', min($times), max($times), $lease],
        );
    }

    /** As DrainsBroadcastSends::failInDoubt(), among the oldest only: a begun send is always one of them. */
    private function failInDoubt(string $broadcastId, int $window): void
    {
        BroadcastCounters::moving($broadcastId, 'queued', 'failed', fn (): int => DB::update(
            "with oldest as (select id, created_at from whatsapp_broadcast_sends where broadcast_id = ? and status = 'queued' order by id limit ?)"
            ." update whatsapp_broadcast_sends s set status = 'failed', failed_at = now(), lease_until = null, updated_at = now(), error = ?::jsonb from oldest o"
            ." where s.id = o.id and s.created_at = o.created_at and s.status = 'queued' and s.attempts > 0 and s.error is null and s.lease_until < now()",
            [$broadcastId, $window + self::CLAIM, json_encode(DrainBroadcast::IN_DOUBT)],
        ));
    }

    private function anyQueued(string $broadcastId): bool
    {
        return DB::selectOne("select 1 as ok from whatsapp_broadcast_sends where broadcast_id = ? and status = 'queued' limit 1", [$broadcastId]) !== null;
    }
}
