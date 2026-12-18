<?php

declare(strict_types=1);

namespace Modules\Workspaces\Domain;

/**
 * Built-in roles, defined in code so every workspace has them and they never drift (#83).
 * Custom roles (per workspace, stored in workspaces_roles) use Custom plus their own grants.
 * The column holding a role is a plain string (20 characters): a new built-in role needs no migration.
 */
enum WorkspaceRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Supervisor = 'supervisor';
    case Agent = 'agent';
    case ConfirmationAgent = 'confirmation_agent';
    case Marketer = 'marketer';
    case ReadOnly = 'read_only';
    case Custom = 'custom';

    /** What every agent does: the inbox, orders and their confirmation, sending messages. */
    private const array AGENT = [
        'workspace.members.view',
        'whatsapp.numbers.view',
        'whatsapp.templates.view',
        'whatsapp.messages.view',
        'whatsapp.messages.send',
        'inbox.conversations.view',
        'inbox.conversations.reply',
        'inbox.notes.create',
        'orders.orders.view',
        'orders.orders.create',
        'orders.orders.update',
        'orders.orders.confirm',
        'confirmation.settings.view',
        // the call queue (#193) and deposits' proofs (#192)
        'confirmation.calls.work',
        'payments.deposits.record',
        // payment links and the prepaid offer from the chat (#215, #189); refunds are the owners' and admins'
        'payments.links.create',
        'couriers.settings.view',
        // a customer's return or exchange, recorded from the chat (#197); a supervisor decides
        'couriers.returns.request',
        'contacts.contacts.view',
        'contacts.contacts.update',
        'contacts.contacts.block',
        'contacts.consent.view',
        'contacts.pii.view',
        // the sales pipeline and follow-up tasks (WP27): their own deals and tasks; giving tasks to others is the supervisor's
        'contacts.deals.view',
        'contacts.deals.manage',
        'contacts.tasks.view',
        'contacts.tasks.manage',
        // the teams and the inbox's rules (hours, assignment), to read only (#553): who to move a conversation to
        'workspace.teams.view',
        // the branches and the places they serve (#291), to read only
        'workspace.branches.view',
        // their own row of agent performance (#143); supervisors see everyone's (they have analytics.reports.view)
        'analytics.performance.view',
        // selling in chat (WP23): the catalogue to send products, and the customer's cart, checkout and stock alerts
        'commerce.catalog.view',
        'selling.carts.manage',
        // comments on posts and ads (#274) and linking an Instagram, Messenger or website chat person to a customer (WP26)
        'channels.comments.view',
        'channels.comments.reply',
        'channels.identities.link',
        // the AI assistant in the composer (WP22): suggestions, summaries, rewrites, translation, transcripts; and taking a
        // conversation from the AI agent or giving it back
        'ai.assist.use',
    ];

    /**
     * Read-only: every `.view` permission and nothing else, except customers' personal data in clear
     * (`contacts.pii.view`, #85: read-only sees phones masked). PermissionsTest checks it against the registered
     * permissions, so a new `.view` permission has to be added here.
     */
    private const array READ_ONLY = [
        'ai.settings.view',
        'analytics.performance.view',
        'analytics.reports.view',
        'automations.automations.view',
        'billing.subscription.view',
        'campaigns.campaigns.view',
        'channels.accounts.view',
        'channels.comments.view',
        'channels.links.view',
        'commerce.catalog.view',
        'commerce.stores.view',
        'compliance.requests.view',
        'compliance.retention.view',
        'confirmation.settings.view',
        'contacts.consent.view',
        'contacts.contacts.view',
        'contacts.deals.view',
        'contacts.segments.view',
        'contacts.tasks.view',
        'couriers.accounts.view',
        'couriers.scorecard.view',
        'couriers.settings.view',
        'couriers.settlements.view',
        'inbox.conversations.view',
        'orders.orders.view',
        'payments.accounts.view',
        'risk.settings.view',
        'selling.settings.view',
        'team.quality.view',
        'team.supervision.view',
        'team.targets.view',
        'whatsapp.messages.view',
        'whatsapp.numbers.view',
        'whatsapp.templates.view',
        'workspace.audit.view',
        'workspace.branches.view',
        'workspace.members.view',
        'workspace.teams.view',
    ];

    /** @return list<string> grants (see PermissionRegistry for the syntax) */
    public function grants(): array
    {
        return match ($this) {
            self::Owner => ['*'],
            self::Admin => ['*', '!workspace.workspace.delete', '!billing.subscription.manage', '!billing.exports.create'],
            // an agent who also leads the team: assigns conversations to anyone, reads the reports
            self::Supervisor => [
                ...self::AGENT,
                'inbox.conversations.assign',
                'inbox.quick_replies.manage',
                'inbox.tags.manage',
                'analytics.reports.view',
                'campaigns.campaigns.view',
                // automations (WP21): to see what runs and why; managing them is the marketer's and the admins'
                'automations.automations.view',
                'channels.links.view',
                'channels.accounts.view',
                'commerce.stores.view',
                'risk.settings.view',
                // runs the confirmation team: its settings (ladder, risk actions, deposits, checks, upsell, calls), holds, waivers
                'confirmation.settings.manage',
                'confirmation.holds.release',
                'payments.deposits.waive',
                // CRM depth (WP27): segments to look at, the team's tasks, duplicate customers
                'contacts.segments.view',
                'contacts.tasks.assign',
                'contacts.contacts.merge',
                // supervision (WP27): the live view, take-over, coaching, quality reviews; targets to look at
                'team.supervision.view',
                'team.supervision.manage',
                'team.quality.view',
                'team.quality.review',
                'team.quality.manage',
                'team.targets.view',
                // everyone's targets and commission (owner decision 2026-12-18); other roles see only their own
                'team.commission.view_all',
                // couriers (WP20): which couriers deliver best where, and the returns queue's decisions
                'couriers.accounts.view',
                'couriers.scorecard.view',
                'couriers.returns.manage',
                'payments.accounts.view',
                // selling in chat (WP23): sees the discounts, shipping rates and selling settings
                'selling.settings.view',
                // the AI agent (WP22): its settings, knowledge and results to read; its answers to review and correct
                'ai.settings.view',
                'ai.answers.review',
            ],
            self::Agent => self::AGENT,
            // the confirmation board and the chat with the customer; no settings, no new orders
            self::ConfirmationAgent => [
                'workspace.members.view',
                'whatsapp.numbers.view',
                'whatsapp.templates.view',
                'inbox.conversations.view',
                'inbox.conversations.reply',
                'inbox.notes.create',
                'orders.orders.view',
                'orders.orders.update',
                'orders.orders.confirm',
                'confirmation.calls.work',
                'payments.deposits.record',
                'payments.links.create',
                'contacts.contacts.view',
                'contacts.pii.view',
                // follow-ups on the orders they confirm (#272)
                'contacts.tasks.view',
                'contacts.tasks.manage',
                'workspace.teams.view',
                'workspace.branches.view',
                'analytics.performance.view',
            ],
            // campaigns and the consent they rely on; orders only to look at
            self::Marketer => [
                'workspace.members.view',
                'whatsapp.numbers.view',
                'whatsapp.templates.view',
                'campaigns.campaigns.view',
                'campaigns.campaigns.create',
                'campaigns.campaigns.send',
                'campaigns.campaigns.cancel',
                // automations (WP21): build, test and publish them (steps that tag, assign or edit customers need those
                // permissions too: the publisher's ceiling)
                'automations.automations.view',
                'automations.automations.manage',
                // chat links, QR codes and the website button (#139)
                'channels.links.view',
                'channels.links.manage',
                // comments on posts and ads and the rules that answer them (#274, #254); the connected accounts to look at
                'channels.accounts.view',
                'channels.comments.view',
                'channels.comments.reply',
                'channels.comments.rules',
                'contacts.contacts.view',
                'contacts.consent.view',
                'contacts.consent.manage',
                'contacts.contacts.import',
                // dynamic segments (#75, #124): the audiences of campaigns and automations; the pipeline to look at
                'contacts.segments.view',
                'contacts.segments.manage',
                'contacts.deals.view',
                'orders.orders.view',
                'analytics.reports.view',
            ],
            self::ReadOnly => self::READ_ONLY,
            self::Custom => [],
        };
    }

    public function isBuiltIn(): bool
    {
        return $this !== self::Custom;
    }

    /** @return array{ar: string, en: string} the role's name, for the team screens */
    public function label(): array
    {
        return match ($this) {
            self::Owner => ['ar' => 'المالك', 'en' => 'Owner'],
            self::Admin => ['ar' => 'مدير', 'en' => 'Admin'],
            self::Supervisor => ['ar' => 'مشرف', 'en' => 'Supervisor'],
            self::Agent => ['ar' => 'موظف', 'en' => 'Agent'],
            self::ConfirmationAgent => ['ar' => 'موظف تأكيد', 'en' => 'Confirmation agent'],
            self::Marketer => ['ar' => 'مسوّق', 'en' => 'Marketer'],
            self::ReadOnly => ['ar' => 'مشاهدة فقط', 'en' => 'Read-only'],
            self::Custom => ['ar' => 'دور مخصص', 'en' => 'Custom role'],
        };
    }

    /** @return array{ar: string, en: string} what the role can do, in one sentence */
    public function description(): array
    {
        return match ($this) {
            self::Owner => [
                'ar' => 'كل الصلاحيات، ومنها حذف مساحة العمل والفواتير.',
                'en' => 'Everything, including deleting the workspace and billing.',
            ],
            self::Admin => [
                'ar' => 'كل الصلاحيات ما عدا حذف مساحة العمل وإدارة الاشتراك (يقدر يشوفه).',
                'en' => 'Everything except deleting the workspace and managing billing (can see it).',
            ],
            self::Supervisor => [
                'ar' => 'كل اللي يعمله الموظف، وكمان يوزّع المحادثات على الفريق ويشوف التقارير.',
                'en' => 'Everything an agent does, plus assigning conversations to the team and reading reports.',
            ],
            self::Agent => [
                'ar' => 'يرد على العملاء، ويعمل الطلبات ويأكدها، من غير ما يغيّر الإعدادات.',
                'en' => 'Replies to customers, creates and confirms orders; no settings.',
            ],
            self::ConfirmationAgent => [
                'ar' => 'لوحة التأكيد: يأكد الطلبات أو يلغيها ويرد على العملاء، من غير إعدادات.',
                'en' => 'The confirmation board: confirms or cancels orders and replies to customers; no settings.',
            ],
            self::Marketer => [
                'ar' => 'الحملات وموافقات العملاء، ويشوف القوالب والطلبات من غير ما يعدّلها.',
                'en' => 'Campaigns and customer consent; sees templates and orders without changing them.',
            ],
            self::ReadOnly => [
                'ar' => 'يشوف كل حاجة ومايغيّرش أي حاجة.',
                'en' => 'Sees everything, changes nothing.',
            ],
            self::Custom => [
                'ar' => 'الصلاحيات اللي اخترتها للدور ده.',
                'en' => 'The permissions chosen for this role.',
            ],
        };
    }
}
