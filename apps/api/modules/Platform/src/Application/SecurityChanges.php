<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Sharding\Catalog;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Support\Carbon;
use Modules\Identity\Application\Events\EmailChanged;
use Modules\Identity\Application\Events\PasswordChanged;
use Modules\Platform\Infrastructure\Models\AuditEvent;

/**
 * One user's security changes, from the platform audit log (#515): what the 2FA-reset runbook's "Stop first" table needs.
 * Password resets are recorded here (the seller's own action: actor `system`, no token, password or IP); the others are
 * staff actions (AccountActions).
 */
final class SecurityChanges
{
    public const string PASSWORD_RESET = 'user.password_reset';

    /** The rows `platform.users.audit` may read: changes to a user's sign-in and account state, nothing else. */
    public const array ACTIONS = [
        self::PASSWORD_RESET, 'user.email_changed', 'user.two_factor_reset', 'user.sessions_revoked',
        'user.suspended', 'user.reactivated', 'user.verification_resent',
    ];

    /** The "last …" facts on the user's page, keyed by the field name AdminUser uses. */
    private const array LATEST = [
        'password_reset_at' => self::PASSWORD_RESET,
        'email_changed_at' => 'user.email_changed',
        'two_factor_reset_at' => 'user.two_factor_reset',
    ];

    public function __construct(private readonly PlatformAudit $audit) {}

    /**
     * Listener for Laravel's PasswordReset, fired by Identity inside the reset's transaction (so the row and the new
     * password commit together). Only a successful reset fires it.
     */
    public function passwordReset(PasswordReset $event): void
    {
        $id = $event->user->getAuthIdentifier();
        if (! is_string($id)) {
            return;
        }
        $this->audit->record(self::PASSWORD_RESET, 'system', ['user', $id], staffUserId: null, request: ['via' => 'password_reset']);
    }

    /** The person changed their own password while signed in (S2): recorded as a password change, `via` says how. */
    public function passwordChanged(PasswordChanged $event): void
    {
        $this->audit->record(self::PASSWORD_RESET, 'system', ['user', $event->userId], staffUserId: null, request: ['via' => 'password_change']);
    }

    /** The person confirmed a new email themselves (S1), as opposed to support changing it (AccountActions). */
    public function emailChanged(EmailChanged $event): void
    {
        $this->audit->record('user.email_changed', 'system', ['user', $event->userId], staffUserId: null, request: ['via' => 'self_service']);
    }

    /**
     * When each change last happened to this user (ISO 8601, null when never): one grouped query on the
     * (target_id, at) index.
     *
     * @return array{password_reset_at: ?string, email_changed_at: ?string, two_factor_reset_at: ?string}
     */
    public function latest(string $userId): array
    {
        $at = Catalog::table('platform_audit_events')
            ->where('target_id', $userId)->where('target_type', 'user')->whereIn('action', array_values(self::LATEST))
            ->groupBy('action')->selectRaw('action, max(at) as at')->pluck('at', 'action');

        $out = [];
        foreach (self::LATEST as $field => $action) {
            $v = $at[$action] ?? null;
            $out[$field] = $v === null ? null : Carbon::parse((string) $v, 'UTC')->toIso8601String();
        }

        /** @var array{password_reset_at: ?string, email_changed_at: ?string, two_factor_reset_at: ?string} */
        return $out;
    }

    /** @return CursorPaginator<int, AuditEvent> */
    public function page(string $userId, ?string $action, int $perPage, mixed $cursor): CursorPaginator
    {
        return AuditEvent::query()
            ->where('target_type', 'user')->where('target_id', $userId)
            ->whereIn('action', $action !== null ? [$action] : self::ACTIONS)
            ->orderByDesc('at')->orderByDesc('id')
            ->cursorPaginate($perPage, cursor: $cursor);
    }

    /** @return array<string, mixed> */
    public static function present(AuditEvent $e): array
    {
        return [
            'id' => $e->id,
            'at' => $e->at->toIso8601String(),
            'actor' => $e->actor,
            'action' => $e->action,
            'reason' => $e->reason,
            'data_summary' => PlatformAudit::dataSummary($e->data),
        ];
    }
}
