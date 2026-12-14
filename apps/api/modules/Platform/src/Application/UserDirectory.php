<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Sharding\Catalog;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use stdClass;

/**
 * Users for Trik HQ (#420): account metadata only. Never passwords, two-step secrets, recovery codes or tokens
 * (only a token's name, when it was created and last used). Session IPs are shortened to their network (a.b.*.*).
 */
final class UserDirectory
{
    /**
     * Search by id, email or name. Newest first. Rows are raw: map them with present().
     *
     * @return CursorPaginator<int, stdClass>
     */
    public function search(?string $q, int $perPage, mixed $cursor): CursorPaginator
    {
        $q = $q !== null ? trim($q) : '';

        /** @var CursorPaginator<int, stdClass> */
        return Catalog::table('users as u')
            ->select('u.id', 'u.name', 'u.email', 'u.email_verified_at', 'u.two_factor_confirmed_at', 'u.suspended_at', 'u.created_at')
            ->selectSub(Catalog::table('workspaces_members as m')->whereColumn('m.user_id', 'u.id')->selectRaw('count(*)'), 'workspaces')
            ->when($q !== '', fn (Builder $b) => Str::isUuid($q)
                ? $b->where('u.id', $q)
                : $b->where(fn (Builder $w) => $w->where('u.email', 'ilike', '%'.addcslashes($q, '%_\\').'%')->orWhere('u.name', 'ilike', '%'.addcslashes($q, '%_\\').'%')))
            ->orderByDesc('u.created_at')->orderByDesc('u.id')
            ->cursorPaginate($perPage, cursor: $cursor);
    }

    /** @return array<string, mixed> */
    public function present(stdClass $u): array
    {
        return [
            'id' => (string) $u->id,
            'name' => (string) $u->name,
            'email' => (string) $u->email,
            'email_verified' => $u->email_verified_at !== null,
            'two_factor' => $u->two_factor_confirmed_at !== null,
            'suspended' => $u->suspended_at !== null,
            'workspaces' => (int) $u->workspaces,
            'created_at' => Carbon::parse((string) $u->created_at, 'UTC')->toIso8601String(),
        ];
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        $u = Catalog::table('users')->where('id', $id)->first(['id', 'name', 'email', 'email_verified_at', 'two_factor_confirmed_at', 'suspended_at', 'suspended_reason', 'created_at']);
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
        $lockKey = 'login-account:'.sha1(Str::lower((string) $u->email));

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
            'sign_in' => ['failed_attempts' => RateLimiter::attempts($lockKey), 'locked' => RateLimiter::tooManyAttempts($lockKey, 20)],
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
