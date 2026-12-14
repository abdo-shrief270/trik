<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardDirectory;
use App\Support\Sharding\ShardRouter;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Workspaces for Trik HQ (#420), metadata only. The registry tables (workspaces, organizations, members, users) have
 * no row-level security and are read directly; everything inside a workspace comes from the definer functions
 * `admin_workspace_metrics`, `admin_workspace_detail` and `admin_workspaces_by_number` (ADR 0013 §4).
 */
final class WorkspaceDirectory
{
    public function __construct(
        private readonly WorkspaceFeatures $features,
        private readonly ShardDirectory $shards,
        private readonly ShardRouter $router,
    ) {}

    /**
     * Search by id, name or slug, a member's email, or the digits of a WhatsApp number. Newest first.
     * Rows are raw: map them with metrics() and present().
     *
     * @return CursorPaginator<int, stdClass>
     */
    public function search(?string $q, bool $includeLab, int $perPage, mixed $cursor): CursorPaginator
    {
        $q = $q !== null ? trim($q) : '';
        $query = Catalog::table('workspaces as w')
            ->leftJoin('workspaces_organizations as o', 'o.id', '=', 'w.organization_id')
            ->select('w.id', 'w.name', 'w.slug', 'w.sandbox', 'w.suspended_at', 'w.created_at', 'o.id as organization_id', 'o.name as organization_name')
            ->selectSub(
                Catalog::table('workspaces_members as m')->join('users as u', 'u.id', '=', 'm.user_id')
                    ->whereColumn('m.workspace_id', 'w.id')->where('m.role', 'owner')->orderBy('m.created_at')->limit(1)->select('u.email'),
                'owner_email',
            )
            ->selectSub(Catalog::table('workspaces_members as m')->whereColumn('m.workspace_id', 'w.id')->selectRaw('count(*)'), 'members')
            ->when(! $includeLab, fn (Builder $b) => $b->where('w.sandbox', false))
            ->when($q !== '', fn (Builder $b) => $b->where(function (Builder $w) use ($q): void {
                if (Str::isUuid($q)) {
                    $w->where('w.id', $q);

                    return;
                }
                $digits = preg_replace('/\D/', '', $q) ?? '';
                if (str_contains($q, '@')) {
                    $w->whereIn('w.id', Catalog::table('workspaces_members as m')->join('users as u', 'u.id', '=', 'm.user_id')
                        ->where('u.email', 'ilike', '%'.self::like($q).'%')->select('m.workspace_id'));
                } elseif (strlen($digits) >= 4 && strlen($digits) >= strlen(preg_replace('/[\s+()-]/', '', $q) ?? '')) {
                    // numbers live on the shards (ADR 0015): ask each, then filter the catalog's workspaces
                    $w->whereIn('w.id', $this->router->all(fn (Connection $db): array => array_map(
                        fn (stdClass $f): string => (string) $f->workspace_id,
                        $db->select('select workspace_id from admin_workspaces_by_number(?)', [$digits]),
                    )));
                } else {
                    $w->where('w.name', 'ilike', '%'.self::like($q).'%')->orWhere('w.slug', 'ilike', '%'.self::like($q).'%');
                }
            }))
            ->orderByDesc('w.created_at')->orderByDesc('w.id');

        /** @var CursorPaginator<int, stdClass> */
        return $query->cursorPaginate($perPage, cursor: $cursor);
    }

    /**
     * Activity per workspace for a page of rows, in one call.
     *
     * @param  list<stdClass>  $rows
     * @return array<string, stdClass>
     */
    public function metrics(array $rows): array
    {
        $ids = array_map(fn (stdClass $r): string => (string) $r->id, $rows);
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->shards->group($ids) as $connection => $onShard) { // each on its shard (ADR 0015)
            foreach (DB::connection($connection)->select('select * from admin_workspace_metrics(?::uuid[])', ['{'.implode(',', $onShard).'}']) as $m) {
                $out[(string) $m->workspace_id] = $m;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, stdClass>  $metrics
     * @return array<string, mixed>
     */
    public function present(stdClass $r, array $metrics): array
    {
        $m = $metrics[(string) $r->id] ?? null;

        return [
            'id' => (string) $r->id,
            'name' => (string) $r->name,
            'slug' => (string) $r->slug,
            'lab' => (bool) $r->sandbox,
            'suspended' => $r->suspended_at !== null,
            'organization' => $r->organization_id !== null ? ['id' => (string) $r->organization_id, 'name' => (string) $r->organization_name] : null,
            'owner_email' => $r->owner_email !== null ? (string) $r->owner_email : null,
            'members' => (int) $r->members,
            'created_at' => self::utc($r->created_at),
            'numbers_active' => (int) ($m->numbers_active ?? 0),
            'stores_active' => (int) ($m->stores_active ?? 0),
            'orders_30d' => (int) ($m->orders_30d ?? 0),
            'last_order_at' => self::iso($m->last_order_at ?? null),
            'last_message_at' => self::iso($m->last_message_at ?? null),
        ];
    }

    public function exists(string $id): bool
    {
        return Catalog::table('workspaces')->where('id', $id)->exists();
    }

    public function organizationExists(string $id): bool
    {
        return Catalog::table('workspaces_organizations')->where('id', $id)->exists();
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        $w = Catalog::table('workspaces as w')->leftJoin('workspaces_organizations as o', 'o.id', '=', 'w.organization_id')
            ->where('w.id', $id)->first(['w.id', 'w.name', 'w.slug', 'w.sandbox', 'w.suspended_at', 'w.suspended_reason', 'w.created_at', 'o.id as organization_id', 'o.name as organization_name']);
        if ($w === null) {
            return null;
        }

        $members = Catalog::table('workspaces_members as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.workspace_id', $id)->orderBy('m.created_at')
            ->get(['u.id', 'u.name', 'u.email', 'u.email_verified_at', 'u.two_factor_confirmed_at', 'm.role', 'm.created_at'])
            ->map(fn (stdClass $m): array => [
                'user_id' => (string) $m->id,
                'name' => (string) $m->name,
                'email' => (string) $m->email,
                'role' => (string) $m->role,
                'email_verified' => $m->email_verified_at !== null,
                'two_factor' => $m->two_factor_confirmed_at !== null,
                'joined_at' => self::utc($m->created_at),
            ])->all();

        /** @var array<string, mixed> $ops */
        $ops = json_decode((string) $this->shards->connection($id)->selectOne('select admin_workspace_detail(?) as d', [$id])->d, true);
        $owner = null;
        foreach ($members as $member) {
            if ($member['role'] === 'owner') {
                $owner = $member;
                break;
            }
        }
        $numbers = is_array($ops['numbers'] ?? null) ? $ops['numbers'] : [];
        $stores = is_array($ops['stores'] ?? null) ? $ops['stores'] : [];
        $active = static fn (array $rows): bool => array_filter($rows, fn (mixed $x): bool => is_array($x) && ($x['status'] ?? null) === 'active') !== [];

        return [
            'id' => (string) $w->id,
            'name' => (string) $w->name,
            'slug' => (string) $w->slug,
            'lab' => (bool) $w->sandbox,
            'suspended_at' => self::iso($w->suspended_at),
            'suspended_reason' => $w->suspended_reason !== null ? (string) $w->suspended_reason : null,
            'deletion' => self::deletion($id),
            'support_access' => app(SupportAccess::class)->forStaff($id),
            'created_at' => self::utc($w->created_at),
            'organization' => $w->organization_id !== null ? ['id' => (string) $w->organization_id, 'name' => (string) $w->organization_name] : null,
            'members' => $members,
            'features' => $this->features->list($id),
            // the seller app's setup checklist, from metadata (templates are only known live, at the provider)
            'checklist' => [
                'email' => (bool) ($owner['email_verified'] ?? false),
                'whatsapp' => $active($numbers),
                'store' => $active($stores),
                'confirmation' => is_array($ops['confirmation'] ?? null) && (bool) ($ops['confirmation']['enabled'] ?? false),
                'team' => count($members) > 1,
            ],
            ...$ops,
        ];
    }

    private static function like(string $s): string
    {
        return addcslashes($s, '%_\\');
    }

    /** A timestamp column without a time zone (stored in UTC) as ISO 8601. */
    private static function utc(mixed $v): ?string
    {
        return $v === null ? null : Carbon::parse((string) $v, 'UTC')->toIso8601String();
    }

    private static function iso(mixed $v): ?string
    {
        return $v === null ? null : Carbon::parse((string) $v)->toIso8601String();
    }

    /** @return array{id: string, status: string, run_after: string|null, requested_by: string}|null the open deletion request (#427) */
    private static function deletion(string $workspaceId): ?array
    {
        $d = Catalog::table('platform_workspace_deletions')->where('workspace_id', $workspaceId)->whereIn('status', ['requested', 'scheduled'])
            ->first(['id', 'status', 'run_after', 'requested_by_email']);

        return $d === null ? null : [
            'id' => (string) $d->id, 'status' => (string) $d->status, 'run_after' => self::iso($d->run_after), 'requested_by' => (string) $d->requested_by_email,
        ];
    }
}
