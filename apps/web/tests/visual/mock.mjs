// The API mock for the visual checks: every answer is generated from the OpenAPI contract
// (packages/contracts/openapi/trik.v1.yaml) with invented Egyptian sample data, so no backend, database or real
// customer data is involved. A few bodies are written by hand where the screens need a coherent story
// (the signed-in user, permissions, a conversation's messages).
import fs from 'node:fs'
import { parse } from 'yaml'

const SPEC = parse(fs.readFileSync(new URL('../../../../packages/contracts/openapi/trik.v1.yaml', import.meta.url), 'utf8'))

/** Where the static builds expect the API (the default `apiBase` in each app's nuxt.config.ts). */
export const API_ORIGIN = 'http://localhost:8080'

// ---------- sample values ----------
const NAMES = ['منى أحمد', 'كريم عبد الله', 'سارة محمود', 'يوسف إبراهيم', 'نهى السيد', 'أحمد فتحي', 'هدى مصطفى', 'عمر خالد', 'ريم طارق', 'Mahmoud Adel']
const STORES = ['بيت القطن', 'Nile Gadgets', 'عطور الشرق', 'Cairo Kicks', 'مطبخ ستي', 'Delta Home']
const TEXTS = ['هو الأوردر هيوصل إمتى؟', 'تمام، أكّد الطلب', 'ممكن أغيّر العنوان؟', 'عايزة مقاس أكبر لو سمحت', 'الشحن بكام للإسكندرية؟', 'شكراً جداً', 'مش هقدر أستلم بكرة']
const PRODUCTS = ['طقم ملايات قطن', 'سماعة بلوتوث', 'عطر عود 50 مل', 'حذاء رياضي أبيض', 'طقم حلل جرانيت']
const GOVS = ['القاهرة', 'الجيزة', 'الإسكندرية', 'الدقهلية', 'الشرقية', 'أسيوط']
const TITLES = ['الرسائل مش بتوصل للعملاء', 'عايز أربط متجر شوبيفاي', 'Templates stuck in review', 'سؤال عن الفاتورة']

/** A stable fake UUID: the same key and index always give the same id, so links between screens resolve. */
export function uuid(key, i) {
  const h = [...`${key}`].reduce((a, c) => (a * 31 + c.charCodeAt(0)) >>> 0, 7).toString(16).padStart(8, '0')
  return `${h}-6a43-4c55-9f1e-${String(i).padStart(12, '0')}`
}
const ago = (hours) => new Date(Date.now() - hours * 3_600_000).toISOString()
const pick = (list, i) => list[i % list.length]

function deref(schema) {
  while (schema && schema.$ref) schema = SPEC.components.schemas[schema.$ref.split('/').pop()]
  return schema
}

/** A sample value for a schema. `key` is the property name (it decides what a string or number looks like). */
function sample(schema, key = '', i = 0, depth = 0) {
  schema = deref(schema)
  if (!schema || depth > 7) return null
  if (schema.allOf) return Object.assign({}, ...schema.allOf.map((s) => sample(s, key, i, depth) ?? {}))
  if (schema.oneOf || schema.anyOf) return sample((schema.oneOf ?? schema.anyOf).find((s) => deref(s).type !== 'null') ?? {}, key, i, depth)
  if (schema.enum) return pick(schema.enum.filter((v) => v !== null), i)
  let type = Array.isArray(schema.type) ? schema.type.find((t) => t !== 'null') : schema.type
  if (!type && schema.properties) type = 'object'
  const k = key.toLowerCase()

  if (type === 'object') {
    const o = {}
    for (const [name, s] of Object.entries(schema.properties ?? {})) o[name] = sample(s, name, i, depth + 1)
    return o
  }
  if (type === 'array') {
    const n = depth > 1 ? 2 : 7
    return Array.from({ length: n }, (_, j) => sample(schema.items, key, depth > 1 ? i + j : j, depth + 1))
  }
  if (type === 'boolean') {
    if (/enabled|verified|active|ok|healthy|open|approved/.test(k)) return true
    if (/needs_fix|suspended|deleted|two_factor|revoked/.test(k)) return i % 4 === 3
    return i % 2 === 0
  }
  if (type === 'integer' || type === 'number') {
    if (k === 'amount') return (350 + ((i * 137) % 9) * 85) * 100
    if (/risk|score/.test(k)) return pick([12, 35, 48, 67, 82, 91, 24], i)
    if (/seconds/.test(k)) return pick([540, 3600 * 3, 3600 * 26, 1200, 3600 * 50, 86400 * 3, 300], i)
    if (/rate|percent|pct/.test(k)) return pick([72, 64, 81, 58], i)
    if (/unread|assigned/.test(k)) return pick([3, 0, 12, 1, 0, 5, 0], i)
    if (/quantity|qty/.test(k)) return 1 + (i % 3)
    if (/days|hours|minutes/.test(k)) return 2 + i
    return pick([42, 7, 128, 3, 19, 64, 0], i)
  }
  // strings
  if (/cursor/.test(k)) return null
  if (schema.format === 'uuid' || k === 'id' || /_id$/.test(k)) return uuid(k === 'id' ? 'id' : k, i)
  if (schema.format === 'date-time' || /_at$|^at$/.test(k)) return /cancelled|deleted|closed|revoked|suspended|resolved/.test(k) ? null : ago(pick([0.2, 1.5, 5, 20, 30, 52, 100], i))
  if (schema.format === 'date' || /^day$|date/.test(k)) return new Date(Date.now() - i * 86_400_000).toISOString().slice(0, 10)
  if (schema.format === 'email' || /email/.test(k)) return `user${i + 1}@example.test`
  if (/phone|wa_id|msisdn/.test(k)) return `2010${String(12345678 + i * 1111111).slice(0, 8)}`
  if (/currency/.test(k)) return 'EGP'
  if (/timezone/.test(k)) return 'Africa/Cairo'
  if (/^number$/.test(k)) return `#${1041 + i}`
  if (/governorate|city|area/.test(k)) return pick(GOVS, i)
  if (/domain|url|link/.test(k)) return `https://store${i + 1}.example.test`
  if (/slug/.test(k)) return `store-${i + 1}`
  if (/workspace.*name|store|shop/.test(k)) return pick(STORES, i)
  if (/^name$|_name$|customer|actor|author|by$/.test(k)) return pick(NAMES, i)
  if (/title|subject/.test(k)) return pick(TITLES, i)
  if (/product|item/.test(k)) return pick(PRODUCTS, i)
  if (/text|preview|body|note|message|reason|description|summary|street|line/.test(k)) return pick(TEXTS, i)
  if (/language|locale/.test(k)) return 'ar'
  if (/ip/.test(k)) return `197.50.${i + 3}.${20 + i}`
  if (/token|key|secret|code/.test(k)) return `demo_${k}_${i + 1}`
  return `${key || 'value'} ${i + 1}`
}

// Most specific path first: /orders/export before /orders/{id}.
const PATHS = Object.keys(SPEC.paths)
  .map((p) => ({ p, re: new RegExp('^' + p.replace(/\{[^}]+\}/g, '([^/]+)') + '$'), statics: p.split('/').filter((s) => !s.startsWith('{')).length }))
  .sort((a, b) => b.statics - a.statics)

/** The contract's success response for a request, filled with sample data; null when the contract has no such route. */
function fromSpec(pathname, method) {
  const hit = PATHS.find((x) => x.re.test(pathname))
  const op = hit && SPEC.paths[hit.p][method.toLowerCase()]
  if (!op) return null
  const code = Object.keys(op.responses).find((c) => `${c}`.startsWith('2'))
  const schema = op.responses[code]?.content?.['application/json']?.schema
  return { status: Number(code) || 200, body: schema ? sample(schema, '', 0, 0) : null }
}

// ---------- hand-made data ----------
export const WORKSPACES = [uuid('ws', 1), uuid('ws', 2), uuid('ws', 3)]
/** The id every generated list starts with: the conversation, order and ticket the detail pages open. */
export const FIRST_ID = uuid('id', 0)

const SELLER_PERMS = ['couriers.settings.view', 'couriers.settings.manage', 'couriers.shipments.create', 'campaigns.campaigns.cancel', 'campaigns.campaigns.create', 'campaigns.campaigns.send', 'campaigns.campaigns.view', 'contacts.consent.manage', 'contacts.consent.view', 'analytics.reports.manage', 'analytics.reports.view', 'commerce.stores.manage', 'commerce.stores.view', 'compliance.requests.export', 'compliance.requests.view', 'confirmation.settings.manage', 'confirmation.settings.view', 'inbox.conversations.view', 'inbox.conversations.assign', 'inbox.conversations.reply', 'orders.orders.view', 'orders.orders.confirm', 'orders.orders.create', 'orders.orders.update', 'risk.settings.manage', 'risk.settings.view', 'whatsapp.numbers.manage', 'whatsapp.numbers.view', 'whatsapp.templates.manage', 'whatsapp.templates.view', 'workspace.members.manage', 'workspace.members.view']
const STAFF_PERMS = ['platform.accounts.manage', 'platform.accounts.suspend', 'platform.audit.view', 'platform.deletions.approve', 'platform.deletions.request', 'platform.desk.assign', 'platform.desk.reply', 'platform.desk.view', 'platform.diagnostics.view', 'platform.flags.manage', 'platform.lab.run', 'platform.limits.above_ceiling', 'platform.maintenance.manage', 'platform.notes.write', 'platform.staff.view', 'platform.support.session', 'platform.users.view', 'platform.workspaces.view']

/** Settings pack (#32, #83, #87, #91, #92): what an owner also holds. Kept apart from the list above. */
const SETTINGS_PERMS = ['workspace.audit.view', 'workspace.roles.manage', 'workspace.workspace.update', 'contacts.contacts.view']
const ORGANISATION = uuid('org', 1)

function sellerHandlers(state, locale = 'ar') {
  const fresh = state === 'firstrun' || state === 'empty'
  const workspaces = (fresh ? ['بيت القطن'] : ['بيت القطن', 'Nile Gadgets', 'عطور الشرق']).map((name, i) => ({
    id: WORKSPACES[i], name, slug: `store-${i + 1}`, role: 'owner', organization_id: ORGANISATION,
    badges: fresh ? { unread: 0, assigned_to_me: 0 } : { unread: [14, 3, 0][i], assigned_to_me: [5, 1, 0][i] },
  }))
  return {
    '/auth/me': () => ({
      // `locale` is the account's language (#89): the app follows it, so each run signs in as someone who reads that language
      user: { id: uuid('user', 1), name: 'Abdo Sherif', email: 'owner@example.test', email_verified: state !== 'firstrun', two_factor: false, locale },
      workspaces,
      organizations: [{ id: ORGANISATION, name: 'مجموعة بيت القطن', role: 'owner', workspaces }],
    }),
    '/workspace/permissions': () => ({ data: { permissions: [...SELLER_PERMS, ...SETTINGS_PERMS] } }),
    // every feature on, except in the `featureoff` state (a workspace without Campaigns)
    '/workspace/features': () => ({ data: { features: { inbox: true, orders: true, commerce: true, risk: true, campaigns: state !== 'featureoff' } } }),
    // No real-time server here: the app falls back to polling.
    '/realtime/token': () => ({ __status: 404, code: 'not-found', status: 404 }),
  }
}

const staffHandlers = () => ({
  '/admin/me': () => ({ data: { id: uuid('staff', 1), name: 'Abdo Sherif', email: 'staff@example.test', role: 'owner', permissions: STAFF_PERMS } }),
})

function walk(o, f) {
  if (!o || typeof o !== 'object') return
  for (const [k, v] of Object.entries(o)) { f(o, k, v); walk(v, f) }
}

const T = (ar, en) => ({ ar, en })
/** GET /workspace/roles as the API sends it (#83): the built-in roles with their grants, labels and descriptions, then one custom role. */
const ROLES = [
  ['owner', ['*'], T('المالك', 'Owner'), T('كل الصلاحيات، ومنها حذف مساحة العمل والفواتير.', 'Everything, including deleting the workspace and billing.')],
  ['admin', ['*', '!workspace.workspace.delete', '!billing.*'], T('مدير', 'Admin'), T('كل الصلاحيات ما عدا حذف مساحة العمل والفواتير.', 'Everything except deleting the workspace and billing.')],
  ['supervisor', ['workspace.members.view', 'whatsapp.numbers.view', 'whatsapp.templates.view', 'whatsapp.messages.view', 'whatsapp.messages.send', 'inbox.conversations.view', 'inbox.conversations.reply', 'inbox.conversations.assign', 'orders.orders.view', 'orders.orders.create', 'orders.orders.update', 'orders.orders.confirm', 'confirmation.settings.view', 'couriers.settings.view', 'contacts.contacts.view', 'contacts.consent.view', 'analytics.reports.view', 'campaigns.campaigns.view', 'commerce.stores.view', 'risk.settings.view'], T('مشرف', 'Supervisor'), T('كل اللي يعمله الموظف، وكمان يوزّع المحادثات على الفريق ويشوف التقارير.', 'Everything an agent does, plus assigning conversations to the team and reading reports.')],
  ['agent', ['workspace.members.view', 'whatsapp.numbers.view', 'whatsapp.templates.view', 'whatsapp.messages.view', 'whatsapp.messages.send', 'inbox.conversations.view', 'inbox.conversations.reply', 'orders.orders.view', 'orders.orders.create', 'orders.orders.update', 'orders.orders.confirm', 'confirmation.settings.view', 'couriers.settings.view', 'contacts.contacts.view', 'contacts.consent.view'], T('موظف', 'Agent'), T('يرد على العملاء، ويعمل الطلبات ويأكدها، من غير ما يغيّر الإعدادات.', 'Replies to customers, creates and confirms orders; no settings.')],
  ['confirmation_agent', ['workspace.members.view', 'whatsapp.numbers.view', 'whatsapp.templates.view', 'inbox.conversations.view', 'inbox.conversations.reply', 'orders.orders.view', 'orders.orders.update', 'orders.orders.confirm', 'contacts.contacts.view'], T('موظف تأكيد', 'Confirmation agent'), T('لوحة التأكيد: يأكد الطلبات أو يلغيها ويرد على العملاء، من غير إعدادات.', 'The confirmation board: confirms or cancels orders and replies to customers; no settings.')],
  ['marketer', ['workspace.members.view', 'whatsapp.numbers.view', 'whatsapp.templates.view', 'campaigns.campaigns.view', 'campaigns.campaigns.create', 'campaigns.campaigns.send', 'campaigns.campaigns.cancel', 'contacts.contacts.view', 'contacts.consent.view', 'contacts.consent.manage', 'orders.orders.view', 'analytics.reports.view'], T('مسوّق', 'Marketer'), T('الحملات وموافقات العملاء، ويشوف القوالب والطلبات من غير ما يعدّلها.', 'Campaigns and customer consent; sees templates and orders without changing them.')],
  ['read_only', ['analytics.reports.view', 'campaigns.campaigns.view', 'commerce.stores.view', 'compliance.requests.view', 'confirmation.settings.view', 'contacts.consent.view', 'contacts.contacts.view', 'couriers.settings.view', 'inbox.conversations.view', 'orders.orders.view', 'risk.settings.view', 'whatsapp.messages.view', 'whatsapp.numbers.view', 'whatsapp.templates.view', 'workspace.audit.view', 'workspace.members.view'], T('مشاهدة فقط', 'Read-only'), T('يشوف كل حاجة ومايغيّرش أي حاجة.', 'Sees everything, changes nothing.')],
].map(([id, permissions, label, descriptions]) => ({ id, name: id, description: descriptions.en, permissions, built_in: true, label, descriptions }))
ROLES.push({ id: uuid('role', 1), name: 'تجهيز الطلبات', description: 'بيشوف الطلبات المتأكدة ويحجز الشحنات', permissions: ['orders.orders.view', 'couriers.shipments.create'], built_in: false, label: null, descriptions: null })

/** GET /workspace/audit/actions and a page of GET /workspace/audit that tells one story (#87). */
const AUDIT_ACTIONS = [
  ['workspace.settings_changed', T('تغيير إعدادات مساحة العمل', 'Workspace settings changed')],
  ['member.invited', T('دعوة عضو', 'Member invited')], ['member.joined', T('انضمام عضو', 'Member joined')], ['member.role_changed', T('تغيير دور عضو', 'Member role changed')], ['member.removed', T('إزالة عضو', 'Member removed')],
  ['role.created', T('إنشاء دور', 'Role created')],
  ['orders.bulk_confirm', T('تأكيد طلبات بالجملة', 'Orders confirmed in bulk')], ['orders.bulk_cancel', T('إلغاء طلبات بالجملة', 'Orders cancelled in bulk')],
  ['campaign.completed', T('اكتمال حملة', 'Campaign completed')],
  ['support_access.granted', T('السماح بدخول الدعم', 'Support access granted')],
].map(([action, label]) => ({ action, group: action.split('.')[0], label }))
const AUDIT_EVENTS = [
  ['member.role_changed', 0, 2, { from: 'agent', to: 'supervisor', custom_role_id: null }, 0.4],
  ['orders.bulk_confirm', 2, null, { requested: 12, succeeded: 11, order_ids: [] }, 3],
  ['member.invited', 0, null, { email: 'nour@example.test', role: 'confirmation_agent', custom_role_id: null }, 7],
  ['workspace.settings_changed', 0, null, { timezone: 'Africa/Cairo' }, 26],
  ['campaign.completed', null, null, null, 30],
  ['member.joined', 4, 4, null, 49],
  ['support_access.granted', 0, null, null, 75],
  ['member.removed', 1, 6, null, 120],
].map(([action, actor, subject, data, hours], i) => ({
  id: uuid('audit', i), action, workspace_id: WORKSPACES[0], data, ip: null, at: ago(hours),
  actor: actor === null ? null : { id: uuid('user_id', actor), name: pick(NAMES, actor) },
  subject: subject === null ? null : { id: uuid('user_id', subject), name: pick(NAMES, subject) },
}))

/** The settings pack's screens (#83, #87, #369): bodies the generator cannot make coherent, filled in place. */
function settingsPack(pathname, body, state) {
  const blank = state === 'empty' || state === 'firstrun'
  if (pathname === '/workspace/roles') body.data = ROLES
  if (pathname === '/workspace/audit/actions') body.data = AUDIT_ACTIONS
  if (pathname === '/workspace/audit') body.data = blank ? [] : AUDIT_EVENTS
  if (pathname === '/organization') body.data = { id: ORGANISATION, name: 'مجموعة بيت القطن', role: 'owner', permissions: ['organization.settings.view', 'organization.settings.update'] }
}

const NO_DELIVERY = { courier: null, tracking_number: null, tracking_url: null, status: null, status_at: null }
const TRACKING = { courier: 'Nile Express', tracking_number: 'NX10451204', tracking_url: 'https://track.example.test/NX10451204' }
const changeRequest = (orderId, over = {}) => ({
  id: uuid('change', 1), order_id: orderId, kind: 'items', status: 'pending', source: 'customer',
  customer_text: 'عايزة أغيّر المقاس لـ L وأزوّد قطعة كمان من نفس اللون لو سمحت',
  proposed: { items: [{ title: 'طقم ملايات قطن', variant: 'L · أبيض', sku: null, quantity: 2, unit_price: 43500 }] },
  applied: null, decided_by: null, decided_at: null, reason: null, created_at: ago(0.6), updated_at: ago(0.5), ...over,
})

/**
 * Order ops (#105, #111–#114), as one story per state: `data` has an open order whose customer asked for a change;
 * `shipped` a delivered order with its tracking history, delivery messages and a review answer; `book` a confirmed
 * order waiting for a shipment.
 */
function orderOps(pathname, body, state) {
  const shipped = state === 'shipped'
  const one = pathname.match(/^\/orders\/([^/]+)$/)
  const fix = (o, i, detail) => {
    if (!o || typeof o !== 'object' || !('change_request' in o) || !('delivery' in o)) return
    if (detail && (shipped || state === 'book') && o.address) Object.assign(o.address, { needs_fix: false })
    if (detail && shipped) Object.assign(o, { status: 'delivered', next_action: null, change_request: null, delivery: { ...TRACKING, status: 'delivered', status_at: ago(20) } })
    else if (detail && state === 'book') Object.assign(o, { status: 'confirmed', next_action: null, change_request: null, delivery: { ...NO_DELIVERY } })
    else {
      const open = ['new', 'confirming', 'awaiting_deposit'].includes(o.status)
      o.change_request = open && i % 4 === 0 ? changeRequest(o.id) : null
      o.items_edited_at = null
      o.delivery = ['shipped', 'delivered', 'returned'].includes(o.status)
        ? { ...TRACKING, status: { shipped: 'out_for_delivery', delivered: 'delivered', returned: 'returned' }[o.status], status_at: ago(5) }
        : { ...NO_DELIVERY }
    }
  }
  if (one && one[1] !== 'board' && body.data && !Array.isArray(body.data)) fix(body.data, 0, true)
  else if (/^\/(orders|orders\/board)$/.test(pathname) && Array.isArray(body.data)) body.data.forEach((o, i) => fix(o, i, false))
  else if (/^\/inbox\/conversations\/[^/]+\/orders$/.test(pathname) && Array.isArray(body.data)) {
    body.data = body.data.slice(0, 3)
    body.data.forEach((o, i) => fix(o, i, false))
    // the first one was created from this chat (#112): it shows in the chat timeline
    if (body.data[0]) Object.assign(body.data[0], { conversation_id: pathname.split('/')[3], placed_at: ago(3), source: 'chat' })
  }
  if (/\/change-requests$/.test(pathname)) {
    const order = pathname.split('/')[2]
    body.data = shipped || state === 'book' ? [] : [
      changeRequest(order),
      changeRequest(order, { id: uuid('change', 2), status: 'approved', customer_text: 'ممكن تشيلوا السماعة من الطلب؟', proposed: null, decided_at: ago(26), created_at: ago(27) }),
      changeRequest(order, { id: uuid('change', 3), status: 'rejected', kind: 'other', customer_text: 'عايز التوصيل يبقى النهارده', proposed: null, reason: 'التوصيل في نفس اليوم مش متاح للجيزة', decided_at: ago(50), created_at: ago(51) }),
    ]
  }
  if (/\/shipment$/.test(pathname) && body.data) {
    body.data = shipped
      ? {
          order_id: pathname.split('/')[2], delivery_status: 'delivered', ...TRACKING,
          shipment: { id: uuid('shipment', 1), provider: 'fake', tracking_number: TRACKING.tracking_number, tracking_url: TRACKING.tracking_url, status: 'delivered', status_at: ago(20), created_at: ago(70) },
          events: [['delivered', 20], ['out_for_delivery', 24], ['failed_attempt', 44], ['out_for_delivery', 48], ['in_transit', 60], ['picked_up', 68]].map(([status, h]) => ({ status, raw_status: status, occurred_at: ago(h) })),
          messages: [
            { kind: 'out_for_delivery', status: 'sent', channel: 'session', reason: null, due_at: null, rating: null, answered_at: null, created_at: ago(48), updated_at: ago(48) },
            { kind: 'failed_attempt', status: 'skipped', channel: null, reason: 'window_closed', due_at: null, rating: null, answered_at: null, created_at: ago(44), updated_at: ago(44) },
            { kind: 'delivered', status: 'sent', channel: 'template', reason: null, due_at: null, rating: null, answered_at: null, created_at: ago(20), updated_at: ago(20) },
            { kind: 'review', status: 'answered', channel: 'template', reason: null, due_at: ago(2), rating: 'good', answered_at: ago(1), created_at: ago(20), updated_at: ago(1) },
          ],
        }
      : { order_id: pathname.split('/')[2], delivery_status: null, courier: null, tracking_number: null, tracking_url: null, shipment: null, events: [], messages: [] }
  }
  if (pathname === '/couriers/settings' && body.data) {
    const names = { picked_up: null, in_transit: null, out_for_delivery: 'order_followup', failed_attempt: null, delivered: 'order_confirmation_ar', returned: null }
    for (const [k, name] of Object.entries(names)) body.data.updates[k] = { enabled: k === 'out_for_delivery' || k === 'delivered' || k === 'failed_attempt', template_name: name }
    Object.assign(body.data, { language: 'ar', number_id: null, providers: ['fake'], review: { enabled: true, delay_hours: 24, template_name: 'order_followup', link: 'https://reviews.example.test/beit-el-otn' } })
  }
  if (/\/order-draft$/.test(pathname) && body.data) {
    Object.assign(body.data, {
      customer_name: 'منى أحمد', customer_phone: '201012345678', address_source: 'previous_order',
      address: { raw: 'ش 9 المعادي عمارة 14 الدور 3', governorate: 'C', area: 'المعادي', street: 'شارع 9', building: '14', floor: '3', apartment: null, landmark: 'جنب محطة المترو', line: 'شارع 9، عمارة 14، المعادي، القاهرة', confidence: 88, order_id: FIRST_ID, order_number: '#1041' },
    })
  }
  return body
}

/** Realism on top of the generated bodies: rates that look like rates, a chat that reads like one. */
function polish(pathname, body, state) {
  if (!body || typeof body !== 'object') return body
  settingsPack(pathname, body, state)
  if (pathname === '/announcements' && Array.isArray(body.data)) body.data = body.data.slice(0, 1)
  if (pathname.startsWith('/analytics')) {
    walk(body, (o, k, v) => {
      if (k === 'rates' && v) Object.keys(v).forEach((name, i) => { v[name] = pick([0.71, 0.12, 0.09, 0.64, 0.18], i) })
      if (k === 'change' && v && typeof v === 'object') Object.keys(v).forEach((name, i) => { if (typeof v[name] === 'number') v[name] = pick([13.4, -6.2, -4.1], i) })
    })
  }
  if (/^\/inbox\/conversations(\/[^/]+)?$/.test(pathname)) {
    const closed = state.startsWith('closed')
    walk(body, (o, k, v) => {
      if (k === 'window' && v) Object.assign(v, closed ? { open: false, closes_at: null } : { open: true, closes_at: new Date(Date.now() + 20 * 3_600_000).toISOString() })
    })
  }
  if (/\/messages$/.test(pathname) && Array.isArray(body.data)) {
    body.data = TEXTS.map((text, i) => ({ id: `m${i}`, direction: i % 2 ? 'out' : 'in', type: 'text', status: i % 2 ? pick(['read', 'delivered', 'sent'], i) : 'received', created_at: ago(6 - i * 0.8), content: { text } }))
  }
  if (/^\/(orders|addresses|inbox)/.test(pathname)) {
    // An address check that agrees with itself: the score, the line (60), "needs fixing" and the order's next step.
    let n = 0
    walk(body, (o, k, v) => {
      if (k !== 'check' || !v || typeof v !== 'object' || !('low_below' in v)) return
      const confidence = pick([42, 88, 71, 35, 93, 64, 51], n++)
      Object.assign(v, { confidence, low: confidence < 60, low_below: 60, reasons: [
        { code: 'governorate_matched', points: 25, ar: 'المحافظة معروفة', en: 'Governorate recognised' },
        { code: 'street_present', points: 20, ar: 'فيه اسم شارع', en: 'Street name found' },
        { code: 'area_unknown', points: -15, ar: 'المنطقة مش معروفة', en: 'Area not recognised' },
      ] })
      if ('confidence' in o) o.confidence = confidence
      if ('needs_fix' in o) o.needs_fix = confidence < 60
    })
    walk(body, (o, k, v) => {
      if (k === 'address' && v && 'next_action' in o) o.next_action = v.needs_fix ? 'fix_address' : 'confirm'
    })
  }
  body = orderOps(pathname, body, state)
  if (/\/templates$/.test(pathname) && Array.isArray(body.data)) {
    body.data.forEach((t, i) => { t.status = pick(['approved', 'approved', 'pending', 'rejected'], i); t.name = pick(['order_confirmation_ar', 'order_followup', 'summer_sale', 'draft_offer'], i) })
  }
  return body
}

/**
 * Answer every API request of a page from the contract.
 *
 * `state`: `data` (lists with rows), `empty` and `firstrun` (a new workspace), `error` (every load fails with a 500),
 * `loading` (nothing ever answers), `guest` (signed out), `closed` / `closedsheet` (inbox with the 24-hour window shut),
 * `featureoff` (Campaigns is not turned on for the workspace). `locale` is the signed-in person's language.
 */
export async function mockApi(page, app, state = 'data', locale = 'ar') {
  const hand = app === 'web' ? sellerHandlers(state, locale) : staffHandlers()
  await page.route(`${API_ORIGIN}/**`, async (route) => {
    const req = route.request()
    const pathname = new URL(req.url()).pathname.replace(/^\/v1/, '')
    const json = (status, body) => route.fulfill({ status, contentType: status >= 400 ? 'application/problem+json' : 'application/json', body: JSON.stringify(body) })

    if (pathname === '/sanctum/csrf-cookie') return route.fulfill({ status: 204 })
    if (state === 'guest' && pathname === '/auth/me') return json(401, { code: 'unauthenticated', status: 401, title: 'Unauthenticated' })
    if (hand[pathname]) {
      const b = hand[pathname]()
      return b.__status ? json(b.__status, b) : json(200, b)
    }
    if (state === 'loading') return // never answers: the page stays on its skeletons
    if (state === 'error') return json(500, { type: 'about:blank', code: 'server-error', status: 500, title: 'Server error', request_id: 'req_demo_123' })

    const gen = fromSpec(pathname, req.method())
    if (!gen) return json(404, { code: 'not-found', status: 404, title: 'Not found' })
    let body = gen.body
    if ((state === 'empty' || state === 'firstrun') && body && typeof body === 'object') {
      if (Array.isArray(body.data)) body.data = []
      if (body.counts) for (const k of Object.keys(body.counts)) body.counts[k] = 0
      if (pathname === '/confirmation/settings' && body.data) body.data.enabled = false
      if (pathname === '/analytics/pilot' && body.data) Object.assign(body.data, { live_at: null, baseline: null, after: null, change: null, daily: [] })
    }
    if (body?.meta && 'next_cursor' in body.meta) body.meta.next_cursor = null
    body = polish(pathname, body, state)
    return json(gen.status === 204 ? 200 : gen.status, body ?? {})
  })
}
