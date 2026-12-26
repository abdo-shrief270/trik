// Trik HQ's answers for the visual checks: one coherent, invented story per screen (H1 to H29). `mock.mjs` asks here
// first and falls back to the answer it generates from the contract. No real customer, address or key is in it.
const HOUR = 3_600_000
const at = (hours) => new Date(Date.now() + hours * HOUR).toISOString()
const ago = (hours) => at(-hours)
/** A Cairo morning `days` from today (10:00 there, a whole hour, so the calendar and the lists read like a plan). */
const day = (days, hour = 10) => { const d = new Date(Date.now() + days * 24 * HOUR); d.setUTCHours(hour - 2, 0, 0, 0); return d.toISOString() }
const id = (n) => `00000000-6a43-4c55-9f1e-${String(n).padStart(12, '0')}`
const STAFF = ['owner@example.test', 'support@example.test', 'engineer@example.test']

// ---------- feature flags ----------
const TOTAL = 142
const F = (feature, state, on, over = {}) => ({
  feature, managed: state !== 'default', state, config: state === 'default' ? 'none' : 'none', plans: [], percent: 100, stage: null, seller_view: 'hidden', expected_at: null, paused_at: null, emergency_at: null,
  version: 'v1', next_change: null, needs: [], needed_by: [], on, workspaces: TOTAL, by_rule: { [on ? 'everyone' : 'off']: on || TOTAL }, ...over,
})
const change = (n, over) => ({ id: id(700 + n), feature: 'campaigns', at: day(n), scheduled: true, state: null, plans: [], percent: null, status: 'scheduled', stage: null, reason: 'Wider once the send errors stayed low.', created_by: id(500), created_at: ago(72), ...over })
const FEATURES = [
  F('inbox', 'everyone', 142, { stage: 'live' }), F('orders', 'everyone', 142, { stage: 'live', needed_by: ['commerce', 'risk'] }), F('contacts', 'everyone', 142, { stage: 'live' }),
  F('billing', 'picked', 9, { stage: 'pilot', next_change: { id: id(706), at: day(6), held: false } }), F('whatsapp_onboarding', 'default', 142, { config: 'all' }), F('media', 'default', 0),
  F('commerce', 'everyone', 142, { stage: 'live', needed_by: ['commerce_woocommerce', 'commerce_sheets', 'commerce_custom'] }), F('commerce_woocommerce', 'picked', 3, { stage: 'pilot', needs: ['commerce'], seller_view: 'coming_soon' }),
  F('commerce_sheets', 'default', 2, { config: 'list', needs: ['commerce'] }), F('commerce_custom', 'off', 0, { needs: ['commerce'] }),
  F('risk', 'everyone', 142, { stage: 'live', needed_by: ['risk_actions', 'deposits'] }), F('risk_actions', 'plans', 51, { plans: ['growth', 'pro'], stage: 'beta', needs: ['risk'], seller_view: 'locked' }),
  F('deposits', 'plans', 18, { plans: ['pro'], stage: 'beta', needs: ['risk'], seller_view: 'locked', next_change: { id: id(703), at: day(3), held: false } }), F('deposit_links', 'default', 0, { needs: ['deposits'], emergency_at: ago(20) }),
  F('confirmation_ladder', 'plans', 51, { plans: ['growth', 'pro'], stage: 'live', seller_view: 'locked' }), F('call_queue', 'plans', 18, { plans: ['pro'], stage: 'beta', seller_view: 'locked' }), F('order_checks', 'off', 0), F('upsell', 'off', 0, { seller_view: 'coming_soon', expected_at: day(40) }),
  F('campaigns', 'plans', 14, { plans: ['growth', 'pro'], percent: 25, stage: 'beta', seller_view: 'locked', next_change: { id: id(706), at: day(6), held: false }, needs: ['contacts'], needed_by: ['automations'] }), F('automations', 'off', 0, { needs: ['campaigns'], seller_view: 'coming_soon' }),
  F('reports', 'plans', 51, { plans: ['growth', 'pro'], stage: 'live', seller_view: 'locked' }), F('profit', 'off', 0),
  F('supervision', 'off', 0), F('branches', 'off', 0), F('outbox', 'default', 0),
]
const FEATURE = (key, state) => {
  const f = FEATURES.find((x) => x.feature === key) ?? FEATURES[0]
  const campaigns = {
    by_rule: { override: 1, plan: 12, picked: 1, rollout_waiting: 37, not_in_plan: 90, emergency: 0, needs: 1 },
    changes: [
      change(-8, { state: 'plans', plans: ['growth', 'pro'], percent: 5, status: 'done', at: day(-8), reason: 'Start with a few Growth and Pro shops.' }),
      change(-1, { percent: 25, status: 'done', at: day(-1) }), change(6, { percent: 50 }), change(13, { percent: 100 }),
    ],
    picks: [{ workspace_id: id(3), name: 'عطور الشرق', lab: false, reason: 'Promised to them in the pilot call.', added_at: ago(240) }],
    history: [
      { at: ago(26), actor: STAFF[0], action: 'features.changed', reason: 'Wider once the send errors stayed low.', workspace_id: null },
      { at: ago(190), actor: STAFF[0], action: 'features.changed', reason: 'Start with a few Growth and Pro shops.', workspace_id: null },
      { at: ago(240), actor: STAFF[1], action: 'features.picked', reason: 'Promised to them in the pilot call.', workspace_id: id(3) },
    ],
  }
  const more = key === 'campaigns' ? campaigns : { changes: [], picks: state === 'ignored' ? campaigns.picks : [], history: [] }
  const detail = (k) => { const x = FEATURES.find((r) => r.feature === k); return { feature: k, state: x?.state ?? 'off', on: x?.on ?? 0 } }
  return { ...f, ...more, needs_detail: f.needs.map(detail), needed_by_detail: f.needed_by.map(detail), paused_reason: null, emergency_reason: f.emergency_at ? 'Payment links answered twice for one order.' : null }
}
const RELEASES = [
  change(-8, { state: 'plans', plans: ['growth', 'pro'], percent: 5, status: 'done' }), change(-1, { percent: 25, status: 'done' }), change(3, { feature: 'deposits', state: 'plans', plans: ['growth', 'pro'], percent: 100, reason: 'Two pilot shops asked for it.' }),
  change(6, { percent: 50 }), change(6, { id: id(790), feature: 'billing', state: 'everyone', percent: 100, reason: 'The gateway is ready.' }), change(13, { percent: 100 }), change(20, { feature: 'upsell', state: 'picked', reason: 'First three shops.' }),
]
const LIMITS = [[300, 1, 1, 10_000], [1500, 5, 2, 50_000], [5000, 50, 5, 250_000]]
const MATRIX = {
  plans: [['starter', 'Starter', 'البداية', 64], ['growth', 'Growth', 'النمو', 33], ['pro', 'Pro', 'المحترفين', 18]].map(([key, name, name_ar, workspaces], i) => ({ key, name, name_ar, workspaces, active: true, limits: { included_orders: LIMITS[i][0], seats: LIMITS[i][1], numbers: LIMITS[i][2], daily_broadcast_limit: LIMITS[i][3] } })),
  features: FEATURES.filter((f) => f.state === 'plans').map((f) => ({ feature: f.feature, plans: f.plans, percent: f.percent, needs: f.needs, version: 'v1' })),
  everyone: FEATURES.filter((f) => f.state === 'everyone').map((f) => f.feature), not_sold: FEATURES.filter((f) => !['everyone', 'plans'].includes(f.state)).map((f) => f.feature),
}
const EFFECT = { at: day(0), changes: { campaigns: { turns_on: 18, turns_off: 0 } }, needs: [], widens: [], kept: 0 }
const RULE = { everyone: ['everyone', null], plans: ['plan', 'growth'], picked: ['not_picked', null], off: ['off', null], default: ['default', null] }
const WS_FEATURES = FEATURES.map((f) => {
  const base = { feature: f.feature, enabled: f.state === 'everyone' || (f.state === 'plans' && f.plans.includes('growth')), source: 'default', default: f.config === 'all', reason: null, updated_at: null, ends_at: null, rule: RULE[f.state][0], detail: RULE[f.state][1] }
  if (f.emergency_at) return { ...base, enabled: false, rule: 'emergency' }
  if (f.feature === 'campaigns') return { ...base, enabled: true, source: 'override', rule: 'override', detail: null, reason: 'Pilot of the winter campaigns.', updated_at: ago(60), ends_at: day(26) }
  if (f.feature === 'deposits' || f.feature === 'call_queue') return { ...base, enabled: false, rule: 'not_in_plan', detail: 'growth' }
  if (f.feature === 'automations') return { ...base, enabled: false, rule: 'needs', detail: 'campaigns' }
  if (f.state === 'default') return { ...base, enabled: f.config === 'all' }
  return base
})

// ---------- customers ----------
const row = (n, name, owner, plan, state, over = {}) => ({
  id: id(n), name, slug: `store-${n}`, lab: false, organization: null, owner_email: `owner${n}@example.test`, owner_name: owner, members: 3 + (n % 4), created_at: ago(24 * (20 + n * 31)), numbers_active: 1, stores_active: 1, orders_30d: 120 * n, last_order_at: ago(n), last_message_at: ago(n / 3),
  suspended: false, plan, plan_name: plan && plan[0].toUpperCase() + plan.slice(1), state, trial_ends_at: null, needs_look: [], last_active_at: ago(n * 2), ...over,
})
const WORKSPACES = [
  row(1, 'بيت القطن', 'منى أحمد', 'growth', 'active', { orders_30d: 1840 }), row(2, 'Nile Gadgets', 'كريم عبد الله', 'starter', 'past_due', { needs_look: ['past_due'], orders_30d: 341 }), row(3, 'عطور الشرق', 'سارة محمود', 'pro', 'active', { numbers_active: 3, stores_active: 2, orders_30d: 4120 }),
  row(4, 'Cairo Kicks', 'Mahmoud Adel', 'growth', 'trial', { trial_ends_at: at(60), needs_look: ['trial_ending', 'no_number'], numbers_active: 0, orders_30d: 12 }), row(5, 'مطبخ ستي', 'نهى السيد', 'starter', 'active', { needs_look: ['number_quality_low'], orders_30d: 260 }),
  row(6, 'Delta Home', 'أحمد فتحي', null, 'no_plan', { needs_look: ['no_recent_orders'], orders_30d: 0, last_order_at: ago(900), last_active_at: ago(700) }), row(7, 'دار الورق', 'هدى مصطفى', 'starter', 'suspended', { suspended: true, orders_30d: 0 }), row(8, 'Sinai Outdoor', 'عمر خالد', 'growth', 'active', { orders_30d: 720 }),
]
const MEMBERS = [['منى أحمد', 'owner', true, 0.2], ['كريم عبد الله', 'admin', true, 3], ['سارة محمود', 'agent', false, 1.5], ['يوسف إبراهيم', 'confirmer', false, 29], ['نهى السيد', 'viewer', false, 720]]
const NUMBERS = [['+20 10 0123 4567', 'بيت القطن', 'active', 1204, 9], ['+20 11 0765 4321', 'بيت القطن جملة', 'active', 318, 41]].map(([phone, name, status, sent, failed], i) => ({ id: id(40 + i), provider: '360dialog', status, display_phone_number: phone, verified_name: name, connected_at: ago(2000 - i * 900), last_message_at: ago(0.1 + i), last_webhook_at: ago(0.05 + i), sent_24h: sent, failed_24h: failed, failure_codes_24h: i ? { 131049: 33, 131026: 8 } : { 131026: 9 }, webhook_backlog: i ? 6 : 0 }))
const STORES = [['shopify', 'beit-elotn.example.test', 'active', 0, 0], ['easyorders', 'elotn.example.test', 'error', 14, 3]].map(([platform, shop_domain, status, skipped_7d, errors_7d], i) => ({ id: id(50 + i), platform, shop_domain, name: i ? 'القطن أونلاين' : 'Beit El Otn', status, installed_at: ago(1900), uninstalled_at: null, last_webhook_at: ago(0.3 + i * 5), backfill_status: 'done', webhook_backlog: i * 2, skipped_7d, errors_7d }))
const GRANT = { id: id(60), mode: 'view', granted_by: 'منى أحمد', granted_at: ago(5), expires_at: at(19), revoked_at: null }
const WORKSPACE = {
  id: id(1), name: 'بيت القطن', slug: 'beit-elotn', lab: false, created_at: ago(24 * 210), organization: { id: id(9), name: 'مجموعة بيت القطن' },
  members: MEMBERS.map(([name, role, two_factor, hours], i) => ({ user_id: id(20 + i), name, email: `member${i + 1}@example.test`, role, email_verified: i !== 4, two_factor, joined_at: ago(24 * (210 - i * 30)), last_active_at: ago(hours) })),
  features: WS_FEATURES, checklist: { email: true, whatsapp: true, store: true, confirmation: true, team: false }, numbers: NUMBERS, stores: STORES,
  orders: { total: 21_480, last_30d: 1840, cod_30d: 1512, last_at: ago(0.4), by_status: { new: 41, confirmed: 1310, cancelled: 212, shipped: 277 } }, confirmations_30d: { confirmed: 1204, cancelled: 171, escalated: 88, expired: 49 },
  confirmation: { enabled: true, template_name: 'order_confirmation_ar', number_id: id(40) }, inbox: { open: 37, total: 9120, last_message_at: ago(0.1) }, suspended_at: null, suspended_reason: null, deletion: null,
  support_access: { active: GRANT, pending_request: null }, invitations: [{ id: id(70), email: 'invited@example.test', role: 'agent', custom_role: null, invited_by: 'منى أحمد', sent_at: ago(30), expires_at: at(138) }],
}
// "Start a shop": a shop that signed up this morning (`data`), half way (`starthalf`), done (`startdone`), and one whose set
// didn't all turn on (`startfailed`, the answer to the button of a fresh shop). The clock is the test's own.
const START_KINDS = ['easyorders', 'woocommerce', 'custom', 'none']
const START_SET = {
  connect: ['commerce', 'commerce_woocommerce', 'commerce_custom', 'own_meta_app'], confirm: ['confirmation_ladder', 'order_checks', 'risk', 'risk_actions', 'deposits', 'call_queue'],
  chat: ['interactive_messages', 'chat_commerce', 'notifications'], grow: ['campaigns', 'reports'],
}
const START_ONLY = { commerce: ['easyorders', 'woocommerce', 'custom'], commerce_woocommerce: ['woocommerce'], commerce_custom: ['custom'] }
const startStep = (id, state, over = {}) => ({ id, optional: ['team', 'two_factor'].includes(id), state, waits_for: null, at: null, phone: null, platforms: [], count: null, last_at: null, note: null, ...over })
function START(state) {
  const on = state !== 'data'
  const off = state === 'startfailed' ? { campaigns: { why: 'emergency', reason: 'New shop' }, order_checks: { why: 'not_saved', can_turn_on: true } } : {}
  const features = Object.entries(START_SET).flatMap(([group, keys]) => keys.map((feature) => {
    const stores = START_ONLY[feature] ?? START_KINDS
    const mine = on && stores.includes('easyorders') && !off[feature]
    return { feature, group, stores, on: mine, why: null, detail: null, reason: mine ? 'New shop' : null, ends_at: null, paused: false, can_turn_on: !on || !stores.includes('easyorders'), ...off[feature] }
  }))
  const email = startStep('email', 'done', { at: ago(on && state !== 'startfailed' ? 24 * 6 : 6) })
  const after = [startStep('confirmation', 'todo', { waits_for: 'template' }), startStep('first_order', 'todo', { waits_for: 'confirmation', count: 0 })]
  const number = startStep('whatsapp', 'done', { at: ago(24 * 5), phone: '+20 10 0000 0142' })
  const later = [startStep('team', 'todo', { count: 1 }), startStep('two_factor', 'todo')]
  const steps = {
    data: [email, startStep('whatsapp', 'todo', { waits_for: 'features' }), startStep('template', 'todo', { waits_for: 'whatsapp' }), startStep('store', 'off', { waits_for: 'features' }), ...after, ...later],
    startfailed: [email, startStep('whatsapp', 'todo'), startStep('template', 'todo', { waits_for: 'whatsapp' }), startStep('store', 'todo'), ...after, ...later],
    starthalf: [email, number, startStep('template', 'pending', { at: ago(24) }), startStep('store', 'done', { at: ago(50), platforms: ['easyorders'], count: 6, last_at: ago(3) }), ...after, startStep('team', 'pending', { at: ago(24), count: 2 }), startStep('two_factor', 'done', { at: ago(24 * 5) })],
    startunasked: [email, number, startStep('template', 'unknown', { note: 'not_asked' }), startStep('store', 'done', { at: ago(50), platforms: ['easyorders'], count: 6, last_at: ago(3) }), ...after, ...later],
    startdone: [email, number, startStep('template', 'done', { at: ago(72) }), startStep('store', 'done', { at: ago(100), platforms: ['easyorders'], count: 41, last_at: ago(0.1) }), startStep('confirmation', 'done', { at: ago(72) }), startStep('first_order', 'done', { at: ago(71), count: 17 }), startStep('team', 'done', { count: 3 }), startStep('two_factor', 'done', { at: ago(24 * 5) })],
  }[state]
  return { store: 'easyorders', features, steps, connections: ['whatsapp_onboarding', 'shopify', 'payments', 'couriers', 'google_sheets', 'social', 'media_scanner', 'ai'].map((id) => ({ id, ready: false })) }
}
const NEW_SHOP = (state) => ({ ...WORKSPACE, name: 'دار سلمى', slug: 'dar-salma', organization: null, created_at: ago(state === 'data' || state === 'startfailed' ? 6 : 24 * 6), members: [{ ...WORKSPACE.members[0], name: 'سلمى حسن' }], invitations: [], support_access: { active: null, pending_request: null } })
const auditRow = (n, hours, source, action, over = {}) => ({ id: id(300 + n), at: ago(hours), source, action, actor: source === 'staff' ? STAFF[n % 3] : pickName(n), actor_role: source === 'team' ? 'admin' : null, reason: null, target: null, subject_user_id: null, data_summary: {}, network: '197.50.*.*', ...over })
const pickName = (n) => MEMBERS[n % 5][0]
const WS_AUDIT = [
  auditRow(1, 2, 'staff', 'flags.changed', { reason: 'Pilot of the winter campaigns.', target: { type: 'feature', id: 'campaigns' }, data_summary: { from: 'off', to: 'on' } }), auditRow(2, 5, 'team', 'support_access.granted', { data_summary: { mode: 'view' } }),
  auditRow(3, 27, 'staff', 'billing.credit_granted', { reason: 'The number took two days longer to connect.' }), auditRow(4, 52, 'team', 'member.role_changed', { data_summary: { from: 'agent', to: 'admin' } }), auditRow(5, 77, 'team', 'whatsapp.number_connected'), auditRow(6, 120, 'team', 'settings.updated'),
]
const TIMELINE = [
  [3, 'staff.support_access.requested', 'staff', { actor: STAFF[1], reason: 'Ticket 1040' }], [6, 'messages.failed', 'problem', { count: 33, code: '131049' }], [27, 'staff.note.added', 'staff', { actor: STAFF[1] }], [30, 'number.connected', 'setup', { phone: '+20 11 0765 4321' }], [100, 'team.member.joined', 'team', { role: 'agent' }], [24 * 12, 'store.connected', 'setup', { platform: 'easyorders' }], [24 * 60, 'confirmation.first', 'setup', {}], [24 * 61, 'store.connected', 'setup', { platform: 'shopify' }], [24 * 210, 'workspace.created', 'setup', {}],
].map(([hours, kind, group, detail]) => ({ at: ago(hours), kind, group, detail }))
const DIAGNOSTICS = {
  numbers: NUMBERS.map((n, i) => ({ id: n.id, display_phone_number: n.display_phone_number, provider: n.provider, status: n.status, last_webhook_at: n.last_webhook_at, sends: Array.from({ length: 6 }, (_, k) => ({ at: ago(0.2 + k * 0.7), status: ['read', 'delivered', 'failed', 'sent', 'read', 'failed'][(k + i) % 6], type: k % 3 === 1 ? 'text' : 'template', template: k % 3 === 1 ? null : 'order_confirmation_ar', error_code: (k + i) % 6 === 2 ? '131049' : (k + i) % 6 === 5 ? '131026' : null, attempts: 1 + ((k + i) % 6 === 2 ? 1 : 0), recipient: `+2010•• ••• ${412 + k}` })) })),
  stores: STORES.map((s, i) => ({ id: s.id, platform: s.platform, shop_domain: s.shop_domain, status: s.status, last_webhook_at: s.last_webhook_at, problems: i ? [{ at: ago(6), topic: 'order.created', outcome: 'no_phone', attempts: 1, processed_at: ago(6), error: null, stuck: false }, { at: ago(3), topic: 'order.updated', outcome: null, attempts: 5, processed_at: null, error: 'The store answered 401 to the order lookup.', stuck: true }] : [] })),
  confirmation_problems: [{ at: ago(4), order_id: id(81), status: 'escalated', outcome: 'no_answer', messages_sent: 1, reminders_sent: 2, resolved_at: null }, { at: ago(9), order_id: id(82), status: 'failed', outcome: null, messages_sent: 0, reminders_sent: 0, resolved_at: null }],
  confirmations_30d: WORKSPACE.confirmations_30d,
}
const LIMITS_SET = [['max_open_invitations', 'workspace', 25, 10, 50, 'override', 'Hiring for the season.'], ['broadcast_daily_cap', 'workspace', 50_000, 50_000, 250_000, 'plan', null], ['max_workspaces_per_organization', 'organization', 3, 3, 10, 'default', null]]
  .map(([key, scope, value, standard, ceiling, source, reason]) => ({ key, scope, value, default: standard, ceiling, source, plan: source === 'plan' ? 'growth' : null, overridden_by: reason ? { id: id(500), email: STAFF[0] } : null, reason, updated_at: reason ? ago(480) : null }))
const NOTES = [['Prefers a call after 14:00. The quality of the second number dropped after the last campaign.', 5], ['اتكلمنا على ربط المتجر التاني، هيبعت البيانات يوم الأحد.', 220]].map(([body, hours], i) => ({ id: id(110 + i), body, author: STAFF[i], created_at: ago(hours) }))
const FAILED = [['SendWhatsAppTemplate', 'messages', 'Meta 131049: message not delivered to keep the ecosystem healthy', 0.3], ['ProcessStoreWebhook', 'webhooks', 'The store answered 401: the access token is no longer valid', 3], ['SendCampaignBatch', 'campaigns', 'Timed out after 120 s', 20]]
const ACCESS = {
  active: GRANT, pending_request: null,
  grants: [{ ...GRANT, answered_request: true, ended: null, ended_at: null, ended_by: null }, { id: id(61), mode: 'act', answered_request: true, granted_by: 'منى أحمد', granted_at: ago(900), expires_at: ago(876), ended: 'revoked', ended_at: ago(890), ended_by: 'منى أحمد' }],
  requests: [{ id: id(62), mode: 'view', duration: '24h', requested_by: STAFF[1], requested_at: ago(6), expires_at: at(42), answered_at: ago(5), state: 'answered' }, { id: id(63), mode: 'view', duration: '1h', requested_by: STAFF[1], requested_at: ago(1500), expires_at: ago(1452), answered_at: null, state: 'expired' }],
}
const users = [['منى أحمد', true, true, 'بيت القطن', 'owner'], ['Mahmoud Adel', false, false, 'Cairo Kicks', 'owner'], ['نهى السيد', true, false, 'مطبخ ستي', 'admin'], ['يوسف إبراهيم', true, false, 'بيت القطن', 'confirmer'], ['Abdo Sherif', true, true, null, null], ['هدى مصطفى', true, false, 'دار الورق', 'owner'], ['عمر خالد', true, true, 'Sinai Outdoor', 'owner']]
const USERS = users.map(([name, email_verified, two_factor, workspace, role], i) => ({ id: id(20 + i), name, email: `member${i + 1}@example.test`, email_verified, two_factor, workspaces: workspace ? 1 + (i === 0 ? 2 : 0) : 0, created_at: ago(24 * (8 + i * 40)), suspended: i === 5, locked: i === 2, locked_until: i === 2 ? at(0.6) : null, staff_role: i === 4 ? 'owner' : null, first_workspace: workspace ? { id: id(i + 1), name: workspace, role } : null, last_active_at: i === 1 ? null : ago(i * 9 + 0.3) }))
const USER = {
  id: id(20), name: 'منى أحمد', email: 'member1@example.test', email_verified_at: ago(24 * 209), two_factor: true, created_at: ago(24 * 210), staff_role: null, workspaces: [{ id: id(1), name: 'بيت القطن', role: 'owner', lab: false }, { id: id(8), name: 'Sinai Outdoor', role: 'admin', lab: false }], organizations: [{ id: id(9), name: 'مجموعة بيت القطن', role: 'owner' }],
  sessions: [{ device: 'Chrome on Windows', network: '197.50.*.*', last_active_at: ago(0.2) }, { device: 'Safari on iPhone', network: '41.33.*.*', last_active_at: ago(30) }], tokens: [{ name: 'Trik for Android', admin: false, last_used_at: ago(12), expires_at: null, created_at: ago(800) }],
  sign_in: { failed_attempts: 2, locked: false, locked_until: null }, suspended_at: null, suspended_reason: null, password_reset_at: ago(24 * 40), email_changed_at: ago(24 * 90), two_factor_reset_at: null, last_active_at: ago(0.2),
}
const DELETIONS = [
  ['Delta Home', 'requested', 'The owner closed the shop and asked by email.', {}], ['Old Bazaar', 'scheduled', 'Two copies of one shop; this one is empty.', { approved_by: STAFF[0], approved_at: ago(6), run_after: at(18) }],
  ['Test Import', 'cancelled', 'The owner asked for it.', { approved_by: STAFF[0], approved_at: ago(200), run_after: ago(176), cancelled_by: STAFF[1], cancelled_at: ago(190), cancel_reason: 'They changed their mind.' }], ['Fayoum Crafts', 'done', 'Closed since the summer.', { approved_by: STAFF[0], approved_at: ago(900), run_after: ago(876), done_at: ago(876) }],
].map(([workspace_name, status, reason, over], i) => ({ id: id(90 + i), workspace_id: id(6 + i), workspace_name, status, reason, requested_by: STAFF[1], requested_at: ago(8 + i * 250), approved_by: null, approved_at: null, run_after: null, cancelled_by: null, cancelled_at: null, cancel_reason: null, done_at: null, yours: false, ...over }))

// ---------- the desk ----------
const ticket = (n, name, workspace_name, subject, status, priority, hours, assignee) => ({ id: id(n), number: 1040 + n, subject, status, priority, channel: 'app', workspace_id: id(n + 1), created_at: ago(hours + 3), updated_at: ago(hours), requester: { name, email: `owner${n}@example.test` }, workspace_name, assignee: assignee ? { id: id(500), name: 'Abdo Sherif' } : null, reason: null, waiting_since: status === 'waiting' ? null : ago(hours), first_reply_seconds: assignee ? 1080 : null })
const TICKETS = [
  ticket(0, 'منى أحمد', 'بيت القطن', 'الرسائل مش بتوصل لبعض العملاء', 'open', 'high', 0.4, true), ticket(1, 'Mahmoud Adel', 'Cairo Kicks', "I can't connect my number", 'new', 'urgent', 0.7, false), ticket(2, 'نهى السيد', 'مطبخ ستي', 'سؤال عن فاتورة ديسمبر', 'waiting', 'normal', 5, true),
  ticket(3, 'كريم عبد الله', 'Nile Gadgets', 'Templates stuck in review', 'open', 'normal', 9, false), ticket(4, 'عمر خالد', 'Sinai Outdoor', 'عايز أضيف متجر تاني', 'open', 'low', 26, true),
]
const event = (n, kind, author_type, author, body, hours, data = {}) => ({ id: id(120 + n), kind, author_type, author, body, at: ago(hours), author_email: author_type === 'staff' ? STAFF[0] : null, data })
const TICKET = {
  ...TICKETS[0], context: { page: '/inbox', version: 'v1.7.0', error: '131049' }, first_response_at: ago(3.1), first_reply_seconds: 1080,
  events: [
    event(1, 'message', 'seller', 'منى أحمد', 'أهلاً، من امبارح فيه عملاء بيقولوا إن رسالة تأكيد الطلب مش بتوصلهم. الرقم التاني بس، الأول شغال عادي.', 3.4), event(2, 'assignment', 'staff', 'Abdo Sherif', null, 3.2, { to: id(500) }),
    event(3, 'message', 'staff', 'Abdo Sherif', 'أهلاً يا منى، شايفين إن WhatsApp بيوقف جزء من رسايل الرقم التاني. ممكن تسمحيلنا ندخل على مساحة العمل عرض بس؟', 3.1), event(4, 'access', 'staff', 'Abdo Sherif', null, 3.05, { mode: 'view', duration: '24h' }),
    event(5, 'note', 'staff', 'Abdo Sherif', 'Code 131049 on 33 sends today: marketing-looking template. Suggest the utility one.', 1.2), event(6, 'priority', 'staff', 'Abdo Sherif', null, 1.1, { from: 'normal', to: 'high' }), event(7, 'message', 'seller', 'منى أحمد', 'تمام، سمحتلكم. مستنية ردكم.', 0.4),
  ],
  seller: { user: { id: id(20), name: 'منى أحمد', email: 'owner0@example.test', email_verified: true, two_factor: true, suspended: false, since: ago(24 * 210) }, workspace: { id: id(1), name: 'بيت القطن', lab: false, suspended: false, role: 'owner', support_access: GRANT }, tickets: 4 },
}
const SAVED = [{ id: id(140), title: 'طلب دخول للدعم', body: 'عشان نقدر نساعدك، ممكن تسمحلنا ندخل عرض بس من الإعدادات، تبويب "دعم تريك"؟', language: 'ar', updated_at: ago(300) }, { id: id(141), title: 'Number quality', body: 'WhatsApp lowered this number’s quality. Send only to customers who wrote to you in the last days until it recovers.', language: 'en', updated_at: ago(500) }]

// ---------- staff and the audit log ----------
const ROLE_AREAS = { owner: () => true, admin: (p) => !/plans|currency|above_ceiling/.test(p), support: (p) => /desk|users\.(view|audit)|workspaces\.view|diagnostics|notes|support\.session/.test(p), engineer: (p) => /workspaces\.view|diagnostics|maintenance|lab|users\.view|flags/.test(p), finance: (p) => /billing\.manage|workspaces\.view|users\.view/.test(p) }
const STAFF_LIST = [['Abdo Sherif', 'owner', 0.1, true], ['Sara Mahmoud', 'support', 3, true], ['Omar Khaled', 'engineer', 50, true], ['Hoda Mostafa', 'finance', null, false]].map(([name, role, hours, two_factor], i) => ({ user_id: id(500 + i), name, email: STAFF[i] ?? 'finance@example.test', role, granted_by: 'cli', granted_at: ago(24 * (300 - i * 60)), note: null, two_factor, last_active_at: hours === null ? null : ago(hours) }))
const audit = (n, hours, actor, action, target, over = {}) => ({ id: id(200 + n), at: ago(hours), actor, staff_user_id: actor === 'system' ? null : id(500), action, target, workspace_id: target?.type === 'workspace' ? target.id : null, organization_id: null, reason: null, request: actor === 'system' ? {} : { ip: '203.0.113.24', method: 'POST' }, data: {}, data_summary: null, step_up: false, ...over })
const AUDIT = [
  audit(1, 0.3, STAFF[0], 'features.changed', { type: 'feature', id: 'campaigns' }, { reason: 'Wider once the send errors stayed low.', step_up: true, data_summary: { from: '5', to: '25' } }), audit(2, 2, STAFF[0], 'flags.changed', { type: 'workspace', id: id(1) }, { reason: 'Pilot of the winter campaigns.' }),
  audit(3, 4, STAFF[1], 'support_access.requested', { type: 'workspace', id: id(1) }, { reason: 'Ticket 1040' }), audit(4, 9, 'system', 'user.password_reset', { type: 'user', id: id(20) }), audit(5, 26, STAFF[1], 'user.email_changed', { type: 'user', id: id(22) }, { reason: 'Lost the old mailbox.', step_up: true, data_summary: { from: 'old@example.test', to: 'member3@example.test', identity_checks: 'whatsapp_number,recent_order' } }),
  audit(6, 30, STAFF[0], 'billing.credit_granted', { type: 'workspace', id: id(1) }, { reason: 'The number took two days longer to connect.', step_up: true }), audit(7, 51, STAFF[0], 'staff.granted', { type: 'user', id: id(503) }, { data_summary: { role: 'finance' } }),
]

// ---------- the system ----------
const QUEUES = [['webhooks', 4, 0], ['messages', 18, 0], ['default', 3, 2], ['campaigns', 0, 0], ['notifications', 1, 0], ['lab', 0, 5]].map(([name, pending, failed]) => ({ name, pending, delayed: name === 'messages' ? 6 : 0, reserved: pending ? 2 : 0, oldest_pending_at: pending ? ago(0.004) : null, failed }))
const TASKS = [['platform:watch', '* * * * *', 0.01, false], ['billing:renew', '0 * * * *', 0.4, false], ['whatsapp:check-numbers', '*/15 * * * *', 0.2, false], ['features:run-changes', '* * * * *', 0.01, false], ['reports:send', '0 9 * * *', 7, false], ['commerce:sync-stores', '*/10 * * * *', 0.6, true]].map(([task, expression, hours, overdue], i) => ({ task, expression, started_at: ago(hours), finished_at: ago(hours - 0.003), runtime_ms: 120 + i * 430, failed: false, next_due_at: overdue ? ago(0.4) : at(0.02), overdue }))
const HEALTH = {
  at: ago(0), queues: QUEUES, scheduler: TASKS, webhooks: { totals: [{ source: 'whatsapp', provider: '360dialog', pending: 12, parked: 0, oldest_at: ago(0.01) }, { source: 'commerce', provider: 'easyorders', pending: 3, parked: 2, oldest_at: ago(6) }], workspaces: [{ workspace_id: id(1), workspace_name: 'بيت القطن', source: 'commerce', provider: 'easyorders', pending: 3, parked: 2, oldest_at: ago(6) }] },
  postgres: { connections: 34, by_state: { active: 3, idle: 31 }, max_connections: 200, size_bytes: 18_400_000_000, longest_active_seconds: [2, 1], slow_queries: [{ query: 'select * from inbox_conversations where workspace_id = $1 order by last_message_at desc limit $2', calls: 18_422, mean_ms: 41.2, total_ms: 758_986 }, { query: 'select count(*) from orders_orders where workspace_id = $1 and created_at > $2', calls: 2204, mean_ms: 28.7, total_ms: 63_254 }] },
  redis: null, disk: { total_bytes: 200_000_000_000, free_bytes: 121_000_000_000 }, centrifugo: { nodes: 1, clients: 212 },
  failed_jobs_watch: { state: 'ok', since: ago(90), checked_at: ago(0.01), stale: false, notified_at: null, held: false, closes_after: null, failed_last_5m: 0, by_queue: [], top_jobs: [], sampled: false, total_state: 'ok', total_estimate: 412, total_bytes: 3_400_000, total_held: false, total_closes_after: null },
  redis_instances: [['queue', 210, 512, 'noeviction', true], ['cache', 88, 256, 'allkeys-lru', false]].map(([role, used, max, policy, aof]) => ({ role, state: 'ok', reachable: true, shared: false, used_bytes: used * 1_048_576, peak_bytes: (used + 40) * 1_048_576, max_bytes: max * 1_048_576, policy, aof_enabled: aof, aof_last_write_status: aof ? 'ok' : null, evicted_keys: 0, clients: 42, version: '8.0.2', pending: role === 'queue' ? 26 : null, oldest_pending_at: role === 'queue' ? ago(0.004) : null })),
  alerts: [
    { key: 'scheduler.overdue', family: 'scheduler_overdue', subject: null, state: 'alert', readable: true, reason: null, since: ago(0.4), checked_at: ago(0.01), stale: false, notified_at: ago(0.38), held: false, closes_after: null, reading: { overdue_seconds: 1440, tasks: [{ task: 'commerce:sync-stores', overdue_seconds: 1440 }], unseen: [] }, cause: 'over_alert_line' },
    { key: 'queue.lag.default', family: 'queue_lag', subject: 'default', state: 'ok', readable: true, reason: null, since: ago(300), checked_at: ago(0.01), stale: false, notified_at: null, held: false, closes_after: null, reading: { queue: 'default', pending: 3, oldest_seconds: 14 }, cause: null },
    { key: 'backups.stale', family: 'backups_stale', subject: null, state: 'ok', readable: true, reason: null, since: ago(900), checked_at: ago(0.01), stale: false, notified_at: null, held: false, closes_after: null, reading: { checked_at: ago(0.1), check_age_seconds: 360, ok: true, problems: 0, last_backup_at: ago(9), last_backup_age_seconds: 32_400, last_full_at: ago(80), last_full_age_seconds: 288_000, reasons: [] }, cause: null },
  ],
  numbers: { totals: { green: 151, yellow: 9, red: 2, unknown: 4, check_failed: 1 }, items: [['مطبخ ستي', '+20 12 0555 0101', 'red', 'TIER_250', null], ['بيت القطن', '+20 11 0765 4321', 'yellow', 'TIER_1K', null], ['Nile Gadgets', '+20 10 0444 0202', 'unknown', null, 'The provider answered 401.']].map(([workspace_name, phone, quality, tier, error], i) => ({ number_id: id(150 + i), workspace_id: id(1 + i), workspace_name, provider: '360dialog', display_phone_number: phone, label: null, quality, messaging_tier: tier, throughput_level: 'STANDARD', name_status: 'APPROVED', account_status: 'APPROVED', checked_at: ago(0.2 + i), check_error: error })) },
}
const RELEASE = (tag, from, outcome, hours, migrations) => ({ tag, from, outcome, at: ago(hours), seconds: 96, migrations })
const OPERATIONS = {
  backups: { checked_at: ago(0.1), stale: false, ok: true, problems: [], wal_archive_lag_seconds: 21, wal_archive_failing: false, repos: ['local', 'offsite'].map((kind, i) => ({ repo: i + 1, kind, backups: 14 - i * 6, ok: true, last_full: { at: ago(80), seconds: 412, size_bytes: 18_400_000_000, stored_bytes: 4_100_000_000 }, last_diff: { at: ago(9 + i), seconds: 61, size_bytes: 2_100_000_000, stored_bytes: 510_000_000 } })) },
  drill: null, drills: [{ repo: 1, kind: 'local', at: ago(24 * 11), seconds: 284.4, ok: true, due: false }, { repo: 2, kind: 'offsite', at: null, seconds: null, ok: null, due: true }],
  release: { running: 'v1.7.0', live: 'v1.7.0', previous: 'v1.6.0', history: [RELEASE('v1.7.0', 'v1.6.0', 'live', 60, ['2026_12_14_100000_create_feature_rules', '2026_12_15_090000_add_saved_replies']), RELEASE('v1.6.0', 'v1.5.1', 'live', 230, []), RELEASE('v1.5.1', 'v1.5.0', 'rolled_back', 260, [])] },
}
const T = (ar, en) => ({ ar, en })
const INCIDENTS = [
  { id: id(160), kind: 'incident', status: 'monitoring', impact: 'minor', components: ['store_sync'], title: T('تأخير في مزامنة المتاجر', 'Store sync is delayed'), started_at: ago(1.2), resolved_at: null, scheduled_start: null, scheduled_end: null, created_by: STAFF[0], duration_seconds: 4320, ongoing: true, updates: [{ status: 'monitoring', body: T('الطلبات بترجع تتزامن، وبنتابع.', 'Orders are syncing again and we are watching.'), at: ago(0.3), by: STAFF[0] }, { status: 'investigating', body: T('بنشوف سبب التأخير.', 'We are looking into the delay.'), at: ago(1.2), by: STAFF[0] }] },
  { id: id(161), kind: 'maintenance', status: 'completed', impact: 'none', components: ['api', 'web_app'], title: T('تحديث قاعدة البيانات', 'Database update'), started_at: ago(200), resolved_at: ago(199.5), scheduled_start: ago(200), scheduled_end: ago(199), created_by: STAFF[0], duration_seconds: 1800, ongoing: false, updates: [{ status: 'completed', body: T('خلص التحديث.', 'The update is done.'), at: ago(199.5), by: STAFF[0] }] },
]
const COMPUTED = { website: 'operational', web_app: 'operational', api: 'operational', whatsapp_receiving: 'operational', whatsapp_sending: 'operational', store_sync: 'operational', realtime: 'operational', email: 'operational' }
const ANNOUNCEMENTS = [
  ['info', 'التقارير الجديدة وصلت: شوف تكلفة كل رسالة من صفحة التقارير.', 'New reports are here: see what every message costs on the Reports page.', [], -20, 100, 'running'], ['warning', 'هنعمل صيانة قصيرة يوم الجمعة الساعة 3 الفجر.', 'Short maintenance on Friday at 3:00 in the morning.', [], 40, 60, 'scheduled'], ['info', 'شكراً لمشاركتكم في تجربة الحملات.', 'Thank you for joining the campaigns pilot.', [id(1), id(3)], -400, -200, 'ended'],
].map(([tone, body_ar, body_en, workspace_ids, from, to, status], i) => ({ id: id(170 + i), tone, body_ar, body_en, workspace_ids, starts_at: at(from), ends_at: at(to), status, created_by: STAFF[0], ended_by: null }))

// ---------- the lab ----------
const scenario = (key, label, source, needs = null) => ({ key, label, source, needs })
const SCENARIOS = [scenario('wa.text', 'Text message', 'whatsapp'), scenario('wa.button_confirm', 'Taps “Confirm”', 'whatsapp', 'A confirmation sent from the lab number'), scenario('wa.status_read', 'Message read', 'whatsapp', 'A message sent from the lab number'), scenario('shopify.order_cod', 'New COD order', 'shopify'), scenario('easyorders.order', 'New order', 'easyorders')]
const ENVIRONMENT = { id: id(180), name: 'Confirmation tests', workspace_id: id(181), created_by: STAFF[2], created_at: ago(300), customer_phone: '+201000000042', whatsapp_number_id: id(182), shopify_domain: 'trik-lab-0a1b2c3d4e5f.myshopify.com', easyorders_store_id: 'lab-7421', secrets_readable: true, has: { shopify_order: true, easyorders_order: false } }
const RUN = (n, s, status, hours) => ({ id: id(190 + n), environment_id: ENVIRONMENT.id, scenario: s, status, error: status === 'failed' ? 'Still waiting after 60 s' : null, http_status: 200, latency_ms: 38 + n * 7, created_at: ago(hours), sent_at: ago(hours), finished_at: ago(hours - 0.001) })
const RUNS = [RUN(0, SCENARIOS[1], 'passed', 0.2), RUN(1, SCENARIOS[3], 'passed', 0.3), RUN(2, SCENARIOS[4], 'failed', 2), RUN(3, SCENARIOS[0], 'passed', 26)]
const STEPS = [['accepted', 'Accepted by the intake', '200 in 38 ms'], ['stored', 'Stored', null], ['processed', 'Processed by the queue', '0.4 s'], ['message', 'Became a message', null], ['conversation', 'In a conversation', null]].map(([key, label, detail]) => ({ key, label, state: 'done', at: ago(0.2), detail }))
const JOURNEYS = [['shopify_cod_confirmed', 'Shopify COD order, confirmed'], ['no_answer', 'No answer, then a call'], ['inbox', 'A question in the inbox']].map(([key, label]) => ({ key, label, steps: ['Send the order', 'Wait for the confirmation', 'Customer confirms'] }))
const CHECK = { id: id(195), environment_id: ENVIRONMENT.id, status: 'passed', trigger: 'release', journey_count: 3, passed: 3, failed: 0, created_at: ago(60), started_at: ago(60), finished_at: ago(59.98), duration_ms: 71_000 }

const series = (days, f) => Array.from({ length: days }, (_, i) => ({ day: new Date(Date.now() - (days - 1 - i) * 24 * HOUR).toISOString().slice(0, 10), ...f(i) }))
const WAVE = [62, 71, 48, 95, 80, 33, 66, 74, 91, 58, 103, 77, 45, 69]
const OVERVIEW = (days) => ({
  days, signups: series(days, (i) => ({ count: [1, 3, 2, 0, 4, 2, 5][i % 7] })), orders: series(days, (i) => ({ count: WAVE[i % 14] * 9, cod: WAVE[i % 14] * 7 })), confirmations: series(days, (i) => ({ confirmed: WAVE[i % 14] * 5, cancelled: WAVE[i % 14], escalated: Math.round(WAVE[i % 14] / 3) })),
  workspaces: TOTAL, active_7d: 97, active_30d: 118, numbers_active: 166, stores_active: 131, messages_24h: { sent: 18_420, received: 9312, failed: 214 }, failure_codes_24h: [{ code: '131049', count: 141 }, { code: '131026', count: 52 }, { code: '131047', count: 21 }], webhook_backlog: 15, failed_jobs_24h: 7, generated_at: ago(0),
})

/** Visits to trik.chat by link, busier over a month. */
const SITE_VISITS = (days, empty) => {
  const rows = empty ? [] : [['cod-tips', 412, 655, 61], [null, 268, 590, 19], ['fb-post-prices', 143, 301, 27], ['reel1', 96, 118, 4], ['tiktok-unboxing', 58, 63, 1], ['bio', 21, 47, 5]]
  const sources = rows.map(([source, ...n]) => { const [visits, pages, whatsapp] = n.map((x) => (days === 30 ? Math.round(x * 3.4) : x)); return { source, kind: source ? 'link' : 'direct', visits, pages, whatsapp } })
  const sum = (key) => sources.reduce((s, r) => s + r[key], 0)
  return { days, from: day(1 - days).slice(0, 10), to: day(0).slice(0, 10), totals: { sources: sources.filter((s) => s.source).length, visits: sum('visits'), pages: sum('pages'), whatsapp: sum('whatsapp') }, sources }
}

const LISTS = {
  '/admin/workspaces': WORKSPACES, '/admin/users': USERS, '/admin/deletions': DELETIONS, '/admin/audit': AUDIT, '/admin/staff': STAFF_LIST, '/admin/desk/tickets': TICKETS, '/admin/desk/saved-replies': SAVED, '/admin/desk/agents': STAFF_LIST.slice(0, 3).map((s) => ({ id: s.user_id, name: s.name })),
  '/admin/announcements': ANNOUNCEMENTS, '/admin/status/incidents': INCIDENTS, '/admin/lab/scenarios': SCENARIOS, '/admin/lab/environments': [ENVIRONMENT], '/admin/lab/runs': RUNS, '/admin/lab/journeys': JOURNEYS, '/admin/lab/checks': [CHECK], '/admin/lab/loads': [],
  '/admin/billing/coupons/uses': [[3, 1, 'PARTNER20', 'بيت القطن', null], [20, 2, 'RAMADAN-27', 'Sinai Outdoor', STAFF[0]], [70, 1, 'PARTNER20', 'Cairo Kicks', null]].map(([hours, n, code, workspace_name, applied_by_staff]) => ({ redeemed_at: ago(hours), coupon_id: id(n), code, workspace_id: id(n), workspace_name, applied_by_staff })),
}

const START_STATES = ['data', 'starthalf', 'startunasked', 'startdone']
/** One answer, `{ status, body }`, or null when the contract's generated one will do. `at`: the page that asks. */
export function hqPack(pathname, method, state, url, staffPermissions, at = '') {
  const ok = (data, meta) => ({ status: 200, body: { data, ...(meta ? { meta } : {}) } })
  const q = new URL(url).searchParams
  const empty = state === 'empty'
  if (method === 'POST' && /^\/admin\/features\/([^/]+\/preview|plans\/preview)$/.test(pathname)) return ok(EFFECT)
  // the Start tab's own shop, on its page only (the rest of HQ keeps its story)
  if (/tab=start/.test(at)) {
    if (/^\/admin\/workspaces\/[^/]+\/start$/.test(pathname)) return state === 'startdown' ? { status: 500, body: { code: 'server-error', status: 500, title: 'Server error' } } : ok({ ...START(method === 'POST' ? 'startfailed' : START_STATES.includes(state) ? state : 'data'), ...(method === 'POST' ? { result: { turned_on: Array.from({ length: 11 }, (_, i) => `f${i}`), not_on: ['order_checks', 'campaigns'] } } : {}) })
    if (/^\/admin\/workspaces\/[^/]+$/.test(pathname) && method === 'GET') return ok(NEW_SHOP(state))
  }
  if (method !== 'GET') return null
  if (pathname in LISTS) {
    let rows = empty ? [] : LISTS[pathname]
    if (pathname === '/admin/workspaces' && q.get('needs_look')) rows = rows.filter((r) => r.needs_look.length)
    if (pathname === '/admin/deletions' && q.get('status') === 'open') rows = rows.filter((r) => ['requested', 'scheduled'].includes(r.status))
    const meta = { per_page: 50, next_cursor: null, prev_cursor: null, ...(pathname.startsWith('/admin/desk/tickets') ? { counts: empty ? { mine: 0, unassigned: 0, open: 0 } : { mine: 3, unassigned: 2, open: 5 } } : {}) }
    return pathname === '/admin/status/incidents' ? { status: 200, body: { data: rows, computed: COMPUTED } } : ok(rows, meta)
  }
  if (pathname === '/admin/features') return ok({ features: empty ? [] : FEATURES, workspaces: TOTAL, releases_paused_at: state === 'paused' ? ago(3) : null })
  if (pathname === '/admin/features/releases') return ok({ from: q.get('from') ?? day(-14), to: q.get('to') ?? day(56), releases_paused_at: state === 'paused' ? ago(3) : null, releases: empty ? [] : RELEASES.map((r) => (state === 'paused' && r.status === 'scheduled' ? { ...r, status: 'held' } : r)), stopped: empty ? [] : [{ feature: 'deposit_links', at: ago(20) }] })
  if (pathname === '/admin/features/plans') return ok(MATRIX)
  let m = /^\/admin\/features\/([^/]+)$/.exec(pathname)
  if (m) return ok(FEATURE(m[1], state))
  if (pathname === '/admin/overview') return empty ? null : ok(OVERVIEW(Number(q.get('days') ?? 14)))
  if (pathname === '/admin/site-visits') return ok(SITE_VISITS(Number(q.get('days') ?? 7), empty))
  if (pathname === '/admin/health') return ok(HEALTH)
  if (pathname === '/admin/notes') return ok(empty ? [] : NOTES)
  if (pathname === '/admin/failed-jobs') return ok(empty ? [] : FAILED.map(([job, queue, error, hours], i) => ({ id: id(130 + i), job: `Modules\\Demo\\${job}`, queue, connection: 'redis', workspace_id: id(1 + i), attempts: 3, error, failed_at: ago(hours) })), { per_page: 50, next_cursor: null, prev_cursor: null, searched_back_to: null, partial: false })
  if (/^\/admin\/(workspaces|organizations)\/[^/]+\/limits$/.test(pathname)) return ok(LIMITS_SET.filter((l) => pathname.includes(`/${l.scope}s/`)))
  if (pathname === '/admin/operations') return ok(OPERATIONS)
  if (pathname === '/admin/maintenance') return ok({ enabled: false, message_ar: null, message_en: null, since: null, changed_by: null })
  if (pathname === '/admin/staff/roles') return ok({ roles: Object.keys(ROLE_AREAS), permissions: staffPermissions.map((key) => ({ key, description: key, roles: Object.fromEntries(Object.entries(ROLE_AREAS).map(([r, holds]) => [r, holds(key)])) })) })
  if (/^\/admin\/desk\/tickets\/[^/]+$/.test(pathname)) return ok(TICKET)
  if (/^\/admin\/lab\/runs\/[^/]+$/.test(pathname)) return ok({ ...RUNS[0], steps: STEPS, request: { method: 'POST', path: '/webhooks/whatsapp', body: { object: 'whatsapp_business_account' } }, response: { status: 200, body: '', ms: 38 } })
  if (/^\/admin\/lab\/checks\/[^/]+$/.test(pathname)) return ok({ ...CHECK, journeys: JOURNEYS.map((j) => ({ journey: j.key, label: j.label, status: 'passed', started_at: ago(60), finished_at: ago(59.99), steps: j.steps.map((label) => ({ label, state: 'done', at: ago(60), detail: null, run_id: null })) })) })
  if (/^\/admin\/users\/[^/]+$/.test(pathname)) return ok(USER)
  if (/^\/admin\/users\/[^/]+\/audit$/.test(pathname)) return ok([{ id: id(230), at: ago(24 * 40), actor: 'system', action: 'user.password_reset', reason: null, data_summary: null }, { id: id(231), at: ago(24 * 90), actor: STAFF[1], action: 'user.email_changed', reason: 'Lost the old mailbox.', data_summary: { from: 'old@example.test', to: 'member1@example.test', identity_checks: 'whatsapp_number,recent_order' } }], { next_cursor: null })
  m = /^\/admin\/workspaces\/[^/]+(?:\/([a-z-]+))?$/.exec(pathname)
  if (m) {
    const one = { undefined: WORKSPACE, features: WS_FEATURES, timeline: TIMELINE, diagnostics: DIAGNOSTICS, 'support-access': ACCESS, start: START('startdone') }
    if (m[1] === 'audit') return ok(WS_AUDIT.filter((r) => !['staff', 'team'].includes(q.get('who')) || r.source === q.get('who')), { next_cursor: null })
    if (String(m[1]) in one) return ok(one[String(m[1])])
  }
  return null
}

/** What the billing answers gained since the refresh: the billing currency and its country check, prices in other currencies, and what each plan earns. */
export function hqBilling(pathname, body) {
  const d = body.data
  if (/^\/admin\/workspaces\/[^/]+\/billing$/.test(pathname)) {
    Object.assign(d, { billing_currency: { currency: 'EGP', source: 'country', country: 'EG', country_currency: 'EGP', override: null, override_at: null, locked_at: null }, country_check: { declared: 'EG', numbers: [{ calling_code: '20', country: 'EG' }, { calling_code: '966', country: 'SA' }], mismatch: true } })
    Object.assign(d.credit, { currency: 'EGP', balances: { EGP: d.credit.balance }, entries: d.credit.entries.map((e) => ({ ...e, currency: 'EGP', created_by: e.created_by && id(503) })) })
  }
  if (pathname === '/admin/billing/plans') {
    d.forEach((p, i) => Object.assign(p, { prices: i === 1 ? { SAR: { monthly_price: 14_900, annual_price: 143_040, overage_price: 30 }, USD: { monthly_price: 3900, annual_price: 37_440, overage_price: 8 } } : {}, subscriptions: { trialing: [9, 14, 2][i], active: [51, 17, 16][i], past_due: [4, 2, 0][i], cancelled: 3, expired: 6 }, monthly_revenue: { EGP: [2_744_500, 2_848_100, 6_398_400][i] } }))
    body.meta = { workspaces: 115, monthly_revenue: { EGP: 11_991_000 } }
  }
  if (pathname === '/admin/billing/coupons') d.forEach((c) => { c.currency = c.kind === 'fixed' ? 'EGP' : null; c.plans ??= [] })
  return body
}
