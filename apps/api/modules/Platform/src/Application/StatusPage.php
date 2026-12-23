<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardRouter;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * The public status page's data (#440, ADR 0014 §5): component states computed from health signals (lab workspaces
 * excluded), worsened (never improved) by the incidents and maintenance staff write in Trik HQ.
 *
 * Published at `GET /v1/status`, cached 30 s. It never says why in technical terms: states and staff-written text
 * only, no errors, hostnames or numbers.
 */
final class StatusPage
{
    public const array COMPONENTS = ['website', 'web_app', 'api', 'whatsapp_receiving', 'whatsapp_sending', 'store_sync', 'realtime', 'email'];

    public const array INCIDENT_STATUSES = ['investigating', 'identified', 'monitoring', 'resolved'];

    public const array MAINTENANCE_STATUSES = ['scheduled', 'in_progress', 'completed'];

    private const string CACHE_KEY = 'status-page';

    /** worst wins */
    private const array RANK = ['operational' => 0, 'maintenance' => 1, 'degraded' => 2, 'outage' => 3];

    public function __construct(private readonly PlatformAudit $audit, private readonly StaffContext $staff, private readonly SystemHealth $health) {}

    /** @return array<string, mixed> the public document, cached 30 s */
    public function public(): array
    {
        /** @var array<string, mixed> */
        return Cache::remember(self::CACHE_KEY, 30, fn (): array => $this->build());
    }

    /**
     * status_signals() over every shard (ADR 0015): counts add up, the oldest backlog wins.
     *
     * @return array<string, int>
     */
    private static function signals(): array
    {
        $s = [];
        $all = app(ShardRouter::class)->all(fn (Connection $db): array => [(array) json_decode((string) $db->scalar('select status_signals()'), true)]);
        foreach ($all as $one) {
            foreach ($one as $key => $value) {
                $s[$key] = str_ends_with((string) $key, '_seconds') ? max($s[$key] ?? 0, (int) $value) : ($s[$key] ?? 0) + (int) $value;
            }
        }

        return $s;
    }

    /** @return array<string, string> component → state, from the signals alone */
    public function computed(): array
    {
        $s = self::signals();
        $lag = $this->queueLag();
        $state = array_fill_keys(self::COMPONENTS, 'operational');

        // WhatsApp receiving: how long the oldest unprocessed delivery has waited; deliveries giving up
        $state['whatsapp_receiving'] = self::worst(
            self::threshold((int) ($s['whatsapp_backlog_seconds'] ?? 0), 120, 600),
            (int) ($s['whatsapp_parked_1h'] ?? 0) > 20 ? 'degraded' : 'operational',
        );
        // WhatsApp sending: the share of sends failing in 15 minutes (from 20 sends up), and sends stuck in the queue
        $sends = (int) ($s['sends_15m'] ?? 0);
        $rate = $sends >= 20 ? ((int) ($s['sends_failed_15m'] ?? 0)) / $sends : 0.0;
        $state['whatsapp_sending'] = self::worst(
            $rate >= 0.5 ? 'outage' : ($rate >= 0.1 ? 'degraded' : 'operational'),
            (int) ($s['sends_stuck'] ?? 0) > 0 ? 'degraded' : 'operational',
        );
        // store sync: stores retry for hours, so a longer allowance
        $state['store_sync'] = self::worst(
            self::threshold((int) ($s['store_backlog_seconds'] ?? 0), 300, 1800),
            (int) ($s['store_parked_1h'] ?? 0) > 20 ? 'degraded' : 'operational',
        );
        // email: queued mail that failed in the last hour, counted up to 10 (all that changes the state). Read through
        // the partial index on mail failures only (failed_jobs can hold millions), so a flood of other failures can't
        // hide them and the read stays under a millisecond.
        $mail = (int) (Catalog::selectOne(
            'select count(*) as n from (select 1 from failed_jobs where failed_at > ? and '.FailedJobs::MAIL_SQL.' limit 10) r',
            [now()->utc()->subHour()->format('Y-m-d H:i:s')],
        )->n ?? 0);
        $state['email'] = $mail >= 10 ? 'outage' : ($mail > 0 ? 'degraded' : 'operational');
        // real time: Centrifugo answers (when it is set up)
        if ((string) config('services.centrifugo.url') !== '') {
            try {
                $this->health->centrifugo();
            } catch (Throwable) {
                $state['realtime'] = 'outage';
            }
        }
        // queue lag holds up everything that runs from the queue
        $queue = self::threshold($lag, 300, 900);
        foreach (['whatsapp_receiving', 'whatsapp_sending', 'store_sync', 'email'] as $c) {
            $state[$c] = self::worst($state[$c], $queue);
        }

        return $state;
    }

    /**
     * @param  array{kind: string, status: string, impact: string, components: list<string>, title_ar: string, title_en: string, body_ar: string, body_en: string, scheduled_start?: string|null, scheduled_end?: string|null, safe_ar?: string|null, safe_en?: string|null}  $in
     * @return array<string, mixed>
     */
    public function open(array $in): array
    {
        $maintenance = $in['kind'] === 'maintenance';
        $this->checkStatus($in['kind'], $in['status']);
        if ($maintenance && (empty($in['scheduled_start']) || empty($in['scheduled_end']))) {
            throw Problem::invalid(['scheduled_start' => ['Planned maintenance needs a start and an end.']]);
        }
        // UTC: a bound date is written without its offset
        $start = $maintenance ? Carbon::parse((string) $in['scheduled_start'])->utc() : now();
        $end = $maintenance ? Carbon::parse((string) $in['scheduled_end'])->utc() : null;
        if ($end !== null && $end->lte($start)) {
            throw Problem::invalid(['scheduled_end' => ['The end must be after the start.']]);
        }

        $id = (string) Str::uuid7();
        Catalog::transaction(function () use ($id, $in, $start, $end, $maintenance): void {
            Catalog::table('platform_status_incidents')->insert([
                'id' => $id, 'kind' => $in['kind'], 'status' => $in['status'], 'impact' => $in['impact'],
                'components' => json_encode(array_values(array_unique($in['components']))), 'title_ar' => trim($in['title_ar']), 'title_en' => trim($in['title_en']),
                'scheduled_start' => $maintenance ? $start : null, 'scheduled_end' => $end, 'started_at' => $start,
                'resolved_at' => in_array($in['status'], ['resolved', 'completed'], true) ? now() : null, 'created_by' => (string) $this->staff->email(),
                ...self::safeColumns($in),
            ]);
            $this->addUpdate($id, $in['status'], $in['body_ar'], $in['body_en']);
        });
        $this->audit->record("status.{$in['kind']}_opened", (string) $this->staff->email(), ['status_incident', $id], null, null, $in['title_en'],
            ['impact' => $in['impact'], 'components' => $in['components'], 'status' => $in['status']]);
        Cache::forget(self::CACHE_KEY);

        return $this->find($id);
    }

    /**
     * @param  array{status: string, body_ar: string, body_en: string, impact?: string|null, components?: list<string>|null, safe_ar?: string|null, safe_en?: string|null}  $in
     * @return array<string, mixed>
     */
    public function update(string $id, array $in): array
    {
        $row = Catalog::table('platform_status_incidents')->where('id', $id)->first() ?? throw Problem::notFound();
        if ($row->resolved_at !== null) {
            throw Problem::make(409, 'incident-closed', 'This is already resolved or completed.');
        }
        $this->checkStatus((string) $row->kind, $in['status']);
        Catalog::transaction(function () use ($id, $in): void {
            Catalog::table('platform_status_incidents')->where('id', $id)->update(array_filter([
                'status' => $in['status'],
                'impact' => $in['impact'] ?? null,
                'components' => isset($in['components']) ? json_encode(array_values(array_unique($in['components']))) : null,
                'resolved_at' => in_array($in['status'], ['resolved', 'completed'], true) ? now() : null,
                'updated_at' => now(),
            ], fn ($v): bool => $v !== null) + self::safeColumns($in));
            $this->addUpdate($id, $in['status'], $in['body_ar'], $in['body_en']);
        });
        $this->audit->record('status.updated', (string) $this->staff->email(), ['status_incident', $id], null, null, (string) $row->title_en, ['status' => $in['status']]);
        Cache::forget(self::CACHE_KEY);

        return $this->find($id);
    }

    /** @return list<array<string, mixed>> the incidents and maintenance of the last 90 days, newest first (staff); one kind or both */
    public function recent(?string $kind = null): array
    {
        return $this->incidents(Catalog::table('platform_status_incidents')
            ->where(fn ($q) => $q->where('started_at', '>', now()->subDays(90))->orWhere('scheduled_start', '>', now()))
            ->when($kind !== null, fn ($q) => $q->where('kind', $kind))
            ->orderByDesc('started_at')->limit(100)->get(), staff: true);
    }

    /** How far back the public history goes (ui-refresh C10: "the page keeps 12 months"). */
    public const int HISTORY_MONTHS = 12;

    /**
     * The public history (ui-refresh C10): incidents and maintenance that started in the last HISTORY_MONTHS months
     * (planned maintenance that hasn't started yet included), newest first, one kind or both; at most 200. Staff-written
     * text and states only, like /v1/status. Cached 60 s per kind.
     *
     * @return list<array<string, mixed>>
     */
    public function history(?string $kind): array
    {
        /** @var list<array<string, mixed>> */
        return Cache::remember(self::CACHE_KEY.':history:'.($kind ?? 'all'), 60, fn (): array => $this->incidents(Catalog::table('platform_status_incidents')
            ->where(fn ($q) => $q->where('started_at', '>', now()->subMonths(self::HISTORY_MONTHS))->orWhere('scheduled_start', '>', now()))
            ->when($kind !== null, fn ($q) => $q->where('kind', $kind))
            ->orderByDesc('started_at')->limit(200)->get(), staff: false));
    }

    /** @return array<string, mixed> one incident for the public page (ui-refresh C11); 404 when older than the history */
    public function publicIncident(string $id): array
    {
        return $this->incidents(Catalog::table('platform_status_incidents')->where('id', $id)
            ->where(fn ($q) => $q->where('started_at', '>', now()->subMonths(self::HISTORY_MONTHS))->orWhere('scheduled_start', '>', now()))
            ->get(), staff: false)[0] ?? throw Problem::notFound();
    }

    /** @return array<string, mixed> */
    private function build(): array
    {
        $computed = $this->computed();
        $rows = Catalog::table('platform_status_incidents')
            ->where(fn ($q) => $q->whereNull('resolved_at')->orWhere('resolved_at', '>', now()->subDays(14)))
            ->orderByDesc('started_at')->limit(50)->get();
        $open = $rows->whereNull('resolved_at');
        $state = $computed;
        // 1. maintenance that is running: its components show as maintenance (expected), not as broken
        foreach ($open->where('kind', 'maintenance') as $r) {
            $running = $r->status === 'in_progress' || ($r->status === 'scheduled' && Carbon::parse((string) $r->scheduled_start)->isPast()
                && ($r->scheduled_end === null || Carbon::parse((string) $r->scheduled_end)->isFuture()));
            foreach ($running ? (array) json_decode((string) $r->components, true) : [] as $c) {
                if (isset($state[$c])) {
                    $state[$c] = 'maintenance';
                }
            }
        }
        // 2. incidents staff declared: they only ever make a component look worse
        foreach ($open->where('kind', 'incident') as $r) {
            $declared = match ((string) $r->impact) {
                'major', 'critical' => 'outage', 'minor' => 'degraded', default => 'operational'
            };
            foreach ((array) json_decode((string) $r->components, true) as $c) {
                if (isset($state[$c])) {
                    $state[$c] = self::worst($state[$c], $declared);
                }
            }
        }

        return [
            'updated_at' => now()->toIso8601String(),
            'overall' => array_reduce($state, fn (string $carry, string $s): string => self::worst($carry, $s), 'operational'),
            'components' => array_map(fn (string $c): array => ['key' => $c, 'state' => $state[$c]], self::COMPONENTS),
            'incidents' => $this->incidents($rows, staff: false),
        ];
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     * @return list<array<string, mixed>>
     */
    private function incidents(Collection $rows, bool $staff): array
    {
        $updates = Catalog::table('platform_status_updates')->whereIn('incident_id', $rows->pluck('id'))->orderByDesc('created_at')->get()->groupBy('incident_id');

        return array_values($rows->map(fn (stdClass $r): array => [
            'id' => (string) $r->id, 'kind' => (string) $r->kind, 'status' => (string) $r->status, 'impact' => (string) $r->impact,
            'components' => array_values((array) json_decode((string) $r->components, true)),
            'title' => ['ar' => (string) $r->title_ar, 'en' => (string) $r->title_en],
            // what customers don't have to worry about (C11), when staff wrote it
            'safe' => $r->safe_ar === null || $r->safe_en === null ? null : ['ar' => (string) $r->safe_ar, 'en' => (string) $r->safe_en],
            'started_at' => self::iso($r->started_at), 'resolved_at' => self::iso($r->resolved_at),
            'scheduled_start' => self::iso($r->scheduled_start), 'scheduled_end' => self::iso($r->scheduled_end),
            // how long it lasted (ui-refresh C10, C11): to its resolution, or so far while open; null before it starts
            ...self::duration($r),
            'updates' => array_values(($updates[$r->id] ?? collect())->map(fn (stdClass $u): array => [
                'status' => (string) $u->status, 'body' => ['ar' => (string) $u->body_ar, 'en' => (string) $u->body_en], 'at' => self::iso($u->created_at),
                ...($staff ? ['by' => (string) $u->created_by] : []),
            ])->all()),
            ...($staff ? ['created_by' => (string) $r->created_by] : []),
        ])->all());
    }

    /** @return array{duration_seconds: int|null, ongoing: bool} */
    private static function duration(stdClass $r): array
    {
        $start = Carbon::parse((string) $r->started_at);
        if ($start->isFuture()) {
            return ['duration_seconds' => null, 'ongoing' => false];
        }
        // signed: maintenance closed before its planned start lasted 0 seconds
        $end = $r->resolved_at !== null ? Carbon::parse((string) $r->resolved_at) : now();

        return ['duration_seconds' => max(0, (int) $start->diffInSeconds($end)), 'ongoing' => $r->resolved_at === null];
    }

    /** @return array<string, mixed> */
    private function find(string $id): array
    {
        return $this->incidents(Catalog::table('platform_status_incidents')->where('id', $id)->get(), staff: true)[0] ?? throw Problem::notFound();
    }

    /**
     * The "what is safe" text as sent: left as it is when not named, cleared when null.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, string|null>
     */
    private static function safeColumns(array $in): array
    {
        if (! array_key_exists('safe_ar', $in) && ! array_key_exists('safe_en', $in)) {
            return [];
        }
        $text = fn (mixed $v): ?string => is_string($v) && trim($v) !== '' ? trim($v) : null;

        return ['safe_ar' => $text($in['safe_ar'] ?? null), 'safe_en' => $text($in['safe_en'] ?? null)];
    }

    private function addUpdate(string $id, string $status, string $ar, string $en): void
    {
        Catalog::table('platform_status_updates')->insert([
            'id' => (string) Str::uuid7(), 'incident_id' => $id, 'status' => $status, 'body_ar' => trim($ar), 'body_en' => trim($en),
            'created_by' => (string) $this->staff->email(), 'created_at' => now(),
        ]);
    }

    private function checkStatus(string $kind, string $status): void
    {
        if (! in_array($status, $kind === 'maintenance' ? self::MAINTENANCE_STATUSES : self::INCIDENT_STATUSES, true)) {
            throw Problem::invalid(['status' => ["Not a status for {$kind}."]]);
        }
    }

    /** Seconds the oldest job on the default queue has waited (0 when it can't tell). */
    private function queueLag(): int
    {
        try {
            $q = Queue::connection();
            $oldest = method_exists($q, 'creationTimeOfOldestPendingJob') ? $q->creationTimeOfOldestPendingJob('default') : null;

            return $oldest !== null ? max(0, now()->getTimestamp() - (int) $oldest) : 0;
        } catch (Throwable) {
            return 0;
        }
    }

    private static function threshold(int $seconds, int $degraded, int $outage): string
    {
        return $seconds >= $outage ? 'outage' : ($seconds >= $degraded ? 'degraded' : 'operational');
    }

    private static function worst(string $a, string $b): string
    {
        return self::RANK[$b] > self::RANK[$a] ? $b : $a;
    }

    private static function iso(mixed $v): ?string
    {
        return $v !== null ? Carbon::parse((string) $v)->utc()->toIso8601String() : null;
    }
}
