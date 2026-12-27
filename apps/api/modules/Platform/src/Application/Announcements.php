<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Http\Problem;
use App\Support\Maintenance\Maintenance;
use App\Support\Realtime\Live;
use App\Support\Sharding\Catalog;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use stdClass;

/**
 * Announcements and maintenance mode (#434, ADR 0013 §8).
 *
 * Staff write them in Trik HQ (audited, with a reason). Sellers read what applies to them: the announcements that are
 * running now for everyone or for one of their workspaces (never which other workspaces one targets), and whether
 * maintenance mode is on.
 */
final class Announcements
{
    public function __construct(private readonly PlatformAudit $audit, private readonly StaffContext $staff) {}

    /**
     * @param  array{tone: string, body_ar: string, body_en: string, starts_at?: string|null, ends_at?: string|null, workspace_ids?: list<string>|null}  $in
     * @return array<string, mixed>
     */
    public function create(array $in, string $reason): array
    {
        // UTC: a bound date is written without its offset
        $starts = isset($in['starts_at']) ? Carbon::parse($in['starts_at'])->utc() : now();
        $ends = isset($in['ends_at']) ? Carbon::parse($in['ends_at'])->utc() : null;
        if ($ends !== null && $ends->lte($starts)) {
            throw Problem::invalid(['ends_at' => ['The end must be after the start.']]);
        }
        $ids = isset($in['workspace_ids']) && $in['workspace_ids'] !== [] ? array_values(array_unique($in['workspace_ids'])) : null;
        if ($ids !== null && Catalog::table('workspaces')->whereIn('id', $ids)->count() !== count($ids)) {
            throw Problem::invalid(['workspace_ids' => ['One of these workspaces does not exist.']]);
        }

        $id = (string) Str::uuid7();
        Catalog::table('platform_announcements')->insert([
            'id' => $id, 'tone' => $in['tone'], 'body_ar' => trim($in['body_ar']), 'body_en' => trim($in['body_en']),
            'workspace_ids' => $ids !== null ? json_encode($ids) : null, 'starts_at' => $starts, 'ends_at' => $ends,
            'created_by' => (string) $this->staff->email(),
        ]);
        self::tell($ids);
        $this->audit->record('announcement.created', (string) $this->staff->email(), ['announcement', $id], null, null, $reason,
            ['tone' => $in['tone'], 'workspaces' => $ids === null ? 'all' : count($ids), 'starts_at' => $starts->toIso8601String(), 'ends_at' => $ends?->toIso8601String()]);

        return $this->find($id);
    }

    /** @return array<string, mixed> Ends it now (or cancels one that hasn't started). */
    public function end(string $id, string $reason): array
    {
        $a = Catalog::table('platform_announcements')->where('id', $id)->first() ?? throw Problem::notFound();
        if ($a->ends_at !== null && Carbon::parse((string) $a->ends_at)->isPast()) {
            throw Problem::make(409, 'announcement-ended', 'This announcement has already ended.');
        }
        $values = ['ends_at' => now(), 'ended_by' => (string) $this->staff->email()];
        if (Carbon::parse((string) $a->starts_at)->isFuture()) {
            $values['starts_at'] = now()->subSecond(); // cancelled before it started: it never shows
        }
        Catalog::table('platform_announcements')->where('id', $id)->update($values);
        self::tell(self::targets($a));
        $this->audit->record('announcement.ended', (string) $this->staff->email(), ['announcement', $id], null, null, $reason);

        return $this->find($id);
    }

    /** @return CursorPaginator<int, stdClass> */
    public function list(int $perPage, ?Cursor $cursor): CursorPaginator
    {
        /** @var CursorPaginator<int, stdClass> $page */
        $page = Catalog::table('platform_announcements')->orderByDesc('starts_at')->orderByDesc('id')->cursorPaginate($perPage, cursor: $cursor);

        return $page;
    }

    /** @return array<string, mixed> for staff */
    public function present(stdClass $a): array
    {
        $ids = self::targets($a);

        return [
            'id' => (string) $a->id, 'tone' => (string) $a->tone, 'body_ar' => (string) $a->body_ar, 'body_en' => (string) $a->body_en,
            'workspace_ids' => $ids,
            'starts_at' => self::iso($a->starts_at), 'ends_at' => self::iso($a->ends_at), 'status' => self::status($a),
            'created_by' => (string) $a->created_by, 'ended_by' => $a->ended_by !== null ? (string) $a->ended_by : null,
        ];
    }

    /**
     * What a seller sees: the announcements running now for everyone or for one of their workspaces, and maintenance.
     *
     * @return array{data: list<array<string, mixed>>, maintenance: array{message_ar: string|null, message_en: string|null, since: string|null}|null}
     */
    public function forUser(string $userId): array
    {
        $mine = Catalog::table('workspaces_members')->where('user_id', $userId)->pluck('workspace_id')->map(fn ($id): string => (string) $id)->all();
        $rows = Catalog::table('platform_announcements')->where('starts_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->where(function ($q) use ($mine): void {
                $q->whereNull('workspace_ids');
                foreach ($mine as $ws) {
                    $q->orWhereRaw('workspace_ids @> ?::jsonb', [json_encode([$ws])]);
                }
            })
            ->orderByRaw("case tone when 'incident' then 0 when 'warning' then 1 else 2 end")->orderByDesc('starts_at')->limit(5)->get();
        $m = Maintenance::state();

        return [
            'data' => array_values($rows->map(function (stdClass $a) use ($mine): array {
                $ids = self::targets($a);

                return [
                    'id' => (string) $a->id, 'tone' => (string) $a->tone, 'body_ar' => (string) $a->body_ar, 'body_en' => (string) $a->body_en,
                    'starts_at' => self::iso($a->starts_at), 'ends_at' => self::iso($a->ends_at),
                    // which of YOUR workspaces it is about; never the others it targets
                    'workspace_ids' => $ids === null ? null : array_values(array_intersect($mine, $ids)),
                ];
            })->all()),
            'maintenance' => $m['enabled'] ? ['message_ar' => $m['message_ar'], 'message_en' => $m['message_en'], 'since' => $m['since']] : null,
        ];
    }

    /**
     * The announcements that begin or end by themselves in this time, and whom that concerns (null: everyone).
     *
     * @return list<array{key: string, at: Carbon, workspaces: list<string>|null}>
     */
    public function turning(Carbon $from, Carbon $to): array
    {
        $turning = [];
        foreach (['starts_at', 'ends_at'] as $moment) {
            foreach (Catalog::table('platform_announcements')->where($moment, '>', $from)->where($moment, '<=', $to)->limit(100)->get(['id', $moment, 'workspace_ids']) as $a) {
                $at = Carbon::parse((string) $a->{$moment});
                $turning[] = ['key' => $a->id.':'.$at->getTimestamp(), 'at' => $at, 'workspaces' => self::targets($a)];
            }
        }

        return $turning;
    }

    /** @param list<string>|null $workspaceIds null: everyone */
    public static function tell(?array $workspaceIds): void
    {
        if ($workspaceIds === null) {
            Live::everyone('notices');
        }
        foreach ($workspaceIds ?? [] as $id) {
            Live::changed($id, 'notices');
        }
    }

    /** @return list<string>|null the workspaces it is for, or null for everyone */
    private static function targets(stdClass $a): ?array
    {
        $ids = $a->workspace_ids !== null ? json_decode((string) $a->workspace_ids, true) : null;

        return is_array($ids) ? array_values(array_map(strval(...), $ids)) : null;
    }

    /** @return array{enabled: bool, message_ar: string|null, message_en: string|null, since: string|null, changed_by: string|null} */
    public function maintenance(): array
    {
        $row = Catalog::table('platform_maintenance')->where('id', 1)->first();

        return [...Maintenance::state(), 'changed_by' => isset($row->changed_by) ? (string) $row->changed_by : null];
    }

    /** @return array{enabled: bool, message_ar: string|null, message_en: string|null, since: string|null, changed_by: string|null} */
    public function setMaintenance(bool $enabled, ?string $messageAr, ?string $messageEn, string $reason): array
    {
        Catalog::transaction(function () use ($enabled, $messageAr, $messageEn, $reason): void {
            Catalog::table('platform_maintenance')->updateOrInsert(['id' => 1], [
                'enabled' => $enabled, 'message_ar' => $enabled ? $messageAr : null, 'message_en' => $enabled ? $messageEn : null,
                'changed_by' => (string) $this->staff->email(), 'changed_at' => now(),
            ]);
            Maintenance::invalidate(); // now (Redis down: the change rolls back) and again once committed
            $this->audit->record($enabled ? 'maintenance.on' : 'maintenance.off', (string) $this->staff->email(), null, null, null, $reason);
        });

        return $this->maintenance();
    }

    /** @return array<string, mixed> */
    private function find(string $id): array
    {
        return $this->present(Catalog::table('platform_announcements')->where('id', $id)->first() ?? throw Problem::notFound());
    }

    private static function status(stdClass $a): string
    {
        return match (true) {
            Carbon::parse((string) $a->starts_at)->isFuture() => 'scheduled',
            $a->ends_at !== null && Carbon::parse((string) $a->ends_at)->lte(now()) => 'ended',
            default => 'running',
        };
    }

    private static function iso(mixed $v): ?string
    {
        return $v !== null ? Carbon::parse((string) $v)->utc()->toIso8601String() : null;
    }
}
