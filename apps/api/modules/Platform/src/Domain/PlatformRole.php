<?php

declare(strict_types=1);

namespace Modules\Platform\Domain;

/** Platform staff roles (ADR 0013 §2). Grants are in the `platform.*` catalogue, never in workspace roles. */
enum PlatformRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Support = 'support';
    case Engineer = 'engineer';
    case Finance = 'finance';

    /** The platform permission catalogue (ADR 0013 §2): one power per permission. */
    public const array PERMISSIONS = [
        'platform.workspaces.view' => 'See workspaces, organizations and their metadata (never customer content)',
        'platform.users.view' => 'See users and their accounts\' metadata',
        'platform.diagnostics.view' => 'See delivery, sync and confirmation diagnostics (metadata, masked numbers)',
        'platform.flags.manage' => 'Turn features on and off per workspace',
        'platform.accounts.suspend' => 'Suspend and reactivate workspaces and users',
        'platform.accounts.manage' => 'Revoke sessions, resend verification, reset two-step sign-in, change emails, force-disconnect, limits',
        'platform.deletions.request' => 'Ask for a workspace to be deleted (an owner approves; it runs 24 hours later)',
        'platform.deletions.approve' => 'Approve or cancel deleting a workspace (never your own request)',
        'platform.notes.write' => 'Read and write internal notes on workspaces and users (staff only, never shown to sellers)',
        'platform.support.session' => 'Open a support session in a workspace that granted access',
        'platform.support.break_glass' => 'Open a support session without a grant (emergencies)',
        'platform.maintenance.manage' => 'System health, failed jobs, webhook replay, announcements, maintenance mode',
        'platform.lab.run' => 'The System Lab: lab workspaces, synthetic webhooks and end-to-end checks (never real data)',
        'platform.staff.view' => 'See platform staff',
        'platform.staff.manage' => 'Manage platform staff',
        'platform.audit.view' => 'Read the platform audit log',
        'platform.billing.manage' => 'Plans, invoices and credits',
    ];

    /** @return list<string> */
    public function grants(): array
    {
        $view = ['platform.workspaces.view', 'platform.users.view', 'platform.diagnostics.view'];

        return match ($this) {
            self::Owner => ['platform.*'],
            self::Admin => [...$view, 'platform.flags.manage', 'platform.accounts.suspend', 'platform.accounts.manage', 'platform.deletions.request', 'platform.notes.write', 'platform.maintenance.manage', 'platform.lab.run', 'platform.staff.view', 'platform.audit.view'],
            self::Support => [...$view, 'platform.support.session', 'platform.notes.write'],
            self::Engineer => [...$view, 'platform.maintenance.manage', 'platform.lab.run', 'platform.notes.write'],
            self::Finance => ['platform.workspaces.view', 'platform.users.view', 'platform.billing.manage'],
        };
    }
}
