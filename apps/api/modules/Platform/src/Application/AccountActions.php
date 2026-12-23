<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Modules\Commerce\Application\DisconnectStore;
use Modules\Identity\Application\AccountAdministration;
use Modules\Platform\Domain\DeletionStatus;
use Modules\Platform\Domain\PlatformRole;
use Modules\WhatsApp\Application\DisconnectNumber;
use Modules\Workspaces\Application\WorkspaceSuspensions;

/**
 * Control actions in Trik HQ (#423, #424). The routes require the permission and a fresh code; every action here also
 * needs a reason and is audited with what changed. Guard rails: nobody acts on their own account, and only the owner
 * acts on another staff member's account (the grant ceiling).
 */
final class AccountActions
{
    public const int RESEND_PER_HOUR = 3;

    public function __construct(
        private readonly PlatformAudit $audit,
        private readonly StaffContext $staff,
        private readonly StaffDirectory $staffDirectory,
        private readonly AccountAdministration $accounts,
        private readonly WorkspaceSuspensions $suspensions,
        private readonly TenantContext $tenant,
        private readonly DisconnectNumber $numbers,
        private readonly DisconnectStore $stores,
    ) {}

    public function suspendWorkspace(string $workspaceId, string $reason): void
    {
        $this->suspensions->suspend($workspaceId, $reason);
        $this->record('workspace.suspended', ['workspace', $workspaceId], $workspaceId, $reason);
    }

    public function reactivateWorkspace(string $workspaceId, string $reason): void
    {
        if (app(WorkspaceDeletions::class)->open($workspaceId)?->status === DeletionStatus::Scheduled) {
            throw Problem::make(409, 'deletion-scheduled', 'This workspace is scheduled for deletion: cancel the deletion first.');
        }
        $this->suspensions->reactivate($workspaceId);
        $this->record('workspace.reactivated', ['workspace', $workspaceId], $workspaceId, $reason);
    }

    public function suspendUser(string $userId, string $reason): void
    {
        $this->guardUser($userId);
        $this->accounts->suspend($userId, $reason);
        $this->record('user.suspended', ['user', $userId], null, $reason);
    }

    public function reactivateUser(string $userId, string $reason): void
    {
        $this->guardUser($userId);
        $this->accounts->reactivate($userId);
        $this->record('user.reactivated', ['user', $userId], null, $reason);
    }

    public function revokeSessions(string $userId, string $reason): int
    {
        $this->guardUser($userId);
        $count = $this->accounts->revokeSessions($userId);
        $this->record('user.sessions_revoked', ['user', $userId], null, $reason, ['count' => $count]);

        return $count;
    }

    /** Ends a sign-in lock (ui-refresh H7). Audited as user.unlocked with whether it was locked. */
    public function unlockSignIn(string $userId, string $reason): bool
    {
        $this->guardUser($userId);
        $was = $this->accounts->unlockSignIn($userId);
        $this->record('user.unlocked', ['user', $userId], null, $reason, ['was_locked' => $was]);

        return $was;
    }

    /**
     * At most RESEND_PER_HOUR per target account, whoever asks (the seller's own route has throttle:6,1): a staff
     * account can't be used to mail-bomb an address. Refused tries aren't counted or audited.
     */
    public function resendVerification(string $userId, string $reason): bool
    {
        $this->guardUser($userId);
        $key = "platform:resend-verification:{$userId}";
        if (! RateLimiter::attempt($key, self::RESEND_PER_HOUR, fn (): bool => true, 3600)) {
            throw new Problem(429, 'resend-throttled', 'Too Many Requests',
                'The verification email was resent to this account '.self::RESEND_PER_HOUR.' times in the last hour. Try again later.', [],
                ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        $sent = $this->accounts->resendVerification($userId);
        $this->record('user.verification_resent', ['user', $userId], null, $reason, ['sent' => $sent]);

        return $sent;
    }

    /** @param array{email_code: bool, whatsapp_code: bool} $checks the runbook's identity checks, both confirmed */
    public function resetTwoFactor(string $userId, string $reason, array $checks): void
    {
        $this->guardUser($userId);
        if (! ($checks['email_code'] && $checks['whatsapp_code'])) {
            throw Problem::invalid(['identity_checks' => ['Confirm both identity checks from the runbook first.']]);
        }
        $this->accounts->resetTwoFactor($userId);
        $this->record('user.two_factor_reset', ['user', $userId], null, $reason, ['identity_checks' => $checks]);
    }

    public function changeEmail(string $userId, string $email, string $reason): void
    {
        $this->guardUser($userId);
        try {
            $old = $this->accounts->changeEmail($userId, $email);
        } catch (InvalidArgumentException $e) {
            throw Problem::invalid(['email' => [$e->getMessage()]]);
        }
        $this->record('user.email_changed', ['user', $userId], null, $reason, ['from' => $old, 'to' => mb_strtolower(trim($email))]);
    }

    public function disconnectNumber(string $workspaceId, string $numberId, string $reason): void
    {
        $this->tenant->run($workspaceId, fn () => $this->numbers->handle($numberId));
        $this->record('number.disconnected', ['whatsapp_number', $numberId], $workspaceId, $reason);
    }

    public function disconnectStore(string $workspaceId, string $storeId, string $reason): void
    {
        $changed = $this->tenant->run($workspaceId, function () use ($storeId): bool {
            try {
                return $this->stores->handle($storeId);
            } catch (InvalidArgumentException) {
                throw Problem::notFound('store-not-found', 'No such store in this workspace.');
            }
        });
        $this->record('store.disconnected', ['store', $storeId], $workspaceId, $reason, ['changed' => $changed]);
    }

    /** Not your own account; another staff member's only as owner. */
    private function guardUser(string $userId): void
    {
        if ($userId === $this->staff->userId()) {
            throw Problem::make(409, 'own-account', 'You can\'t do this to your own account.');
        }
        if ($this->staffDirectory->roleOf($userId) !== null && $this->staff->role() !== PlatformRole::Owner) {
            throw Problem::forbidden('staff-account', 'Only the owner can do this to a staff member\'s account.');
        }
        if (! Catalog::table('users')->where('id', $userId)->exists()) {
            throw Problem::notFound();
        }
    }

    /**
     * @param  array{0: string, 1: string}  $target
     * @param  array<string, mixed>  $data
     */
    private function record(string $action, array $target, ?string $workspaceId, string $reason, array $data = []): void
    {
        $this->audit->record($action, (string) $this->staff->email(), $target, $workspaceId, null, $reason, $data);
    }
}
