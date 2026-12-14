<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Sharding\Catalog;
use Modules\Identity\Application\StaffCredentials;
use Modules\Platform\Domain\PlatformRole;
use Modules\Platform\Infrastructure\Models\Staff;

/**
 * Who is platform staff (ADR 0013 §2). Granting and revoking happen only through `trik:staff` on the server; no HTTP
 * route calls grant() or revoke().
 */
final class StaffDirectory
{
    public function __construct(
        private readonly StaffCredentials $identity,
        private readonly PlatformAudit $audit,
    ) {}

    /** The active role of a user, or null if they aren't staff. */
    public function roleOf(string $userId): ?PlatformRole
    {
        return Staff::query()->where('user_id', $userId)->whereNull('revoked_at')->first()?->role;
    }

    public function grant(string $email, PlatformRole $role, string $grantedBy, ?string $note = null): Staff
    {
        $userId = $this->identity->idForEmail($email) ?? throw new \DomainException("No Trik account with the email {$email}.");

        if (! $this->identity->twoFactorEnabled($userId)) {
            throw new \DomainException('Staff must have two-step sign-in on. Ask them to turn it on in Settings → Account first.');
        }

        return Catalog::transaction(function () use ($userId, $role, $grantedBy, $note, $email): Staff {
            $current = Staff::query()->where('user_id', $userId)->whereNull('revoked_at')->lockForUpdate()->first();
            $current?->forceFill(['revoked_at' => now()])->save();

            $staff = Staff::query()->create(['user_id' => $userId, 'role' => $role, 'granted_by' => $grantedBy, 'note' => $note, 'granted_at' => now()]);
            $this->audit->record('staff.granted', $grantedBy, target: ['user', $userId], data: [
                'email' => $email, 'role' => $role->value, 'previous_role' => $current?->role->value, 'note' => $note,
            ]);

            return $staff;
        });
    }

    public function revoke(string $email, string $revokedBy): bool
    {
        $userId = $this->identity->idForEmail($email);
        if ($userId === null) {
            return false;
        }

        return Catalog::transaction(function () use ($userId, $revokedBy, $email): bool {
            $current = Staff::query()->where('user_id', $userId)->whereNull('revoked_at')->lockForUpdate()->first();
            if ($current === null) {
                return false;
            }
            $current->forceFill(['revoked_at' => now()])->save();
            $this->audit->record('staff.revoked', $revokedBy, target: ['user', $userId], data: ['email' => $email, 'role' => $current->role->value]);

            return true;
        });
    }

    /** @return list<array{user_id: string, name: string|null, email: string|null, role: string, granted_by: string, granted_at: string, note: string|null}> */
    public function active(): array
    {
        return array_values(Staff::query()->whereNull('revoked_at')->orderBy('granted_at')->get()
            ->map(function (Staff $s): array {
                $p = $this->identity->profile($s->user_id);

                return [
                    'user_id' => $s->user_id, 'name' => $p['name'] ?? null, 'email' => $p['email'] ?? null, 'role' => $s->role->value,
                    'granted_by' => $s->granted_by, 'granted_at' => $s->granted_at->toIso8601String(), 'note' => $s->note,
                ];
            })->all());
    }

    /**
     * Email addresses of Trik's owner staff (not revoked), for alerts and deletion notices: one email each, so owners
     * never see each other's address.
     *
     * @param  string|null  $exceptUserId  leave this staff member out (the one who acted)
     * @return list<string>
     */
    public function ownerEmails(?string $exceptUserId = null): array
    {
        $ids = Staff::query()->whereNull('revoked_at')->where('role', PlatformRole::Owner)
            ->when($exceptUserId !== null, fn ($q) => $q->where('user_id', '!=', $exceptUserId))->pluck('user_id')->all();
        if ($ids === []) {
            return [];
        }

        return array_values(Catalog::table('users')->whereIn('id', $ids)->orderBy('email')->pluck('email')->map(fn ($e): string => (string) $e)->all());
    }
}
