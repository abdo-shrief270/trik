<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Sharding\Catalog;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Modules\Identity\Application\AccountAdministration;
use stdClass;

/**
 * Users for Trik HQ (#420): account metadata only. Never passwords, two-step secrets, recovery codes or tokens
 * (only a token's name, when it was created and last used). Session IPs are shortened to their network (a.b.*.*).
 */
final class UserDirectory
{
    /** The list's filters (ui-refresh H6): not verified, no two-step sign-in, locked or suspended, Trik staff. */
    public const array FILTERS = ['unverified', 'no_two_factor', 'locked', 'staff'];

    /**
     * When a user last used Trik: their newest token use or web session (UTC, without a zone). A correlated
     * subquery on the indexed token and session columns, for one page of users.
     */
    private const string LAST_ACTIVE_SQL = 'greatest('
        .'(select max(t.last_used_at) from personal_access_tokens t where t.tokenable_id = u.id),'
        .'(select to_timestamp(max(s.last_activity)) at time zone \'UTC\' from sessions s where s.user_id = u.id))';

    /**
     * Search by id, email or name, and filter (FILTERS). Newest first. Rows are raw: map them with present().
     *
     * @return CursorPaginator<int, stdClass>
     */
    public function search(?string $q, int $perPage, mixed $cursor, ?string $filter = null): CursorPaginator
    {
        $q = $q !== null ? trim($q) : '';
        $staff = Catalog::table('platform_admins as pa')->whereColumn('pa.user_id', 'u.id')->whereNull('pa.revoked_at');

        /** @var CursorPaginator<int, stdClass> */
        return Catalog::table('users as u')
            ->select('u.id', 'u.name', 'u.email', 'u.email_verified_at', 'u.two_factor_confirmed_at', 'u.suspended_at', 'u.sign_in_locked_until', 'u.created_at')
            ->selectSub(Catalog::table('workspaces_members as m')->whereColumn('m.user_id', 'u.id')->selectRaw('count(*)'), 'workspaces')
            ->selectSub((clone $staff)->select('pa.role')->limit(1), 'staff_role')
            ->selectSub(Catalog::table('workspaces_members as m')->join('workspaces as w', 'w.id', '=', 'm.workspace_id')->whereColumn('m.user_id', 'u.id')
                ->orderBy('m.created_at')->limit(1)->selectRaw("json_build_object('id', w.id, 'name', w.name, 'role', m.role)::text"), 'first_workspace')
            ->selectRaw(self::LAST_ACTIVE_SQL.' as last_active_at')
            ->when($q !== '', fn (Builder $b) => Str::isUuid($q)
                ? $b->where('u.id', $q)
                : $b->where(fn (Builder $w) => $w->where('u.email', 'ilike', '%'.addcslashes($q, '%_\\').'%')->orWhere('u.name', 'ilike', '%'.addcslashes($q, '%_\\').'%')))
            ->when($filter === 'unverified', fn (Builder $b) => $b->whereNull('u.email_verified_at'))
            ->when($filter === 'no_two_factor', fn (Builder $b) => $b->whereNull('u.two_factor_confirmed_at'))
            ->when($filter === 'locked', fn (Builder $b) => $b->where(fn (Builder $w) => $w->whereNotNull('u.suspended_at')->orWhere('u.sign_in_locked_until', '>', now())))
            ->when($filter === 'staff', fn (Builder $b) => $b->whereExists($staff->selectRaw('1')))
            ->orderByDesc('u.created_at')->orderByDesc('u.id')
            ->cursorPaginate($perPage, cursor: $cursor);
    }

    /** @return array<string, mixed> */
    public function present(stdClass $u): array
    {
        $first = $u->first_workspace !== null ? (array) json_decode((string) $u->first_workspace, true) : null;
        $lockedUntil = $u->sign_in_locked_until !== null ? Carbon::parse((string) $u->sign_in_locked_until) : null;

        return [
            'id' => (string) $u->id,
            'name' => (string) $u->name,
            'email' => (string) $u->email,
            'email_verified' => $u->email_verified_at !== null,
            'two_factor' => $u->two_factor_confirmed_at !== null,
            'suspended' => $u->suspended_at !== null,
            'locked' => $lockedUntil !== null && $lockedUntil->isFuture(),
            'locked_until' => $lockedUntil !== null && $lockedUntil->isFuture() ? $lockedUntil->utc()->toIso8601String() : null,
            'staff_role' => $u->staff_role !== null ? (string) $u->staff_role : null,
            'workspaces' => (int) $u->workspaces,
            'first_workspace' => $first !== null ? ['id' => (string) ($first['id'] ?? ''), 'name' => (string) ($first['name'] ?? ''), 'role' => (string) ($first['role'] ?? '')] : null,
            'last_active_at' => $u->last_active_at !== null ? Carbon::parse((string) $u->last_active_at, 'UTC')->toIso8601String() : null,
            'created_at' => Carbon::parse((string) $u->created_at, 'UTC')->toIso8601String(),
        ];
    }

    /**
     * When each user last used Trik (their newest token use or web session), for a list of ids.
     *
     * @param  list<string>  $ids
     * @return array<string, string|null> user id => ISO 8601
     */
    public static function lastActive(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Catalog::table('users as u')->whereIn('u.id', $ids)->select('u.id')->selectRaw(self::LAST_ACTIVE_SQL.' as last_active_at')->get()
            ->mapWithKeys(fn (stdClass $r): array => [(string) $r->id => $r->last_active_at !== null ? Carbon::parse((string) $r->last_active_at, 'UTC')->toIso8601String() : null])
            ->all();
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        $u = Catalog::table('users')->where('id', $id)->first(['id', 'name', 'email', 'email_verified_at', 'two_factor_confirmed_at', 'suspended_at', 'suspended_reason', 'sign_in_locked_until', 'created_at']);
        if ($u === null) {
            return null;
        }
        $utc = fn (mixed $v): ?string => $v === null ? null : Carbon::parse((string) $v, 'UTC')->toIso8601String();

        $workspaces = Catalog::table('workspaces_members as m')->join('workspaces as w', 'w.id', '=', 'm.workspace_id')
            ->where('m.user_id', $id)->orderBy('m.created_at')
            ->get(['w.id', 'w.name', 'w.sandbox', 'm.role'])
            ->map(fn (stdClass $w): array => ['id' => (string) $w->id, 'name' => (string) $w->name, 'role' => (string) $w->role, 'lab' => (bool) $w->sandbox])->all();

        $organizations = Catalog::table('workspaces_organization_members as m')->join('workspaces_organizations as o', 'o.id', '=', 'm.organization_id')
            ->where('m.user_id', $id)->get(['o.id', 'o.name', 'm.role'])
            ->map(fn (stdClass $o): array => ['id' => (string) $o->id, 'name' => (string) $o->name, 'role' => (string) $o->role])->all();

        $sessions = Catalog::table('sessions')->where('user_id', $id)->orderByDesc('last_activity')->limit(10)
            ->get(['ip_address', 'user_agent', 'last_activity'])
            ->map(fn (stdClass $s): array => [
                'device' => self::device((string) $s->user_agent),
                'network' => self::network((string) $s->ip_address),
                'last_active_at' => Carbon::createFromTimestamp((int) $s->last_activity)->toIso8601String(),
            ])->all();

        $tokens = Catalog::table('personal_access_tokens')->where('tokenable_id', $id)->orderByDesc('created_at')->limit(20)
            ->get(['name', 'abilities', 'last_used_at', 'expires_at', 'created_at'])
            ->map(fn (stdClass $t): array => [
                'name' => (string) $t->name,
                'admin' => str_contains((string) $t->abilities, 'platform'),
                'last_used_at' => $utc($t->last_used_at),
                'expires_at' => $utc($t->expires_at),
                'created_at' => $utc($t->created_at),
            ])->all();

        $staff = Catalog::table('platform_admins')->where('user_id', $id)->whereNull('revoked_at')->value('role');
        $lockKey = AccountAdministration::signInLockKey((string) $u->email);
        $lockedUntil = $u->sign_in_locked_until !== null ? Carbon::parse((string) $u->sign_in_locked_until) : null;
        $locked = RateLimiter::tooManyAttempts($lockKey, 20);

        return [
            'id' => (string) $u->id,
            'name' => (string) $u->name,
            'email' => (string) $u->email,
            'email_verified_at' => $utc($u->email_verified_at),
            'two_factor' => $u->two_factor_confirmed_at !== null,
            'created_at' => $utc($u->created_at),
            'staff_role' => $staff !== null ? (string) $staff : null,
            'suspended_at' => $u->suspended_at !== null ? Carbon::parse((string) $u->suspended_at)->toIso8601String() : null,
            'suspended_reason' => $u->suspended_reason !== null ? (string) $u->suspended_reason : null,
            'workspaces' => $workspaces,
            'organizations' => $organizations,
            'sessions' => $sessions,
            'tokens' => $tokens,
            // the account-wide sign-in limit (LoginRequest: 20 failures an hour, any IP)
            'sign_in' => [
                'failed_attempts' => RateLimiter::attempts($lockKey),
                'locked' => $locked,
                // when the lock ends by itself (from the limiter while it holds; the mirrored column otherwise)
                'locked_until' => $locked ? now()->addSeconds(RateLimiter::availableIn($lockKey))->utc()->toIso8601String()
                    : ($lockedUntil?->isFuture() === true ? $lockedUntil->utc()->toIso8601String() : null),
            ],
            'last_active_at' => self::lastActive([$id])[$id] ?? null,
            // the 2FA-reset runbook's "Stop first" facts (#515): password_reset_at, email_changed_at, two_factor_reset_at
            ...app(SecurityChanges::class)->latest($id),
        ];
    }

    /** "Chrome on Android" from a user agent: enough to recognise a device, nothing more. */
    public static function device(string $ua): string
    {
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') => 'Opera',
            str_contains($ua, 'Chrome/') => 'Chrome',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Safari/') => 'Safari',
            $ua === '' => 'Unknown',
            default => 'Other',
        };
        $os = match (true) {
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => null,
        };

        return $os !== null ? "{$browser} on {$os}" : $browser;
    }

    /** The network an IP belongs to (a.b.*.*, or the first two IPv6 groups), never the full address. */
    public static function network(string $ip): ?string
    {
        if ($ip === '') {
            return null;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $p = explode('.', $ip);

            return "{$p[0]}.{$p[1]}.*.*";
        }
        $p = explode(':', $ip);

        return ($p[0] ?? '').':'.($p[1] ?? '').':…';
    }
}
