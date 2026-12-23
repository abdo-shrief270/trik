<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Workspaces\Application\AuditLog;
use stdClass;

/**
 * The seller's consent for Trik support (A3, #428, ADR 0013 §6.1).
 *
 * A workspace owner or admin lets Trik support see their workspace for 1 hour, 24 hours or 7 days, view only (the
 * default) or view and act, and can revoke it at any time. Every step is in the workspace's own audit log. Support
 * can send a request link that opens the grant screen prefilled ("may we look, to solve ticket #2291?").
 *
 * This records consent only. Support sessions that use it are A4 (ADR 0013 §6.2), after the penetration test.
 */
final class SupportAccess
{
    public const array DURATIONS = ['1h' => 1, '24h' => 24, '7d' => 168];

    public const int REQUEST_HOURS = 48;

    public function __construct(private readonly AuditLog $audit, private readonly TenantContext $tenant, private readonly PlatformAudit $platformAudit, private readonly StaffContext $staff) {}

    /** @return array{active: array<string, mixed>|null, history: list<array<string, mixed>>} Inside the workspace. */
    public function forSeller(string $workspaceId): array
    {
        $rows = Catalog::table('support_access_grants as g')->leftJoin('users as u', 'u.id', '=', 'g.granted_by')
            ->where('g.workspace_id', $workspaceId)->orderByDesc('g.created_at')->orderByDesc('g.id')->limit(10)
            ->get(['g.id', 'g.mode', 'g.expires_at', 'g.revoked_at', 'g.created_at', 'u.name as granted_by_name']);

        $present = fn (stdClass $g): array => [
            'id' => (string) $g->id, 'mode' => (string) $g->mode, 'granted_by' => $g->granted_by_name !== null ? (string) $g->granted_by_name : null,
            'granted_at' => self::iso($g->created_at), 'expires_at' => self::iso($g->expires_at), 'revoked_at' => self::iso($g->revoked_at),
        ];
        $active = $rows->first(fn (stdClass $g): bool => self::isActive($g));

        return ['active' => $active !== null ? $present($active) : null, 'history' => array_values($rows->map($present)->all())];
    }

    /**
     * Grants access (replacing any open grant). With a request token, it answers that request.
     *
     * @return array<string, mixed>
     */
    public function grant(string $workspaceId, string $userId, string $mode, string $duration, ?string $token): array
    {
        return Catalog::transaction(function () use ($workspaceId, $userId, $mode, $duration, $token): array {
            $request = $token !== null ? $this->openRequest($workspaceId, $token) : null;
            $this->closeOpen($workspaceId, $userId);
            $id = (string) Str::uuid7();
            $expires = now()->addHours(self::DURATIONS[$duration]);
            Catalog::table('support_access_grants')->insert([
                'id' => $id, 'workspace_id' => $workspaceId, 'mode' => $mode, 'granted_by' => $userId,
                'request_id' => $request?->id, 'expires_at' => $expires, 'created_at' => now(),
            ]);
            if ($request !== null) {
                Catalog::table('support_access_requests')->where('id', $request->id)->update(['used_at' => now()]);
            }
            $this->audit->workspace($workspaceId, 'support_access.granted', $userId, data: [
                'mode' => $mode, 'duration' => $duration, 'expires_at' => $expires->toIso8601String(), 'request' => $request !== null,
            ]);

            return $this->forSeller($workspaceId);
        });
    }

    /** @return array<string, mixed> */
    public function revoke(string $workspaceId, string $userId): array
    {
        return Catalog::transaction(function () use ($workspaceId, $userId): array {
            if ($this->closeOpen($workspaceId, $userId, onlyActive: true) === 0) {
                throw Problem::make(409, 'no-support-access', 'Trik support has no access to this workspace.');
            }
            $this->audit->workspace($workspaceId, 'support_access.revoked', $userId);

            return $this->forSeller($workspaceId);
        });
    }

    /**
     * What a request link asks for, for the grant screen. Inside the workspace.
     *
     * @return array<string, mixed>
     */
    public function request(string $workspaceId, string $token): array
    {
        $r = $this->openRequest($workspaceId, $token);

        return [
            'mode' => (string) $r->mode, 'duration' => (string) $r->duration, 'message' => $r->message !== null ? (string) $r->message : null,
            'requested_by' => (string) $r->requested_by_name, 'expires_at' => self::iso($r->expires_at),
        ];
    }

    /**
     * Trik support asks for access: a link to the seller's grant screen (48 hours, once). Staff copy it into
     * WhatsApp or email. Audited on both sides: the seller's log shows Trik support asked.
     *
     * @return array{link: string, expires_at: string}
     */
    public function ask(string $workspaceId, string $mode, string $duration, ?string $message, string $reason): array
    {
        $token = Str::random(48);
        $expires = now()->addHours(self::REQUEST_HOURS);
        $name = $this->staffName();
        $this->tenant->run($workspaceId, function () use ($workspaceId, $token, $mode, $duration, $message, $expires, $name): void {
            Catalog::table('support_access_requests')->insert([
                'id' => (string) Str::uuid7(), 'workspace_id' => $workspaceId, 'token_hash' => hash('sha256', $token), 'mode' => $mode,
                'duration' => $duration, 'message' => $message !== null ? mb_substr(trim($message), 0, 300) : null,
                'requested_by' => $this->staff->userId(), 'requested_by_name' => $name, 'expires_at' => $expires, 'created_at' => now(),
            ]);
            $this->audit->workspace($workspaceId, 'support_access.requested', null, data: ['by' => $name, 'mode' => $mode, 'duration' => $duration]);
        });
        $this->platformAudit->record('support_access.requested', (string) $this->staff->email(), ['workspace', $workspaceId], $workspaceId, null, $reason,
            ['mode' => $mode, 'duration' => $duration]);

        $base = rtrim((string) config('app.frontend_url'), '/');

        return ['link' => "{$base}/settings/team?workspace={$workspaceId}&support_request={$token}", 'expires_at' => $expires->toIso8601String()];
    }

    /**
     * For Trik HQ: is there access now, or a request waiting? Never who in the workspace, beyond the grant's author.
     *
     * @return array{active: array<string, mixed>|null, pending_request: array<string, string|null>|null}
     */
    public function forStaff(string $workspaceId): array
    {
        return $this->tenant->run($workspaceId, function () use ($workspaceId): array {
            $active = $this->forSeller($workspaceId)['active'];
            $pending = Catalog::table('support_access_requests')->where('workspace_id', $workspaceId)->whereNull('used_at')
                ->where('expires_at', '>', now())->orderByDesc('created_at')->orderByDesc('id')->first(['mode', 'duration', 'expires_at', 'requested_by_name']);

            return [
                'active' => $active,
                'pending_request' => $pending !== null ? ['mode' => (string) $pending->mode, 'duration' => (string) $pending->duration,
                    'expires_at' => self::iso($pending->expires_at), 'requested_by' => (string) $pending->requested_by_name] : null,
            ];
        });
    }

    /**
     * The access history for Trik HQ's Support tab (ui-refresh H27): the last 50 grants (who granted, mode, when,
     * how it ended: revoked by the seller, ended by staff, or expired) and the last 50 requests (who asked, mode,
     * duration, answered, expired or open). Never a token.
     *
     * @return array{active: array<string, mixed>|null, pending_request: array<string, string|null>|null, grants: list<array<string, mixed>>, requests: list<array<string, mixed>>}
     */
    public function historyForStaff(string $workspaceId): array
    {
        $now = $this->forStaff($workspaceId);

        return $this->tenant->run($workspaceId, function () use ($workspaceId, $now): array {
            $grants = Catalog::table('support_access_grants as g')->leftJoin('users as u', 'u.id', '=', 'g.granted_by')->leftJoin('users as r', 'r.id', '=', 'g.revoked_by')
                ->where('g.workspace_id', $workspaceId)->orderByDesc('g.created_at')->orderByDesc('g.id')->limit(50)
                ->get(['g.id', 'g.mode', 'g.request_id', 'g.expires_at', 'g.revoked_at', 'g.revoked_by', 'g.granted_by', 'g.created_at', 'u.name as granted_by_name', 'r.name as revoked_by_name'])
                ->map(function (stdClass $g): array {
                    $ended = match (true) {
                        self::isActive($g) => null,
                        $g->revoked_at !== null && Carbon::parse((string) $g->revoked_at)->lt(Carbon::parse((string) $g->expires_at)) => 'revoked',
                        default => 'expired',
                    };

                    return [
                        'id' => (string) $g->id, 'mode' => (string) $g->mode, 'answered_request' => $g->request_id !== null,
                        'granted_by' => $g->granted_by_name !== null ? (string) $g->granted_by_name : null,
                        'granted_at' => self::iso($g->created_at), 'expires_at' => self::iso($g->expires_at),
                        'ended' => $ended, 'ended_at' => $ended === null ? null : self::iso($ended === 'revoked' ? $g->revoked_at : $g->expires_at),
                        'ended_by' => $ended === 'revoked' && $g->revoked_by_name !== null ? (string) $g->revoked_by_name : null,
                    ];
                })->all();
            $requests = Catalog::table('support_access_requests')->where('workspace_id', $workspaceId)->orderByDesc('created_at')->orderByDesc('id')->limit(50)
                ->get(['id', 'mode', 'duration', 'requested_by_name', 'expires_at', 'used_at', 'created_at'])
                ->map(fn (stdClass $r): array => [
                    'id' => (string) $r->id, 'mode' => (string) $r->mode, 'duration' => (string) $r->duration, 'requested_by' => (string) $r->requested_by_name,
                    'requested_at' => self::iso($r->created_at), 'expires_at' => self::iso($r->expires_at), 'answered_at' => self::iso($r->used_at),
                    'state' => $r->used_at !== null ? 'answered' : (Carbon::parse((string) $r->expires_at)->isPast() ? 'expired' : 'open'),
                ])->all();

            return [...$now, 'grants' => array_values($grants), 'requests' => array_values($requests)];
        });
    }

    private function openRequest(string $workspaceId, string $token): stdClass
    {
        $r = Catalog::table('support_access_requests')->where('workspace_id', $workspaceId)->where('token_hash', hash('sha256', $token))->first();
        if ($r === null || $r->used_at !== null || Carbon::parse((string) $r->expires_at)->isPast()) {
            throw Problem::make(410, 'support-request-expired', 'This request has expired or was already answered. Ask Trik support for a new link.');
        }

        return $r;
    }

    /** Closes the open grant (an expired one at its expiry). Returns how many were still active. */
    private function closeOpen(string $workspaceId, string $userId, bool $onlyActive = false): int
    {
        $q = Catalog::table('support_access_grants')->where('workspace_id', $workspaceId)->whereNull('revoked_at');
        $active = (clone $q)->where('expires_at', '>', now())->count();
        if (! $onlyActive || $active > 0) {
            $q->update(['revoked_at' => DB::raw('least(now(), expires_at)'), 'revoked_by' => $userId]);
        }

        return $active;
    }

    private function staffName(): string
    {
        $name = (string) (Catalog::table('users')->where('id', $this->staff->userId())->value('name') ?? '');
        $first = trim(explode(' ', trim($name))[0] ?? '');

        return $first !== '' ? mb_substr($first, 0, 60) : 'Trik support';
    }

    private static function isActive(stdClass $g): bool
    {
        return $g->revoked_at === null && Carbon::parse((string) $g->expires_at)->isFuture();
    }

    private static function iso(mixed $v): ?string
    {
        return $v !== null ? Carbon::parse((string) $v)->utc()->toIso8601String() : null;
    }
}
