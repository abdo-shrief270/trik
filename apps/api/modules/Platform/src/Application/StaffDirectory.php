<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Sharding\Catalog;
use Illuminate\Support\Carbon;
use Modules\Identity\Application\StaffCredentials;
use Modules\Platform\Domain\PlatformRole;
use Modules\Platform\Infrastructure\Models\AuditEvent;
use Modules\Platform\Infrastructure\Models\Staff;
use Modules\Platform\Infrastructure\PlatformGate;
use Modules\Workspaces\Application\MailRecipient;
use stdClass;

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

    /**
     * Active staff, with two-step sign-in and when each was last active in HQ (their newest audit row: every admin
     * request writes one; the per-staff index answers it).
     *
     * @return list<array{user_id: string, name: string|null, email: string|null, role: string, granted_by: string, granted_at: string, note: string|null, two_factor: bool, last_active_at: string|null}>
     */
    public function active(): array
    {
        return array_values(Staff::query()->whereNull('revoked_at')->orderBy('granted_at')->get()
            ->map(function (Staff $s): array {
                $p = $this->identity->profile($s->user_id);
                $last = AuditEvent::query()->where('staff_user_id', $s->user_id)->max('at');

                return [
                    'user_id' => $s->user_id, 'name' => $p['name'] ?? null, 'email' => $p['email'] ?? null, 'role' => $s->role->value,
                    'granted_by' => $s->granted_by, 'granted_at' => $s->granted_at->toIso8601String(), 'note' => $s->note,
                    'two_factor' => $this->identity->twoFactorEnabled($s->user_id),
                    'last_active_at' => $last !== null ? Carbon::parse((string) $last)->utc()->toIso8601String() : null,
                ];
            })->all());
    }

    /**
     * What each role may do (ui-refresh H18), from PlatformRole: every permission of the catalogue with its
     * description and, per role, whether the role holds it (the owner's `platform.*` holds all). Read from the code,
     * so the table HQ shows can't drift from what the gate answers.
     *
     * @return array{roles: list<string>, permissions: list<array{key: string, description: string, roles: array<string, bool>}>}
     */
    public static function roleMap(): array
    {
        $roles = PlatformRole::cases();
        $registry = PlatformGate::registry(); // the gate's own answer
        $permissions = [];
        foreach (PlatformRole::PERMISSIONS as $key => $description) {
            $held = [];
            foreach ($roles as $role) {
                $held[$role->value] = $registry->allows($role->grants(), $key);
            }
            $permissions[] = ['key' => $key, 'description' => $description, 'roles' => $held];
        }

        return ['roles' => array_map(fn (PlatformRole $r): string => $r->value, $roles), 'permissions' => $permissions];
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
        return array_map(fn (MailRecipient $r): string => $r->email, $this->ownerRecipients($exceptUserId));
    }

    /**
     * The same people with their name and language, for the emails themselves.
     *
     * @return list<MailRecipient>
     */
    public function ownerRecipients(?string $exceptUserId = null): array
    {
        $ids = Staff::query()->whereNull('revoked_at')->where('role', PlatformRole::Owner)
            ->when($exceptUserId !== null, fn ($q) => $q->where('user_id', '!=', $exceptUserId))->pluck('user_id')->all();
        if ($ids === []) {
            return [];
        }

        return array_values(Catalog::table('users')->whereIn('id', $ids)->orderBy('email')->get(['email', 'name', 'locale'])
            ->map(fn (stdClass $u): MailRecipient => new MailRecipient((string) $u->email, (string) $u->name, $u->locale === 'en' ? 'en' : 'ar'))->all());
    }
}
