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
        'platform.users.audit' => 'See one user\'s security changes from the audit log (password resets, email changes, two-step resets), not the full log',
        'platform.diagnostics.view' => 'See delivery, sync and confirmation diagnostics (metadata, masked numbers)',
        'platform.flags.manage' => 'Turn features on and off per workspace',
        'platform.accounts.suspend' => 'Suspend and reactivate workspaces and users',
        'platform.accounts.manage' => 'Revoke sessions, unlock a locked sign-in, resend verification, reset two-step sign-in, change emails, force-disconnect, limits',
        'platform.limits.above_ceiling' => 'Set a per-account limit above its config ceiling (the owner only)',
        'platform.deletions.request' => 'Ask for a workspace to be deleted (an owner approves; it runs 24 hours later)',
        'platform.deletions.approve' => 'Approve or cancel deleting a workspace (never your own request)',
        'platform.desk.view' => 'See the help desk: the queue and tickets (sellers\' messages to Trik, account metadata)',
        'platform.desk.reply' => 'Answer tickets, write internal notes, set status, priority and reason, take a ticket',
        'platform.desk.assign' => 'Assign tickets to other staff',
        'platform.notes.write' => 'Read and write internal notes on workspaces and users (staff only, never shown to sellers)',
        'platform.support.session' => 'Open a support session in a workspace that granted access',
        'platform.support.break_glass' => 'Open a support session without a grant (emergencies)',
        'platform.maintenance.manage' => 'System health, failed jobs, webhook replay, announcements, what\'s new, the status page, maintenance mode',
        'platform.lab.run' => 'The System Lab: lab workspaces, synthetic webhooks and end-to-end checks (never real data)',
        'platform.staff.view' => 'See platform staff',
        'platform.staff.manage' => 'Manage platform staff',
        'platform.audit.view' => 'Read the platform audit log',
        'platform.billing.manage' => 'Trials, invoices, credits and codes',
        'platform.plans.manage' => 'Change plan prices, bundles and limits (the owner only; applies to new subscriptions and renewals)',
        'platform.billing.currency' => 'Override the currency a workspace is billed in (the owner only; applies from its next term)',
    ];

    /** @return list<string> */
    public function grants(): array
    {
        $view = ['platform.workspaces.view', 'platform.users.view', 'platform.diagnostics.view'];

        return match ($this) {
            self::Owner => ['platform.*'],
            self::Admin => [...$view, 'platform.flags.manage', 'platform.accounts.suspend', 'platform.accounts.manage', 'platform.deletions.request', 'platform.notes.write', 'platform.desk.view', 'platform.desk.reply', 'platform.desk.assign', 'platform.maintenance.manage', 'platform.lab.run', 'platform.staff.view', 'platform.audit.view', 'platform.users.audit'],
            self::Support => [...$view, 'platform.users.audit', 'platform.support.session', 'platform.notes.write', 'platform.desk.view', 'platform.desk.reply'],
            self::Engineer => [...$view, 'platform.maintenance.manage', 'platform.lab.run', 'platform.notes.write', 'platform.desk.view'],
            self::Finance => ['platform.workspaces.view', 'platform.users.view', 'platform.billing.manage'],
        };
    }
}
