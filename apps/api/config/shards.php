<?php

use App\Support\Sharding\ShardConnections;

/*
 * Sharding by workspace (ADR 0015). Every database has the same schema; each table has a home:
 *  - the catalog: global data, and what is needed before a workspace's shard is known (sign-in, permissions,
 *    invitations, webhook routing) or by staff across all workspaces;
 *  - the shards: the data that grows with customers. A shard also keeps copies of its workspaces' rows (and their
 *    organizations'), for its foreign keys.
 * tests/Architecture/ShardHomesTest.php checks that every table is listed exactly once and that models agree.
 */
return [
    // The catalog's connections: the app's (row-level security) and the owner's (migrations, system work).
    'catalog' => 'pgsql',
    'catalog_owner' => 'owner',

    // shard id => ['app' => connection, 'owner' => connection]. Shard 1 is the catalog's database unless
    // DB_SHARD_1_HOST / DB_SHARD_1_DATABASE say otherwise.
    'shards' => ShardConnections::map(fn (string $key): mixed => env($key)),

    // Where a new organization's first workspace goes: null = the shard with the fewest workspaces, or a shard id.
    // An organization's later workspaces always join its shard (its views read them together).
    'placement' => is_numeric(env('TRIK_SHARD_PLACEMENT')) ? (int) env('TRIK_SHARD_PLACEMENT') : null,

    'catalog_tables' => [
        // framework
        'migrations', 'users', 'password_reset_tokens', 'sessions', 'personal_access_tokens', 'cache', 'cache_locks',
        'jobs', 'job_batches', 'failed_jobs',
        // the devices an account signed in from, as hashes (E12)
        'identity_sign_in_devices',
        // workspaces, organizations, membership and permissions
        'workspaces', 'workspaces_organizations', 'workspaces_organization_members', 'workspaces_organization_audit_events',
        'workspaces_members', 'workspaces_roles', 'workspaces_invitations', 'workspaces_audit_events', 'workspace_features',
        'workspaces_transfers', 'workspaces_feature_marks',
        // Trik HQ and support
        'platform_admins', 'platform_announcements', 'platform_maintenance', 'platform_notes', 'platform_schedule_runs', 'platform_alerts',
        'platform_status_incidents', 'platform_status_updates', 'platform_audit_events', 'platform_workspace_deletions',
        'platform_whats_new', 'platform_whats_new_reads',
        // the marketing site's visits, as totals per day and link
        'platform_site_visits',
        'platform_lab_environments', 'platform_lab_runs', 'platform_lab_checks', 'platform_lab_loads', 'platform_limit_overrides',
        // feature flags v2: rules, their changes, picked customers and "pause all releases" (registry, staff only)
        'platform_feature_rules', 'platform_feature_changes', 'platform_feature_picks', 'platform_feature_controls',
        'support_tickets', 'support_ticket_events', 'support_access_grants', 'support_access_requests', 'support_saved_replies',
        // reference data, the same for every workspace (each database has a copy: the migration seeds every one)
        'addresses_districts', 'message_costs_rates',
        // billing across workspaces: partner codes, the organization's billing contact (#292, #371)
        'billing_coupons', 'billing_coupon_redemptions', 'billing_contacts',
        // the plan catalogue, edited in Trik HQ (each subscription keeps a copy of its plan's terms), its prices per currency
        'billing_plans', 'billing_plan_prices',
    ],

    'shard_tables' => [
        'contacts_contacts', 'contacts_consents', 'contacts_attributes', 'contacts_events', 'contacts_imports', 'contacts_exports',
        // CRM depth (WP27): segments, the pipeline, tasks, duplicates and merges
        'contacts_segments', 'contacts_pipeline_stages', 'contacts_lost_reasons', 'contacts_deals', 'contacts_tasks', 'contacts_duplicates', 'contacts_duplicate_scans', 'contacts_merges',
        // "do not message" tombstones: an erased customer's opt-outs, as a keyed hash of the number (owner decision 2026-12-18)
        'contacts_optout_tombstones',
        'orders_orders', 'orders_items', 'orders_events', 'orders_change_requests', 'orders_exports', 'orders_saved_views',
        'inbox_conversations', 'inbox_badge_counts', 'inbox_notes', 'inbox_mentions', 'inbox_quick_replies', 'inbox_tags',
        'inbox_conversation_tags', 'inbox_saved_views',
        'whatsapp_numbers', 'whatsapp_messages', 'whatsapp_webhook_events', 'whatsapp_inbound_keys', 'whatsapp_broadcast_sends', 'whatsapp_broadcast_stats', 'whatsapp_number_pace', 'whatsapp_early_statuses', 'whatsapp_reactions',
        'whatsapp_onboardings', 'whatsapp_meta_apps', 'whatsapp_templates', 'whatsapp_number_alerts', 'whatsapp_number_alert_dismissals',
        'commerce_stores', 'commerce_webhook_events', 'commerce_order_versions',
        'commerce_products', 'commerce_customers', 'commerce_carts', 'commerce_api_keys', 'commerce_webhook_endpoints',
        'commerce_webhook_deliveries', 'commerce_sheet_rows', 'commerce_order_writes', 'commerce_collections', 'commerce_collection_products', 'commerce_product_pictures',
        // selling in chat (WP23): carts, discounts, shipping rates, back-in-stock alerts
        'selling_settings', 'selling_shipping_rates', 'selling_discounts', 'selling_discount_redemptions', 'selling_carts', 'selling_stock_alerts', 'selling_shopper_taps',
        'developer_api_keys', 'developer_api_usage', 'developer_webhook_subscriptions', 'developer_webhook_deliveries', 'developer_otp_codes',
        'confirmation_settings', 'confirmation_runs', 'confirmation_address_requests', 'confirmation_calls', 'confirmation_attempts', 'confirmation_upsells', 'confirmation_order_codes',
        'payments_deposits', 'payments_accounts', 'payments_links', 'payments_events', 'payments_settings',
        'risk_settings', 'risk_assessments',
        'couriers_settings', 'couriers_shipments', 'couriers_shipment_events', 'couriers_order_messages',
        'couriers_accounts', 'couriers_handoffs', 'couriers_settlements', 'couriers_rescues', 'couriers_suggestions', 'couriers_returns',
        'analytics_pilots', 'compliance_requests', 'compliance_retention', 'team_branches',
        'campaigns_campaigns', 'campaigns_pending_recipients',
        'channels_chat_links', 'channels_tracked_links', 'channels_clicks', 'channels_touches', 'channels_attributions', 'channels_website_buttons',
        // more channels (WP26): Instagram, Messenger, the website chat, comments and their rules
        'channels_accounts', 'channels_identities', 'channels_messages', 'channels_meta_events', 'channels_comments', 'channels_comment_rules',
        'channels_handoffs', 'channels_connect_sessions', 'channels_commenter_links', 'channels_posts',
        'team_settings', 'team_teams', 'team_team_members', 'team_agents', 'team_auto_messages', 'team_assignment_events', 'team_response_breaches',
        'team_coaching_notes', 'team_quality_checklists', 'team_quality_reviews', 'team_targets', 'team_activity_days',
        'billing_subscriptions', 'billing_usage', 'billing_invoices', 'billing_payments', 'billing_payment_methods',
        'billing_credits', 'billing_data_exports', 'billing_currency_overrides',
        'message_costs_daily', 'message_costs_broadcasts', 'message_costs_budgets', 'message_costs_alerts',
        'analytics_digest_preferences', 'analytics_digest_runs', 'analytics_digest_sends', 'analytics_report_schedules',
        // the transactional outbox and what consumers handled (#29): written in the change's transaction, so on its shard
        'events_outbox', 'events_consumed',
        // jobs between a change's commit and the queue (StoredJobs)
        'queue_stored_jobs',
        'automations_automations', 'automations_versions', 'automations_runs', 'automations_run_steps',
        // media files and their usage per workspace (#94)
        'media_files', 'media_usage',
        // the per-person notifications feed and preferences (W64, S1)
        'notifications_items', 'notifications_preferences',
        // the AI assistant and agent (WP22): settings, usage, knowledge, the agent's conversations, answers, audit, transcripts
        'ai_settings', 'ai_usage', 'ai_knowledge_sources', 'ai_knowledge_chunks', 'ai_conversations', 'ai_answers', 'ai_actions', 'ai_transcripts',
        'ai_budget_holds',
        // true profit and ad spend (#220–#224)
        'profit_settings', 'profit_product_costs', 'profit_fx_rates', 'profit_ad_accounts', 'profit_ad_spend', 'profit_orders', 'profit_daily',
    ],

    // Catalog rows each shard keeps a copy of (written by ShardMirror), so shard tables can reference them.
    'mirrored_tables' => ['workspaces_organizations', 'workspaces'],
];
