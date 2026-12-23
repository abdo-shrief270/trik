<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use stdClass;

/**
 * What's new (ui-refresh A11): release notes for sellers. Staff write them in Trik HQ (`platform.maintenance.manage`,
 * a fresh code, a reason, audited); every signed-in user reads the published ones in the help menu, with how many are
 * new since they last opened it. The same for every workspace: nothing here is tenant data. Empty until staff publish
 * an entry, so there is nothing to switch on.
 */
final class WhatsNew
{
    /** How many entries a seller sees (newest first), and so the most the unread count can be. */
    public const int FEED = 30;

    public function __construct(private readonly PlatformAudit $audit, private readonly StaffContext $staff) {}

    /** @return array{data: list<array<string, mixed>>, meta: array{unread: int, seen_at: string|null}} */
    public function forUser(string $userId): array
    {
        $seen = Catalog::table('platform_whats_new_reads')->where('user_id', $userId)->value('seen_at');
        $seenAt = $seen !== null ? Carbon::parse((string) $seen) : null;
        $rows = Catalog::table('platform_whats_new')->whereNull('withdrawn_at')->where('published_at', '<=', now())
            ->orderByDesc('published_at')->orderByDesc('id')->limit(self::FEED)->get();
        $entries = array_values($rows->map(fn (stdClass $r): array => [
            ...self::present($r),
            'unread' => $seenAt === null || Carbon::parse((string) $r->published_at)->gt($seenAt),
        ])->all());

        return ['data' => $entries, 'meta' => [
            'unread' => count(array_filter($entries, fn (array $e): bool => $e['unread'])),
            'seen_at' => $seenAt?->utc()->toIso8601String(),
        ]];
    }

    /** The user opened the feed: everything published until now is read. */
    public function markSeen(string $userId): void
    {
        Catalog::table('platform_whats_new_reads')->upsert([['user_id' => $userId, 'seen_at' => now()]], ['user_id'], ['seen_at']);
    }

    /** @return list<array<string, mixed>> every entry, newest first, withdrawn and scheduled ones too (staff) */
    public function all(): array
    {
        return array_values(Catalog::table('platform_whats_new')->orderByDesc('published_at')->orderByDesc('id')->limit(200)->get()
            ->map(fn (stdClass $r): array => [...self::present($r), 'withdrawn_at' => self::iso($r->withdrawn_at), 'created_by' => (string) $r->created_by])->all());
    }

    /**
     * @param  array{kind: string, version?: string|null, title_ar: string, title_en: string, body_ar: string, body_en: string, link?: string|null, published_at?: string|null}  $in
     * @return array<string, mixed>
     */
    public function publish(array $in, string $reason): array
    {
        $id = (string) Str::uuid7();
        $at = isset($in['published_at']) ? Carbon::parse($in['published_at'])->utc() : now(); // UTC: a bound date is written without its offset
        Catalog::transaction(function () use ($id, $in, $at, $reason): void {
            Catalog::table('platform_whats_new')->insert([
                'id' => $id, 'kind' => $in['kind'], 'version' => $in['version'] ?? null,
                'title_ar' => trim($in['title_ar']), 'title_en' => trim($in['title_en']), 'body_ar' => trim($in['body_ar']), 'body_en' => trim($in['body_en']),
                'link' => $in['link'] ?? null, 'published_at' => $at, 'created_by' => (string) $this->staff->email(), 'created_at' => now(),
            ]);
            $this->audit->record('whats_new.published', (string) $this->staff->email(), ['whats_new', $id], null, null, $reason,
                ['kind' => $in['kind'], 'version' => $in['version'] ?? null, 'published_at' => $at->toIso8601String()]);
        });

        return $this->find($id);
    }

    /** @return array<string, mixed> Takes an entry off the feed (it stays in HQ, marked withdrawn). */
    public function withdraw(string $id, string $reason): array
    {
        $row = Catalog::table('platform_whats_new')->where('id', $id)->first() ?? throw Problem::notFound();
        if ($row->withdrawn_at !== null) {
            throw Problem::make(409, 'whats-new-withdrawn', 'This entry was already withdrawn.');
        }
        Catalog::transaction(function () use ($id, $reason): void {
            Catalog::table('platform_whats_new')->where('id', $id)->update(['withdrawn_at' => now()]);
            $this->audit->record('whats_new.withdrawn', (string) $this->staff->email(), ['whats_new', $id], null, null, $reason);
        });

        return $this->find($id);
    }

    /** @return array<string, mixed> */
    private function find(string $id): array
    {
        $r = Catalog::table('platform_whats_new')->where('id', $id)->first() ?? throw Problem::notFound();

        return [...self::present($r), 'withdrawn_at' => self::iso($r->withdrawn_at), 'created_by' => (string) $r->created_by];
    }

    /** @return array<string, mixed> */
    private static function present(stdClass $r): array
    {
        return [
            'id' => (string) $r->id, 'kind' => (string) $r->kind, 'version' => $r->version !== null ? (string) $r->version : null,
            'title' => ['ar' => (string) $r->title_ar, 'en' => (string) $r->title_en],
            'body' => ['ar' => (string) $r->body_ar, 'en' => (string) $r->body_en],
            'link' => $r->link !== null ? (string) $r->link : null,
            'published_at' => self::iso($r->published_at),
        ];
    }

    private static function iso(mixed $v): ?string
    {
        return $v !== null ? Carbon::parse((string) $v)->utc()->toIso8601String() : null;
    }
}
