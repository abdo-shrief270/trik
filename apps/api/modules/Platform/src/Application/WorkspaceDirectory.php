<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardDirectory;
use App\Support\Sharding\ShardRouter;
use App\Support\Tenancy\TenantContext;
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

    /** A workspace's state on the list (ui-refresh H2): from the subscription, the suspension and the lab flag. */
    public const array STATES = ['trial', 'trial_ended', 'active', 'past_due', 'cancelled', 'expired', 'no_plan', 'suspended', 'lab'];

    /** Why a workspace needs a look (ui-refresh H2), each from metadata only. */
    public const array REASONS = ['past_due', 'number_quality_low', 'no_number', 'no_recent_orders', 'trial_ending'];

    /** How many workspaces a plan, state or "needs a look" filter considers at most (newest first). */
    public const int FILTER_SCAN = 5000;

    /**
     * Search by id, name or slug, a member's email, or the digits of a WhatsApp number; filter by plan, state and
     * "needs a look". Newest first. Rows are raw: map them with metrics(), signals() and present().
     *
     * The plan, state and reasons live with each workspace on its shard (ADR 0015): with one of those filters, the
     * newest FILTER_SCAN workspaces matching the rest are asked on their shards and the page is cut from the matches.
     *
     * @return CursorPaginator<int, stdClass>
     */
    public function search(?string $q, bool $includeLab, int $perPage, mixed $cursor, ?string $plan = null, ?string $state = null, bool $needsLook = false): CursorPaginator
    {
        $q = $q !== null ? trim($q) : '';
        $base = Catalog::table('workspaces as w')
            ->when(! $includeLab && $state !== 'lab', fn (Builder $b) => $b->where('w.sandbox', false))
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
            }));

        if ($plan !== null || $state !== null || $needsLook) {
            $candidates = array_values((clone $base)->orderByDesc('w.created_at')->orderByDesc('w.id')->limit(self::FILTER_SCAN)
                ->get(['w.id', 'w.sandbox', 'w.suspended_at', 'w.created_at'])->all());
            $signals = $this->signals($candidates);
            $ids = [];
            foreach ($candidates as $c) {
                $sig = $signals[(string) $c->id] ?? null;
                $row = self::facts($c, $sig);
                if (($plan === null || $row['plan'] === ($plan === 'none' ? null : $plan))
                    && ($state === null || $row['state'] === $state)
                    && (! $needsLook || $row['needs_look'] !== [])) {
                    $ids[] = (string) $c->id;
                }
            }
            $base->whereIn('w.id', $ids);
        }

        $query = $base
            ->leftJoin('workspaces_organizations as o', 'o.id', '=', 'w.organization_id')
            ->select('w.id', 'w.name', 'w.slug', 'w.sandbox', 'w.suspended_at', 'w.created_at', 'o.id as organization_id', 'o.name as organization_name')
            ->selectSub(
                Catalog::table('workspaces_members as m')->join('users as u', 'u.id', '=', 'm.user_id')
                    ->whereColumn('m.workspace_id', 'w.id')->where('m.role', 'owner')->orderBy('m.created_at')->limit(1)->select('u.email'),
                'owner_email',
            )
            ->selectSub(
                Catalog::table('workspaces_members as m')->join('users as u', 'u.id', '=', 'm.user_id')
                    ->whereColumn('m.workspace_id', 'w.id')->where('m.role', 'owner')->orderBy('m.created_at')->limit(1)->select('u.name'),
                'owner_name',
            )
            ->selectSub(Catalog::table('workspaces_members as m')->whereColumn('m.workspace_id', 'w.id')->selectRaw('count(*)'), 'members')
            // the members' newest token use: when someone last worked in it, not only when a customer wrote
            ->selectSub(Catalog::table('workspaces_members as m')->join('personal_access_tokens as t', 't.tokenable_id', '=', 'm.user_id')
                ->whereColumn('m.workspace_id', 'w.id')->selectRaw('max(t.last_used_at)'), 'members_last_used_at')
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
        return $this->perShard($rows, 'select * from admin_workspace_metrics(?::uuid[])');
    }

    /**
     * Plan, subscription state, numbers by quality and the last order and message per workspace (ui-refresh H2), from
     * admin_workspace_signals() on each workspace's shard.
     *
     * @param  list<stdClass>  $rows  rows with an `id`
     * @return array<string, stdClass>
     */
    public function signals(array $rows): array
    {
        return $this->perShard($rows, 'select * from admin_workspace_signals(?::uuid[])');
    }

    /**
     * @param  list<stdClass>  $rows
     * @return array<string, stdClass>
     */
    private function perShard(array $rows, string $sql): array
    {
        $ids = array_map(fn (stdClass $r): string => (string) $r->id, $rows);
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->shards->group($ids) as $connection => $onShard) { // each on its shard (ADR 0015)
            foreach (DB::connection($connection)->select($sql, ['{'.implode(',', $onShard).'}']) as $m) {
                $out[(string) $m->workspace_id] = $m;
            }
        }

        return $out;
    }

    /**
     * Plan, state and the "needs a look" reasons of one workspace, from its catalog row (sandbox, suspended_at,
     * created_at) and its signals.
     *
     * @return array{plan: string|null, plan_name: string|null, state: string, trial_ends_at: string|null, needs_look: list<string>, last_order_at: string|null, last_message_at: string|null}
     */
    public static function facts(stdClass $r, ?stdClass $s): array
    {
        $status = $s?->subscription_status !== null ? (string) $s->subscription_status : null;
        $trialEnds = $s?->trial_ends_at !== null ? Carbon::parse((string) $s->trial_ends_at) : null;
        $state = match (true) {
            (bool) $r->sandbox => 'lab',
            $r->suspended_at !== null => 'suspended',
            $status === null => 'no_plan',
            $status === 'trialing' => $trialEnds !== null && $trialEnds->isPast() ? 'trial_ended' : 'trial',
            in_array($status, ['active', 'past_due', 'cancelled', 'expired'], true) => $status,
            default => 'no_plan',
        };
        $reasons = [];
        if (! (bool) $r->sandbox && $r->suspended_at === null) {
            if ($status === 'past_due') {
                $reasons[] = 'past_due';
            }
            if ((int) ($s->numbers_low_quality ?? 0) > 0) {
                $reasons[] = 'number_quality_low';
            }
            if ((int) ($s->numbers_active ?? 0) === 0 && Carbon::parse((string) $r->created_at, 'UTC')->lt(now()->subDay())) {
                $reasons[] = 'no_number';
            }
            if ((int) ($s->orders_total ?? 0) > 0 && $s?->last_order_at !== null && Carbon::parse((string) $s->last_order_at)->lt(now()->subDays(5))) {
                $reasons[] = 'no_recent_orders';
            }
            if ($state === 'trial' && $trialEnds !== null && $trialEnds->lt(now()->addDays(3))) {
                $reasons[] = 'trial_ending';
            }
        }

        return [
            'plan' => $s?->plan !== null ? (string) $s->plan : null,
            'plan_name' => $s?->plan_name !== null ? (string) $s->plan_name : null,
            'state' => $state,
            'trial_ends_at' => $trialEnds?->utc()->toIso8601String(),
            'needs_look' => $reasons,
            'last_order_at' => self::iso($s->last_order_at ?? null),
            'last_message_at' => self::iso($s->last_message_at ?? null),
        ];
    }

    /**
     * @param  array<string, stdClass>  $metrics
     * @param  array<string, stdClass>  $signals
     * @return array<string, mixed>
     */
    public function present(stdClass $r, array $metrics, array $signals = []): array
    {
        $m = $metrics[(string) $r->id] ?? null;
        $facts = self::facts($r, $signals[(string) $r->id] ?? null);
        $times = array_filter([
            self::iso($m->last_order_at ?? null), self::iso($m->last_message_at ?? null),
            isset($r->members_last_used_at) ? self::utc($r->members_last_used_at) : null,
        ]);
        $stamps = array_map(fn (string $t): int => Carbon::parse($t)->getTimestamp(), $times);

        return [
            'id' => (string) $r->id,
            'name' => (string) $r->name,
            'slug' => (string) $r->slug,
            'lab' => (bool) $r->sandbox,
            'suspended' => $r->suspended_at !== null,
            'organization' => $r->organization_id !== null ? ['id' => (string) $r->organization_id, 'name' => (string) $r->organization_name] : null,
            'owner_email' => $r->owner_email !== null ? (string) $r->owner_email : null,
            'owner_name' => isset($r->owner_name) ? (string) $r->owner_name : null,
            'members' => (int) $r->members,
            'created_at' => self::utc($r->created_at),
            'numbers_active' => (int) ($m->numbers_active ?? 0),
            'stores_active' => (int) ($m->stores_active ?? 0),
            'orders_30d' => (int) ($m->orders_30d ?? 0),
            'last_order_at' => self::iso($m->last_order_at ?? null),
            'last_message_at' => self::iso($m->last_message_at ?? null),
            'plan' => $facts['plan'],
            'plan_name' => $facts['plan_name'],
            'state' => $facts['state'],
            'trial_ends_at' => $facts['trial_ends_at'],
            'needs_look' => $facts['needs_look'],
            'last_active_at' => $stamps !== [] ? Carbon::createFromTimestamp(max($stamps), 'UTC')->toIso8601String() : null,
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
        $seen = UserDirectory::lastActive(array_values(array_map(fn (array $m): string => $m['user_id'], $members)));
        $members = array_map(fn (array $m): array => [...$m, 'last_active_at' => $seen[$m['user_id']] ?? null], $members);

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
            'invitations' => $this->invitations($id),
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
            // maps: {} without any, never the [] an empty PHP array becomes
            'numbers' => array_values(array_map(fn (mixed $n): mixed => is_array($n) ? [...$n, 'failure_codes_24h' => (object) ($n['failure_codes_24h'] ?? [])] : $n, $numbers)),
            'orders' => [...(is_array($ops['orders'] ?? null) ? $ops['orders'] : []), 'by_status' => (object) ($ops['orders']['by_status'] ?? [])],
            'confirmations_30d' => (object) ($ops['confirmations_30d'] ?? []),
        ];
    }

    /**
     * The workspace's open invitations (ui-refresh H26): email, role, who invited and when it ends. Never the token.
     * Inside the workspace (row-level security).
     *
     * @return list<array<string, mixed>>
     */
    private function invitations(string $id): array
    {
        return app(TenantContext::class)->run($id, fn (): array => array_values(Catalog::table('workspaces_invitations as i')
            ->leftJoin('users as u', 'u.id', '=', 'i.invited_by')->leftJoin('workspaces_roles as r', 'r.id', '=', 'i.custom_role_id')
            ->where('i.workspace_id', $id)->whereNull('i.accepted_at')->whereNull('i.revoked_at')->where('i.expires_at', '>', now())
            ->orderByDesc('i.created_at')->limit(100)
            ->get(['i.id', 'i.email', 'i.role', 'r.name as custom_role', 'u.name as invited_by', 'i.created_at', 'i.expires_at'])
            ->map(fn (stdClass $i): array => [
                'id' => (string) $i->id, 'email' => (string) $i->email, 'role' => (string) $i->role,
                'custom_role' => $i->custom_role !== null ? (string) $i->custom_role : null,
                'invited_by' => $i->invited_by !== null ? (string) $i->invited_by : null,
                'sent_at' => self::utc($i->created_at), 'expires_at' => self::utc($i->expires_at),
            ])->all()));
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
