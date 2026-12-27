<?php

/*
 * Live updates (App\Support\Realtime\Live): the areas a screen can listen to, who hears that one changed, and which tables it is
 * made of. A message only says "this area changed"; the screen reads the API again (`useLive('campaigns', refresh)`).
 */
return [
    /*
     * null: every member of the workspace, on `workspace:{id}`. A list of permissions: only somebody who has one of them, on
     * `workspace:{id}:{area}` (POST /v1/realtime/token subscribes them): a member doesn't even learn that something moved in a
     * part of the shop their role can't see. The permissions are those of the routes that answer the area's screens.
     */
    'areas' => [
        // announcements and maintenance mode
        'notices' => null,
        // which features are on, and how those that aren't show
        'features' => null,
        // the workspace itself: its name and settings, suspended or active again
        'workspace' => null,

        'orders' => ['orders.orders.view'],
        'calls' => ['confirmation.calls.work'],
        'inbox_tools' => ['inbox.conversations.view'],
        'comments' => ['channels.comments.view'],
        'campaigns' => ['campaigns.campaigns.view'],
        'automations' => ['automations.automations.view'],
        'contacts' => ['contacts.contacts.view'],
        'consent' => ['contacts.consent.view'],
        'segments' => ['contacts.segments.view'],
        'deals' => ['contacts.deals.view'],
        'tasks' => ['contacts.tasks.view'],
        'duplicates' => ['contacts.contacts.merge'],
        'contact_imports' => ['contacts.contacts.import'],
        'contact_exports' => ['contacts.contacts.export'],
        'order_exports' => ['orders.orders.export'],
        'data_exports' => ['billing.exports.create'],
        'catalog' => ['commerce.catalog.view'],
        'stock_alerts' => ['selling.carts.manage'],
        'selling' => ['selling.settings.view'],
        'stores' => ['commerce.stores.view'],
        'store_tools' => ['commerce.stores.manage'],
        'numbers' => ['whatsapp.numbers.view'],
        'templates' => ['whatsapp.templates.view'],
        'channels' => ['channels.accounts.view'],
        'chat_links' => ['channels.links.view'],
        'payments' => ['payments.accounts.view'],
        'couriers' => ['couriers.accounts.view'],
        'handoffs' => ['couriers.shipments.create'],
        'settlements' => ['couriers.settlements.view'],
        'costs' => ['analytics.reports.view'],
        'profit' => ['profit.finance.read'],
        'members' => ['workspace.members.view'],
        'teams' => ['workspace.teams.view', 'workspace.branches.view'],
        'quality' => ['team.quality.view', 'team.targets.view'],
        'ai' => ['ai.settings.view'],
        'developer' => ['developer.api.manage'],
        'billing' => ['billing.subscription.view'],
        'privacy' => ['compliance.requests.view', 'compliance.retention.view'],
        'support_access' => ['workspace.members.manage'],
    ],

    /*
     * Which area a table belongs to. Every write to it inside a workspace, wherever it comes from (a page, a job, the scheduler, a
     * webhook), tells that area after the commit (TrikPostgresConnection): nobody has to remember to. Every table of config/shards.php
     * is here (LiveTablesTest): a new one says which screens show it, or null and why it tells nothing.
     */
    'tables' => [
        'orders_orders' => 'orders', 'orders_items' => 'orders', 'orders_events' => 'orders', 'orders_change_requests' => 'orders',
        'payments_deposits' => 'orders', 'payments_links' => 'orders', 'payments_events' => 'orders',
        'couriers_shipments' => 'orders', 'couriers_shipment_events' => 'orders', 'couriers_rescues' => 'orders', 'couriers_returns' => 'orders',
        'confirmation_runs' => 'orders', 'confirmation_attempts' => 'orders', 'confirmation_address_requests' => 'orders', 'confirmation_upsells' => 'orders',
        'risk_assessments' => 'orders',
        'confirmation_calls' => 'calls',
        'orders_exports' => 'order_exports',
        'orders_saved_views' => 'orders',

        'inbox_quick_replies' => 'inbox_tools', 'inbox_saved_views' => 'inbox_tools', 'inbox_tags' => 'inbox_tools',
        'channels_comments' => 'comments', 'channels_comment_rules' => 'comments', 'channels_posts' => 'comments',

        'campaigns_campaigns' => 'campaigns', 'whatsapp_broadcast_stats' => 'campaigns',
        'automations_automations' => 'automations', 'automations_versions' => 'automations', 'automations_runs' => 'automations',

        'contacts_contacts' => 'contacts', 'contacts_attributes' => 'contacts', 'contacts_events' => 'contacts', 'contacts_merges' => 'contacts',
        'contacts_consents' => 'consent', 'contacts_segments' => 'segments', 'contacts_tasks' => 'tasks',
        'contacts_deals' => 'deals', 'contacts_pipeline_stages' => 'deals', 'contacts_lost_reasons' => 'deals',
        'contacts_duplicates' => 'duplicates', 'contacts_duplicate_scans' => 'duplicates',
        'contacts_imports' => 'contact_imports', 'contacts_exports' => 'contact_exports',

        'commerce_products' => 'catalog', 'commerce_collections' => 'catalog', 'commerce_collection_products' => 'catalog',
        'selling_stock_alerts' => 'stock_alerts', 'selling_shipping_rates' => 'selling', 'selling_discounts' => 'selling', 'selling_settings' => 'selling',

        'commerce_stores' => 'stores',
        'commerce_api_keys' => 'store_tools', 'commerce_webhook_endpoints' => 'store_tools', 'commerce_webhook_deliveries' => 'store_tools',
        'whatsapp_numbers' => 'numbers', 'whatsapp_onboardings' => 'numbers', 'whatsapp_meta_apps' => 'numbers',
        'whatsapp_number_alerts' => 'numbers', 'whatsapp_number_alert_dismissals' => 'numbers',
        'whatsapp_templates' => 'templates',
        'channels_accounts' => 'channels', 'channels_connect_sessions' => 'channels',
        'channels_chat_links' => 'chat_links', 'channels_website_buttons' => 'chat_links',

        'payments_accounts' => 'payments', 'payments_settings' => 'payments',
        'couriers_accounts' => 'couriers', 'couriers_settings' => 'couriers', 'couriers_handoffs' => 'handoffs', 'couriers_settlements' => 'settlements',

        'message_costs_daily' => 'costs', 'message_costs_budgets' => 'costs', 'message_costs_alerts' => 'costs',
        'profit_settings' => 'profit', 'profit_product_costs' => 'profit', 'profit_fx_rates' => 'profit', 'profit_ad_accounts' => 'profit',
        'profit_ad_spend' => 'profit', 'profit_daily' => 'profit',

        'workspaces' => 'workspace',
        'workspaces_members' => 'members', 'workspaces_roles' => 'members', 'workspaces_invitations' => 'members',
        'team_teams' => 'teams', 'team_team_members' => 'teams', 'team_settings' => 'teams', 'team_auto_messages' => 'teams', 'team_branches' => 'teams',
        'team_quality_checklists' => 'quality', 'team_quality_reviews' => 'quality', 'team_targets' => 'quality',

        'ai_settings' => 'ai', 'ai_knowledge_sources' => 'ai', 'ai_answers' => 'ai', 'ai_actions' => 'ai',
        'developer_api_keys' => 'developer', 'developer_webhook_subscriptions' => 'developer', 'developer_webhook_deliveries' => 'developer',
        'billing_subscriptions' => 'billing', 'billing_invoices' => 'billing', 'billing_payments' => 'billing', 'billing_payment_methods' => 'billing',
        'billing_credits' => 'billing', 'billing_currency_overrides' => 'billing', 'billing_data_exports' => 'data_exports',
        'compliance_requests' => 'privacy', 'compliance_retention' => 'privacy',

        // events of their own, with ids (Inbox, Team, Notifications: `inbox:{workspace}` and `user:{id}`)
        'inbox_conversations' => null, 'inbox_badge_counts' => null, 'inbox_notes' => null, 'inbox_mentions' => null, 'inbox_conversation_tags' => null,
        'whatsapp_messages' => null, 'whatsapp_reactions' => null, 'channels_messages' => null, 'channels_identities' => null, 'channels_handoffs' => null, 'channels_commenter_links' => null,
        'team_agents' => null, 'team_assignment_events' => null, 'team_response_breaches' => null, 'team_coaching_notes' => null,
        'notifications_items' => null, 'notifications_preferences' => null,
        'workspace_features' => null, // Features::invalidate() tells `features`
        // rules on a form: never replaced under the person who is typing
        'confirmation_settings' => null, 'risk_settings' => null, 'analytics_digest_preferences' => null, 'analytics_report_schedules' => null,
        // the machine room: what sellers see of it is written to a table above in the same transaction
        'queue_stored_jobs' => null, 'whatsapp_webhook_events' => null, 'whatsapp_inbound_keys' => null, 'whatsapp_broadcast_sends' => null, 'whatsapp_number_pace' => null, 'whatsapp_early_statuses' => null,
        'commerce_webhook_events' => null, 'commerce_order_versions' => null, 'commerce_customers' => null, 'commerce_carts' => null, 'commerce_sheet_rows' => null,
        'commerce_order_writes' => null, 'commerce_product_pictures' => null, 'selling_discount_redemptions' => null, 'selling_carts' => null, 'selling_shopper_taps' => null,
        'confirmation_order_codes' => null, 'couriers_order_messages' => null, 'couriers_suggestions' => null, 'contacts_optout_tombstones' => null,
        'campaigns_pending_recipients' => null, 'automations_run_steps' => null, 'message_costs_broadcasts' => null, 'profit_orders' => null,
        'channels_tracked_links' => null, 'channels_clicks' => null, 'channels_touches' => null, 'channels_attributions' => null, 'channels_meta_events' => null,
        'developer_api_usage' => null, 'developer_otp_codes' => null, 'billing_usage' => null, 'team_activity_days' => null,
        'ai_usage' => null, 'ai_knowledge_chunks' => null, 'ai_conversations' => null, 'ai_transcripts' => null, 'ai_budget_holds' => null,
        'analytics_pilots' => null, 'analytics_digest_runs' => null, 'analytics_digest_sends' => null,
        'events_outbox' => null, 'events_consumed' => null, 'media_files' => null, 'media_usage' => null,
        // the catalog: people, organisations and Trik's own staff, not of one workspace
        'migrations' => null, 'users' => null, 'password_reset_tokens' => null, 'sessions' => null, 'personal_access_tokens' => null, 'cache' => null, 'cache_locks' => null,
        'jobs' => null, 'job_batches' => null, 'failed_jobs' => null, 'identity_sign_in_devices' => null,
        'workspaces_organizations' => null, 'workspaces_organization_members' => null, 'workspaces_organization_audit_events' => null, 'workspaces_audit_events' => null,
        'workspaces_transfers' => null, 'workspaces_feature_marks' => null,
        'platform_admins' => null, 'platform_announcements' => null, 'platform_maintenance' => null, 'platform_notes' => null, 'platform_schedule_runs' => null, 'platform_alerts' => null,
        'platform_status_incidents' => null, 'platform_status_updates' => null, 'platform_audit_events' => null, 'platform_workspace_deletions' => null,
        'platform_whats_new' => null, 'platform_whats_new_reads' => null, 'platform_site_visits' => null,
        'platform_lab_environments' => null, 'platform_lab_runs' => null, 'platform_lab_checks' => null, 'platform_lab_loads' => null, 'platform_limit_overrides' => null,
        'platform_feature_rules' => null, 'platform_feature_changes' => null, 'platform_feature_picks' => null, 'platform_feature_controls' => null,
        'support_tickets' => null, 'support_ticket_events' => null, 'support_saved_replies' => null, 'support_access_grants' => 'support_access', 'support_access_requests' => 'support_access',
        'addresses_districts' => null, 'message_costs_rates' => null,
        'billing_coupons' => null, 'billing_coupon_redemptions' => null, 'billing_contacts' => null, 'billing_plans' => null, 'billing_plan_prices' => null,
    ],
    /*
     * Trik HQ: the areas of its screens, on `workspace:hq:{area}` (a workspace's id is a UUID, so no seller's channel is ever one
     * of these), for staff whose role has one of the permissions (POST /v1/admin/realtime/token). Any write to these tables tells
     * them, inside a workspace or not. The message doesn't say which workspace.
     */
    'hq' => [
        'areas' => [
            'announcements' => ['platform.maintenance.manage'],
            'status' => ['platform.maintenance.manage'],
            'health' => ['platform.maintenance.manage'],
            'features' => ['platform.workspaces.view'],
            'workspaces' => ['platform.workspaces.view'],
            'channels' => ['platform.diagnostics.view'],
            'billing' => ['platform.workspaces.view'],
            'plans' => ['platform.billing.manage', 'platform.plans.manage'],
            'reels' => ['platform.workspaces.view'],
            'users' => ['platform.users.view'],
            'desk' => ['platform.desk.view'],
            'support_access' => ['platform.workspaces.view'],
            'notes' => ['platform.notes.write'],
            'deletions' => ['platform.deletions.request'],
            'staff' => ['platform.staff.view'],
            'audit' => ['platform.audit.view'],
            'lab' => ['platform.lab.run'],
        ],
        'tables' => [
            'platform_announcements' => 'announcements', 'platform_maintenance' => 'announcements', 'platform_whats_new' => 'announcements',
            'platform_status_incidents' => 'status', 'platform_status_updates' => 'status',
            // `health`: platform_alerts and platform_schedule_runs are written every minute, mostly to say that nothing changed. PlatformAlerts and
            // ScheduleRecorder tell it when an alert or a task goes from one state to another
            'platform_feature_rules' => 'features', 'platform_feature_changes' => 'features', 'platform_feature_picks' => 'features',
            'platform_feature_controls' => 'features', 'workspace_features' => 'features',
            'workspaces' => 'workspaces', 'workspaces_organizations' => 'workspaces', 'workspaces_members' => 'workspaces', 'platform_limit_overrides' => 'workspaces',
            'whatsapp_numbers' => 'channels', 'commerce_stores' => 'channels',
            'billing_subscriptions' => 'billing', 'billing_invoices' => 'billing', 'billing_credits' => 'billing', 'billing_payments' => 'billing',
            'billing_plans' => 'plans', 'billing_plan_prices' => 'plans', 'billing_coupons' => 'plans', 'billing_coupon_redemptions' => 'plans',
            'platform_site_visits' => 'reels',
            'users' => 'users',
            'support_tickets' => 'desk', 'support_ticket_events' => 'desk', 'support_saved_replies' => 'desk',
            'support_access_grants' => 'support_access', 'support_access_requests' => 'support_access',
            'platform_notes' => 'notes', 'platform_workspace_deletions' => 'deletions', 'platform_admins' => 'staff',
            // `audit`: told by PlatformAudit, for actions only. A page read is a row there as well, the audit page's own included
            'platform_lab_environments' => 'lab', 'platform_lab_runs' => 'lab', 'platform_lab_checks' => 'lab', 'platform_lab_loads' => 'lab',
        ],
    ],
];
