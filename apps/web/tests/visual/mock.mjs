// The API mock for the visual checks: every answer is generated from the OpenAPI contract
// (packages/contracts/openapi/trik.v1.yaml) with invented Egyptian sample data, so no backend, database or real
// customer data is involved. A few bodies are written by hand where the screens need a coherent story
// (the signed-in user, permissions, a conversation's messages).
import fs from 'node:fs'
import { parse } from 'yaml'
import { hqBilling, hqPack } from './hq.mjs'
import { GOVERNORATES, boardPage, boardRows, boardSummary, inboxCounts, inboxPage, inboxRows, orderRows, ordersCounts, ordersPage, viewsStore } from './lists.mjs'
import { orderFormPack } from './orderForm.mjs'

const SPEC = parse(fs.readFileSync(new URL('../../../../packages/contracts/openapi/trik.v1.yaml', import.meta.url), 'utf8'))

/** Where the static builds expect the API (the default `apiBase` in each app's nuxt.config.ts). */
export const API_ORIGIN = 'http://localhost:8080'

// ---------- sample values ----------
const NAMES = ['منى أحمد', 'كريم حسن', 'سارة محمود', 'يوسف إبراهيم', 'نهى السيد', 'أحمد فتحي', 'هدى مصطفى', 'عمر خالد', 'ريم طارق', 'Mahmoud Adel']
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

// Inbox tools (#57, #62–#64, #67–#71): tags, notes with a mention, a teammate typing, quick replies, saved views,
// mentions and a bulk answer. Team members come from the generated /workspace/members (user_id 0…6, NAMES in order).
const member = (i) => uuid('user_id', i)
const TAGS = [['مرتجع', 'red'], ['جملة', 'blue'], ['شكوى', 'orange'], ['VIP', 'purple'], ['استفسار شحن', 'teal'], ['متابعة', 'green'], ['مقاسات', 'pink'], ['دفع مقدم', 'amber']]
  .map(([name, color], i) => ({ id: uuid('tag', i), name, color, created_at: ago(200 - i) }))
const QUICK_REPLIES = [
  ['shipping', 'مواعيد التوصيل', 'أهلاً {{customer_name}} 👋 التوصيل بياخد من 2 لـ 4 أيام شغل.', 'Hi {{customer_name}}, delivery takes 2 to 4 working days.', true, 42],
  ['track', 'لينك التتبع', 'طلبك رقم {{order_number}} في الطريق. تقدر تتابعه من هنا: {{tracking_link}}', 'Order {{order_number}} is on its way. Track it here: {{tracking_link}}', true, 31],
  ['return', 'خطوات الاسترجاع', 'تقدر ترجّع المنتج خلال 14 يوم من الاستلام. ابعتلنا صورة المنتج ورقم الطلب.', null, true, 12],
  ['thanks', 'Thank you', 'شكراً لثقتك فينا يا {{customer_name}} 🌟', 'Thank you for your order, {{customer_name}}!', false, 7],
  ['size', 'جدول المقاسات', 'المقاسات المتاحة: S, M, L, XL. لو محتاج مساعدة في الاختيار قولّي طولك ووزنك.', null, false, 0],
].map(([shortcut, title, body_ar, body_en, shared, usage_count], i) => ({
  id: uuid('quick', i), title, shortcut, body_ar, body_en, shared, owner_id: shared ? null : uuid('user', 1), usage_count,
  last_used_at: usage_count ? ago(3 + i * 20) : null, created_at: ago(400), updated_at: ago(90),
}))
const NOTE = (i, hours, author, body, mentions = [], edited = false) => ({ id: uuid('note', i), conversation_id: FIRST_ID, author_id: author, body, mentions, edited_at: edited ? ago(hours - 0.1) : null, created_at: ago(hours) })
const MENTIONS = [
  ['@Salma Nabil العميلة عايزة تغيّر العنوان قبل الشحن، ممكن تراجع؟', 0.4, 2, null],
  ['@Salma Nabil approved the refund for order 1048?', 5, 1, null],
  ['محتاجين رد على سؤال المقاسات @Salma Nabil', 30, 3, ago(20)],
].map(([excerpt, hours, author, read_at], i) => ({ customer_name: pick(['منى أحمد', 'Karim Adel', null], i), id: uuid('mention', i), note_id: uuid('note', 10 + i), conversation_id: uuid('id', i), author_id: member(author), excerpt, read_at, created_at: ago(hours) }))

// Click-to-chat (#139, #243): chat links with their numbers, the website button, a conversation's source.
const SHORT = 'https://api.trik.chat'
const CHAT_LINKS = [
  ['بايو Instagram', 'instagram', 'k7m2q9xa4b', 'عايزة أعرف أكتر عن الفستان', 'Hi, I want to know more', 1284, 902, 213, 61, 47, 1_892_500, true],
  ['Facebook – عرض الشتاء', 'facebook', 'p3d8v6c1za', 'عايز أطلب عرض الشتاء', null, 640, 511, 88, 19, 12, 498_000, true],
  ['فلاير المعرض', 'print', 'h9t4n2w7er', 'شفت الفلاير وعايز أعرف الأسعار', null, 77, 70, 9, 2, 0, 0, false],
  ['Website', 'website', 'x5b1j8f3qs', 'أهلاً، عندي سؤال', 'Hello, I have a question', 356, 301, 54, 14, 9, 377_000, true],
].map(([name, source, code, ar, en, clicks, visitors, conversations, orders, delivered, revenue, active], i) => ({
  id: uuid('chatlink', i), name, code, url: `${SHORT}/c/${code}`, qr_url: `${SHORT}/c/${code}?v=q`,
  whatsapp_url: `https://wa.me/201001234567?text=${encodeURIComponent(`${ar}\n\nref: ${code}`)}`, number_id: uuid('number', 0),
  message: { ar, en }, source, utm: { source: null, medium: null, campaign: null }, campaign_id: null, active,
  stats: { clicks, visitors, conversations, orders, delivered_orders: delivered, delivered_revenue: revenue, currency: 'EGP' }, created_at: ago(500 - i * 50), updated_at: ago(40),
}))
const WEBSITE_BUTTON = {
  configured: true, enabled: true, chat_link_id: CHAT_LINKS[3].id, position: 'right', colour: 'green',
  greeting: { ar: 'محتاج مساعدة؟ كلّمنا على WhatsApp', en: 'Need help? Chat with us on WhatsApp' }, language: 'auto',
  script_url: `${SHORT}/w/m4k8z2c7p1q9x3vb.js`, snippet: `<script src="${SHORT}/w/m4k8z2c7p1q9x3vb.js" async></script>`, updated_at: ago(30),
}

function chatLinksPack(pathname, method, state) {
  const ok = (data, status = 200) => ({ status, body: { data } })
  if (pathname === '/chat-links' && method === 'GET') return { status: 200, body: { data: state === 'empty' ? [] : CHAT_LINKS, meta: { next_cursor: null } } }
  if (pathname === '/chat-links' && method === 'POST') return ok(CHAT_LINKS[0], 201)
  if (/^\/chat-links\/[^/]+$/.test(pathname)) return method === 'DELETE' ? { status: 204, body: null } : ok(CHAT_LINKS[0])
  if (pathname === '/website-button') return ok(state === 'empty' ? { ...WEBSITE_BUTTON, configured: false, chat_link_id: null, greeting: { ar: null, en: null }, script_url: null, snippet: null, updated_at: null } : WEBSITE_BUTTON)
  if (/^\/inbox\/conversations\/[^/]+\/source$/.test(pathname)) {
    return ok(state === 'empty' ? null : { kind: 'chat_link', at: ago(2), chat_link: { id: CHAT_LINKS[0].id, name: CHAT_LINKS[0].name, source: 'instagram' }, campaign_id: null, ad: null })
  }
  return null
}

function inboxTools(pathname, method, state) {
  if (!pathname.startsWith('/inbox/') || state === 'empty' || state === 'firstrun') return null
  const ok = (data, status = 200) => ({ status, body: { data } })
  if (pathname === '/inbox/tags') return method === 'GET' ? ok(TAGS) : ok({ ...TAGS[0], id: uuid('tag', 99) }, 201)
  if (pathname === '/inbox/quick-replies' && method === 'GET') return ok(QUICK_REPLIES)
  if (/\/quick-replies\/[^/]+\/render$/.test(pathname)) return ok({ text: 'طلبك رقم 1048 في الطريق. تقدر تتابعه من هنا: ', language: 'ar', variables: { order_number: '1048', tracking_link: null }, missing: ['tracking_link'] })
  if (pathname === '/inbox/mentions') return { status: 200, body: { data: MENTIONS, meta: { next_cursor: null } } }
  if (pathname === '/inbox/mentions/unread-count') return ok({ unread: 2 })
  if (pathname === '/inbox/mentions/read') return ok({ unread: 0 })
  if (/\/presence$/.test(pathname)) return ok([{ user_id: member(2), state: state === 'collision' ? 'typing' : 'viewing', expires_at: new Date(Date.now() + 20_000).toISOString() }])
  if (pathname === '/inbox/conversations/bulk') return ok([{ conversation_id: uuid('id', 0), result: 'ok' }, { conversation_id: uuid('id', 1), result: 'unchanged' }])
  // someone else answered first (#63): the reply is refused with their message
  if (state === 'collision' && method === 'POST' && /\/messages$/.test(pathname)) {
    return { status: 409, body: { type: 'about:blank', code: 'conversation-changed', status: 409, title: 'Conversation changed', message: { id: uuid('msg', 9), direction: 'out', type: 'text', status: 'sent', sent_by: member(2), created_at: ago(0.01), content: { text: { body: 'تمام يا فندم، غيّرنا العنوان وهيتشحن بكرة إن شاء الله.' } } } } }
  }
  return null
}
// Team and hours (#544): the rules, teams, the team panel, response times and a conversation's assignment timeline.
const TEAMS = [['المبيعات', [0, 1, 3], null], ['خدمة العملاء', [2, 4, 5], 'least_busy'], ['المرتجعات', [1, 6], 'off']].map(([name, people, strategy], i) => ({ id: uuid('team', i), name, assignment_strategy: strategy, member_ids: people.map(member), created_at: ago(400) }))
const BRANCHES = [
  ['فرع الإسكندرية', 1, ['ALX', 'BH', 'MT', 'KFS'], [], false], ['فرع الجيزة', 0, ['FYM', 'BNS'], ['GZ.dokki', 'GZ.mohandessin', 'GZ.haram', 'GZ.faisal'], false],
  ['فرع أكتوبر', null, [], ['GZ.6-october', 'GZ.sheikh-zayed'], false], ['المخزن الرئيسي', 1, ['C', 'KB'], [], true],
].map(([name, team, regions, districts, fallback], i) => ({ id: uuid('branch', i), name, team_id: team === null ? null : TEAMS[team].id, regions, districts, fallback, created_at: ago(300), updated_at: ago(30) }))
const DISTRICTS = {
  GZ: [['dokki', 'الدقي', 'Dokki'], ['mohandessin', 'المهندسين', 'Mohandessin'], ['haram', 'الهرم', 'Haram'], ['faisal', 'فيصل', 'Faisal'], ['6-october', '6 أكتوبر', '6th of October'], ['sheikh-zayed', 'الشيخ زايد', 'Sheikh Zayed'], ['imbaba', 'إمبابة', 'Imbaba'], ['agouza', 'العجوزة', 'Agouza']],
  C: [['nasr-city', 'مدينة نصر', 'Nasr City'], ['maadi', 'المعادي', 'Maadi'], ['heliopolis', 'مصر الجديدة', 'Heliopolis'], ['shubra', 'شبرا', 'Shubra']],
}
const DAY = [{ from: '10:00', to: '14:00' }, { from: '17:00', to: '22:00' }]
/** The workspace's default capacity (#553): what an agent without their own gets. */
const DEFAULT_CAPACITY = 15
const RULES = {
  timezone: 'Africa/Cairo', open_now: true,
  hours: { enabled: true, days: { sat: DAY, sun: DAY, mon: DAY, tue: DAY, wed: DAY, thu: [{ from: '10:00', to: '16:00' }], fri: [] }, closures: [{ from: '2027-03-20', to: '2027-03-22', name: 'عيد الفطر' }, { from: '2027-04-25', to: '2027-04-25', name: 'عيد تحرير سيناء' }] },
  assignment: { strategy: 'round_robin', reassign_offline: true, reassign_manual: false, default_capacity: DEFAULT_CAPACITY },
  auto_away_minutes: 10,
  messages: {
    cooldown_hours: 12,
    welcome: { enabled: true, text: { ar: 'أهلاً بيك في بيت القطن! وصلتنا رسالتك وهنرد عليك في أقرب وقت.', en: 'Welcome to Beit El Otn! We got your message and will reply shortly.' } },
    away: { enabled: true, text: { ar: 'شكراً لرسالتك. إحنا خارج مواعيد الشغل دلوقتي وهنرد عليك أول ما نفتح الساعة 10 الصبح.', en: null } },
  },
  response_targets: { first_response_minutes: 15, next_response_minutes: 120, business_hours: true },
}
const RULES_OFF = {
  timezone: 'Africa/Cairo', open_now: true, hours: { enabled: false, days: { sat: [], sun: [], mon: [], tue: [], wed: [], thu: [], fri: [] }, closures: [] },
  assignment: { strategy: 'off', reassign_offline: false, reassign_manual: false, default_capacity: null }, auto_away_minutes: 10,
  messages: { cooldown_hours: 12, welcome: { enabled: false, text: { ar: null, en: null } }, away: { enabled: false, text: { ar: null, en: null } } },
  response_targets: { first_response_minutes: null, next_response_minutes: null, business_hours: true },
}
const AGENTS = [
  ['online', 'manual', 7, 10, true, null, 'supervisor'], ['online', 'manual', 12, 12, true, null, 'agent'], ['away', 'auto', 4, 10, true, null, 'agent'], ['online', 'manual', 2, null, true, null, 'agent'],
  ['offline', 'manual', 0, 8, false, { sat: [{ from: '16:00', to: '24:00' }], sun: [{ from: '16:00', to: '24:00' }], mon: [], tue: [], wed: [], thu: [], fri: [] }, 'confirmation_agent'], ['offline', 'auto', 3, 10, true, null, 'agent'],
].map(([status, source, open, capacity, onShift, shift, role], i) => ({
  user_id: member(i), name: NAMES[i], role, status, status_source: source, status_changed_at: ago(0.3 + i), last_seen_at: ago(0.2 + i * 0.7), capacity, effective_capacity: capacity ?? DEFAULT_CAPACITY, shift, on_shift: onShift, open_conversations: open,
  team_ids: TEAMS.filter((t) => t.member_ids.includes(member(i))).map((t) => t.id),
}))
const ASSIGNMENTS = [
  { id: uuid('asg', 3), source: 'person', reason: null, actor_id: member(0), assignee_id: member(2), previous_assignee_id: member(1), team_id: TEAMS[1].id, previous_team_id: TEAMS[1].id, at: ago(0.6) },
  { id: uuid('asg', 2), source: 'auto', reason: 'team', actor_id: null, assignee_id: member(1), previous_assignee_id: null, team_id: TEAMS[1].id, previous_team_id: TEAMS[0].id, at: ago(2.2) },
  { id: uuid('asg', 1), source: 'auto', reason: 'agent_offline', actor_id: null, assignee_id: null, previous_assignee_id: member(4), team_id: TEAMS[0].id, previous_team_id: TEAMS[0].id, at: ago(5) },
  { id: uuid('asg', 0), source: 'auto', reason: 'new', actor_id: null, assignee_id: member(4), previous_assignee_id: null, team_id: TEAMS[0].id, previous_team_id: null, at: ago(26) },
]
function teamPack(pathname, method, state, url = '') {
  const blank = state === 'empty' || state === 'firstrun'
  const ok = (data, status = 200) => ({ status, body: { data } })
  if (/^\/inbox\/conversations\/[^/]+\/assignments$/.test(pathname)) return { status: 200, body: { data: blank ? [] : ASSIGNMENTS, meta: { next_cursor: null } } }
  if (pathname === '/addresses/districts') { const g = new URL(url, 'http://x').searchParams.get('governorate'); return ok((DISTRICTS[g] ?? []).map(([c, name_ar, name_en]) => ({ code: `${g}.${c}`, governorate: g, name_ar, name_en }))) }
  if (!pathname.startsWith('/team/')) return null
  if (pathname === '/team/rules') return ok(blank ? RULES_OFF : RULES)
  if (pathname === '/team/teams') return method === 'GET' ? ok(blank ? [] : TEAMS) : ok(TEAMS[0], 201)
  if (/^\/team\/teams\//.test(pathname)) return ok(TEAMS[0])
  if (pathname === '/team/branches') return method === 'GET' ? ok(blank ? [] : state === 'norest' ? BRANCHES.map((b) => ({ ...b, fallback: false })) : BRANCHES) : ok(BRANCHES[0], 201)
  if (/^\/team\/branches\//.test(pathname)) return ok(BRANCHES[0])
  if (pathname === '/team/agents') return ok(blank ? [] : AGENTS)
  if (pathname === '/team/agents/me' || pathname === '/team/agents/me/heartbeat' || pathname === '/team/agents/me/status') return ok({ ...AGENTS[0], status: blank ? 'offline' : 'online', status_source: 'manual' })
  if (/^\/team\/agents\//.test(pathname)) return ok(AGENTS[0])
  if (pathname === '/team/response-times') return ok({ from: ago(168), to: ago(0), overdue_now: blank ? 0 : 3, breached: blank ? 0 : 17, first_response: { average_seconds: blank ? null : 540, count: blank ? 0 : 212 } })
  return null
}

export const WORKSPACES = [uuid('ws', 1), uuid('ws', 2), uuid('ws', 3)]
/** The id every generated list starts with: the conversation, order and ticket the detail pages open. */
export const FIRST_ID = uuid('id', 0)

// ---------- customers (#73, #74, #79, #72, #77, #55, #78, #61): one customer's story, the same on every screen ----------
const CUSTOM_FIELDS = [
  { key: 'birthday', label: 'تاريخ الميلاد', type: 'date', options: [] },
  { key: 'size', label: 'المقاس', type: 'select', options: ['S', 'M', 'L', 'XL'] },
  { key: 'city', label: 'City', type: 'text', options: [] },
  { key: 'children', label: 'عدد الأطفال', type: 'number', options: [] },
]
const VALUE = {
  counts: { orders: 9, open: 1, delivered: 6, returned: 0, refused: 2, cancelled: 0 },
  values: { orders: 612000, delivered: 418500, returned: 0, refused: 131000 },
  average_order_value: 69750, currency: 'EGP', first_order_at: ago(24 * 190), last_order_at: ago(30),
  delivery_success_rate: 0.75, refusal_rate: 0.25, tier: 'vip',
}
function contactProfile(state) {
  const blocked = state === 'blocked'
  return {
    id: FIRST_ID, name: 'منى أحمد', phone: '201012345678', email: 'mona@example.test', language: 'ar',
    attributes: { birthday: '1994-03-21', size: 'M', city: 'المعادي', children: 2 },
    first_seen_at: ago(24 * 200), last_seen_at: ago(1.5), updated_at: ago(20),
    blocked: blocked ? { at: ago(50), by: uuid('user', 1), reason: 'رفضت 3 طلبات ورا بعض ومابتردش على التأكيد' } : null,
    flags: [
      { code: 'refusals', source: 'risk', reason: null, data: { refused: 2, finished: 8, rate: 0.25 }, at: ago(300), by: null },
      { code: 'manual', source: 'manual', reason: 'بتغيّر العنوان بعد الشحن، راجع معاها قبل ما تأكد', at: ago(90), by: member(2) },
    ],
    conversations: [{ id: FIRST_ID, status: 'open', unread_count: 3, last_message_at: ago(1.5) }],
    value: VALUE,
    consent: {
      states: [
        { channel: 'whatsapp', purpose: 'marketing', status: 'granted', source: 'csv_import', attested: true, actor_id: uuid('user', 1), changed_at: ago(400) },
        { channel: 'whatsapp', purpose: 'utility', status: 'none', source: null, attested: false, actor_id: null, changed_at: null },
      ],
      may_receive: { marketing: true, utility: true },
    },
  }
}
const TIMELINE = [
  ['note', 1.6, 1, { conversation_id: FIRST_ID, preview: 'كلمت شركة الشحن: الأوردر هيتسلم بكرة قبل الضهر.' }],
  ['conversation_opened', 6, null, { conversation_id: FIRST_ID }],
  ['order_shipped', 20, null, { order_id: FIRST_ID, number: '#1048' }],
  ['order_confirmed', 28, null, { order_id: FIRST_ID, number: '#1048' }],
  ['order_created', 30, null, { order_id: FIRST_ID, number: '#1048' }],
  ['contact_flagged', 90, 2, {}],
  ['campaign_message', 130, null, { broadcast_id: uuid('campaign', 1), status: 'read' }],
  ['contact_updated', 170, 2, { fields: ['name', 'attributes'] }],
  ['order_returned', 300, null, { order_id: uuid('id', 3), number: '#1031' }],
  ['order_delivered', 380, null, { order_id: uuid('id', 4), number: '#1019' }],
  ['consent_granted', 400, 1, { purpose: 'marketing', source: 'csv_import' }],
  ['contact_imported', 400, 1, { import_id: uuid('import', 1), created: true }],
].map(([type, hours, actor, data], i) => ({ id: uuid('event', i), type, at: ago(hours), actor_id: actor === null ? null : actor === 1 ? uuid('user', 1) : member(actor), data }))
const IMPORT_COLUMNS = { phone: 'موبايل', name: 'الاسم', email: 'البريد', language: null, attributes: { size: 'المقاس' }, ignored: ['ملاحظات'] }
const importReport = (over) => ({
  id: null, status: 'preview', dry_run: true, rows: 1250, valid: 1212, created: 0, updated: 0, duplicates: 26, rejected: 12,
  errors: [
    { line: 14, column: 'موبايل', value: '0101234', reason: 'invalid-phone' },
    { line: 57, column: 'موبايل', value: '', reason: 'missing-phone' },
    { line: 203, column: 'البريد', value: 'sara@@example', reason: 'invalid-email' },
    { line: 388, column: 'المقاس', value: 'XXXL', reason: 'invalid-attribute' },
  ],
  columns: IMPORT_COLUMNS,
  preview: NAMES.slice(0, 5).map((name, i) => ({ phone: `2010${String(12345678 + i * 1111111).slice(0, 8)}`, name, email: i % 2 ? null : `customer${i + 1}@example.test`, language: null, attributes: { size: pick(['M', 'L', 'S'], i) } })),
  consent: null, ...over,
})
const IMPORTS = [
  importReport({ id: uuid('import', 3), status: 'running', dry_run: false, rows: 18400, valid: 18211, preview: [], errors: [], created_at: ago(0.05), finished_at: null, error: null, progress: { processed: 7000, total: 18211 } }),
  importReport({ id: uuid('import', 2), status: 'done', dry_run: false, created: 1180, updated: 32, preview: [], created_at: ago(26), finished_at: ago(25.98), error: null, progress: { processed: 1212, total: 1212 } }),
  importReport({ id: uuid('import', 1), status: 'failed', dry_run: false, rows: 40210, valid: 0, duplicates: 0, rejected: 0, errors: [], preview: [], error: 'import-too-large', created_at: ago(400), finished_at: ago(400), progress: { processed: 0, total: null } }),
]
const CONTACT_EXPORTS = [
  { id: uuid('cexport', 3), status: 'running', rows: null, size: null, filters: {}, error: null, created_at: ago(0.03), ready_at: null, expires_at: null },
  { id: uuid('cexport', 2), status: 'ready', rows: 412, size: 58_300, filters: { tier: 'vip', consent: { marketing: 'granted' } }, error: null, created_at: ago(20), ready_at: ago(19.9), expires_at: new Date(Date.now() + 52 * 3_600_000).toISOString() },
  { id: uuid('cexport', 1), status: 'expired', rows: 64, size: null, filters: { blocked: true }, error: null, created_at: ago(300), ready_at: ago(299.9), expires_at: ago(228) },
]
/**
 * The customers screens. `masked`: a member without contacts.pii.view (phones and emails come masked, the phone
 * search is refused); `blocked`: the customer is blocked; `empty`: a workspace with no fields, imports or exports.
 */
function contactsPack(pathname, method, state) {
  const ok = (data, status = 200) => ({ status, body: { data } })
  const blank = state === 'empty' || state === 'firstrun'
  const mask = (p) => (state === 'masked' ? { ...p, phone: `+${p.phone.slice(0, 4)}••••${p.phone.slice(-4)}`, email: p.email ? `${p.email[0]}•••@${p.email.split('@')[1]}` : null } : p)
  if (pathname === '/contacts/attributes') return ok(blank ? [] : CUSTOM_FIELDS)
  if (pathname === '/contacts/imports') return method === 'GET' ? ok(blank ? [] : IMPORTS) : ok(importReport({}))
  if (pathname === '/contacts/exports') return method === 'GET' ? ok(blank ? [] : CONTACT_EXPORTS) : ok(CONTACT_EXPORTS[0], 202)
  if (/^\/contacts\/[^/]+\/timeline$/.test(pathname)) return { status: 200, body: { data: blank ? [] : TIMELINE, meta: { per_page: 20, next_cursor: blank ? null : 'next', prev_cursor: null } } }
  if (/^\/contacts\/[^/]+(\/(block|flag))?$/.test(pathname) && !/\/(attributes|imports|exports)$/.test(pathname)) return ok(mask(contactProfile(state)))
  if (/^\/inbox\/conversations\/[^/]+\/customer$/.test(pathname)) return ok({ contact: mask(contactProfile(state)), latest_orders: [] })
  if (pathname === '/contacts' && method === 'GET' && !blank) {
    return { status: 200, body: { data: NAMES.map((name, i) => mask({
      id: uuid('id', i), name: i === 4 ? null : name, phone: `2010${String(12345678 + i * 1111111).slice(0, 8)}`, email: i % 3 === 0 ? `customer${i + 1}@example.test` : null,
      tag_ids: i % 3 === 0 ? [TAGS[i % 8].id, ...(i === 3 ? [TAGS[6].id] : [])] : [], blocked: i === 2 || i === 7, conversation_id: i % 4 === 3 ? null : uuid('id', i), created_at: ago(2 + i * 31),
      // the value in the list and the flags (#555): a VIP, regulars, new ones (one who never ordered), a refuser
      value: pick([
        { orders: 14, delivery_success_rate: 0.93, refusal_rate: 0.07, tier: 'vip' }, { orders: 4, delivery_success_rate: 1, refusal_rate: 0, tier: 'regular' },
        { orders: 6, delivery_success_rate: 0.4, refusal_rate: 0.6, tier: 'new' }, { orders: 0, delivery_success_rate: null, refusal_rate: null, tier: 'new' },
        { orders: 3, delivery_success_rate: 0.67, refusal_rate: 0.33, tier: 'regular' }, { orders: 1, delivery_success_rate: null, refusal_rate: null, tier: 'new' },
      ], i),
      flags: i % 6 === 2 ? [{ code: 'refusals', source: 'risk', reason: null, data: { refused: 3, finished: 5, rate: 0.6 }, at: ago(40), by: null }] : i === 4 ? [{ code: 'manual', source: 'manual', reason: 'طلب مرتين وما استلمش', data: null, at: ago(90), by: member(1) }] : i === 6 ? [{ code: 'high_risk_order', source: 'risk', reason: null, data: { order_id: uuid('id', 3), score: 82, threshold: 70 }, at: ago(3), by: null }] : [],
    })), meta: { per_page: 50, next_cursor: null, prev_cursor: null } } }
  }
  return null
}

// ---------- segments, deals, follow-ups, products and stock alerts (W13, W14, W15, W17) ----------
const person = (i) => ({ id: uuid('id', i), name: NAMES[i % NAMES.length], phone: `2010${String(12345678 + i * 1111111).slice(0, 8)}` })
const SEGMENTS = [
  ['موافقين ومطلبوش من 90 يوم', 'قايمة نرجّعهم بيها في الحملات', 612, { match: 'all', rules: [
    { field: 'consent.marketing', op: 'is', value: 'granted' }, { field: 'orders.last_order', op: 'before_days', value: 90 }, { field: 'orders.delivered_count', op: 'gte', value: 1 },
    { match: 'any', rules: [{ field: 'tier', op: 'in', value: ['regular', 'vip'] }, { field: 'orders.total_value', op: 'gte', value: 150000 }] },
    { field: 'flag', op: 'not_has', value: 'refusals' }, { field: 'blocked', op: 'is', value: false },
  ] }],
  ['اشتروا فساتين الشتا', 'أي فستان من أكتوبر', 320, { match: 'all', rules: [{ field: 'orders.product', op: 'bought', value: 'فستان كتان' }] }],
  ['New this month', 'First seen in the last 30 days', 284, { match: 'all', rules: [{ field: 'created', op: 'within_days', value: 30 }] }],
  ['VIP القاهرة والجيزة', null, 148, { match: 'all', rules: [{ field: 'tier', op: 'in', value: ['vip'] }, { field: 'orders.governorate', op: 'in', value: ['C', 'GZ'] }] }],
  ['مقاس L وأكبر', 'حقل المقاس L أو XL', 122, { match: 'any', rules: [{ field: 'attribute.size', op: 'eq', value: 'L' }, { field: 'attribute.size', op: 'eq', value: 'XL' }] }],
  ['رفضوا مرتين أو أكتر', 'اطلب منهم عربون الأول', 96, { match: 'all', rules: [{ field: 'flag', op: 'has', value: 'refusals' }] }],
  ['سلة متسابة، 7 أيام', null, 41, { match: 'all', rules: [{ field: 'cart.abandoned', op: 'within_days', value: 7 }] }],
].map(([name, description, count, definition], i) => ({ id: uuid('segment', i), name, description, definition, count, counted_at: ago(210), created_by: member(0), created_at: ago(900), updated_at: ago(210) }))
const CRM_STAGES = [['new_lead', 'عميل جديد', 'open', 5, 2190000], ['contacted', 'اتكلمنا', 'open', 4, 2740000], ['interested', 'مهتم', 'open', 3, 4700000], ['customer', 'بقى عميل', 'won', 9, 6120000], ['repeat_customer', 'عميل بيرجع', 'won', 0, 0], ['lost', 'خسرناها', 'lost', 4, 1290000]]
  .map(([key, name, kind, deals, value], position) => ({ id: uuid('stage', position), key, name, kind, position, deals, value }))
const CRM_REASONS = ['السعر عالي', 'اشترى من حد تاني', 'مبيردش'].map((label, position) => ({ id: uuid('reason', position), label, position, archived: false }))
const day = (n) => new Date(Date.now() + n * 86_400_000).toISOString().slice(0, 10)
const DEALS = [
  [0, 'يونيفورم لعيادة أسنان', 960000, 1, 6, 1], [0, 'لبس فرح، 6 فساتين', 714000, null, 26, 2], [0, 'إيشاربات لمحل هدايا', 320000, null, 90, 3], [0, 'School staff shirts', 116000, 9, 100, 0],
  [1, 'جملة: 120 إيشارب قطن', 1440000, 5, 75, 2], [1, 'بوتيك في إسكندرية، أول طلبية', 820000, 13, 20, 3], [1, 'هدايا شركات، 30 علبة', 360000, -1, 240, 0], [1, 'طقم أم وبنتها', 120000, null, 220, 4],
  [2, 'يونيفورم فندق، 60 قطعة', 2700000, 18, 50, 2], [2, 'Wholesale: winter coats, a very long title that has to wrap on the card and stay readable', 1150000, 10, 30, 1], [2, 'معازيم فرح، 4 فساتين', 490000, 2, 3, 0],
  [3, 'مرايل كافيه، 25 قطعة', 625000, null, 72, 1], [3, 'جملة: قمصان كتان', 980000, null, 160, 0], [5, 'تيشيرتات جيم', 510000, null, 120, 3], [5, 'لبس حفلة أطفال', 220000, null, 190, 1],
].map(([s, title, value, close, hours, owner], i) => ({
  id: uuid('deal', i), title, value, currency: 'EGP', status: CRM_STAGES[s].kind, stage_id: CRM_STAGES[s].id, contact: person(i), owner_id: member(owner), conversation_id: i % 2 ? null : uuid('id', i), order_id: s === 3 ? uuid('id', i) : null,
  lost_reason_id: s === 5 ? CRM_REASONS[i % 3].id : null, lost_note: null, expected_close_on: close === null ? null : day(close), stage_entered_at: ago(hours), closed_at: s > 2 ? ago(hours) : null, created_by: member(1), created_at: ago(hours + 60), updated_at: ago(hours),
}))
const CRM_TASKS = [
  ['ابعت قايمة الأسعار لـ40 يونيفورم', -22, null, 0, 0, null], ['كلّم العميل عن استرجاع فلوس 1012', -3, null, 5, null, 5], ['تابع عرض سعر الإيشاربات', 0.4, 0.2, 4, 4, 4], ['اسأل هدى عن مقاسات الأربع فساتين', 0.8, null, 6, 10, null],
  ['قول لسارة لما البيج مقاس S يرجع', 30, null, 2, null, 2], ['Send the wholesale contract', 260, null, 9, null, null],
].map(([title, due, remind, who, deal, chat], i) => ({
  id: uuid('task', i), title, notes: i === 2 ? 'العرض اتبعت السبت: 120 إيشارب بـ120 ج.م للواحد. طلب خصم 10% فوق 100 قطعة.' : null, status: 'open', due_at: ago(-due), overdue: due < 0, remind_at: ago(-(remind ?? due)), reminded_at: null,
  owner_id: i === 5 ? member(2) : uuid('user', 1), contact: person(who), conversation_id: chat === null ? null : uuid('id', chat), deal_id: deal === null ? null : uuid('deal', deal), completed_at: null, completed_by: null, created_by: member(2), created_at: ago(90), updated_at: ago(90),
}))
const PRODUCT_ROWS = [
  ['فستان كتان لف', 'LD', 'store', 119000, [['بيج · S', 6], ['بيج · M', 0], ['بيج · L', 4], ['بيج · XL', 1], ['زيتي · S', 0], ['زيتي · M', 3]], 'active'], ['إيشارب قطن', 'CS', 'store', 18000, [['زيتي', 30], ['رملي', 20], ['كحلي', 12]], 'active'],
  ['قميص كتان', 'LS', 'store', 36000, [['أبيض · M', 3], ['أزرق · L', 0]], 'active'], ['بلوزة ساتان', 'SB', 'store', 65500, [['وردي · S', 0], ['عاجي · M', 0]], 'active'], ['Linen trousers with a deliberately long product name for the table', 'LT', 'store', 181000, [['Sand · S', 21]], 'active'],
  ['علبة هدايا إيشاربات', 'GB-01', 'builtin', 42000, null, 'active'], ['باكدج جملة: 20 إيشارب', 'WS-20', 'builtin', 240000, 8, 'draft'],
].map(([title, sku, source, price, stock, status], i) => {
  const variants = Array.isArray(stock) ? stock.map(([name, n], v) => ({ id: `v${i}-${v}`, title: name, sku: `${sku}-${v}`, price: null, stock: n })) : []
  const total = variants.length ? variants.reduce((a, v) => a + v.stock, 0) : stock
  return { id: uuid('product', i), source, store_id: source === 'store' ? uuid('store', 0) : null, title, description: null, status, sku, price, currency: 'EGP', stock: total, in_stock: total === null || total > 0, weight_grams: null, image_url: null, media_id: null, url: source === 'store' ? `https://store.example.test/products/${sku}` : null, variants, editable: source === 'builtin', created_at: ago(900), updated_at: ago(20) }
})
const COLLECTIONS = [['كولكشن الشتا', [0, 2, 4]], ['فساتين', [0]], ['هدايا تحت 500', [1, 5]]].map(([name, ids], i) => ({ id: uuid('collection', i), name, description: null, product_ids: ids.map((p) => uuid('product', p)), created_at: ago(500), updated_at: ago(100) }))
const STOCK_ALERTS = [[0, 1, 2], [0, 1, 3], [0, 4, 4], [2, 1, 5], [3, 0, 6], [0, 1, 7]].map(([p, v, who], i) => ({ id: uuid('alert', i), product_id: uuid('product', p), variant_id: `v${p}-${v}`, contact_id: uuid('id', who), status: 'waiting', consent_source: i % 2 ? 'customer_tap' : 'agent', consented_at: ago(40), recorded_by: i % 2 ? null : member(1), expires_at: ago(-24 * (10 + i)), notified_at: null, outcome: i === 4 ? 'window-closed' : null, created_at: ago(40) }))
function customerScreens(pathname, method, state, url) {
  const blank = state === 'empty' || state === 'firstrun'
  const q = new URL(url).searchParams
  const ok = (data, status = 200) => ({ status, body: { data } })
  const page = (data) => ({ status: 200, body: { data: blank ? [] : data, meta: { per_page: 50, next_cursor: null, prev_cursor: null } } })
  const id = pathname.split('/')[3]
  if (pathname === '/crm/segments') return method === 'GET' ? ok(blank ? [] : SEGMENTS) : ok(SEGMENTS[0], 201)
  if (pathname === '/crm/segments/preview') return ok({ count: 612, sample: Array.from({ length: 6 }, (_, i) => person(i)) })
  if (/^\/crm\/segments\/[^/]+\/contacts$/.test(pathname)) return { status: 200, body: { data: NAMES.map((_, i) => person(i)), meta: { next_after: null } } }
  if (/^\/crm\/segments\//.test(pathname)) return ok(SEGMENTS.find((s) => s.id === id) ?? SEGMENTS[0])
  if (pathname === '/crm/pipeline/report') return ok({ from: ago(720), to: ago(0), won: { count: blank ? 0 : 9, value: blank ? 0 : 6120000 }, lost: { count: blank ? 0 : 4, value: blank ? 0 : 1290000 }, win_rate: blank ? null : 0.69, lost_by_reason: blank ? [] : CRM_REASONS.map((r, i) => ({ reason_id: r.id, label: r.label, count: [2, 1, 1][i], value: 300000, share: [0.5, 0.25, 0.25][i] })) })
  if (pathname.startsWith('/crm/pipeline')) return ok({ stages: blank ? CRM_STAGES.map((s) => ({ ...s, deals: 0, value: 0 })) : CRM_STAGES, lost_reasons: CRM_REASONS })
  if (pathname === '/crm/deals') return method === 'GET' ? page(DEALS.filter((d) => (!q.get('stage') || d.stage_id === q.get('stage')) && (!q.get('status') || d.status === q.get('status')))) : ok(DEALS[0], 201)
  if (/^\/crm\/deals\/[^/]+\/move$/.test(pathname)) return ok(DEALS.find((d) => d.id === id) ?? DEALS[0])
  if (/^\/crm\/deals\//.test(pathname)) return ok(DEALS.find((d) => d.id === id) ?? DEALS[0])
  if (pathname === '/crm/tasks') return method === 'GET' ? page(CRM_TASKS.filter((x) => (q.get('status') ?? 'open') === 'open' && (!q.get('deal_id') || x.deal_id === q.get('deal_id')))) : ok(CRM_TASKS[0], 201)
  if (/^\/crm\/tasks\//.test(pathname)) return ok(CRM_TASKS.find((x) => x.id === id) ?? CRM_TASKS[0])
  if (pathname === '/catalog/products') return method === 'GET' ? page(PRODUCT_ROWS) : ok(PRODUCT_ROWS[5], 201)
  if (/^\/catalog\/products\//.test(pathname)) return ok(PRODUCT_ROWS.find((p) => p.id === id) ?? PRODUCT_ROWS[0])
  if (pathname === '/catalog/collections') return method === 'GET' ? page(COLLECTIONS) : ok(COLLECTIONS[0], 201)
  if (pathname === '/selling/stock-alerts') return page(STOCK_ALERTS.filter((a) => (!q.get('product_id') || a.product_id === q.get('product_id')) && (q.get('status') ?? 'waiting') === 'waiting'))
  return null
}

// ---------- WhatsApp setup (#48, #52–#54, #267, #268) ----------
// Two real numbers (one healthy, one with a quality warning near its limit) and the test number; templates in every
// status with a rejection; the library in three dialects. Invented data only.
export const WA_STATE = 'demostate'.padEnd(48, '0')
const WA_NUMBER = (i) => uuid('number_id', i)
const WA_HEALTH = [
  { quality_rating: 'GREEN', messaging_tier: 'TIER_10K', throughput_level: 'STANDARD', name_status: 'APPROVED', account_status: 'CONNECTED', policy_flags: [], checked_at: ago(0.2) },
  { quality_rating: 'YELLOW', messaging_tier: 'TIER_1K', throughput_level: 'STANDARD', name_status: 'PENDING_REVIEW', account_status: 'FLAGGED', policy_flags: [], checked_at: ago(0.4) },
]
const WA_NUMBERS = [
  { id: WA_NUMBER(0), provider: '360dialog', external_id: 'ch_sales', waba_id: '100200300400', display_phone_number: '+20 10 1234 5678', verified_name: 'بيت القطن', status: 'active', capabilities: ['templates'], webhook_url: 'https://api.example.test/webhooks/whatsapp/demo', label: 'المبيعات', color: '#4F3BF0', default_team_id: null, test: false, webhook_verified_at: ago(300), health: WA_HEALTH[0], recent_alerts: 0 },
  { id: WA_NUMBER(1), provider: '360dialog', external_id: 'ch_support', waba_id: '100200300400', display_phone_number: '+20 11 5550 1234', verified_name: 'بيت القطن - خدمة العملاء', status: 'active', capabilities: ['templates'], webhook_url: 'https://api.example.test/webhooks/whatsapp/demo2', label: 'خدمة العملاء', color: '#0F7B74', default_team_id: null, test: false, webhook_verified_at: null, health: WA_HEALTH[1], recent_alerts: 2 },
  { id: WA_NUMBER(2), provider: 'lab', external_id: 'lab_test', waba_id: null, display_phone_number: '+20 10 0000 0001', verified_name: null, status: 'active', capabilities: ['templates'], webhook_url: '', label: 'Test number', color: '#5B6170', default_team_id: null, test: true, webhook_verified_at: ago(40), health: {}, recent_alerts: 0 },
]
// a number on the seller's own Meta app, in the states its dialog shows; `oaneeds`: connected before the app's details were asked for
const OWN_APP = { app_id: '4815162342108', callback_url: 'https://api.example.test/webhooks/whatsapp/meta_app/0193f0aa-5c1e-7b52-9a77-3f1f6a2f9c11', state: 'waiting', callback: 'automatic', callback_error: null, callback_confirmed_at: null, verified_at: null, token_expires_at: null }
const WA_OWN = (state) => ({ ...WA_NUMBERS[0], provider: 'meta_cloud', external_id: '100200300400500', webhook_verified_at: state === 'oagreen' ? ago(1) : null, needs_own_app: state.endsWith('needs'),
  own_app: state.endsWith('needs') ? null : { ...OWN_APP, ...(state === 'oagreen' ? { state: 'receiving', verified_at: ago(1), callback_confirmed_at: ago(1) } : {}), ...(state === 'oamanual' ? { callback: 'manual', callback_error: 'app' } : {}), ...(state === 'oaends' ? { token_expires_at: new Date(Date.now() + 9 * 86_400_000).toISOString() } : {}) } })
const WA_FULL_HEALTH = [
  { number_id: WA_NUMBER(0), test: false, error: null, ...WA_HEALTH[0], tier_usage: { tier: 'TIER_10K', limit: 10000, used: 1240, share: 0.124 }, messages_per_second: 80, alerts: [] },
  {
    number_id: WA_NUMBER(1), test: false, error: null, ...WA_HEALTH[1], tier_usage: { tier: 'TIER_1K', limit: 1000, used: 820, share: 0.82 }, messages_per_second: 80,
    alerts: [
      { id: uuid('alert', 0), number_id: WA_NUMBER(1), kind: 'quality_dropped', data: { from: 'GREEN', to: 'YELLOW' }, created_at: ago(3) },
      { id: uuid('alert', 1), number_id: WA_NUMBER(1), kind: 'tier_limit_near', data: { tier: 'TIER_1K', limit: 1000, used: 820 }, created_at: ago(1.2) },
    ],
  },
]
const WA_TPL = (i, name, language, category, status, body, examples, over = {}) => ({
  id: uuid('template', i), number_id: WA_NUMBER(0), test_number: false, name, language, category, status, header: null, body, examples, footer: null,
  buttons: [], components: [], provider_template_id: status === 'draft' ? null : `9900${i}`, library_key: null, rejection: null,
  submitted_at: status === 'draft' ? null : ago(50 + i * 9), status_changed_at: status === 'draft' ? null : ago(40 + i * 9), created_at: ago(90 + i * 9), updated_at: ago(40 + i * 9), ...over,
})
const QR = (...texts) => texts.map((text) => ({ type: 'quick_reply', text, url: null, phone_number: null, example: null }))
const WA_TEMPLATES = [
  WA_TPL(0, 'order_confirmation_ar', 'ar', 'utility', 'approved', 'أهلاً {{1}} 👋 طلبك رقم {{2}} وصلنا، والمطلوب عند الاستلام {{3}}. تأكد الطلب؟', ['منى', '1048', '950 ج.م'], { buttons: QR('تأكيد', 'تعديل', 'إلغاء'), library_key: 'order_confirmation.ar_eg' }),
  WA_TPL(1, 'winter_offer_ar', 'ar', 'utility', 'rejected', 'يا {{1}}، خصم 20% على كل الملايات لحد آخر الأسبوع! اطلب دلوقتي من {{2}} قبل ما الكمية تخلص.', ['منى', 'https://store.example.test'], {
    rejection: { reason: 'INCORRECT_CATEGORY', suggestion: { code: 'change-category', en: 'The category does not match the text. Use Utility only for a specific order or account update; anything that promotes or sells is Marketing.', ar: 'التصنيف مش مناسب للنص. "خدمي" (Utility) لتحديث عن طلب أو حساب معين بس، وأي حاجة فيها عرض أو بيع تبقى "تسويقي" (Marketing).' } },
  }),
  WA_TPL(2, 'shipping_out_for_delivery_ar', 'ar', 'utility', 'pending', 'أهلاً {{1}}، طلبك رقم {{2}} خرج للتوصيل النهارده. تابعه من هنا: {{3}} وخلي الموبايل جنبك.', ['منى', '1048', 'https://track.example.test/NX1'], { number_id: WA_NUMBER(1) }),
  WA_TPL(3, 'review_request_en', 'en', 'utility', 'paused', 'Hi {{1}}, your order {{2}} was delivered. How was it? Your answer helps us do better.', ['Mona', '1048'], { buttons: QR('Great', 'Okay', 'Not good') }),
  WA_TPL(4, 'reorder_reminder_ar', 'ar', 'marketing', 'draft', 'أهلاً {{1}} 👋 عدّى شهر على طلبك الأخير. تحب نجهزلك نفس الطلب تاني؟ اطلب من هنا: {{2}} في أي وقت.', ['منى', 'https://store.example.test'], { footer: 'ابعت إيقاف عشان نوقف الرسايل' }),
  WA_TPL(5, 'order_confirmation_test', 'ar', 'utility', 'approved', 'أهلاً {{1}} 👋 طلبك رقم {{2}} وصلنا، والمطلوب عند الاستلام {{3}}. تأكد الطلب؟', ['منى', '1048', '950 ج.م'], { number_id: WA_NUMBER(2), test_number: true, buttons: QR('تأكيد', 'تعديل', 'إلغاء') }),
]
const LIB = (base, use_case, category, variables, texts) => Object.entries(texts).map(([dialect, t]) => ({
  key: `${base}.${dialect}`, use_case, dialect, name: `${base}${dialect === 'ar_eg' ? '_ar' : dialect === 'ar_gulf' ? '_ar_gulf' : '_en'}`, language: dialect === 'en' ? 'en' : 'ar', category, variables,
  body: t[0], examples: t[1], footer: t[3] ?? null, buttons: t[2] ?? [],
}))
const WA_LIBRARY = [
  ...LIB('order_confirmation', 'confirmation', 'utility', ['customer_name', 'order_number', 'amount'], {
    ar_eg: ['أهلاً {{1}} 👋 طلبك رقم {{2}} وصلنا، والمطلوب عند الاستلام {{3}}. تأكد الطلب؟', ['منى', '1048', '950 ج.م'], ['تأكيد', 'تعديل', 'إلغاء']],
    ar_gulf: ['هلا {{1}} 👋 وصلنا طلبك رقم {{2}}، والمبلغ عند الاستلام {{3}}. نأكد الطلب؟', ['نورة', '1048', '250 ر.س'], ['تأكيد', 'تعديل', 'إلغاء']],
    en: ['Hi {{1}} 👋 We got your order {{2}}. You pay {{3}} on delivery. Shall we confirm it?', ['Mona', '1048', 'EGP 950'], ['Confirm', 'Change', 'Cancel']],
  }),
  ...LIB('address_request', 'address_request', 'utility', ['customer_name', 'order_number'], {
    ar_eg: ['أهلاً {{1}}، عشان نشحن طلبك رقم {{2}} محتاجين العنوان بالتفصيل: المحافظة والمنطقة والشارع ورقم العمارة.', ['منى', '1048']],
    ar_gulf: ['هلا {{1}}، عشان نشحن طلبك رقم {{2}} نحتاج العنوان بالتفصيل: المدينة والحي والشارع ورقم المبنى.', ['نورة', '1048']],
    en: ['Hi {{1}}, to ship order {{2}} we need your full address: city, area, street and building number.', ['Mona', '1048']],
  }),
  ...LIB('shipping_out_for_delivery', 'shipping_update', 'utility', ['customer_name', 'order_number', 'tracking_link'], {
    ar_eg: ['أهلاً {{1}}، طلبك رقم {{2}} خرج للتوصيل النهارده. تابعه من هنا: {{3}} وخلي الموبايل جنبك.', ['منى', '1048', 'https://track.example.test/NX1']],
    ar_gulf: ['هلا {{1}}، طلبك رقم {{2}} طلع للتوصيل اليوم. تابعه من هنا: {{3}} وخل الجوال قريب منك.', ['نورة', '1048', 'https://track.example.test/NX1']],
    en: ['Hi {{1}}, order {{2}} is out for delivery today. Track it here: {{3}} and keep your phone nearby.', ['Mona', '1048', 'https://track.example.test/NX1']],
  }),
  ...LIB('review_request', 'review_request', 'utility', ['customer_name', 'order_number'], {
    ar_eg: ['أهلاً {{1}}، طلبك رقم {{2}} وصلك. إيه رأيك فيه؟ ردك بيساعدنا نبقى أحسن.', ['منى', '1048'], ['ممتاز', 'كويس', 'مش كويس']],
    ar_gulf: ['هلا {{1}}، وصلك طلبك رقم {{2}}. وش رايك فيه؟ ردك يساعدنا نتحسن.', ['نورة', '1048'], ['ممتاز', 'جيد', 'مو زين']],
    en: ['Hi {{1}}, your order {{2}} was delivered. How was it? Your answer helps us do better.', ['Mona', '1048'], ['Great', 'Okay', 'Not good']],
  }),
  ...LIB('abandoned_cart', 'abandoned_cart', 'marketing', ['customer_name', 'cart_link'], {
    ar_eg: ['أهلاً {{1}}، لسه في حاجات مستنياك في السلة. كمّل طلبك من هنا: {{2}} قبل ما الكمية تخلص.', ['منى', 'https://store.example.test/cart'], [], 'ابعت إيقاف عشان نوقف الرسايل'],
    ar_gulf: ['هلا {{1}}، باقي أغراض تنتظرك في السلة. كمّل طلبك من هنا: {{2}} قبل لا تخلص الكمية.', ['نورة', 'https://store.example.test/cart'], [], 'أرسل إيقاف لإيقاف الرسائل'],
    en: ['Hi {{1}}, you left something in your cart. Finish your order here: {{2}} while it is in stock.', ['Mona', 'https://store.example.test/cart'], [], 'Reply STOP to stop these messages'],
  }),
]
function whatsappPack(pathname, method, state, url) {
  if (!pathname.startsWith('/whatsapp/')) return null
  const blank = state === 'empty' || state === 'firstrun'
  const ok = (data, status = 200, meta) => ({ status, body: meta ? { data, meta } : { data } })
  const problem = (status, code, extra = {}) => ({ status, body: { type: 'about:blank', title: code, status, code, ...extra } })
  const numbers = blank ? [] : WA_NUMBERS.map((n, i) => ({ ...n, default_team_id: i === 0 ? TEAMS[0].id : i === 1 ? TEAMS[1].id : null }))
  if (state?.startsWith('oa')) {
    if (method === 'GET' && pathname === '/whatsapp/numbers') return ok([WA_OWN(state)], 200, { limit: { used: 1, limit: 2, plan: 'Growth', source: 'plan' } })
    if (pathname === '/whatsapp/numbers' && state === 'oarefused') return problem(422, 'own-app-token-permissions', { missing: ['whatsapp_business_management'] })
    if (/\/own-app(\/callback)?$/.test(pathname)) return ok({ ...WA_OWN(state), verify_token: 'Demo'.padEnd(40, '7') })
  }
  if (pathname === '/whatsapp/numbers' && method === 'GET') {
    const list = state === 'wasingle' || state === 'waconnected' ? numbers.slice(0, 1).map((n) => ({ ...n, webhook_verified_at: state === 'waconnected' ? null : n.webhook_verified_at })) : numbers
    const used = list.filter((n) => !n.test).length
    return ok(list, 200, { limit: { used, limit: 2, plan: 'Growth', source: 'plan' } })
  }
  const health = pathname.match(/^\/whatsapp\/numbers\/([^/]+)\/health$/)
  if (health) return ok(WA_FULL_HEALTH.find((h) => h.number_id === health[1]) ?? { number_id: health[1], test: true, alerts: [] })
  if (/^\/whatsapp\/numbers\/[^/]+\/test-message$/.test(pathname)) return ok({ message_id: uuid('message', 1), status: 'queued', test: false }, 202)
  if (/^\/whatsapp\/numbers\/[^/]+$/.test(pathname) && method !== 'GET') return ok(numbers[0])
  if (pathname === '/whatsapp/onboarding') return ok({ id: uuid('onboarding', 0), provider: 'fake', status: 'pending', failure_code: null, number_id: null, expires_at: new Date(Date.now() + 3_600_000).toISOString(), completed_at: null, created_at: ago(0), state: WA_STATE, launch: { kind: 'instant', url: null, config: {} } }, 201)
  if (/^\/whatsapp\/onboarding\/[^/]+\/complete$/.test(pathname)) {
    if (state === 'waconnecting') return { hang: true }
    if (state === 'wafailed') return problem(409, 'number-registered-elsewhere')
    if (state === 'walimit') return problem(402, 'plan-number-limit', { limit: 2, plan: 'Growth' })
    return ok({ onboarding: { id: uuid('onboarding', 0), provider: '360dialog', status: 'completed', number_id: WA_NUMBER(0) }, number: { ...WA_NUMBERS[0], webhook_verified_at: null } }, 201)
  }
  if (pathname === '/whatsapp/test-number') return ok(WA_NUMBERS[2])
  if (pathname === '/whatsapp/test-number/inbound') return ok({ number_id: WA_NUMBER(2), message_id: 'wamid.demo', test: true }, 202)
  if (pathname === '/whatsapp/template-library') return ok(WA_LIBRARY)
  if (/^\/whatsapp\/template-library\/[^/]+\/use$/.test(pathname)) return ok(WA_TEMPLATES[4], 201)
  if (pathname === '/whatsapp/templates' && method === 'GET') {
    const q = new URL(url).searchParams
    const list = blank ? [] : WA_TEMPLATES.filter((t) => (!q.get('status') || t.status === q.get('status')) && (!q.get('number_id') || t.number_id === q.get('number_id')))
    return ok(list, 200, { next_cursor: null, prev_cursor: null })
  }
  const tpl = pathname.match(/^\/whatsapp\/templates\/([^/]+)(\/submit)?$/)
  if (tpl) return ok(WA_TEMPLATES.find((t) => t.id === tpl[1]) ?? WA_TEMPLATES[0])
  if (pathname === '/whatsapp/templates') return ok(WA_TEMPLATES[4], 201)
  return null
}
/** A template of the mock by its name (the pages open the rejected one in the editor). */
export const waTemplateId = (name) => WA_TEMPLATES.find((t) => t.name === name)?.id

const SELLER_PERMS = ['couriers.settings.view', 'couriers.settings.manage', 'couriers.shipments.create', 'campaigns.campaigns.cancel', 'campaigns.campaigns.create', 'campaigns.campaigns.send', 'campaigns.campaigns.view', 'automations.automations.view', 'automations.automations.manage', 'contacts.consent.manage', 'contacts.consent.view', 'analytics.reports.manage', 'analytics.reports.view', 'commerce.stores.manage', 'commerce.stores.view', 'compliance.requests.export', 'compliance.requests.view', 'confirmation.settings.manage', 'confirmation.settings.view', 'inbox.conversations.view', 'inbox.conversations.assign', 'inbox.conversations.reply', 'inbox.notes.create', 'inbox.tags.manage', 'inbox.quick_replies.manage', 'orders.orders.view', 'orders.orders.confirm', 'orders.orders.create', 'orders.orders.update', 'risk.settings.manage', 'risk.settings.view', 'whatsapp.numbers.manage', 'whatsapp.numbers.view', 'whatsapp.templates.manage', 'whatsapp.templates.view', 'workspace.members.manage', 'workspace.members.view', 'workspace.teams.view', 'workspace.teams.manage', 'contacts.pii.view', 'channels.links.view', 'channels.links.manage', 'confirmation.calls.work', 'confirmation.holds.release', 'payments.deposits.record', 'payments.deposits.waive']
const STAFF_PERMS = ['platform.accounts.manage', 'platform.accounts.suspend', 'platform.audit.view', 'platform.deletions.approve', 'platform.deletions.request', 'platform.desk.assign', 'platform.desk.reply', 'platform.desk.view', 'platform.diagnostics.view', 'platform.flags.manage', 'platform.lab.run', 'platform.limits.above_ceiling', 'platform.maintenance.manage', 'platform.notes.write', 'platform.staff.view', 'platform.support.session', 'platform.users.view', 'platform.workspaces.view', 'platform.billing.manage', 'platform.plans.manage', 'platform.users.audit', 'platform.billing.currency']

/** Settings pack (#32, #83, #87, #91, #92): what an owner also holds. Kept apart from the list above. */
const SETTINGS_PERMS = ['workspace.branches.view', 'workspace.branches.manage', 'contacts.segments.view', 'workspace.audit.view', 'workspace.roles.manage', 'workspace.workspace.update', 'contacts.contacts.view']
/** Customers (#73…#78): what an owner holds. `contacts.pii.view` is left out in the `masked` state (#85). */
const CONTACT_PERMS = ['contacts.contacts.update', 'contacts.contacts.block', 'contacts.contacts.import', 'contacts.contacts.export', 'contacts.attributes.manage',
  // customers (UI refresh): segments, deals, follow-ups, the catalogue and its stock alerts
  'contacts.segments.view', 'contacts.segments.manage', 'contacts.deals.view', 'contacts.deals.manage', 'contacts.pipeline.manage', 'contacts.tasks.view', 'contacts.tasks.manage', 'contacts.tasks.assign', 'commerce.catalog.view', 'commerce.catalog.manage', 'selling.carts.manage']
const ORGANISATION = uuid('org', 1)
/** Billing (#147–#153): an owner sees and manages it. */
const BILLING_PERMS = ['billing.subscription.view', 'billing.subscription.manage', 'billing.exports.create']

// ---------- reports and message costs (#140–#145, #133–#136, #125, #226, #227) ----------
// One coherent story: a Cairo seller with two stores, a month half gone, USD 31.20 of a USD 50 budget spent.
// `budgetstop`: 97% spent with the hard stop on (a campaign would pass it). `agentown`: an agent, who sees only
// their own row. `empty`: a workspace with nothing in the period.
const USD = (n) => Math.round(n * 1_000_000)
const RATES = { egypt: [64400, 3600, 3600, 3600], saudi_arabia: [57600, 10700, 10700, 10700], uae: [57600, 15700, 15700, 15700], rest_of_middle_east: [39200, 9100, 9100, 9100], other: [60400, 7700, 7700, 7700] }
const COST_CATEGORIES = ['marketing', 'utility', 'authentication', 'service']
const egp = (micros) => ({ currency: 'EGP', amount_minor: Math.round((micros / 1_000_000) * 50 * 100), rate_per_usd: 50, estimate: true })
const totals = (messages, billable, cost) => ({ messages, billable, free: messages - billable, cost_micros: USD(cost) })
const dayOf = (n) => new Date(Date.now() + 2 * 3_600_000 - n * 86_400_000).toISOString().slice(0, 10)
const STAGES = { placed: 1284, contacted: 1239, confirmed: 1012, shipped: 968, delivered: 842, refused: 97, cancelled: 220 }
const scale = (share) => Object.fromEntries(Object.entries(STAGES).map(([k, v]) => [k, Math.round(v * share)]))
const FUNNEL_GROUPS = {
  source: [['shopify', 0.62], ['easy_orders', 0.31], ['manual', 0.07]],
  governorate: [['القاهرة', 0.34], ['الجيزة', 0.22], ['الإسكندرية', 0.17], ['الدقهلية', 0.12], ['الشرقية', 0.09], [null, 0.06]],
  courier: [['Bosta', 0.55], ['Mylerz', 0.33], [null, 0.12]],
  get branch() { return [[BRANCHES[3].id, 0.46], [BRANCHES[1].id, 0.24], [BRANCHES[0].id, 0.19], [BRANCHES[2].id, 0.08], [null, 0.03]] },
}
const PERIOD = (key, n, orders, conf, refusal, confirmedMinor, deliveredMinor, conversations, costs) => ({
  key, from: dayOf(n - 1), to: dayOf(0), orders, confirmation_rate: conf, refusal_rate: refusal,
  revenue: { currency: 'EGP', confirmed_minor: confirmedMinor, delivered_minor: deliveredMinor }, conversations, message_costs: costs,
})
const DASHBOARD = () => ({
  timezone: 'Africa/Cairo', generated_at: ago(0.05), source: null,
  now: { open_conversations: 23, unread_conversations: 14, overdue_conversations: 3 },
  periods: [
    PERIOD('today', 1, { placed: 42, open: 14, confirmed: 23, cancelled: 5, shipped: 8, delivered: 6, refused: 1 }, 0.821, 0.143, 1_845_000, 420_000, { started: 31, first_responses: 28, first_response_avg_seconds: 240, targets_missed: 2 }, totals(96, 41, 1.62)),
    PERIOD('7d', 7, { placed: 318, open: 39, confirmed: 232, cancelled: 47, shipped: 201, delivered: 163, refused: 21 }, 0.832, 0.114, 18_620_000, 13_040_000, { started: 244, first_responses: 236, first_response_avg_seconds: 410, targets_missed: 19 }, totals(742, 331, 12.48)),
    PERIOD('30d', 30, { placed: 1284, open: 52, confirmed: 1012, cancelled: 220, shipped: 968, delivered: 842, refused: 97 }, 0.821, 0.103, 81_150_000, 67_400_000, { started: 1012, first_responses: 987, first_response_avg_seconds: 380, targets_missed: 64 }, totals(3105, 1398, 46.9)),
  ],
})
const ZERO_PERIOD = (key, n) => PERIOD(key, n, { placed: 0, open: 0, confirmed: 0, cancelled: 0, shipped: 0, delivered: 0, refused: 0 }, null, null, 0, 0, { started: 0, first_responses: 0, first_response_avg_seconds: null, targets_missed: 0 }, totals(0, 0, 0))
const AGENT_ROWS = [[214, 1630, 198, 180, 171, 5400, 4, 132, 10_420_000], [187, 1402, 170, 320, 150, 7900, 11, 96, 7_610_000], [121, 866, 117, 95, 104, 3100, 0, 141, 11_930_000], [64, 420, 58, 1260, 49, 26_000, 17, 22, 1_480_000], [0, 0, 0, null, 0, null, 0, 9, 705_000]]
  .map(([handled, messages, first, median, resolved, resolution, missed, confirmations, revenue], i) => ({
    user_id: uuid('user_id', i), name: NAMES[i], conversations_handled: handled, messages_sent: messages, first_responses: first, first_response_median_seconds: median,
    resolved, resolution_median_seconds: resolution, targets_missed: missed, confirmations, confirmed_revenue_minor: revenue, satisfaction: null,
  }))
const CAMPAIGN_RESULTS = () => [['عروض الشتاء: خصم 20%', 'completed', 'marketing', 30, 420, 398, 271, 4, 25.2], ['Back in stock: cotton sets', 'completed', 'marketing', 150, 185, 179, 120, 1, 11.4], ['تحديث مواعيد الشحن في العيد', 'completed', 'utility', 220, 240, 236, 198, 0, 0.85], ['عيد الأم', 'scheduled', 'marketing', null, 0, 0, 0, 0, 0]]
  .map(([name, status, template_category, hours, sent, delivered, read, failed, cost], i) => ({
    campaign_id: i === 0 ? FIRST_ID : uuid('campaign', i), name, status, template_category, started_at: hours === null ? null : ago(hours), sent, delivered, read, failed,
    cost_micros: USD(cost), billable: delivered - Math.round(delivered * 0.03), free: Math.round(delivered * 0.03),
  }))
const COST_DAILY = () => Array.from({ length: 30 }, (_, i) => {
  const n = 29 - i
  const messages = 60 + ((i * 37) % 70) + (i === 12 || i === 24 ? 520 : 0)
  const billable = Math.round(messages * (i === 12 || i === 24 ? 0.9 : 0.42))
  return { date: dayOf(n), messages, billable, free: messages - billable, cost_micros: USD(i === 12 ? 14.2 : i === 24 ? 11.6 : 0.3 + ((i * 13) % 9) / 10) }
})
const breakdown = (rows) => rows.map(([key, messages, billable, cost]) => ({ key, ...totals(messages, billable, cost) }))
const METER = (state) => {
  const stop = state === 'budgetstop'
  const spent = stop ? 48.6 : 31.2
  const both = (rows) => rows.map(([key, today, month]) => ({ key, today: totals(...today), month: totals(...month) }))
  return {
    currency: 'USD', timezone: 'Africa/Cairo', today: { date: dayOf(0), ...totals(96, 41, 1.62) }, month: { month: dayOf(0).slice(0, 7), ...totals(1890, 842, spent) },
    local_estimate: { today: egp(USD(1.62)), month: egp(USD(spent)) },
    by_category: both([['marketing', [18, 18, 1.16], [310, 301, spent - 11.4]], ['utility', [23, 23, 0.08], [541, 541, 1.95]], ['authentication', [0, 0, 0], [0, 0, 0]], ['service', [55, 0, 0.38], [1039, 0, 9.45]]]),
    by_number: both([[WA_NUMBER(0), [70, 30, 1.2], [1310, 590, spent * 0.7]], [WA_NUMBER(1), [26, 11, 0.42], [580, 252, spent * 0.3]]]),
    by_source: both([['campaign', [18, 18, 1.16], [310, 301, spent - 11.4]], ['automatic', [23, 23, 0.08], [541, 541, 1.95]], ['agent', [55, 0, 0.38], [1039, 0, 9.45]], ['api', [0, 0, 0], [0, 0, 0]]]),
    free_tier: [{ number_id: WA_NUMBER(0), allowance: 1000, service_messages: 240, used: 240, remaining: 760 }, { number_id: WA_NUMBER(1), allowance: 1000, service_messages: 1039, used: 1000, remaining: 0 }],
    budget: BUDGET(state),
  }
}
const BUDGET = (state) => {
  const stop = state === 'budgetstop'
  const spent = stop ? 48.6 : 31.2
  if (state === 'empty') return { currency: 'USD', monthly_micros: null, categories: {}, hard_stop_marketing: false, month: dayOf(0).slice(0, 7), spent_micros: 0, spent_by_category: {}, percent: null, alerts: [], updated_at: null }
  return {
    currency: 'USD', monthly_micros: USD(50), categories: { marketing: USD(40), utility: null, authentication: null, service: null }, hard_stop_marketing: true, month: dayOf(0).slice(0, 7),
    spent_micros: USD(spent), spent_by_category: { marketing: USD(spent - 11.4), utility: USD(1.95), service: USD(9.45) }, percent: Math.floor((spent / 50) * 100),
    alerts: [{ scope: 'total', level: 50, at: ago(90) }, ...(stop ? [{ scope: 'total', level: 80, at: ago(20) }, { scope: 'marketing', level: 80, at: ago(20) }] : [])], updated_at: ago(300),
  }
}
/** The campaign preview's estimate (#125): 1,250 customers, mostly Egypt; in `budgetstop` it passes the budget and is refused. */
const COST_ESTIMATE = (state) => {
  const by_market = [['egypt', 1180, 12], ['saudi_arabia', 46, 0], ['uae', 24, 0]].map(([market, recipients, free]) => ({ market, recipients, free, rate_micros: RATES[market][0], cost_micros: (recipients - free) * RATES[market][0] }))
  const cost = by_market.reduce((a, m) => a + m.cost_micros, 0)
  const spent = USD(state === 'budgetstop' ? 48.6 : 31.2)
  const limit = USD(state === 'budgetstop' ? 50 : 150)
  return {
    currency: 'USD', category: 'marketing', recipients: 1250, free: 12, by_market, cost_micros: cost, local_estimate: egp(cost),
    budget: state === 'empty' ? null : { monthly_micros: limit, category_micros: null, spent_micros: spent, remaining_after_micros: limit - spent - cost, exceeds: spent + cost > limit, hard_stop: true },
  }
}
const SCHEDULES = () => [['dashboard', 'weekly', [0, 1], true, 3], ['costs', 'monthly', [0], true, 16], ['agents', 'weekly', [0, 2, 3], false, 3]].map(([report, frequency, to, enabled, inDays], i) => ({
  id: uuid('schedule', i), report, frequency, recipients: to.map((n) => uuid('user_id', n)), enabled, next_run_at: days(inDays), last_sent_at: i === 2 ? null : ago(100), created_by: uuid('user_id', 0), created_at: ago(900),
}))

function reportsPack(pathname, method, state, url = '') {
  if (!pathname.startsWith('/analytics/') && !pathname.startsWith('/message-costs/')) return null
  const blank = state === 'empty' || state === 'firstrun'
  const ok = (data, status = 200) => ({ status, body: { data } })
  const range = { from: dayOf(29), to: dayOf(0), timezone: 'Africa/Cairo' }
  if (pathname === '/message-costs/meter') return ok(blank ? { ...METER('empty'), today: { date: dayOf(0), ...totals(0, 0, 0) }, month: { month: dayOf(0).slice(0, 7), ...totals(0, 0, 0) }, local_estimate: { today: egp(0), month: egp(0) }, free_tier: [{ number_id: WA_NUMBER(0), allowance: 1000, service_messages: 0, used: 0, remaining: 1000 }] } : METER(state))
  if (pathname === '/message-costs/budget') return ok(BUDGET(blank ? 'empty' : state))
  if (pathname === '/message-costs/rates') return ok(Object.entries(RATES).flatMap(([market, r]) => COST_CATEGORIES.map((category, i) => ({ market, category, currency: 'USD', rate_micros: r[i], effective_from: '2026-10-01', source: 'meta-rate-card-2026-10' }))))
  if (pathname === '/analytics/dashboard') return ok(blank ? { ...DASHBOARD(), now: { open_conversations: 0, unread_conversations: 0, overdue_conversations: 0 }, periods: [ZERO_PERIOD('today', 1), ZERO_PERIOD('7d', 7), ZERO_PERIOD('30d', 30)] } : DASHBOARD())
  if (pathname === '/analytics/funnel') {
    const q = new URL(url, 'http://x').searchParams
    const by = q.get('by')
    const n = q.get('from') && q.get('to') ? (Date.parse(q.get('to')) - Date.parse(q.get('from'))) / 86_400_000 + 1 : 30
    const past = q.get('to') && q.get('to') < dayOf(0)
    const size = Math.min(1, n / 30) * (past ? 0.92 : 1)
    const worse = (s) => (past ? { ...s, confirmed: Math.round(s.confirmed * 0.95), cancelled: Math.round(s.cancelled * 1.2), refused: Math.round(s.refused * 1.3) } : s)
    const groups = blank ? [] : (FUNNEL_GROUPS[by] ?? []).map(([key, share], i) => ({ key, stages: worse({ ...scale(share * size), refused: Math.round(97 * share * size * (0.7 + (i % 4) * 0.25)) }) }))
    const stages = blank ? scale(0) : worse(scale(size))
    return ok({ ...range, by: by ?? null, stages, rates: { contacted: 0.965, confirmed: past ? 0.785 : 0.821, delivered: 0.87, refused: past ? 0.132 : 0.103 }, groups })
  }
  if (pathname === '/analytics/agents') return ok({ ...range, scope: state === 'agentown' ? 'own' : 'all', agents: blank ? [] : state === 'agentown' ? [{ ...AGENT_ROWS[1], name: 'Salma Nabil' }] : AGENT_ROWS })
  if (pathname === '/analytics/campaigns') {
    const rows = blank ? [] : CAMPAIGN_RESULTS()
    const sum = (k) => rows.reduce((n, r) => n + r[k], 0)
    const totals = { campaigns: rows.length, ...Object.fromEntries(['sent', 'delivered', 'read', 'failed', 'cost_micros', 'billable', 'free'].map((k) => [k, sum(k)])) }
    return { status: 200, body: { data: rows, meta: { per_page: 100, next_cursor: blank || new URL(url, 'http://x').searchParams.get('cursor') ? null : 'more', prev_cursor: null, totals } } }
  }
  if (/^\/analytics\/campaigns\/[^/]+\/results$/.test(pathname)) {
    const c = CAMPAIGN_RESULTS()[0]
    return ok({ ...c, attribution_days: 7, replied: 41, opted_out: 2, orders: 18, revenue_minor: 1_305_000, currency: 'EGP', cost_per_order_micros: Math.round(c.cost_micros / 18), local_estimate: egp(c.cost_micros) })
  }
  if (pathname === '/analytics/costs') {
    return ok({
      ...range, currency: 'USD', totals: blank ? totals(0, 0, 0) : totals(3105, 1398, 46.9), local_estimate: egp(blank ? 0 : USD(46.9)),
      by_category: blank ? [] : breakdown([['marketing', 520, 508, 32.7], ['utility', 890, 890, 3.2], ['service', 1695, 0, 11]]),
      by_number: blank ? [] : breakdown([[WA_NUMBER(0), 2140, 960, 32.8], [WA_NUMBER(1), 965, 438, 14.1]]),
      by_source: blank ? [] : breakdown([['campaign', 520, 508, 32.7], ['automatic', 890, 890, 3.2], ['agent', 1695, 0, 11]]),
      by_market: blank ? [] : breakdown([['egypt', 2960, 1290, 40.1], ['saudi_arabia', 98, 74, 4.3], ['uae', 47, 34, 2.5]]),
      daily: blank ? [] : COST_DAILY(),
    })
  }
  if (pathname === '/analytics/digest') return ok({ enabled: true, default: method === 'GET', hour: 9, timezone: 'Africa/Cairo' })
  if (pathname === '/analytics/schedules') return method === 'GET' ? ok(blank ? [] : SCHEDULES()) : ok(SCHEDULES()[0], 201)
  if (/^\/analytics\/schedules\//.test(pathname)) return ok(SCHEDULES()[0])
  return null
}

/** Reports (#140–#145): an owner also sees agent performance and manages the budget. */
const REPORT_PERMS = ['analytics.performance.view', 'message_costs.budget.manage', 'profit.finance.read', 'profit.costs.manage', 'profit.ad_spend.manage', 'couriers.scorecard.view', 'couriers.settlements.view',
  'team.supervision.view', 'team.supervision.manage', 'team.quality.view', 'team.quality.review', 'team.quality.manage', 'team.targets.view', 'team.targets.manage', 'team.commission.view_all']

// ---------- profit, ads, couriers, the live view, quality and targets (#203, #222–#224, #277–#281) ----------
const wave = (i, base, swing) => Math.round(base + Math.sin(i * 1.3) * swing + ((i * 37) % 11) * swing * 0.06)
const PROFIT = (o) => {
  const n = { orders: 0, delivered: 0, refused: 0, cancelled: 0, open: 0, estimated_orders: 0, units: 0, revenue: 0, product_cost: 0, shipping_cost: 0, return_cost: 0, cod_fee: 0, payment_fee: 0, message_cost: 0, ad_cost: 0, unallocated_cost: 0, ...o }
  const profit = n.revenue - n.product_cost - n.shipping_cost - n.return_cost - n.cod_fee - n.payment_fee - n.message_cost - n.ad_cost
  return { ...n, profit, margin: n.revenue ? profit / n.revenue : null }
}
const COURIER_ROWS = [['bosta', 642, 23, 578, 41, 2.2, 1.2, 3, 56_644_000, 3_980_400], ['mylerz', 429, 20, 364, 45, 2.6, 1.4, 6, 34_944_000, 2_359_500]]
const PLACES = [['C', 280, 0.967, 1.6, 161, 0.903, 2.2], ['GZ', 130, 0.944, 1.9, 78, 0.878, 2.6], ['ALX', 70, 0.896, 2.8, 95, 0.945, 2.1], ['DK', 62, 0.9, 2.9, 36, 0.8, 3.8], ['GH', 45, 0.86, 3.1, 32, 0.76, 4], ['ASN', 3, 1, 5, 2, 0.5, 6]]
const courierRow = (provider, governorate, area, shipments, rate, d) => { const delivered = Math.round(shipments * rate); return { provider, governorate, area, shipments, in_transit: 0, delivered, refused: shipments - delivered, delivery_rate: delivered / shipments, refusal_rate: 1 - delivered / shipments, avg_days_to_deliver: d, avg_attempts: 1.3, avg_settlement_days: provider === 'bosta' ? 3 : 6, cod_collected: delivered * 96_000, fees: shipments * 5900, score: rate } }
const ADS = [['لينين دريس بيج: فيديو', 'كولكشن الشتا', 'meta', 'ad', 640, 212, 171, 21_375_000, 4_680_000, true], ['Black Friday 20% off everything, for a very long ad name that keeps going until it has to be cut somewhere', 'Black Friday', 'meta', 'ad', 520, 168, 126, 13_860_000, 3_890_000, true], ['Pleated skirt try-on', 'TikTok Spark', 'tiktok', 'ad', 230, 58, 39, 4_290_000, 2_140_000, false], ['طقم إيشارب حرير هدية', 'هدايا', 'meta', 'ad', 96, 22, 13, 780_000, 990_000, true], ['وصل جديد: بوست إنستجرام', null, 'meta', 'post', 84, 31, 25, 3_000_000, 0, true]]
  .map(([headline, campaign_name, platform, source_type, conversations, orders, delivered_orders, delivered_revenue, spend, spend_complete], i) => ({ ad_id: `12020${i}`, platform, source_type, headline, source_url: 'https://example.test/ad', ad_name: null, campaign_id: campaign_name && `c${i}`, campaign_name, conversations, orders, delivered_orders, delivered_revenue, spend, spend_complete, impressions: 48_000 - i * 7000, clicks: 1310 - i * 180, roas: spend ? delivered_revenue / spend : null, cost_per_delivered: spend ? Math.round(spend / delivered_orders) : null }))
const LISTS = [{ id: uuid('checklist', 0), name: 'محادثة تأكيد أوردر', archived: false, created_at: ago(900), items: [['greet', 'سلّم على العميل باسمه', 1], ['items', 'أكّد المنتجات والمقاس والإجمالي', 3], ['address', 'أكّد العنوان ويوم التوصيل', 3], ['deposit', 'طلب العربون في الطلب الخطر', 2], ['next', 'قفل بالخطوة الجاية', 1]].map(([key, label, weight]) => ({ key, label, weight })) }, { id: uuid('checklist', 1), name: 'Sales chat', archived: true, created_at: ago(2000), items: [{ key: 'a', label: 'Offered a matching item', weight: 1 }] }]
const REVIEWS = [[1, 92, 'واضحة في العربون. اقفلي بالخطوة الجاية.', 2], [3, 58, 'العميلة استنت 40 دقيقة عشان تعرف المخزون.', 30], [2, 75, null, 34], [1, 100, null, 60]].map(([who, score, comment, h], i) => ({ id: uuid('review', i), checklist_id: LISTS[0].id, agent_id: member(who), conversation_id: i === 2 ? null : FIRST_ID, reviewer_id: member(0), answers: { greet: true, items: true, address: score > 60, deposit: null, next: score > 95 }, score, comment, created_at: ago(h) }))
const target = (i, month, [c, d, v], [tc, td, tv], amount) => ({ user_id: member(i), name: NAMES[i], month, currency: 'EGP', results: { confirmed_orders: c, confirmed_value: v * 2, delivered_orders: d, delivered_value: v }, targets: { confirmed_orders: tc, delivered_orders: td, delivered_value: tv }, progress: { confirmed_orders: tc ? c / tc : null, delivered_orders: td ? d / td : null, delivered_value: tv ? v / tv : null }, commission: { per_delivered: 500, rate_bp: 100, amount } })
const NOTES = [{ id: uuid('note', 0), agent_id: member(2), author_id: uuid('user', 1), conversation_id: null, body: 'ردود بالليل بتتأخر. اتفقنا: تسلّم المحادثات قبل ما تبعد.', created_at: ago(170) }]
function insightsPack(pathname, method, state, url) {
  if (!/^\/(addresses\/governorates$|profit\/(ad-|fx)|analytics\/(profit|ads|confirmation|pilot)|couriers\/scorecard|team\/(supervision|quality|targets|activity|me\/))/.test(pathname)) return null
  const blank = state === 'empty' || state === 'firstrun'
  const q = new URL(url, 'http://x').searchParams
  const ok = (data, meta, status = 200) => ({ status, body: { data, ...(meta ? { meta } : {}) } })
  if (pathname === '/addresses/governorates') return ok(GOVERNORATES)
  const range = { from: q.get('from') ?? dayOf(29), to: q.get('to') ?? dayOf(0), timezone: 'Africa/Cairo' }
  const count = Math.max(1, Math.round((Date.parse(range.to) - Date.parse(range.from)) / 86_400_000) + 1)
  // the period before is a little worse, so a change shows
  const past = range.to < dayOf(0) ? 0.86 : 1
  const days = Array.from({ length: count }, (_, i) => new Date(Date.parse(range.from) + i * 86_400_000).toISOString().slice(0, 10))
  if (pathname === '/analytics/profit') {
    const by = q.get('by') ?? 'day'
    const day = (i, key) => ({ key, label: null, ...PROFIT({ orders: wave(i, 42 * past, 6), delivered: wave(i, 31 * past, 5), refused: 3, cancelled: 5, open: 1, units: 50, revenue: wave(i, 2_700_000 * past, 380_000), product_cost: wave(i, 1_130_000, 90_000), shipping_cost: 205_000, return_cost: 26_000, cod_fee: 31_000, payment_fee: 4_000, message_cost: 9_000, ad_cost: i === 4 ? 1_400_000 : 494_000 }) })
    const list = blank ? [] : days.map((d, i) => day(i, d))
    const sum = PROFIT(Object.fromEntries(['orders', 'delivered', 'refused', 'cancelled', 'open', 'units', 'revenue', 'product_cost', 'shipping_cost', 'return_cost', 'cod_fee', 'payment_fee', 'message_cost', 'ad_cost'].map((k) => [k, list.reduce((n, d) => n + d[k], 0)])))
    const products = [['فستان كتان لف', 212, 9_800_000, 0], ['كارديجان تريكو واسع', 164, 7_900_000, 900_000], ['جيبة ميدي بليسيه', 141, 5_500_000, 700_000], ['Wide-leg trousers, high waist, petrol blue, sizes S to XXL', 98, 3_600_000, 500_000], ['إيشارب حرير', 203, 2_100_000, 1_300_000], ['حزام جلد', 40, 700_000, 0]].map(([label, delivered, revenue, ad_cost], i) => ({ key: `SKU-${i}`, label, ...PROFIT({ orders: delivered + 30, delivered, revenue, product_cost: Math.round(revenue * 0.48), ad_cost }) }))
    return ok({ ...range, by, currency: 'EGP', totals: { ...sum, estimated_orders: blank ? 0 : 12 }, groups: by === 'product' ? (blank ? [] : products) : list, refreshed_at: ago(0.2) })
  }
  if (pathname === '/analytics/ads') return ok({ ...range, currency: 'EGP', ads: blank ? [] : ADS })
  if (pathname === '/analytics/confirmation') {
    const daily = days.map((date, i) => { const placed = wave(i, 42 * past, 6); const cancelled = 4 + (i % 4); const open = i > count - 4 ? 4 + (i % 5) : 0; return { date, placed, cancelled, confirmed: placed - cancelled - open, median_minutes: 4 } })
    const t = (k) => (blank ? 0 : daily.reduce((n, d) => n + d[k], 0))
    const totals = { placed: t('placed'), confirmed: t('confirmed'), cancelled: t('cancelled'), open: t('placed') - t('confirmed') - t('cancelled') }
    const part = (x, list) => list.map(([k, share]) => [k, Math.round(x * share)])
    return ok({ ...range, totals, confirmation_rate: blank ? null : totals.confirmed / (totals.confirmed + totals.cancelled), cancellation_rate: null, time_to_confirm: { median_minutes: blank ? null : 4, p90_minutes: blank ? null : 130, within_hour_share: blank ? null : 0.81 },
      by_channel: blank ? {} : Object.fromEntries(part(totals.confirmed, [['whatsapp', 0.71], ['agent', 0.17], ['call', 0.09], ['sms', 0.03]])), cancellation_reasons: blank ? [] : part(totals.cancelled, [['customer_cancelled', 0.39], ['unreachable', 0.3], ['duplicate', 0.14], ['wrong_address', 0.1], ['out_of_stock', 0.07]]).map(([code, n]) => ({ code, count: n })), daily: blank ? [] : daily })
  }
  if (pathname === '/analytics/pilot') {
    if (blank) return ok({ live_at: null, live_at_source: null, baseline_days: 90, timezone: 'Africa/Cairo', baseline: null, after: null, change: null, daily: [] })
    const daily = Array.from({ length: 40 }, (_, i) => { const n = 39 - i; const placed = wave(i, 42, 5); const refused = n < 3 ? 0 : 2 + (i % 3); const delivered = n < 3 ? 0 : placed - 10; return { date: dayOf(n), placed, open: n < 2 ? 6 : 0, confirmed: placed - 6, cancelled: 6, shipped: placed - 8, delivered, refused, timed: 20, median_confirm_minutes: 4, rates: { confirmation: 0.87, cancellation: 0.13, refusal: n < 3 ? null : refused / (delivered + refused) } } })
    return ok({ live_at: ago(24 * 25), live_at_source: 'first_confirmation', baseline_days: 30, timezone: 'Africa/Cairo', baseline: { from: ago(24 * 55), to: ago(24 * 25), counts: { placed: 1196, open: 0, confirmed: 861, cancelled: 335, shipped: 861, delivered: 704, refused: 157, timed: 0, median_confirm_minutes: 340 }, rates: { confirmation: 0.72, cancellation: 0.28, refusal: 0.182 } },
      after: { from: ago(24 * 25), to: ago(0), counts: { placed: 1090, open: 23, confirmed: 946, cancelled: 121, shipped: 915, delivered: 792, refused: 68, timed: 900, median_confirm_minutes: 4 }, rates: { confirmation: 0.887, cancellation: 0.113, refusal: 0.079 } }, change: { confirmation: 16.7, cancellation: -16.7, refusal: -10.3 }, daily })
  }
  if (pathname === '/couriers/scorecard') {
    const suggestions = { decided: 1071, overridden: 59, override_rate: 0.055 }
    const meta = { from: range.from, to: range.to, suggestions, timezone: 'Africa/Cairo', currency: 'EGP' }
    if (blank) return ok([], { ...meta, suggestions: { decided: 0, overridden: 0, override_rate: null } })
    if (q.get('group') === 'courier') return ok(COURIER_ROWS.map(([provider, shipments, in_transit, delivered, refused, d, a, s, cod_collected, fees]) => ({ provider, governorate: null, area: null, shipments, in_transit, delivered: Math.round(delivered * (past === 1 ? 1 : 0.97)), refused, delivery_rate: delivered / (delivered + refused) - (past === 1 ? 0 : 0.018), refusal_rate: refused / (delivered + refused), avg_days_to_deliver: d, avg_attempts: a, avg_settlement_days: s, cod_collected, fees, score: 1, currency: 'EGP', other_currencies: provider === 'bosta' ? [{ currency: 'SAR', cod_collected: 412_500, fees: 22_000 }] : [] })), meta)
    const area = q.get('group') === 'area'
    return ok(PLACES.flatMap(([g, bn, br, bd, mn, mr, md]) => [courierRow('bosta', g, area ? 'المعادي' : null, bn, br, bd), courierRow('mylerz', g, area ? 'المعادي' : null, mn, mr, md)]), meta)
  }
  if (pathname === '/profit/ad-accounts' && method === 'GET') return ok(blank ? [] : [['meta', '1000000001', 'Beit El Otn Ads', 'EGP', 'active', null], ['tiktok', '7000000000000000001', 'Beit El Otn', 'USD', 'error', 'token-invalid']].map(([platform, external_id, name, currency, status, last_error], i) => ({ id: uuid('adacc', i), platform, external_id, name, currency, status, has_refresh_token: false, token_expires_at: null, last_synced_at: ago(i ? 80 : 0.2), last_error, last_error_at: last_error && ago(76), created_at: ago(900) })))
  if (pathname === '/profit/ad-spend') return ok(blank ? [] : [['meta', 1, 'EGP', 164_000, 164_000, 'api', true], ['meta', 1, 'EGP', 109_000, 109_000, 'api', true], ['tiktok', 1, 'USD', 1420, 71_000, 'csv', true], ['tiktok', 2, 'USD', 1380, null, 'csv', true], ['tiktok', 2, 'USD', 1380, null, 'api', false]].map(([platform, n, currency, spend, spend_converted, source, counted], i) => ({ id: uuid('spend', i), platform, day: dayOf(n), campaign_id: 'c1', campaign_name: 'كولكشن الشتا', adset_id: 's1', adset_name: 'Women 25–44 Cairo', ad_id: `a${i}`, ad_name: ADS[i % 4].headline, account_id: null, currency, spend, spend_converted, impressions: 48_200 - i * 5000, clicks: 1310 - i * 200, source, counted })), { next_cursor: null, per_page: 20 })
  if (pathname === '/profit/fx-rates' && method === 'GET') return ok(blank ? [] : [{ currency: 'USD', effective_from: dayOf(1), rate: '50.25', rate_micros: 50_250_000 }], { currency: 'EGP' })
  if (pathname === '/team/supervision/live') {
    if (blank) return ok({ agents: [], queue: { unassigned: 0, oldest_waiting_since: null, by_team: [] } })
    return ok({ agents: AGENTS.map((a, i) => ({ user_id: a.user_id, name: a.name, role: a.role, status: a.status, last_seen_at: a.last_seen_at, on_shift: a.on_shift, open_conversations: a.open_conversations, effective_capacity: a.effective_capacity, awaiting_reply: [2, 4, 3, 0, 0, 0][i], oldest_awaiting_since: [ago(0.1), ago(2.6), ago(3.1), null, null, null][i] })), queue: { unassigned: 3, oldest_waiting_since: ago(0.24), by_team: [{ team_id: TEAMS[0].id, unassigned: 2 }, { team_id: null, unassigned: 1 }] } })
  }
  if (pathname === '/team/activity' || pathname === '/team/me/activity') return ok(blank ? [] : [6, 5, 4, 3, 1, 0].map((n) => ({ user_id: member(2), name: NAMES[2], day: dayOf(n), first_seen_at: `${dayOf(n)}T07:04:00Z`, last_seen_at: `${dayOf(n)}T14:20:00Z`, active_minutes: n ? 300 + n * 25 : 125 })))
  if (/\/notes$|\/coaching-notes$/.test(pathname)) return method === 'GET' ? ok(blank ? [] : NOTES, { next_before: null }) : ok(NOTES[0], null, 201)
  if (pathname === '/team/quality/checklists') return ok(blank ? [] : LISTS)
  if (pathname === '/team/quality/reviews' || pathname === '/team/me/quality-reviews') return ok(blank ? [] : REVIEWS, { next_before: null })
  if (pathname === '/team/quality/scores') {
    if (blank) return ok([])
    if (q.get('interval') === 'month' && count < 40) return ok([[1, 6, 92], [3, 5, 64], [2, 5, 78]].map(([i, reviews, average]) => ({ agent_id: member(i), period: range.from, reviews, average })))
    return ok([1, 2, 3].flatMap((m) => Array.from({ length: 12 }, (_, i) => ({ agent_id: member(m), period: dayOf((11 - i) * 7), reviews: 2, average: [0, 86 + i * 0.5, 80 - (i % 3), 76 - i][m] }))))
  }
  const month = q.get('month') ?? dayOf(0).slice(0, 7)
  if (pathname === '/team/targets') return ok(blank ? [] : [target(1, month, [78, 61, 7_420_000], [100, 80, 10_000_000], 104_700), target(2, month, [60, 47, 5_590_000], [90, 70, 8_500_000], 79_400), target(3, month, [27, 19, 2_160_000], [60, null, 6_000_000], 31_100)], { scope: 'all' })
  if (pathname === '/team/me/targets') return ok(target(1, month, [78, 61, 7_420_000], [100, 80, 10_000_000], 104_700))
  return null
}

// the settings sections of the UI refresh (S11, S12, S17 to S20, S22, S27, S28): an owner sees and changes all of them
const SETTINGS_REFRESH_PERMS = ['channels.accounts.view', 'channels.accounts.manage', 'channels.comments.view', 'channels.comments.rules', 'payments.accounts.view', 'payments.accounts.manage', 'ai.settings.view', 'ai.settings.manage', 'ai.answers.review', 'selling.settings.view', 'selling.settings.manage', 'developer.api.manage', 'profit.finance.read', 'profit.costs.manage', 'profit.ad_spend.manage', 'couriers.accounts.view', 'couriers.accounts.manage', 'couriers.scorecard.view', 'couriers.settlements.view', 'couriers.settlements.manage', 'selling.carts.manage', 'compliance.retention.view', 'compliance.retention.manage', 'workspace.branches.view', 'workspace.branches.manage', 'commerce.catalog.view', 'commerce.catalog.manage']

/** The inbox's redrawn screens: what an owner holds beyond the lists above. */
const INBOX_PERMS = ['ai.assist.use', 'payments.links.create', 'profit.finance.read', 'contacts.contacts.merge', 'channels.comments.view', 'channels.comments.reply', 'channels.comments.rules', 'channels.accounts.view']

// ---------- comments, notifications, duplicates, suggestions and the website chat (W16, W63, W64, W19, A15) ----------
/** A widget's key as the API makes them (16 characters of its base32). */
export const WIDGET_KEY = 'm4k8z2c7p1q9x3vb'
const RULE_ROWS = [
  ['أسئلة السعر', ['بكام', 'السعر', 'price', 'كام'], [], 'أهلاً! الفستان بـ 1,190 جنيه ومتاح مقاس L. تحبي نحجزلك واحد؟', ['بعتنالك التفاصيل في الرسايل', 'راسلناك على الخاص'], true],
  ['أسئلة الشحن', ['توصيل', 'shipping'], [], 'التوصيل من 2 لـ 4 أيام، والدفع عند الاستلام.', [], true],
  ['Winter reel, everyone', [], ['178414000000482193'], null, ['شكراً لاهتمامك 🌟'], false],
].map(([name, keywords, post_ids, private_reply, public_replies, active], i) => ({ id: uuid('crule', i), account_id: null, name, keywords, post_ids, private_reply, public_replies, active, position: i, created_at: ago(300), updated_at: ago(90) }))
const ANSWER = (hours, text, by = null) => ({ at: ago(hours), by, text, automatic: !by })
const COMMENTS = [
  ['سلمى فؤاد', 'instagram', 'السعر كام؟ ومتاح مقاس L؟', 1.2, { rule_id: uuid('crule', 0), rule_outcome: 'private-sent', private_reply: ANSWER(1.19, 'أهلاً! الفستان بـ 1,190 جنيه ومتاح مقاس L. تحبي نحجزلك واحد؟') }],
  ['Dina Farouk', 'facebook', 'Is the white one available in XL?', 1.5, { rule_outcome: 'no-match' }],
  ['فادي نصار', 'instagram', 'بكام؟', 2, { rule_id: uuid('crule', 0), rule_outcome: 'private-sent,public-sent', private_reply: ANSWER(2, 'أهلاً!'), public_reply: ANSWER(2, 'بعتنالك التفاصيل في الرسايل') }],
  ['رنا صبحي مصطفى الحسيني محمد السيد إبراهيم', 'facebook', 'طلبت من أسبوع ومفيش حاجة وصلت!!', 4, { rule_outcome: 'blocked' }],
  ['Basma Ezzat', 'facebook', 'قماش رخيص، متشتروش', 27, { rule_outcome: 'no-match', hidden: true }],
  ['وائل جمال', 'instagram', 'التوصيل لإسكندرية كام؟', 30, { rule_id: uuid('crule', 1), rule_outcome: 'private-recipient-' }],
].map(([name, channel, text, hours, over], i) => ({
  id: uuid('id', i), account_id: uuid('account', channel === 'instagram' ? 0 : 1), channel, comment_id: `c_${i}`, post_id: i % 2 ? '178414000000771002' : '178414000000482193', parent_id: null,
  author: { id: `p_${i}`, name }, text, status: 'open', hidden: false, rule_id: null, rule_outcome: null, private_reply: null, public_reply: null, commented_at: ago(hours), created_at: ago(hours), ...over,
  post: i % 2
    ? { id: '178414000000771002', caption: 'وصل جديد: قمصان الكتان رجعت\nكل المقاسات من S لـ XXL، والتوصيل لكل المحافظات.', picture_url: null, permalink_url: 'https://social.example.test/p/771002', posted_at: ago(70), comments: 23, open: 7 }
    : { id: '178414000000482193', caption: null, picture_url: null, permalink_url: null, posted_at: null, comments: 48, open: 5 },
}))
const ACCOUNTS = [['instagram', 'بيت القطن', 'beit.elotn'], ['messenger', 'بيت القطن', null], ['webchat', 'متجر بيت القطن', null]].map(([kind, name, username], i) => ({
  id: uuid('account', i), kind, external_id: `ext_${i}`, page_id: null, name, username, status: 'active', connected_at: ago(900), disconnected_at: null, created_at: ago(900),
  webchat: kind === 'webchat' ? { key: WIDGET_KEY, enabled: true, allowed_origins: ['https://beit.example.test'], chat_link_id: null, greeting: { ar: 'أهلاً بيك! اسألنا عن أي حاجة.', en: 'Hi! Ask us anything.' } } : null,
}))
const NEWS = [
  ['order', 'delivery_failed', { type: 'order', id: FIRST_ID }, null, { customer_name: 'هدى نبيل', order_number: '#1039', status: 'failed_attempt' }, false, 0.6],
  ['mention', 'mentioned', { type: 'conversation', id: FIRST_ID }, { id: member(2), name: 'كريم سامي' }, { customer_name: 'منى أحمد', note_id: uuid('note', 10) }, false, 0.9],
  ['assignment', 'assigned', { type: 'conversation', id: FIRST_ID }, { id: member(2), name: 'كريم سامي' }, { customer_name: 'سارة محمود', source: 'person' }, true, 1.6],
  ['order', 'deposit_paid', { type: 'order', id: FIRST_ID }, null, { customer_name: 'Youssef Ali', order_number: '#1050', amount: 15000, currency: 'EGP' }, false, 0.7],
  ['assignment', 'customer_replied', { type: 'conversation', id: FIRST_ID }, null, { customer_name: 'سارة محمود' }, false, 1.8],
  ['order', 'order_needs_call', { type: 'order', id: FIRST_ID }, null, { customer_name: 'Youssef Ali', order_number: '#1050', reason: 'no_reply' }, false, 2.4],
  ['order', 'order_refused', { type: 'order', id: FIRST_ID }, null, { customer_name: 'سلمى فؤاد', order_number: '#1036' }, true, 19],
  ['system', 'template_approved', { type: 'template', id: uuid('template', 1) }, null, { template_name: 'order_reminder_ar', language: 'ar' }, true, 19.5],
  ['system', 'campaign_finished', { type: 'campaign', id: FIRST_ID }, null, { campaign_name: 'كولكشن الشتا', status: 'completed' }, true, 20],
  ['assignment', 'assigned', null, null, { source: 'auto' }, true, 27],
].map(([kind, event, target, actor, data, read, hours], i) => ({ id: uuid('news', i), kind, event, target, actor, data, read, read_at: read ? ago(hours) : null, created_at: ago(hours) }))
const PERSON = (i, name, phone) => ({ id: uuid('id', i), name, phone })
const PAIRS = [
  [PERSON(0, 'منى أحمد', '201012345678'), PERSON(11, 'Mona A.', '201112340148'), ['email'], 50], [PERSON(1, 'عمر خالد', '201000000052'), PERSON(12, 'عمر خالد', '01000000052'), ['phone', 'name'], 90],
  [PERSON(2, 'هدى نبيل', '201000000039'), PERSON(13, 'Hoda Nabeel', '201000000039'), ['phone'], 60], [PERSON(3, 'طارق منصور', '201000000044'), PERSON(14, 'طارق منصور', '201100000144'), ['name'], 30],
].map(([a, b, reasons, score], i) => ({ id: uuid('pair', i), contacts: [a, b], reasons, score, status: 'open', found_at: ago(5), decided_at: null }))
const MERGES = [[0, 21, 2, 22, null], [4, 22, 20, 4, null], [5, 23, 80, -56, null], [6, 24, 90, -66, ago(80)]].map(([target, source, hours, left, undone], i) => ({ id: uuid('merge', i), target_id: uuid('id', target), source_id: uuid('id', source), merged_by: member(i % 3), created_at: ago(hours), undo_until: new Date(Date.now() + left * 3_600_000).toISOString(), undone_at: undone, can_undo: left > 0 && !undone }))

function inboxScreens(pathname, method, state, url = '') {
  const blank = state === 'empty' || state === 'firstrun'
  const ok = (data, status = 200, meta) => ({ status, body: { data, ...(meta ? { meta } : {}) } })
  const page = (rows) => ok(blank ? [] : rows, 200, { per_page: 30, next_cursor: null, prev_cursor: null, next_before: null })
  if (pathname === '/channels/comments') return ok(blank ? [] : COMMENTS, 200, { per_page: 30, next_cursor: null, prev_cursor: null, open: blank ? 0 : 12 })
  if (pathname === '/channels/comment-rules') return ok(blank ? [] : RULE_ROWS)
  if (pathname === '/channels/accounts') {
    const kind = url && new URL(url).searchParams.get('kind')
    return ok(blank ? [] : ACCOUNTS.filter((a) => !kind || a.kind === kind))
  }
  if (/^\/channels\/comments\/[^/]+/.test(pathname)) return ok(COMMENTS.find((c) => pathname.includes(c.id)) ?? COMMENTS[0])
  if (pathname === '/notifications/unread-count') return ok({ unread: blank ? 0 : 3, by_kind: { mention: blank ? 0 : 1, assignment: 0, order: blank ? 0 : 2, system: 0 } })
  if (pathname === '/notifications/read') return ok({ unread: 0, by_kind: { mention: 0, assignment: 0, order: 0, system: 0 } })
  if (pathname === '/notifications') return page(NEWS)
  if (pathname === '/crm/duplicates') return ok(blank ? [] : PAIRS, 200, { per_page: 25, next_cursor: null, prev_cursor: null, totals: blank ? { open: 0, merged: 0, dismissed: 0 } : { open: 7, merged: 12, dismissed: 3 }, last_scan: blank ? null : { at: ago(13), customers: 3412 } })
  if (pathname === '/crm/merges') return page(MERGES)
  if (/^\/contacts\/[^/]+\/duplicates$/.test(pathname)) return ok(blank ? [] : PAIRS.slice(0, 2).map((p) => ({ contact: p.contacts[1], reasons: p.reasons, score: p.score })))
  // the second customer of the pair under review: another number, another name, and an opt-out
  if (pathname === `/contacts/${uuid('id', 11)}`) {
    const p = contactProfile(state)
    return ok({ ...p, id: uuid('id', 11), name: 'Mona A.', phone: '201112340148', attributes: { birthday: null, size: 'M' }, first_seen_at: ago(24 * 11), flags: [], conversations: [{ ...p.conversations[0], id: uuid('id', 11) }], value: { ...VALUE, counts: { ...VALUE.counts, orders: 1, open: 0 } }, consent: { ...p.consent, states: p.consent.states.map((c) => (c.purpose === 'marketing' ? { ...c, status: 'revoked', changed_at: ago(260) } : c)) } })
  }
  if (/\/suggestion$/.test(pathname) && pathname.startsWith('/ai/')) return ok({ text: 'اختيار حلو يا منى! فستان كتان، بيج، مقاس L: 1,190 ج.م + 75 ج.م توصيل، الدفع عند الاستلام. هيوصلك في خلال [?] أيام.', language: 'ar', sources: [{ source_id: uuid('src', 0), title: 'فستان كتان لف' }, { source_id: uuid('src', 1), title: 'أسعار الشحن' }] })
  if (/^\/profit\/orders\//.test(pathname)) return ok({ order_id: FIRST_ID, day: dayOf(1), status: 'confirming', outcome: 'open', currency: 'EGP', revenue: 125_000, product_cost: 68_000, shipping_cost: 7_500, return_cost: 0, cod_fee: 1_500, payment_fee: 0, message_cost: 200, ad_cost: 13_000, profit: 34_800, estimated: true, costed: true, missing: [], attribution: null, computed_at: ago(1) })
  if (/^\/orders\/[^/]+\/courier-suggestion$/.test(pathname)) return ok({ order_id: FIRST_ID, suggested: { account_id: uuid('cour', 0), provider: 'bosta' }, basis: 'area', candidates: [{ account_id: uuid('cour', 0), provider: 'bosta', label: 'Bosta', is_default: true, level: 'area', finished: 120, delivery_rate: 0.91, refusal_rate: 0.06, avg_days_to_deliver: 2.1, avg_settlement_days: 5, score: 0.9 }], decision: null })
  if (/^\/orders\/[^/]+\/payment-links$/.test(pathname) && method === 'GET') return ok([{ id: uuid('plink', 0), order_id: FIRST_ID, account_id: null, provider: 'paymob', purpose: 'order', amount: 125_000, discount: 0, currency: 'EGP', status: 'open', url: 'https://pay.example.test/x', expires_at: new Date(Date.now() + 26 * 3_600_000).toISOString(), sent: true, created_at: ago(3) }])
  if (/^\/webchat\/[^/]+\/session$/.test(pathname)) return state === 'gone' ? { status: 404, body: { code: 'webchat-not-found', status: 404 } } : ok({ shop: { name: 'بيت القطن', logo_url: null }, visitor_token: 'wv1.demo.demo', expires_at: null, greeting: { ar: 'أهلاً بيك في بيت القطن. اسألنا عن المقاسات أو التوصيل أو طلبك.', en: 'Welcome! Ask us about sizes, delivery or your order.' }, whatsapp: true, realtime: null })
  if (/^\/webchat\/[^/]+\/messages$/.test(pathname)) return ok(method === 'GET' ? [['visitor', 'الفستان الكتان البيج متاح مقاس S؟', 0.4], ['business', 'أيوه متاح. التوصيل للقاهرة بياخد يومين والدفع عند الاستلام.', 0.35]].map(([from, text, h], i) => ({ id: uuid('wm', i), from, text, agent: from === 'business' ? 'كريم' : null, created_at: ago(h) })) : { id: uuid('wm', 9), from: 'visitor', text: 'شكراً', agent: null, created_at: ago(0) }, 200, { seen_up_to: uuid('wm', 0) })
  return null
}

function sellerHandlers(state, locale = 'ar') {
  const fresh = state === 'firstrun' || state === 'empty'
  const workspaces = (fresh ? ['بيت القطن'] : ['بيت القطن', 'Nile Gadgets', 'عطور الشرق']).map((name, i) => ({
    id: WORKSPACES[i], name, slug: `store-${i + 1}`, role: 'owner', organization_id: ORGANISATION,
    badges: fresh ? { unread: 0, assigned_to_me: 0 } : { unread: [14, 3, 0][i], assigned_to_me: [5, 1, 0][i] },
  }))
  return {
    '/auth/me': () => ({
      // `locale` is the account's language (#89): the app follows it, so each run signs in as someone who reads that language
      user: { id: uuid('user', 1), name: 'Salma Nabil', email: 'owner@example.test', email_verified: state !== 'firstrun', two_factor: false, locale },
      workspaces,
      organizations: [{ id: ORGANISATION, name: 'مجموعة بيت القطن', role: 'owner', workspaces }],
    }),
    // `masked`: someone who sees phones masked (#85) and reads the team settings without changing them
    // `agentown`: an agent, who sees their own performance and none of the other reports or the budget (#143)
    '/workspace/permissions': () => ({ data: { permissions: [...SELLER_PERMS, ...SETTINGS_PERMS, ...BILLING_PERMS, ...CONTACT_PERMS, ...REPORT_PERMS, ...SETTINGS_REFRESH_PERMS, ...INBOX_PERMS, ...ORDER_PERMS].filter((p) => state !== 'masked' || (p !== 'contacts.pii.view' && p !== 'workspace.teams.manage')).filter((p) => state !== 'agentown' || !/^(analytics\.reports|message_costs|profit|couriers\.scorecard|team\.(supervision|quality|targets|commission))\b/.test(p)) } }),
    // every feature on, except in the `featureoff` state (a workspace without Campaigns)
    '/workspace/features': () => ({ data: { features: { inbox: true, branches: true, orders: true, commerce: true, risk: true, campaigns: state !== 'featureoff', billing: true, reports: true, command_bar: true, customer_pages: true, ad_spend: true, supervision: true, commerce_woocommerce: true, commerce_sheets: true, commerce_custom: true, store_pages: true, own_meta_app: true, whatsapp_onboarding: state !== 'walegacy' && !state?.startsWith('oaold'),
      // the confirmation power-ups (WP19): on, so their settings, the call queue and the order's deposit card show
      confirmation_ladder: true, call_queue: true, risk_actions: true, deposits: true, deposit_links: false, order_checks: true, upsell: true,
      // orders and home: the catalogue picker
      chat_commerce: true, retention: true,
      // the inbox (UI refresh): files, payment links, suggestions, other channels with comments, duplicates, profit, couriers, notifications
      media: true, payment_links: true, ai_assist: true, instagram: true, messenger: true, webchat: true, crm: true, profit: true, couriers: true, automations: true, order_exports: true, notifications: state !== 'notifyoff', contacts: true },
      // feature flags v2: what Settings › Features lists
      items: [['campaigns', { can_hide: true }], ['automations', { can_hide: true, new_since: ago(40), seen: false }], ['risk_actions', { can_hide: true }], ['deposits', { can_hide: true, badge: 'beta' }], ['call_queue', { can_hide: true, hidden_for_team: true }], ['reports', { can_hide: true }], ['ai_agent', { can_hide: true, badge: 'pilot', until: ago(-600) }], ['inbox', {}], ['orders', {}],
        ['commerce_woocommerce', { view: 'coming_soon', expected_at: ago(-700) }], ['gulf', { view: 'coming_soon', notify: true }], ['interactive_messages', { view: 'locked', plan: 'pro' }], ['branches', { view: 'locked', plan: 'pro' }]]
        .filter(([f]) => state !== 'featureoff' || f !== 'campaigns')
        .map(([feature, extra]) => ({ feature, view: 'on', badge: null, plan: null, expected_at: null, until: null, new_since: null, seen: true, notify: false, upgrade_requested: false, hidden_for_team: false, can_hide: false, ...extra })) } }),
    // No real-time server here: the app falls back to polling.
    '/realtime/token': () => ({ __status: 404, code: 'not-found', status: 404 }),
  }
}

const staffHandlers = () => ({
  '/admin/me': () => ({ data: { id: uuid('staff', 1), name: 'كريم حسن', email: 'staff@example.test', role: 'owner', permissions: STAFF_PERMS } }),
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
/** Settings and billing (S1 to S33): the answers whose shape matters more than a generated sample. */
const LOCALE_EN = JSON.parse(fs.readFileSync(new URL('../../i18n/locales/en.json', import.meta.url), 'utf8'))
const permissionKeys = (o, p = '') => Object.entries(o).flatMap(([k, v]) => (typeof v === 'string' ? [`${p}${k}`] : permissionKeys(v, `${p}${k}.`)))
function settingsScreens(pathname, method, state) {
  const ok = (data, meta) => ({ status: method === 'POST' ? 201 : 200, body: meta ? { data, meta } : { data } })
  // three stores, one of each kind that has its own page: Shopify, a Google Sheet that is set up, and a custom store
  if (pathname === '/commerce/stores' && method === 'GET') {
    const store = (i, platform, name, shop, over = {}) => ({ id: uuid('store', i), platform, shop_domain: shop, name, account: null, status: 'active', scopes: [], installed_at: ago(900), uninstalled_at: null, last_webhook_at: ago(1), backfill: { status: 'done', since: ago(2400), imported: 1284, skipped: 6, started_at: ago(900), finished_at: ago(899), error: null }, settings: {}, capabilities: ['orders_in', 'status_out', 'backfill'], url: null, health: { last_sync_at: ago(1), last_error: null, last_error_detail: null, last_error_at: null }, counts: { products: 0, customers: 0, open_carts: 0 }, sheet: null, ...over })
    return ok([
      store(1, 'shopify', 'بيت القطن', 'cotton-house.myshopify.com', { settings: { tag_orders: true, write_address: true, cancel_in_store: false, write_fulfillment: false }, capabilities: ['orders_in', 'status_out', 'backfill', 'products', 'customers', 'carts', 'fulfillment_out'], counts: { products: 148, customers: 2310, open_carts: 12 } }),
      store(2, 'sheets', 'طلبات الموقع', 'demo-spreadsheet-id-000000000000000', { account: 'orders@example.test', url: 'https://docs.google.com/spreadsheets/d/demo-spreadsheet-id-000000000000000', settings: { write_orders: true, read_status: true }, capabilities: ['orders_out', 'status_in'], sheet: { spreadsheet_id: 'demo-spreadsheet-id-000000000000000', title: 'طلبات بيت القطن', sheet: 'Orders', language: 'ar', columns: { order_number: 'A', placed_at: 'B', customer_name: 'C', phone: 'D', address: 'E', governorate: 'F', items: 'G', total: 'H', payment: 'I', status: 'J', tracking: 'K' } } }),
      store(3, 'custom', 'متجر الموقع', 'custom-000003', { backfill: { status: 'unsupported', since: null, imported: 0, skipped: 0, started_at: null, finished_at: null, error: null }, capabilities: ['orders_in', 'api_keys', 'webhooks_out'] }),
    ])
  }
  if (pathname === '/notifications/preferences') {
    const row = (event, kind, sound) => ({ event, kind, in_app: true, sound, email: false, push: false })
    return ok({ events: [row('assigned', 'assignment', true), row('mentioned', 'mention', true), row('customer_replied', 'assignment', false), row('order_needs_call', 'order', false), row('delivery_failed', 'order', false), row('deposit_paid', 'order', true), row('order_refused', 'order', false), row('campaign_finished', 'system', false), row('template_approved', 'system', false), row('daily_summary', 'system', false)], channels: ['in_app', 'sound', 'email', 'push'], delivered_channels: ['in_app', 'sound'] })
  }
  if (pathname === '/organization') return ok({ id: ORGANISATION, name: 'مجموعة بيت القطن', role: 'owner', permissions: ['organization.settings.view', 'organization.settings.update', 'organization.workspaces.view', 'organization.workspaces.transfer', 'organization.members.view', 'organization.members.manage', 'organization.workspace_members.manage', 'organization.billing.manage', 'organization.reports.view', 'organization.audit.view'] })
  if (pathname === '/organization/reports/brands') {
    const brand = (i, placed, confirmed, delivered, usd) => ({ workspace_id: WORKSPACES[i], name: ['بيت القطن', 'Nile Gadgets', 'عطور الشرق'][i], stages: { placed }, rates: { confirmed, delivered }, message_costs: { messages: placed * 4, billable: placed * 2, free: placed * 2, cost_micros: usd * 1_000_000 } })
    return ok({ from: '2026-12-08', to: '2026-12-22', timezone: 'Africa/Cairo', brands: [brand(0, 742, 0.78, 0.81, 41), brand(1, 214, 0.71, 0.76, 9.8), brand(2, 96, 0.8, 0.84, 5.2)], totals: { stages: { placed: 1052 }, rates: { confirmed: 0.767, delivered: 0.8 }, message_costs: { cost_micros: 56_000_000 } }, hidden: 0 })
  }
  if (pathname === '/confirmation/settings') {
    return ok({
      enabled: true, number_id: null, template_name: 'order_confirmation_ar', template_language: state === 'wronglanguage' ? 'en' : 'ar', reminder_template_name: state === 'wronglanguage' ? 'order_followup' : null, reminder_after_minutes: 120, max_reminders: 1, escalate_after_minutes: 120,
      confirmed_reply: 'تمام! طلبك اتأكد وهيتشحن خلال يومين.', cancelled_reply: 'تم إلغاء الطلب. لو غيرتي رأيك كلمينا في أي وقت.', change_reply: 'تمام، قوليلي عايزة تغيري إيه؟', address_capture: true, address_template_name: 'order_followup', change_options: true,
      ladder: { quiet_hours: '22:00-09:00', stop_on_reply: true }, risk_actions: { deposit_at: 60, call_at: 80, hold_at: null }, checks: { enabled: true, duplicate_window_hours: 24, duplicate_action: 'call', sms_fallback: false },
      deposits: { mode: 'fixed', value: 20000, methods: ['manual', 'link'], instructions: 'InstaPay: beitelotn@instapay\nابعتي صورة التحويل هنا بعد الدفع.', expiry_hours: 24 },
      upsell: { enabled: true, offers: [{ title: 'إيشارب حرير', sku: 'SCF-01', price: 18000 }, { title: 'تغليف هدية', sku: 'GFT-00', price: 3500 }] }, calls: { retry_minutes: 30, max_attempts: 3, team_id: null },
    })
  }
  if (pathname === '/analytics/confirmation') return ok({ from: '2026-11-24', to: '2026-12-23', timezone: 'Africa/Cairo', totals: { placed: 1212, confirmed: 945, cancelled: 97, open: 170 }, confirmation_rate: 0.907, cancellation_rate: 0.093, time_to_confirm: { median_minutes: 18, p90_minutes: 240, within_hour_share: 0.71 }, by_channel: { whatsapp: 790, agent: 155 }, cancellation_reasons: [{ code: 'changed_mind', count: 41 }, { code: 'unreachable', count: 32 }, { code: 'duplicate', count: 24 }], daily: [] })
  if (pathname === '/risk/settings') {
    const weights = { baseline: 10, first_order: 10, refused_before: 25, cancelled_before: 10, unreachable_before: 10, delivered_before: -5, high_value: 15, address_incomplete: 15, address_flagged: 10, late_night: 5 }
    return ok({ threshold: 60, weights: { ...weights, baseline: 15, cancelled_before: 12 }, defaults: { threshold: 70, weights } })
  }
  if (/^\/orders\/[^/]+\/risk$/.test(pathname)) {
    const reason = (code, points, ar, en) => ({ code, points, params: {}, text: { ar, en } })
    const reasons = [reason('refused_before', 50, 'رفض طلبين قبل كده', 'Refused 2 orders before'), reason('baseline', 15, 'نقطة البداية', 'Starting point'), reason('cancelled_before', 12, 'لغى طلب قبل كده', 'Cancelled 1 order before'), reason('delivered_before', -5, 'استلم طلب قبل كده', 'Received 1 order before')]
    return ok({ score: 72, threshold: 60, flagged: true, top: reasons.filter((r) => r.code !== 'baseline').slice(0, 3), reasons, model: 'rules-v1', scored_at: ago(3) })
  }
  if (pathname === '/addresses/governorates') return ok(GOVERNORATES)
  // S22: product costs and profit; S23 to S25: the inbox tools and fields; S27: privacy; S28: developers
  if (pathname === '/profit/settings') return ok({ currency: 'EGP', shipping_cost: 5500, return_cost: 4000, cod_fee_bps: 100, cod_fee_fixed: 500, payment_fee_bps: 275, include_message_costs: true })
  if (pathname === '/profit/product-costs' && method === 'GET') {
    const cost = (i, sku, amount, from, note, source = 'manual') => ({ id: uuid('cost', i), sku, cost: amount * 100, currency: 'EGP', effective_from: from, note, source, created_at: ago(200) })
    return ok([cost(1, 'LIN-DRS-BG', 698, '2026-12-01', 'سعر المورد الجديد'), cost(2, 'LIN-DRS-BG', 640, '2026-10-01', null, 'csv'), cost(3, 'WOL-COT-CM', 1150, '2026-10-01', null, 'csv'), cost(4, 'SLK-SCF-01', 70, '2026-10-01', null, 'csv'), cost(5, 'KNT-SWT-GR', 310, '2030-01-01', 'من السنة الجديدة')], { per_page: 20, next_cursor: 'more', prev_cursor: null })
  }
  if (pathname === '/profit/fx-rates') return ok([{ currency: 'USD', effective_from: '2026-12-01', rate: '50.000000', rate_micros: 50_000_000 }, { currency: 'USD', effective_from: '2026-10-01', rate: '49.200000', rate_micros: 49_200_000 }, { currency: 'SAR', effective_from: '2026-10-01', rate: '13.300000', rate_micros: 13_300_000 }], { currency: 'EGP' })
  if (pathname === '/profit/ad-accounts' && method === 'GET') return ok([{ id: uuid('ads', 1), platform: 'meta', external_id: 'act_0000000000', name: 'بيت القطن', currency: 'USD', status: 'active', has_refresh_token: false, token_expires_at: null, last_synced_at: ago(4), last_error: null, last_error_at: null, created_at: ago(900) }, { id: uuid('ads', 2), platform: 'tiktok', external_id: '0000000', name: 'TikTok', currency: 'EGP', status: 'error', has_refresh_token: false, token_expires_at: null, last_synced_at: ago(200), last_error: 'token-invalid', last_error_at: ago(150), created_at: ago(900) }])
  if (/^\/profit\/orders\//.test(pathname)) return ok({ order_id: pathname.split('/')[3], day: '2026-12-18', status: 'delivered', outcome: 'delivered', currency: 'EGP', revenue: 125000, product_cost: 69800, shipping_cost: 5500, return_cost: 0, cod_fee: 1750, payment_fee: 0, message_cost: 1200, ad_cost: 15000, profit: 31750, estimated: false, costed: true, missing: [], attribution: null, computed_at: ago(5) })
  if (pathname === '/analytics/digest') return ok({ enabled: true, default: false, hour: 8, timezone: 'Africa/Cairo', frequency: 'daily' })
  if (pathname === '/compliance/requests' && method === 'GET') {
    const request = (i, kind, state, result, extra) => ({ id: uuid('privacy', i), kind, origin: 'shopify', origin_ref: 'beit.myshopify.com', status: state, result, export_available: false, export_expires_at: null, created_at: ago(i * 60), completed_at: state === 'done' ? ago(i * 59) : null, requested_by: null, verification_method: null, due_at: null, overdue: false, ...extra })
    return ok([request(1, 'data_request', 'done', { orders: 4, contacts: 1 }, { export_available: true, export_expires_at: ago(-600) }), request(2, 'customer_erase', 'pending', { orders: 2, contacts: 1 }, { origin: 'direct', origin_ref: null, requested_by: uuid('user', 1), due_at: ago(-500) }), request(3, 'data_request', 'done', { orders: 1, contacts: 1 }), request(4, 'shop_redact', 'failed', { orders: 88, contacts: 85 })], { overdue: 0 })
  }
  if (pathname === '/compliance/retention') return ok({ conversations_days: 730, media_days: 365, logs_days: 90, limits: { min_days: { conversations: 30, media: 7, logs: 7 }, max_days: 3650 }, never_purged: ['orders'], updated_at: ago(300), last_run_at: ago(9), last_result: {} })
  if (pathname === '/workspace/support-access' && method === 'GET') return ok({ active: null, history: [{ id: uuid('access', 1), mode: 'view', granted_by: 'منى أحمد', granted_at: ago(330), expires_at: ago(306), revoked_at: null }, { id: uuid('access', 2), mode: 'act', granted_by: 'منى أحمد', granted_at: ago(1200), expires_at: ago(1199), revoked_at: ago(1199.5) }] })
  if (pathname === '/developer/catalog') return ok({ scopes: ['contacts:read', 'contacts:write', 'contacts.pii', 'messages:read', 'messages:write', 'orders:read', 'orders:write', 'reports:read'].map((scope) => ({ scope, needs_permission: 'x', allowed: scope !== 'contacts.pii' })), events: ['order.created', 'order.updated', 'order.status_changed', 'order.address_fixed', 'order.delivery_changed', 'conversation.opened', 'conversation.closed', 'message.received', 'contact.created', 'contact.updated'] })
  if (pathname === '/developer/keys' && method === 'GET') {
    const key = (i, name, mode, scopes, n, state, extra) => ({ id: uuid('key', i), name, prefix: `trk_${mode === 'live' ? 'dev' : 'test'}_8f2k${i}`, mode, scopes, ip_allowlist: null, rate_limit_per_minute: null, monthly_quota: null, requests_this_month: n, created_at: ago(2000), last_used_at: ago(i), expires_at: null, revoked_at: null, status: state, ...extra })
    return ok([key(1, 'صفحة الدفع', 'live', ['orders:write', 'orders:read', 'contacts:read', 'messages:write'], 18420, 'active', { monthly_quota: 100000 }), key(2, 'Zapier', 'live', ['contacts:read', 'orders:read'], 2104, 'rotating', { expires_at: ago(-20) }), key(3, 'تجارب', 'test', ['orders:write', 'orders:read'], 310, 'active'), key(4, 'ERP قديم', 'live', ['orders:read'], 0, 'expired', { expires_at: ago(500) })])
  }
  if (pathname === '/developer/webhooks' && method === 'GET') {
    const hook = (i, url, events, extra) => ({ id: uuid('hook', i), url, events, description: null, source: 'app', active: true, consecutive_failures: 0, failing_since: null, disabled_at: null, disabled_reason: null, last_delivery_at: ago(i), created_at: ago(2000), ...extra })
    return ok([hook(1, 'https://shop.beit.example.test/hooks/trik', ['order.created', 'order.updated', 'order.status_changed', 'order.address_fixed', 'order.delivery_changed'], { description: 'تحديثات الطلبات للمتجر' }), hook(2, 'https://hooks.zapier.example.test/catch/000/abc', ['contact.created'], { source: 'hook' }), hook(3, 'https://erp.beit.example.test/trik', ['order.status_changed'], { active: false, consecutive_failures: 40, disabled_reason: 'failing', disabled_at: ago(80) })])
  }
  if (/^\/developer\/webhooks\/[^/]+\/deliveries$/.test(pathname)) {
    const sent = (i, event, state, code, extra) => ({ id: uuid('delivery', i), subscription_id: uuid('hook', 1), event, event_id: uuid('event', i), status: state, attempts: 1, next_attempt_at: null, response_status: code, response_excerpt: null, error: null, duration_ms: 182, created_at: ago(i), delivered_at: ago(i), ...extra })
    return ok([sent(1, 'order.status_changed', 'delivered', 200), sent(2, 'order.created', 'delivered', 200), sent(3, 'order.address_fixed', 'pending', null, { error: 'timeout', next_attempt_at: ago(-0.3) }), sent(20, 'order.delivery_changed', 'failed', 500)], { per_page: 10, next_cursor: 'more', prev_cursor: null })
  }
  if (pathname === '/developer/usage') {
    const months = ['2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12']
    const of = (i, name, counts) => counts.flatMap((requests, m) => (requests === null ? [] : [{ key_id: uuid('key', i), name, prefix: null, month: months[m], requests }]))
    return ok([...of(1, 'صفحة الدفع', [null, null, 4210, 21880, 24301, 18420]), ...of(2, 'Zapier', [null, null, null, 1204, 2950, 2104]), ...of(4, 'ERP قديم', [3120, 3340, 3010, 12, 0, 0])])
  }
  // S18: the gateway, the links' settings; S19: discounts and stock alerts; S20: the agent
  if (pathname === '/payments/accounts' && method === 'GET') {
    return ok([{ id: uuid('gateway', 1), provider: 'paymob', name: 'Paymob', label: 'بيت القطن', status: 'active', is_default: true, last_error: null, webhook_url: 'https://api.example.test/hooks/payments/paymob/p_41c', capabilities: ['refunds', 'partial_refunds'], created_at: ago(1900), updated_at: ago(20) }],
      { gateways: [{ key: 'paymob', name: 'Paymob', capabilities: ['refunds', 'partial_refunds'], credentials: ['secret_key', 'public_key', 'integration_id', 'hmac_secret'] }, { key: 'fake', name: 'Test gateway', capabilities: ['refunds'], credentials: ['api_key'] }] })
  }
  if (pathname === '/payments/settings') return ok({ prepaid: { enabled: true, on_confirm: true, discount_type: 'percent', discount_value: 500 }, link_hours: 24, language: 'ar' })
  if (pathname === '/selling/discounts' && method === 'GET') {
    const off = (i, name, code, kind, value, extra) => ({ id: uuid('discount', i), name, code, kind, value, max_discount: null, min_subtotal: 0, usage_limit: null, per_customer_limit: null, used_count: 0, automatic: code === null, starts_at: null, ends_at: null, active: true, archived: false, created_at: ago(900), updated_at: ago(90), ...extra })
    return ok([off(1, 'خصم الترحيب', 'WELCOME10', 'percent', 10, { max_discount: 15000, min_subtotal: 50000, usage_limit: 1000, per_customer_limit: 1, used_count: 318 }), off(2, 'شحن الشتا', null, 'free_shipping', 0, { min_subtotal: 150000, used_count: 204, starts_at: '2026-12-01T00:00:00Z', ends_at: '2026-12-31T21:59:59Z' }), off(3, 'VIP 15', 'VIP15', 'percent', 15, { usage_limit: 200, per_customer_limit: 2, used_count: 41 }), off(4, 'عرض العيد', 'EID50', 'fixed', 5000, { min_subtotal: 40000, usage_limit: 1000, per_customer_limit: 1, used_count: 612, ends_at: '2026-06-30T20:59:59Z' }), off(5, 'رأس السنة', 'NY2027', 'percent', 20, { max_discount: 30000, min_subtotal: 80000, usage_limit: 500, per_customer_limit: 1, starts_at: '2030-12-31T22:00:00Z' })], { per_page: 100, next_cursor: null, prev_cursor: null })
  }
  if (pathname === '/selling/stock-alerts') {
    const alert = (i, status, source, h) => ({ id: uuid('alert', i), product_id: uuid('product', Math.min(i, 2)), variant_id: 'v1', contact_id: uuid('contact', i), status, consent_source: source, consented_at: ago(h), recorded_by: null, expires_at: ago(-400), notified_at: status === 'notified' ? ago(60) : null, outcome: null, created_at: ago(h) })
    return ok([alert(1, 'waiting', 'customer_tap', 3), alert(2, 'waiting', 'agent', 90), alert(3, 'notified', 'customer_tap', 260)], { per_page: 10, next_cursor: 'more', prev_cursor: null })
  }
  if (/^\/catalog\/products\/[^/]+$/.test(pathname) && method === 'GET') return ok({ id: pathname.split('/')[3], source: 'store', title: 'فستان كتان', status: 'active', price: 125000, currency: 'EGP', stock: 0, in_stock: false, variants: [{ id: 'v1', title: 'بيج · S', sku: 'LIN-01', price: 125000, stock: 0 }], editable: false, created_at: ago(900), updated_at: ago(90) })
  if (pathname === '/ai/settings') {
    return ok({ agent_enabled: true, brand_name: 'بيت القطن', tone: 'friendly', greeting: { ar: 'أهلا بيكي في بيت القطن! أنا المساعد الآلي، أقدر أساعدك في إيه؟', en: 'Hi, welcome to Beit El Otn! I am the shop assistant. How can I help?' }, handoff_message: { ar: 'هحولك دلوقتي لزميلتي تساعدك.', en: 'I am passing you to a teammate who can help.' }, reply_language: 'match', dialect: 'egyptian', instructions: 'خلي الرد قصير. التوصيل في القاهرة من يوم ليومين. ماتوعدش بخصم.', escalation_topics: ['استرجاع', 'شكوى', 'جملة', 'مقاس غلط'], allowed_actions: ['order_status', 'products', 'confirm_order'], use_catalog: true, handoff_team_id: null, max_turns: 8, monthly_budget_micros: 20_000_000 })
  }
  if (pathname === '/ai/usage') {
    const used = (feature, calls, usd, seconds = 0) => ({ feature, calls, input_tokens: calls * 900, output_tokens: calls * 120, audio_seconds: seconds, cost_micros: usd * 1_000_000 })
    return ok({ month: '2026-12', budget_micros: 20_000_000, spent_micros: 12_400_000, remaining_micros: 7_600_000, budget_reached: false, by_feature: [used('agent', 4212, 9.1), used('assist', 1830, 1.7), used('summary', 612, 0.6), used('transcribe', 208, 0.7, 8460), used('translate', 96, 0.1), used('knowledge', 47, 0.2)] })
  }
  if (pathname === '/ai/knowledge' && method === 'GET') {
    const source = (i, kind, title, extra) => ({ id: uuid('source', i), kind, title, url: null, question: null, answer: null, status: 'ready', error: null, chunk_count: 1, created_at: ago(900), refreshed_at: ago(i * 40), ...extra })
    return ok([source(1, 'url', 'الشحن والمرتجعات', { url: 'https://beit.example.test/shipping', chunk_count: 14 }), source(2, 'document', 'دليل المقاسات.csv', { chunk_count: 32 }), source(3, 'faq', 'بتوصلوا بره مصر؟', { question: 'بتوصلوا بره مصر؟', answer: 'لسه. بنوصل لكل محافظات مصر.' }), source(4, 'answer', 'الكتان شفاف؟', { question: 'الكتان شفاف؟', answer: 'لأ، مبطن بالكامل.' }), source(5, 'url', 'كتالوج الشتا', { url: 'https://beit.example.test/lookbook.pdf', status: 'failed', error: 'not-text', chunk_count: 0 })], { per_page: 100, next_cursor: null, prev_cursor: null })
  }
  if (pathname === '/ai/knowledge/search') return { status: 200, body: { data: [{ id: uuid('piece', 1), source_id: uuid('source', 1), kind: 'url', title: 'الشحن والمرتجعات', content: 'التوصيل للمعادي خلال يوم إلى يومين. الاسترجاع خلال 14 يوم من الاستلام.', score: 0.71 }] } }
  if (pathname === '/ai/results') return ok({ from: '2026-11-24', to: '2026-12-23', conversations: 1406, resolved: 884, resolution_rate: 0.63, replies: 4212, handoffs: 522, handoff_reasons: [{ reason: 'asked_for_person', count: 201 }, { reason: 'escalation_topic', count: 148 }, { reason: 'no_answer', count: 96 }, { reason: 'other', count: 77 }], orders_created: 0, orders_confirmed: 311, orders_cancelled: 0, orders_edited: 12, reviews: { approved: 198, corrected: 31, rejected: 11, rated_up: 0, rated_down: 0 }, cost_micros: 9_100_000, minutes_saved: 2820 })
  if (pathname === '/ai/answers') return ok([1, 2, 3].map((i) => ({ id: uuid('answer', i), conversation_id: FIRST_ID, inbound_message_id: uuid('message', i), message_id: uuid('message', 9 + i), customer_text: ['الفستان الكتان بيتغسل إزاي؟', 'بتوصلوا المعادي في قد إيه؟', 'فيه مقاس L؟'][i - 1], reply: ['يتغسل على البارد ومن غير نشافة.', 'التوصيل للمعادي خلال يوم إلى يومين.', 'أيوه، متوفر باللون البيج.'][i - 1], language: 'ar', outcome: 'replied', review_status: 'pending', created_at: ago(i) })), { per_page: 20, next_cursor: null, prev_cursor: null })
  // S16, S17: rates, courier accounts, the scorecard and the settlements
  if (pathname === '/selling/shipping-rates' && method === 'GET') {
    const rate = (i, governorate, district, name, fee, kg, free, min, max, active = true) => ({ id: uuid('rate', i), governorate, district, name, base_fee: fee * 100, included_grams: 1000, per_kg_fee: kg * 100, free_over: free && free * 100, min_days: min, max_days: max, active, created_at: ago(900), updated_at: ago(400) })
    return ok([rate(1, 'C', null, 'القاهرة والجيزة', 55, 10, 1500, 1, 2), rate(2, 'C', 'C.maadi', 'المعادي في نفس اليوم', 40, 10, 1000, 0, 1), rate(3, 'GZ', null, 'القاهرة والجيزة', 55, 10, 1500, 1, 2), rate(4, 'ALX', null, 'إسكندرية', 65, 12, 2000, 2, 3), rate(5, 'DK', null, 'الدلتا', 70, 12, null, 2, 4), rate(6, 'ASN', null, 'الصعيد', 95, 15, null, 4, 6, false), rate(7, null, null, 'باقي مصر', 80, 15, null, 3, 5)], { per_page: 100, next_cursor: null, prev_cursor: null })
  }
  if (pathname === '/selling/shipping/quote') return ok({ quoted: true, fee: 0, rate_id: uuid('rate', 2), min_days: 0, max_days: 1, free: true, weight_grams: 1800, district: 'C.maadi' })
  if (pathname === '/selling/settings') return ok({ receipts_enabled: true, language: 'ar', default_weight_grams: 500, back_in_stock_template: 'order_followup', back_in_stock_template_language: 'ar', stock_alert_days: 30, checkout_links_enabled: true })
  if (pathname === '/couriers/accounts' && method === 'GET') {
    const account = (i, provider, name, label, extra) => ({ id: uuid('courier', i), provider, name, label, status: 'active', is_default: i === 1, last_error: null, webhook_url: `https://api.example.test/hooks/couriers/${provider}/c_8f2k${i}`, capabilities: ['labels', 'polling'], created_at: ago(1900), updated_at: ago(20), ...extra })
    const providers = [['bosta', 'Bosta', ['api_key', 'business_location_id']], ['mylerz', 'Mylerz', ['api_key']], ['fake', 'Fake courier', ['api_key']]].map(([key, name, credentials]) => ({ key, name, credentials, capabilities: ['labels', 'polling'] }))
    return ok([account(1, 'bosta', 'Bosta', 'مخزن القاهرة', { capabilities: ['labels', 'bulk_labels', 'polling', 'reschedule', 'settlements'] }), account(2, 'mylerz', 'Mylerz', 'إسكندرية والدلتا', { last_error: 'unauthorized' })], { providers })
  }
  if (pathname === '/couriers/scorecard') {
    const row = (provider, governorate, shipments, rate, days, attempts, cash, fee, score) => ({ provider, governorate, area: null, shipments, in_transit: 12, delivered: Math.round(shipments * rate), refused: Math.round(shipments * (1 - rate)), delivery_rate: rate, refusal_rate: 1 - rate, avg_days_to_deliver: days, avg_attempts: attempts, avg_settlement_days: cash, cod_collected: shipments * 95000, fees: shipments * fee * 100, score })
    return ok([row('bosta', 'C', 884, 0.91, 1.4, 1.2, 6, 52, 88), row('bosta', 'GZ', 412, 0.88, 1.8, 1.3, 6, 52, 82), row('bosta', 'ALX', 316, 0.84, 2.6, 1.5, 7, 60, 71), row('mylerz', 'ALX', 228, 0.9, 2.1, 1.2, 9, 58, 84), row('mylerz', 'DK', 176, 0.79, 3.4, 1.7, 9, 64, 58)], { from: '2026-09-25', to: '2026-12-23', suggestions: { decided: 2016, overridden: 142, override_rate: 0.07 } })
  }
  if (pathname === '/couriers/settlements' && method === 'GET') {
    const paid = (i, provider, reference, on, source, lines, miss, cash, fees) => ({ id: uuid('settlement', i), account_id: uuid('courier', provider === 'bosta' ? 1 : 2), provider, reference, source, settled_on: on, lines, matched: lines - miss, unmatched: Array.from({ length: miss }, (_, n) => `7748120${n}`), cod_collected: cash * 100, fees: fees * 100, net: (cash - fees) * 100, currency: 'EGP', created_at: ago(80) })
    return ok([paid(1, 'bosta', 'BST-1220', '2026-12-20', 'api', 312, 0, 298450, 16224), paid(2, 'bosta', 'BST-1213', '2026-12-13', 'api', 288, 3, 271900, 14976), paid(3, 'mylerz', 'MYL-1211', '2026-12-11', 'csv', 96, 0, 88300, 5568)], { per_page: 10, next_cursor: null, prev_cursor: null })
  }
  if (pathname === '/workspace/permissions/catalog') {
    const by = {}
    for (const key of permissionKeys(LOCALE_EN.perms)) (by[key.split('.')[0]] ??= []).push({ key, description: key })
    return ok(Object.entries(by).map(([module, permissions]) => ({ module, permissions })))
  }
  return null
}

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
  return body
}

// ---------- billing (#147–#153, #292, #371) ----------
const days = (n) => new Date(Date.now() + n * 86_400_000).toISOString()
const PLAN = (key, name, ar, monthly, included, overage, seats, numbers, broadcasts) => ({ key, name, names: { ar, en: name }, currency: 'EGP', monthly_price: monthly, annual_price: Math.floor((monthly * 12 * 85) / 100), annual_discount_percent: 15, included_orders: included, overage_price: overage, seats, numbers, daily_broadcast_limit: broadcasts })
const PLANS = [PLAN('starter', 'Starter', 'البداية', 49900, 300, 150, 1, 1, 10000), PLAN('growth', 'Growth', 'النمو', 149900, 1500, 100, 5, 2, 50000), PLAN('pro', 'Pro', 'المحترفين', 399900, 5000, 75, 50, 5, 250000)]
const CONTACT = { email: 'accounts@example.test', company_name: 'بيت القطن للتجارة', tax_id: '100-200-300', address: 'المعادي، القاهرة', updated_at: ago(300) }
const invoice = (i, over = {}) => {
  const plan = 149900
  const extra = [0, 4200, 0, 11800][i % 4]
  const subtotal = plan + extra
  return {
    id: i === 0 ? FIRST_ID : uuid('invoice', i), number: `TRK-2026-${String(412 - i * 37).padStart(6, '0')}`, kind: 'subscription', status: 'paid', currency: 'EGP', plan: 'growth', interval: 'month',
    period: { start: days(-30 * (i + 1) - 14), end: days(-30 * i - 14) },
    lines: [{ type: 'plan', description: 'Growth plan (monthly)', quantity: 1, unit_amount: plan, amount: plan }, ...(extra ? [{ type: 'overage', description: 'Orders over the bundle', quantity: extra / 100, unit_amount: 100, amount: extra }] : [])],
    subtotal, discount: 0, tax_rate_basis_points: 0, tax: 0, total: subtotal, credit_applied: i === 1 ? 20000 : 0, amount_due: 0, billing_contact: CONTACT,
    issued_at: days(-30 * i - 14), due_at: days(-30 * i - 7), paid_at: days(-30 * i - 14), voided_at: null, ...over,
  }
}
const OPEN_INVOICE = invoice(0, { status: 'open', amount_due: 149900, paid_at: null, issued_at: days(-9), due_at: days(-2), period: { start: days(-9), end: days(21) } })

/** The subscription per state: `trial` (day 8 of 14), `pastdue` (limited, an invoice to pay), `cancelling`; otherwise active on Growth. */
function subscription(state) {
  const base = {
    status: 'active', plan: PLANS[1], interval: 'month', plan_chosen: true, access: { state: 'full', reason: null, grace_ends_at: null }, trial: null,
    period: { start: days(-14), end: days(16) }, term_ends_at: days(16), cancel_at_period_end: false, cancelled_at: null, ended_at: null, past_due_since: null,
    pending_change: null, coupon: { code: 'PARTNER20', kind: 'percent', value: 20, invoices_left: 2 }, credit_balance: 25000, open_invoice: null,
    payment_method: { id: uuid('method', 1), gateway: 'paymob', brand: 'Visa', last4: '4242', expires: '08/28' },
    overage: { mode: 'allow', cap: null }, currency: 'EGP', renewal_note: null,
  }
  if (state === 'trial' || state === 'empty' || state === 'firstrun') return { ...base, status: 'trialing', plan_chosen: false, trial: { ends_at: days(6), included_orders: 100, days_left: 6 }, period: { start: days(-8), end: days(6) }, term_ends_at: days(6), coupon: null, credit_balance: 0, payment_method: null }
  if (state === 'pastdue') return { ...base, status: 'past_due', access: { state: 'limited', reason: 'payment_overdue', grace_ends_at: null }, past_due_since: days(-9), coupon: null, credit_balance: 0, open_invoice: { id: OPEN_INVOICE.id, number: OPEN_INVOICE.number, amount_due: OPEN_INVOICE.amount_due, due_at: OPEN_INVOICE.due_at } }
  if (state === 'cancelling') return { ...base, cancel_at_period_end: true, cancelled_at: ago(30), pending_change: null, coupon: null }
  return { ...base, pending_change: { plan: 'starter', interval: 'month', at: days(16) } }
}

function usage(state) {
  const trial = state === 'trial' || state === 'empty' || state === 'firstrun'
  const span = trial ? 8 : 14
  const by_day = Array.from({ length: span }, (_, i) => ({ date: days(i - span + 1).slice(0, 10), orders: trial ? [3, 5, 2, 8, 6, 9, 4, 7][i] : [62, 71, 48, 95, 80, 12, 66, 74, 91, 58, 103, 77, 20, 69][i] }))
  const used = by_day.reduce((n, d) => n + d.orders, 0)
  const included = trial ? 100 : 1500
  const forecast = Math.round((used / span) * (trial ? 14 : 30))
  const over = Math.max(0, used - included)
  return { period: { start: days(-span), end: days(trial ? 6 : 16) }, trial, included, used, remaining: Math.max(0, included - used), forecast, overage_orders: over, overage_price: 100, overage_amount: over * 100, forecast_overage_amount: trial ? 0 : Math.max(0, forecast - included) * 100, currency: 'EGP', timezone: 'Africa/Cairo', by_day, overage: { mode: 'allow', cap: null, confirmations_stopped: false, held_back: 0 } }
}

const INVOICE_HTML = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Invoice</title><style>body{font:14px system-ui;margin:32px;color:#14121F}table{width:100%;border-collapse:collapse;margin-top:24px}td,th{padding:8px 0;border-bottom:1px solid #E5E7EB;text-align:start}</style></head><body><h1>Invoice TRK-2026-000412</h1><p>Trik · Billed to: Beit El Otn Trading</p><table><tr><th>Item</th><th>Amount</th></tr><tr><td>Growth plan (monthly)</td><td>EGP 1,499</td></tr><tr><th>Total</th><th>EGP 1,499</th></tr></table></body></html>'

// ---- growth: the shared feature pages (W60 locked, W61 just turned on, M9 states) ----
// `featurelocked` (an owner on Starter, Campaigns in Growth), `featuremember` (the same for someone who cannot change
// the plan), `featuresoon` (Campaigns announced) and `featurenew` (Automations turned on two hours ago).
const FEATURE_STATES = ['featurelocked', 'featuremember', 'featuresoon', 'featurenew']
const FEATURE_ITEM = (feature, view, over = {}) => ({ feature, view, badge: null, plan: null, expected_at: null, until: null, new_since: null, seen: true, notify: false, upgrade_requested: false, hidden_for_team: false, can_hide: false, ...over })
function featureStates(pathname, state, hand) {
  if (!FEATURE_STATES.includes(state)) return null
  if (pathname === '/workspace/features') {
    const { features } = hand[pathname]().data
    if (state === 'featurenew') return { data: { features: { ...features, automations: true }, items: [FEATURE_ITEM('automations', 'on', { new_since: ago(2), seen: false }), FEATURE_ITEM('deposits', 'on', { new_since: ago(72) }), FEATURE_ITEM('call_queue', 'on', { new_since: ago(220) })] } }
    const item = state === 'featuresoon' ? FEATURE_ITEM('campaigns', 'coming_soon', { expected_at: days(27) }) : FEATURE_ITEM('campaigns', 'locked', { plan: 'growth' })
    return { data: { features: { ...features, campaigns: false }, items: [item] } }
  }
  // a member, not the owner: "Ask the owner to upgrade" is theirs
  if (state === 'featuremember' && pathname === '/auth/me') { const me = hand[pathname](); return { ...me, workspaces: me.workspaces.map((w) => ({ ...w, role: 'agent' })) } }
  if (state === 'featuremember' && pathname === '/workspace/permissions') return { data: { permissions: hand[pathname]().data.permissions.filter((p) => !p.startsWith('billing.')) } }
  if (state === 'featuremember' && pathname === '/workspace/members') return { data: [{ id: uuid('member', 0), user_id: uuid('user_id', 9), name: 'ليلى حسن', email: 'owner@example.test', role: 'owner' }], meta: { next_cursor: null } }
  if (state === 'featurelocked' && pathname === '/billing/offer') return { data: PLANS, meta: { currency: 'EGP', workspace_billing_currency: 'EGP' } }
  if (state === 'featurelocked' && pathname === '/billing/subscription') return { data: { ...subscription('data'), plan: PLANS[0], pending_change: null } }
  return null
}

// ---- growth: campaigns that tell one story (W30 to W33) ----
const CAMPAIGN_SEGMENTS = [['اشتروا في آخر 90 يوم', 4820], ['VIP · 3 أوردرات أو أكتر', 860], ['سألوا عن الكتان', 1310]].map(([name, count], i) => ({
  id: uuid('segment', i), name, description: null, definition: { match: 'all', rules: [{ field: 'orders.count', op: 'gte', value: 1 }] }, count, counted_at: ago(5), created_by: null, created_at: ago(900), updated_at: ago(90),
}))
const CAMPAIGN = (i, name, status, category, count, stats, over = {}) => ({
  id: i === 0 ? FIRST_ID : uuid('campaign', i), name, status, number_id: WA_NUMBER(0), template: { name: ['winter_offer_ar', 'shipping_delay_ar'][category === 'utility' ? 1 : 0], language: 'ar', category, components: category === 'utility' ? [{ type: 'body', parameters: [{ type: 'text', text: 'منى' }] }] : [] },
  audience: { purpose: category, count, segment_id: i % 4 === 3 || category === 'utility' ? null : CAMPAIGN_SEGMENTS[i % 3].id }, schedule_at: null, deferred_for_quiet_hours: false, deferred_for_daily_limit: false, parts: null, failure: null,
  stats: stats && { total: count, queued: stats[0], sent: 20, delivered: 400, read: stats[3], failed: stats[4], cancelled: 0, reached: { sent: stats[1], delivered: stats[2], read: stats[3] }, updated_at: ago(0.02) },
  scheduled_at: null, started_at: stats ? ago(30 + i * 40) : null, completed_at: status === 'completed' ? ago(29 + i * 40) : null, cancelled_at: null, failed_at: null, created_by: uuid('user_id', 0), created_at: ago(60 + i * 40), updated_at: ago(50 + i * 40), tracked_links: [], ...over,
})
const CAMPAIGNS = () => [
  CAMPAIGN(0, 'رجع المخزون: فساتين الكتان', 'sending', 'marketing', 1310, [810, 500, 486, 301, 14], { parts: { current: 1, total: 3, remaining_recipients: 810, next_at: days(1), remaining_cancelled_at: null, skipped_recipients: 0 } }),
  CAMPAIGN(1, 'كولكشن الشتا', 'completed', 'marketing', 4820, [0, 4806, 4790, 3540, 14]),
  CAMPAIGN(2, 'عرض آخر السنة: دخول بدري لأحسن العملاء قبل ما العرض يفتح للكل', 'scheduled', 'marketing', null, null, { schedule_at: days(3), scheduled_at: ago(4) }),
  CAMPAIGN(3, 'تأخير الشحن في إسكندرية', 'completed', 'utility', 2930, [0, 2925, 2921, 2570, 5]),
  CAMPAIGN(4, 'عرض العيد', 'draft', 'marketing', null, null),
  CAMPAIGN(5, 'عرض المدارس', 'failed', 'marketing', null, null, { failure: { code: 'template-not-approved', detail: '' }, failed_at: ago(200) }),
]
const AUTOMATION_FLOW = {
  trigger: { type: 'order_created' }, conditions: [{ field: 'order.payment', op: 'eq', value: 'cod' }], settings: { purpose: 'utility' },
  steps: [
    { id: 'thanks', type: 'send_template', template: { name: 'winter_offer_ar', language: 'ar', params: [] } },
    { id: 'big', type: 'branch', condition: { field: 'order.total', op: 'gte', value: 150000 }, then: 'tag', else: 'hello' },
    { id: 'tag', type: 'tag', tag_id: uuid('tag', 3), action: 'add', next: 'wait' },
    { id: 'hello', type: 'send_text', text: { ar: 'أهلاً {{contact.first_name}}، طلبك رقم {{order.number}} وصلنا وبنجهزه.', en: 'Hi {{contact.first_name}}, we got your order {{order.number}}.' }, next: 'wait' },
    { id: 'wait', type: 'wait', minutes: 240 },
    { id: 'person', type: 'handoff', team_id: uuid('team', 0), note: 'العميل لسه مردش' },
  ],
}
const AUTOMATIONS = () => [
  ['تأكيد الأوردر', 'active', 'order_created', 7, false, 'confirmation_follow_up', 61, null], ['تحديثات الشحن', 'active', 'order_shipped', 2, false, 'shipping_updates', 43, null],
  ['استرجاع السلة المتسابة', 'active', 'cart_abandoned', 3, true, 'abandoned_cart', 12, { code: 'template-not-approved', at: ago(9) }], ['متابعة فشل التوصيل', 'active', 'order_delivery_failed', 1, false, null, 4, null],
  ['طلب تقييم', 'paused', 'order_delivered', 2, false, 'review_request', 0, null], ['رجّعهم تاني', 'draft', 'customer_inactive', null, true, null, 0, null],
].map(([name, status, trigger, published_version, draft_changed, recipe_key, live_runs, last_error], i) => ({
  id: i === 0 ? FIRST_ID : uuid('automation', i), name, description: null, status, trigger, priority: (i + 1) * 10, published_version, draft_changed, recipe_key, live_runs, last_error, created_at: ago(900), updated_at: ago(20 + i),
}))
const RECIPES = [
  ['confirmation_follow_up', 'orders', 'شكر بعد تأكيد الطلب', 'Thank-you after confirmation', 'رسالة شكر للعميل أول ما يأكد طلبه، فيها رقم الطلب.', 'Thanks the customer as soon as they confirm, with the order number.', 'order_confirmed', []],
  ['abandoned_cart', 'marketing', 'تذكير السلة المتروكة', 'Abandoned cart reminder', 'بعد ساعة من ترك السلة: تذكير برابط إكمال الطلب، ويقف لو العميل طلب.', 'One hour after a cart is left: a reminder with its link; stops if the customer orders.', 'cart_abandoned', ['abandoned_cart']],
  ['shipping_updates', 'orders', 'تحديث الشحن', 'Shipping update', 'لما الطلب يتشحن: رسالة برقم الطلب ورابط التتبع.', 'When an order ships: a message with the order number and the tracking link.', 'order_shipped', ['shipping_picked_up']],
  ['review_request', 'orders', 'طلب تقييم', 'Review request', 'بعد التسليم بـ ٣ أيام: نسأل العميل عن رأيه.', 'Three days after delivery: ask the customer what they thought.', 'order_delivered', ['review_request']],
  ['welcome', 'conversations', 'رسالة ترحيب', 'Welcome message', 'أول رسالة من عميل جديد: ترحيب وسؤال إزاي نساعده.', "A new customer's first message: a welcome and how we can help.", 'message_received', []],
  ['faq_price', 'faq', 'سؤال: السعر', 'FAQ: price', 'لما العميل يسأل عن السعر: رد جاهز.', 'A customer asks the price: a ready answer.', 'keyword', []],
].map(([key, category, ar, en, dar, den, trigger, templates]) => ({ key, category, name: { ar, en }, description: { ar: dar, en: den }, trigger, templates }))
const RUNS = () => [
  ['منى عادل', 'waiting', 'wait', 3, 2.2, null, null], ['عمر خالد', 'running', 'hello', 2, 2.4, null, null], ['طارق منصور', 'completed', null, 5, 4, null, null], ['هدى نبيل', 'exited', 'person', 5, 20, 'handoff', null],
  ['سلمى رضا', 'failed', 'thanks', 1, 26, null, { code: 'template-not-approved', detail: '' }],
].map(([name, status, current_step, steps_taken, hours, exit_reason, error], i) => ({
  id: uuid('run', i), automation_id: FIRST_ID, version_id: uuid('version', 0), contact: { id: uuid('contact', i), name, phone: `2010555512${i}0` }, trigger: 'order_created', context: { order_id: FIRST_ID, conversation_id: FIRST_ID }, status, current_step,
  next_at: status === 'waiting' ? days(0.08) : null, exit_reason, error, steps_taken, started_at: ago(hours), finished_at: status === 'waiting' || status === 'running' ? null : ago(hours - 1),
}))
const VERSIONS = () => [7, 6, 5, 4, 3, 2, 1].map((version, i) => ({ id: uuid('version', i), version, trigger: 'order_created', published_by: uuid('user_id', i % 2), published_at: ago(100 + i * 200), definition: AUTOMATION_FLOW }))
function automationsPack(pathname, method, state, url) {
  if (!pathname.startsWith('/automations')) return null
  const blank = state === 'empty' || state === 'firstrun' || state === 'featurenew'
  const ok = (data, meta, status = 200) => ({ status, body: { data, ...(meta ? { meta } : {}) } })
  const pages = { per_page: 100, next_cursor: null, prev_cursor: null }
  if (pathname === '/automations/recipes') return ok(RECIPES)
  if (pathname === '/automations/summary') return ok(blank ? [] : AUTOMATIONS().slice(0, 5).map((a, i) => { const runs = [1284, 1071, 186, 129, 0][i]; return { automation_id: a.id, runs, completed: Math.round(runs * [0.91, 0.96, 0.94, 0.97, 0][i]), failed: [22, 0, 3, 0, 0][i], messages: [1680, 1071, 159, 129, 0][i], cost_micros: USD([6.05, 3.86, 0.57, 0.46, 0][i]), cost_egp: egp(USD([6.05, 3.86, 0.57, 0.46, 0][i])) } }), { days: 30, since: ago(720) })
  if (pathname === '/automations') return method === 'GET' ? ok(blank || new URL(url).searchParams.get('status') === 'archived' ? [] : AUTOMATIONS(), pages) : ok({ ...AUTOMATIONS()[5], definition: {} }, null, 201)
  if (pathname.endsWith('/install')) return ok({ ...AUTOMATIONS()[5], definition: AUTOMATION_FLOW }, null, 201)
  if (pathname.endsWith('/runs')) { const want = new URL(url).searchParams.get('status'); return ok(blank ? [] : RUNS().filter((r) => !want || r.status === want), { ...pages, per_page: 25 }) }
  if (/\/runs\/[^/]+$/.test(pathname)) {
    const run = RUNS().find((r) => pathname.endsWith(r.id)) ?? RUNS()[0]
    const steps = [['thanks', 'send_template', 'done', null, null, 3600], ['big', 'branch', 'done', null, { result: false, next: 'hello' }, null], ['hello', 'send_text', 'skipped', 'window-closed', null, null], ['wait', 'wait', 'waiting', null, null, null]]
    return ok({ ...run, steps: steps.map(([step_id, type, status, code, outcome, cost], i) => ({ step_id, type, status, code, outcome, message_id: cost ? uuid('message', i) : null, cost_micros: cost, at: ago(2.2 - i * 0.1) })), cost_micros: 3600, cost_egp: egp(3600) })
  }
  if (pathname.endsWith('/versions')) return ok(blank ? [] : VERSIONS())
  if (pathname.endsWith('/stats')) return ok({ runs: { running: 9, waiting: 52, completed: 1163, exited: 38, failed: 22 }, exits: { handoff: 38 }, steps: AUTOMATION_FLOW.steps.map((x, i) => { const reached = [1284, 1262, 402, 860, 1240, 38][i]; return { step_id: x.id, type: x.type, reached, done: reached - 30, skipped: i === 3 ? 27 : 0, failed: i === 0 ? 22 : 0, waiting: i === 4 ? 52 : 0, codes: i === 3 ? { 'window-closed': 27 } : i === 0 ? { 'template-not-approved': 22 } : {}, cost_micros: i === 0 ? USD(6.05) : 0 } }), cost_micros: USD(6.05), cost_egp: egp(USD(6.05)) })
  if (pathname.endsWith('/test')) {
    return ok({ entered: true, blocked: false, conditions: [{ condition: AUTOMATION_FLOW.conditions[0], holds: true }], cost_micros: 3600, cost_egp: egp(3600), steps: [
      { step_id: 'thanks', type: 'send_template', would: 'send', detail: {}, cost_micros: 3600 }, { step_id: 'big', type: 'branch', would: 'branch', detail: { result: false, next: 'hello' } }, { step_id: 'hello', type: 'send_text', would: 'skipped', code: 'window-closed', detail: {} },
      { step_id: 'wait', type: 'wait', would: 'wait', detail: { minutes: 240 } }, { step_id: 'person', type: 'handoff', would: 'handoff', detail: {} } ] })
  }
  // the builder: the first one is published; the draft one is still being made
  const a = AUTOMATIONS().find((x) => pathname.includes(x.id)) ?? AUTOMATIONS()[0]
  return ok({ ...a, definition: a.status === 'draft' ? { trigger: { type: 'customer_inactive', days: 60 }, steps: [{ id: 'hi', type: 'send_text', text: { ar: '', en: '' } }] } : AUTOMATION_FLOW, ...(pathname.endsWith('/pause') ? { status: 'paused' } : {}) })
}
function growthPack(pathname, method, state, at, url) {
  const automations = automationsPack(pathname, method, state, url)
  if (automations) return automations
  const blank = state === 'empty' || state === 'firstrun'
  const ok = (data, meta, status = 200) => ({ status, body: { data, ...(meta ? { meta } : {}) } })
  if (pathname === '/crm/segments' && !new URL(at).pathname.startsWith('/contacts')) return ok(blank ? [] : CAMPAIGN_SEGMENTS)
  if (blank && ['/commerce/stores', '/payments/accounts', '/couriers/accounts'].includes(pathname) && method === 'GET') return ok([])
  if (/^\/workspace\/features\/[^/]+\/(seen|notify|upgrade-request)$/.test(pathname)) return ok(FEATURE_ITEM(pathname.split('/')[3], 'locked', { plan: 'growth', notify: true, upgrade_requested: true }))
  if (pathname === '/contacts/consent/summary') {
    return ok({
      total_contacts: blank ? 0 : 9400, purposes: [{ purpose: 'marketing', granted: blank ? 0 : 4120, revoked: blank ? 0 : 212, unknown: blank ? 0 : 5068 }, { purpose: 'utility', granted: 0, revoked: blank ? 0 : 212, unknown: blank ? 0 : 9188 }],
      recent: blank ? [] : [['منى عادل', 'revoked', 'stop_word', 2], ['عمر خالد', 'granted', 'manual', 26], ['سارة محمود', 'granted', 'csv_import', 110], ['طارق منصور', 'revoked', 'manual', 140]].map(([name, status, source, hours], i) => ({
        id: uuid('consent', i), channel: 'whatsapp', purpose: 'marketing', status, source, attested: status === 'granted', actor_id: null, created_at: ago(hours), contact: { id: uuid('contact', i), name, phone: `2010555512${i}0` },
      })),
    })
  }
  if (pathname === '/contacts/consent/imports') return ok({ rows: 1240, accepted: 1198, granted: 1046, already_granted: 118, opted_out: 34, duplicates: 22, rejected: 20, errors: [{ line: 14, value: '0100-abc', reason: 'invalid-phone' }, { line: 88, value: '', reason: 'missing-phone' }] })
  // the guided setup's first confirmed order: the history the API really writes, most of it not told there
  if (/^\/orders\/[^/]+\/timeline$/.test(pathname) && at.includes('/setup')) return ok([['created', 26, { source: 'shopify' }], ['risk_flagged', 26, { score: 12 }], ['confirmation_sent', 25.9, { attempt: 1 }], ['status_changed', 25.8, { from: 'new', to: 'confirming' }], ['confirmation_reply', 25.5, { action: 'confirm' }], ['status_changed', 25.5, { from: 'confirming', to: 'confirmed', channel: 'whatsapp' }], ['store_updated', 25.4, { store: 'shopify' }]].map(([type, hours, data]) => ({ type, at: ago(hours), actor_id: null, data })))
  if (/^\/campaigns\/[^/]+\/failures$/.test(pathname)) return ok([['not_on_whatsapp', 8], ['marketing_limit', 4], ['template', 2]].map(([cause, count]) => ({ cause, count, codes: [{ code: '131026', count }] })), { failed: 14 })
  if (pathname === '/campaigns' && method === 'GET' && state !== 'parts') return ok(blank ? [] : CAMPAIGNS(), { per_page: 25, next_cursor: null, prev_cursor: null })
  // the wizard resumes a draft; the campaign's own page shows one that is going out in parts
  if (/^\/campaigns(\/[^/]+)?$/.test(pathname) && state !== 'parts') return ok(method !== 'GET' || at.includes('/campaigns/new') ? CAMPAIGNS()[4] : CAMPAIGNS()[0], null, method === 'POST' ? 201 : 200)
  return null
}

/** Billing answers that tell one story per state. Null: not a billing route (the contract's generated answer is used). */
function sellerBilling(pathname, method, state) {
  const trial = state === 'trial' || state === 'empty' || state === 'firstrun'
  const invoices = trial ? [] : state === 'pastdue' ? [OPEN_INVOICE, invoice(1), invoice(2)] : [invoice(0), invoice(1), invoice(2), invoice(3)]
  if (method !== 'GET') return null
  if (pathname === '/billing/subscription') return { data: subscription(state) }
  if (pathname === '/billing/plans' || pathname === '/billing/offer') return { data: PLANS, meta: { currency: 'EGP', trial: { days: 14, plan: 'growth', included_orders: 100 }, vat: { enabled: false, rate_basis_points: 1400 } } }
  if (pathname === '/billing/usage') return { data: usage(state) }
  if (pathname === '/billing/invoices') return { data: invoices, meta: { next_cursor: null } }
  if (/^\/(organization\/)?billing\/invoices\/[^/]+\/html$/.test(pathname)) return { __html: INVOICE_HTML }
  if (/^\/billing\/invoices\/[^/]+$/.test(pathname)) return { data: invoices[0] ?? invoice(0) }
  if (pathname === '/billing/payment-methods') return { data: [] }
  // back from a checkout: decided by the gateway, whatever the address says
  if (/^\/billing\/payments\/[^/]+$/.test(pathname)) return { data: { id: pathname.split('/').at(-1), status: state === 'paying' ? 'pending' : state === 'payfailed' ? 'failed' : 'paid', method: 'checkout', amount: 149900, currency: 'EGP', invoice_id: uuid('invoice', 0), invoice_status: state === 'data' ? 'paid' : 'open', failure_code: null, created_at: ago(0.1), completed_at: state === 'data' ? ago(0.01) : null } }
  if (pathname === '/billing/exports') {
    return { data: trial ? [] : [
      { id: uuid('export', 1), status: 'running', size: null, counts: null, error: null, created_at: ago(0.05), ready_at: null, expires_at: null },
      { id: FIRST_ID, status: 'ready', size: 13_002_342, counts: { orders: 18240, order_items: 26110, contacts: 9120, conversations: 7400, messages: 96000, campaigns: 14 }, error: null, created_at: ago(20), ready_at: ago(19.8), expires_at: days(2) },
      { id: uuid('export', 3), status: 'expired', size: null, counts: null, error: null, created_at: ago(400), ready_at: ago(399), expires_at: ago(328) },
    ] }
  }
  if (pathname === '/organization/billing') {
    return { data: { contact: CONTACT, workspaces: [
      { workspace: { id: WORKSPACES[0], name: 'بيت القطن' }, status: 'active', plan: 'Growth', interval: 'month', access: 'full', period: { start: days(-14), end: days(16) }, usage: { used: 926, included: 1500 }, amount_due: 0, currency: 'EGP' },
      { workspace: { id: WORKSPACES[1], name: 'Nile Gadgets' }, status: 'past_due', plan: 'Starter', interval: 'month', access: 'limited', period: { start: days(-20), end: days(10) }, usage: { used: 341, included: 300 }, amount_due: 56050, currency: 'EGP' },
      { workspace: { id: WORKSPACES[2], name: 'عطور الشرق' }, status: null, plan: null, interval: null, access: 'full', period: null, usage: null, amount_due: 0, currency: 'EGP' },
    ] } }
  }
  if (pathname === '/organization/billing/invoices') return { data: [{ ...OPEN_INVOICE, id: uuid('invoice', 9), plan: 'starter', amount_due: 56050, total: 56050, subtotal: 56050, lines: [{ type: 'plan', description: 'Starter plan (monthly)', quantity: 1, unit_amount: 49900, amount: 49900 }, { type: 'overage', description: 'Orders over the bundle', quantity: 41, unit_amount: 150, amount: 6150 }], workspace: { id: WORKSPACES[1], name: 'Nile Gadgets' } }, ...[invoice(0), invoice(1), invoice(2)].map((inv) => ({ ...inv, workspace: { id: WORKSPACES[0], name: 'بيت القطن' } }))], meta: { next_before: null } }
  return null
}

/** HQ: one workspace's billing (a trial reopened once, credit granted and partly used) and the codes. */
function staffBilling(pathname, method) {
  if (method !== 'GET') return null
  if (/^\/admin\/workspaces\/[^/]+\/billing$/.test(pathname)) {
    return { data: {
      subscription: subscription('pastdue'), usage: { period: { start: days(-14), end: days(16) }, used: 926, included: 1500 },
      invoices: [OPEN_INVOICE, invoice(1), invoice(2)],
      payments: [
        { id: uuid('payment', 1), invoice_id: OPEN_INVOICE.id, gateway: 'paymob', method: 'saved', status: 'failed', amount: 149900, currency: 'EGP', failure_code: 'card_declined', created_at: ago(26), completed_at: ago(26) },
        { id: uuid('payment', 2), invoice_id: uuid('invoice', 1), gateway: 'paymob', method: 'checkout', status: 'paid', amount: 134100, currency: 'EGP', failure_code: null, created_at: ago(1056), completed_at: ago(1056) },
      ],
      payment_methods: 1,
      credit: { balance: 5000, entries: [
        { id: uuid('credit', 1), amount: 25000, reason: 'تعويض عن تأخير ربط الرقم (تذكرة 1042)', invoice_id: null, created_by: 'finance@example.test', created_at: ago(1100) },
        { id: uuid('credit', 2), amount: -20000, reason: 'Applied to invoice TRK-2026-000375', invoice_id: uuid('invoice', 1), created_by: null, created_at: ago(1056) },
      ] },
    } }
  }
  if (pathname === '/billing/plans' || pathname === '/billing/offer') return sellerBilling(pathname, method, 'data')
  if (pathname === '/admin/billing/plans') {
    return { data: PLANS.map((p, i) => ({ ...p, active: i < 2, sort_order: (i + 1) * 10, version: [3, 1, 2][i], updated_at: ago(900 * (i + 1)), updated_by: i === 1 ? null : { id: uuid('staff', 1), email: 'owner@example.test' } })) }
  }
  if (pathname === '/admin/billing/coupons') {
    const coupon = (i, over) => ({ id: uuid('coupon', i), code: 'PARTNER20', kind: 'percent', value: 20, duration: 'repeating', duration_months: 3, plans: null, partner: null, expires_at: null, max_uses: null, used_count: 0, active: true, created_at: ago(200 * i), ...over })
    return { data: [
      coupon(1, { partner: 'Bosta partners', max_uses: 200, used_count: 37, expires_at: days(60) }),
      coupon(2, { code: 'RAMADAN-27', kind: 'fixed', value: 30000, duration: 'once', plans: ['growth', 'pro'], used_count: 112 }),
      coupon(3, { code: 'PILOT_FREE', value: 100, duration: 'forever', max_uses: 10, used_count: 10, partner: 'Pilot sellers' }),
      coupon(4, { code: 'LAUNCH50', value: 50, duration: 'once', active: false, used_count: 8 }),
    ] }
  }
  return null
}

/** Realism on top of the generated bodies: rates that look like rates, a chat that reads like one. */
function polish(pathname, body, state, url = '', at = '') {
  if (!body || typeof body !== 'object') return body
  settingsPack(pathname, body, state)
  if (pathname === '/announcements' && Array.isArray(body.data)) body.data = body.data.slice(0, 1)
  // campaigns: sent in one go, unless the run shows one over the daily limit (part 1 sent, the rest tomorrow)
  if (/^\/campaigns(\/[^/]+)?$/.test(pathname)) {
    const list = Array.isArray(body.data) ? body.data : body.data ? [body.data] : []
    list.forEach((c, i) => {
      if (!c || typeof c !== 'object' || !('status' in c)) return
      c.deferred_for_daily_limit = false
      c.parts = null
      if (state === 'parts' && i === 0) {
        Object.assign(c, { status: 'sending', completed_at: null, cancelled_at: null, failed_at: null, failure: null, parts: { current: 1, total: 2, remaining_recipients: 3_420, next_at: days(1), remaining_cancelled_at: null } })
        if (c.stats) Object.assign(c.stats, { total: 10_000, queued: 1_250, sent: 8_750, delivered: 8_100, read: 5_200, failed: 0, cancelled: 0 })
      }
    })
  }
  // a number's templates, as the campaign wizard reads them: two a campaign can send, so the wizard can be walked to its review step
  // (the settings pages read the shop's own ones below)
  if (/^\/whatsapp\/numbers\/[^/]+\/templates$/.test(pathname) && !/\/settings/.test(at)) {
    body.data = [
      { id: uuid('tpl', 0), name: 'winter_offer_ar', language: 'ar', status: 'APPROVED', category: 'MARKETING', components: [{ type: 'BODY', text: 'عروض الشتاء وصلت! خصم 20% على كل أطقم الملايات لحد يوم الجمعة.' }, { type: 'FOOTER', text: 'للإلغاء ابعت: إلغاء' }] },
      { id: uuid('tpl', 1), name: 'shipping_delay_ar', language: 'ar', status: 'APPROVED', category: 'UTILITY', components: [{ type: 'BODY', text: 'أهلاً {{1}}، طلبك هيتأخر يوم واحد بسبب ضغط الشحن. شكراً لصبرك.' }] },
    ]
  }
  if (/^\/campaigns\/[^/]+$/.test(pathname) && body.data?.template) Object.assign(body.data.template, { name: 'winter_offer_ar', language: 'ar', category: 'marketing', values: [] })
  // the campaign preview: what it would cost, and (in `budgetstop`) the budget that refuses it (#125, #136)
  if (/^\/campaigns\/[^/]+\/preview$/.test(pathname) && body.data) {
    body.data.cost_estimate = COST_ESTIMATE(state)
    body.data.audience_count = 1250
    // what goes today, tomorrow and how long it takes, saying the same thing as the count
    if (state !== 'parts') Object.assign(body.data, { estimated_seconds: 840, purpose: 'marketing', deferred_for_quiet_hours: false, quiet_hours: { applies: true, start: '22:00', end: '08:00', timezone: 'Africa/Cairo' }, split: { parts: 1, first_part: 1250, per_day: 2000, last_part: 1250, first_part_at: ago(0), next_part_at: null, last_part_at: ago(0) }, daily_cap: { cap: 2000, used: 40, remaining: 1960, fits: true, source: 'meta_tier', plan: null, timezone: 'Africa/Cairo', resets_at: days(0.5) } })
    body.data.problems = state === 'budgetstop' ? ['message-budget-reached'] : []
  }
  if (pathname.startsWith('/analytics')) {
    walk(body, (o, k, v) => {
      if (k === 'rates' && v) Object.keys(v).forEach((name, i) => { v[name] = pick([0.71, 0.12, 0.09, 0.64, 0.18], i) })
      if (k === 'change' && v && typeof v === 'object') Object.keys(v).forEach((name, i) => { if (typeof v[name] === 'number') v[name] = pick([13.4, -6.2, -4.1], i) })
    })
  }
  if (/^\/inbox\/conversations(\/[^/]+(\/(read|snooze|unsnooze))?)?$/.test(pathname)) {
    const closed = state.startsWith('closed')
    walk(body, (o, k, v) => {
      if (k === 'window' && v) Object.assign(v, closed ? { open: false, closes_at: null, free_until: null, entry: null, free_reply: false, free_reason: null } : { open: true, closes_at: new Date(Date.now() + 20 * 3_600_000).toISOString(), free_until: null, entry: null, free_reply: true, free_reason: 'free_tier' })
    })
  }
  // one conversation keeps the id it was asked by
  const one = pathname.match(/^\/inbox\/conversations\/([^/]+)(?:\/(?:read|snooze))?$/)
  if (one && body.data?.id) body.data.id = one[1]
  if (/\/messages$/.test(pathname) && Array.isArray(body.data)) {
    body.data = TEXTS.map((text, i) => ({ id: `m${i}`, direction: i % 2 ? 'out' : 'in', type: 'text', status: i % 2 ? pick(['read', 'delivered', 'sent'], i) : 'received', created_at: ago(6 - i * 0.8), content: { text: i === 1 ? 'أهلاً بيك في بيت القطن! وصلتنا رسالتك وهنرد عليك في أقرب وقت.' : text }, automatic: i === 1 }))
    // internal notes between the messages: a teammate's with a mention, and one of the signed-in person's own (editable)
    if (state !== 'empty') Object.assign(body, chatActivity(body.data))
    body.notes = state === 'empty' ? [] : [
      NOTE(1, 1.6, uuid('user', 1), 'كلمت شركة الشحن: الأوردر هيتسلم بكرة قبل الضهر.', [], true),
      NOTE(0, 3.9, member(2), '@كريم حسن العميلة طلبت تغيير العنوان، راجع قبل ما نشحن <b>مهم</b>', [member(1)]),
    ]
  }
  if (/^\/inbox\/conversations(\/[^/]+(\/(read|snooze|unsnooze))?)?$/.test(pathname) && state !== 'empty') {
    // tags, priority and one snoozed conversation: what the list and the chat header show
    let n = 0
    walk(body, (o, k, v) => {
      if (k !== 'tags' || !Array.isArray(v) || !('priority' in o)) return
      const i = n++
      o.tags = [[TAGS[0], TAGS[3]], [], [TAGS[4]], [TAGS[2], TAGS[1], TAGS[5]], [], [TAGS[6]], []][i % 7]
      o.priority = ['high', 'none', 'none', 'urgent', 'low', 'none', 'none'][i % 7]
      o.snoozed_until = i % 7 === 2 ? new Date(Date.now() + 26 * 3_600_000).toISOString() : null
      o.snoozed_by = i % 7 === 2 ? uuid('user', 1) : null
      if (i % 7 === 0) o.assignee_id = member(2)
      if (o.contact) Object.assign(o.contact, { blocked: state === 'blocked', flags: i % 7 === 3 ? o.contact.flags ?? [] : [] })
      o.status = 'open'
      o.number_id = WA_NUMBER(i % 5 === 4 ? 2 : i % 2)
      // teams, the response target (one overdue, one due soon) and an automatic last message
      o.team_id = [TEAMS[1].id, TEAMS[0].id, null, TEAMS[0].id, null, TEAMS[2].id, null][i % 7]
      o.assignment_source = i % 7 === 0 ? 'person' : 'auto'
      o.response = i % 7 === 0 ? { awaiting_since: ago(1.4), due_at: ago(0.9), overdue: true, breached_at: ago(0.9) } : i % 7 === 5 ? { awaiting_since: ago(0.1), due_at: new Date(Date.now() + 8 * 60_000).toISOString(), overdue: false, breached_at: null } : { awaiting_since: null, due_at: null, overdue: false, breached_at: null }
      if (o.last_message) o.last_message.automatic = i % 7 === 4
      // the customer's open order on the row (W1): one of each story, one customer without an order
      o.order = ROW_ORDERS[i % ROW_ORDERS.length]
      if (i % 7 === 4 && o.last_message) Object.assign(o.last_message, { direction: 'out', preview: 'أهلاً بيك في بيت القطن! وصلتنا رسالتك.' })
      // only a search says where it matched (#548): a message (its words around the match), else the name
      const q = pathname === '/inbox/conversations' && url ? new URL(url).searchParams.get('q') : null
      if (!q) delete o.match
      else if (i % 3 === 1) o.match = { in: 'message', message_id: uuid('message', i), at: ago(30 + i), snippet: pick([{ before: '…الأوردر باسم ', text: q, after: ' والعنوان اتغيّر، ممكن تأكدوا قبل الشحن؟…' }, { before: 'أنا ', text: q, after: '، طلبت امبارح ومحدش كلمني' }], i) }
      else o.match = { in: 'contact' }
    })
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
  // phones as someone without `contacts.pii.view` gets them (#85)
  if (state === 'masked') walk(body, (o, k, v) => { if ((k === 'phone' || k === 'contact_phone' || k === 'customer_phone') && typeof v === 'string' && /^\+?\d{8,}$/.test(v)) o[k] = `+${v.replace(/\D/g, '').slice(0, 4)}••••${v.slice(-4)}` })
  body = orderOps(pathname, body, state)
  if (/\/templates$/.test(pathname) && Array.isArray(body.data)) {
    body.data.forEach((t, i) => {
      t.status = pick(['approved', 'approved', 'pending', 'rejected'], i); t.name = pick(['order_confirmation_ar', 'order_followup', 'summer_sale', 'draft_offer'], i)
      if (pathname.startsWith('/whatsapp/numbers/')) Object.assign(t, { language: 'ar', components: [{ type: 'BODY', text: 'أهلا {{1}}، استلمنا طلبك رقم {{2}}. الإجمالي {{3}}، الدفع عند الاستلام.', example: { body_text: [['منى', '1048', '1,250 جنيه']] } }, { type: 'BUTTONS', buttons: ['تأكيد', 'تغيير حاجة', 'إلغاء'].map((text) => ({ type: 'QUICK_REPLY', text })) }] })
    })
  }
  return body
}

// ---- access: sign-in, support, and the pages a shop's customer opens (A1 to A16, C1 to C3, C7, C8) ----
/** A payment link's secret, one per state it can be in (`open…`, `paid…`), and an order-tracking token. */
export const PAY = (status) => status.padEnd(40, '0')
export const TRACK = (at) => at.padEnd(59, '0')
const ACCESS_TOKEN = 'Demo'.padEnd(48, '7')
const TICKET = (i, number, subject, status, hours) => ({ id: i === 0 ? FIRST_ID : uuid('ticket', i), number, subject, status, priority: 'normal', channel: 'app', workspace_id: WORKSPACES[i === 3 ? 1 : 0], created_at: ago(hours + 2), updated_at: ago(hours) })
const TICKETS = () => [
  TICKET(0, 2291, 'العملاء مش بتوصلهم رسالة التأكيد', 'waiting', 1), TICKET(1, 2289, 'Agent can’t sign in after the invitation', 'open', 24), TICKET(2, 2240, 'الرسايل اتأخرت يوم 9 ديسمبر', 'solved', 340),
  TICKET(3, 2198, 'ينفع فاتورة واحدة في الشهر وعليها الرقم الضريبي؟ عندنا أكتر من مساحة عمل ومحتاجين نجمعهم كلهم في فاتورة واحدة', 'solved', 600), TICKET(4, 2104, 'أوردرات Shopify بتوصل متأخر', 'closed', 1000),
]
const TICKET_EVENTS = (origin) => [
  { id: uuid('tev', 0), kind: 'message', author_type: 'seller', author: null, body: 'من يوم الحد وعملاء كتير بيقولوا إن رسالة التأكيد ماوصلتهمش، فالطلبات واقفة في «مستني التأكيد» وبنكلمهم واحد واحد.\nمفيش حاجة اتغيرت عندنا. ممكن تشوفوا؟', at: ago(3) },
  { id: uuid('tev', 1), kind: 'message', author_type: 'staff', author: 'أميرة', body: 'أهلًا، لقيت السبب: WhatsApp نزّل جودة الخط الرئيسي بعد آخر حملة، وبيأخر بعض الرسايل لكام يوم.', at: ago(2.7) },
  { id: uuid('tev', 2), kind: 'message', author_type: 'staff', author: 'أميرة', body: `محتاجة أشوف مساحة العمل ساعة واحدة: ${origin}/settings/team?workspace=${WORKSPACES[0]}&support_request=${ACCESS_TOKEN}`, at: ago(1) },
]
const PAYMENT = (status) => ({
  status: status === 'late' ? 'open' : status, store: 'بيت القطن', order_number: '1048', purpose: status === 'cancelled' ? 'order' : 'deposit', amount: 20_000, discount: 0, currency: 'EGP', order_total: 125_000, remaining_on_delivery: status === 'cancelled' ? 0 : 105_000,
  expires_at: status === 'expired' || status === 'late' ? ago(30) : days(1), paid_at: status === 'paid' || status === 'refunded' ? ago(1) : null, paid_amount: status === 'paid' || status === 'refunded' ? 20_000 : null, checkout_url: status === 'open' ? 'https://pay.example.test/checkout/demo' : null,
})
const TRACKING_PAGE = (at) => {
  const steps = ['placed', 'confirmed', 'shipped', 'out_for_delivery', 'delivered'].map((key, i) => ({ key, at: i <= ['placed', 'confirmed', 'shipped', 'out', 'delivered'].indexOf(at) ? ago(90 - i * 20) : null }))
  return {
    number: '1041', status: 'shipped', store: 'بيت القطن', delivery_status: null, courier: at === 'placed' ? null : 'Bosta', tracking_number: at === 'placed' ? null : 'BST48210937', tracking_url: at === 'placed' ? null : 'https://track.example.test/BST48210937', total: 89_000, remaining_on_delivery: at === 'cancelled' || at === 'delivered' ? 0 : 69_000, currency: 'EGP', payment_method: 'cod',
    items: [{ title: 'قميص قطن', variant: 'أبيض · L', quantity: 2 }], placed_at: ago(90), delivered_at: null, steps: at === 'cancelled' ? [steps[0], { key: 'cancelled', at: ago(70) }].map((s) => ({ ...s, at: s.at ?? ago(90) })) : steps, whatsapp_url: 'https://wa.me/201055501234?text=1041',
  }
}
function accessPack(pathname, method, state, origin) {
  const ok = (data, status = 200) => ({ status, body: { data } })
  if (state === 'guest' && pathname === '/auth/login') return { status: 200, body: { challenge: 'demo-challenge' } }
  if (state === 'guest' && pathname === '/auth/forgot-password') return { status: 200, body: { message: 'sent' } }
  if (/^\/invitations\/[^/]+$/.test(pathname)) return ok({ workspace: { name: 'بيت القطن' }, inviter: { name: 'ليلى حسن' }, email: 'hana@example.test', role: 'agent', custom_role: null, status: 'pending', expires_at: days(5) })
  if (pathname === '/status') return ok({ updated_at: ago(0), overall: 'operational', components: [], incidents: [] })
  if (pathname.startsWith('/whats-new')) {
    const entry = (i, kind, version, ar, en, link, unread) => ({ id: uuid('whatsnew', i), kind, version, title: { ar: ar[0], en: en[0] }, body: { ar: ar[1], en: en[1] }, link, published_at: ago(40 + i * 90), unread: unread && method === 'GET' })
    const data = state === 'empty' ? [] : [
      entry(0, 'new', '1.8.0', ['العربون بلينك دفع', 'اطلب عربون من عميل خطره عالي من الشات أو من صفحة الطلب.'], ['Deposits by payment link', 'Ask a risky customer for a deposit from the chat or the order page.'], '/orders', true),
      entry(1, 'improved', '1.8.0', ['خطر الرفض بقى عارف منطقة شركة الشحن', 'الدرجة بقت بتبص على توصيل كل شركة شحن في منطقة العميل.'], ['Refusal risk knows the courier’s area', 'The score now looks at how each courier delivers in the customer’s area.'], null, true),
      entry(2, 'fixed', '1.7.1', ['طلبات Shopify المتأخرة', 'الطلبات اللي اتأخرت وصلت كلها.'], ['Late Shopify orders', 'The orders that were late have all arrived.'], null, false),
    ]
    return { status: 200, body: { data, meta: { unread: data.filter((e) => e.unread).length, seen_at: ago(200) } } }
  }
  const pay = /^\/pay\/([a-z]+)0+$/.exec(pathname)?.[1]
  if (pay) return pay === 'missing' ? { status: 404, body: { code: 'not-found', status: 404 } } : ok(PAYMENT(pay))
  const track = /^\/track\/([a-z]+)0+$/.exec(pathname)?.[1]
  if (track) return ok(TRACKING_PAGE(track))
  if (pathname === '/support/tickets' && method === 'GET') return ok(state === 'empty' ? [] : TICKETS())
  if (/^\/support\/tickets\/[^/]+(\/messages)?$/.test(pathname)) {
    const { ...ticket } = TICKETS()[state === 'ticketclosed' ? 4 : 0]
    return state === 'ticketmissing' ? { status: 404, body: { code: 'not-found', status: 404 } } : ok({ ...ticket, events: TICKET_EVENTS(origin) })
  }
  if (/^\/workspace\/support-access\/requests\//.test(pathname)) return ok({ mode: 'act', duration: '1h', message: 'عشان أحل الطلب #2291', requested_by: 'أميرة', expires_at: days(2) })
  if (pathname === '/workspace/support-access' && method === 'GET') return ok({ active: null, history: [] })
  return null
}

// ---------- orders and home (W2 to W9, C6): one shop's day, the same orders on every screen ----------
const ORDER_PERMS = ['couriers.shipments.create', 'couriers.settings.view', 'couriers.returns.request', 'couriers.returns.manage', 'profit.finance.read', 'commerce.catalog.view', 'confirmation.calls.work', 'payments.deposits.record', 'payments.deposits.waive', 'confirmation.holds.release', 'risk.settings.manage', 'inbox.conversations.view', 'workspace.members.view', 'orders.orders.export', 'orders.orders.confirm', 'contacts.contacts.view']
const EGP = (pounds) => ({ amount: pounds * 100, currency: 'EGP' })
const AREAS = [['C', 'المعادي', 'شارع 9'], ['GZ', 'الدقي', 'شارع التحرير'], ['ALX', 'سموحة', 'شارع فوزي معاذ'], ['DK', 'المنصورة', 'شارع الجمهورية'], ['C', 'مدينة نصر', 'شارع عباس العقاد'], ['GZ', '6 أكتوبر', 'المحور المركزي']]
// [status, stage, risk, waiting hours, extras]
const DAY_ORDERS = [
  ['awaiting_deposit', 'awaiting_customer', 72, 0.2, { deposit: { status: 'requested', due: EGP(200), paid: null }, change: true }],
  ['confirming', 'needs_call', 81, 7.2, { hold: { since: ago(7), reason: 'risk_hold' }, needs_call: { since: ago(7), reason: 'risk_hold' } }],
  ['confirming', 'new', 18, 0.1, {}],
  ['confirming', 'needs_call', 58, 2.7, { needs_call: { since: ago(2.7), reason: 'no_reply' } }],
  ['awaiting_deposit', 'awaiting_customer', 41, 2.1, { deposit: { status: 'paid', due: EGP(150), paid: EGP(150) } }],
  ['new', 'new', 30, 0.9, { fix: true }],
  ['new', 'new', 23, 0.6, { checks: ['duplicate_phone'] }],
  ['confirmed', 'confirmed', 12, 0, {}],
  ['ready_to_ship', 'confirmed', 35, 0, { delivery: { courier: 'Bosta', tracking_number: 'BST48210962', tracking_url: null, status: null, status_at: null } }],
  ['shipped', 'confirmed', 22, 0, { delivery: { courier: 'Bosta', tracking_number: 'BST48210963', tracking_url: null, status: 'out_for_delivery', status_at: ago(3) } }],
  ['delivered', 'confirmed', 9, 0, { delivery: { courier: 'Mylerz', tracking_number: 'MYL-7702-19', tracking_url: null, status: 'delivered', status_at: ago(20) }, delivered_at: ago(20) }],
  ['returned', 'confirmed', 66, 0, { delivery: { courier: 'Mylerz', tracking_number: 'MYL-7702-08', tracking_url: null, status: 'returned', status_at: ago(40) } }],
  ['cancelled', 'cancelled', 88, 0, {}],
]
function dayOrder(i) {
  const [status, stage, risk_score, waited, x] = DAY_ORDERS[i % DAY_ORDERS.length]
  const [governorate, area, street] = pick(AREAS, i)
  const price = 420 + ((i * 137) % 9) * 85
  const id = uuid('id', i)
  const confidence = x.fix ? 42 : 88
  return {
    id, number: `#${1041 + i}`, source: pick(['shopify', 'chat', 'easyorders'], i), status, stage, risk_score, waiting_seconds: Math.round(waited * 3600),
    next_action: x.fix ? 'fix_address' : status === 'awaiting_deposit' ? 'resend_deposit_link' : ['new', 'confirming'].includes(status) ? 'confirm' : null,
    contact_id: uuid('contact', i), customer: { name: i === 6 ? 'Mohamed Hassan El-Sayed Mostafa Ibrahim' : pick(NAMES, i), phone: `2010${String(12345678 + i * 1111111).slice(0, 8)}` },
    payment_method: i % 5 === 2 ? 'prepaid' : 'cod', subtotal: EGP(price), shipping: EGP(60), discount: EGP(0), total: EGP(price + 60), cod_amount: EGP(i % 5 === 2 ? 0 : price + 60),
    items: [{ title: pick(PRODUCTS, i), variant: pick(['أبيض · L', 'بيج · M', null], i), sku: `SKU-${100 + i}`, quantity: 1, unit_price: EGP(price), total: EGP(price) }],
    address: { raw: `${street} ${area} جنب المسجد الدور 3`, country: 'EG', region: governorate, governorate, area, street, building: '14', floor: '3', apartment: null, landmark: 'جنب المسجد', line: `${street}، عمارة 14، ${area}`, needs_fix: !!x.fix, fixed_at: null, confidence,
      check: { confidence, low: confidence < 60, low_below: 60, reasons: [{ code: 'street_present', points: 20, ar: 'فيه اسم شارع', en: 'Street name found' }, { code: 'area_unknown', points: -15, ar: 'المنطقة مش معروفة', en: 'Area not recognised' }] } },
    delivery: x.delivery ?? { courier: null, tracking_number: null, tracking_url: null, status: null, status_at: null }, delivered_at: x.delivered_at ?? null,
    note: i === 0 ? 'العميلة طلبت التوصيل قبل الجمعة. كلمها قبل ما المندوب يتحرك.' : null, placed_at: ago(1 + i * 5), confirmed_at: null, cancelled_at: null, shipped_at: null, owner_id: i % 3 ? null : member(2), conversation_id: id, items_edited_at: null,
    needs_call: x.needs_call ?? null, hold: x.hold ?? null, deposit: x.deposit ?? null, checks: x.checks ?? [], risk_action: null, change_request: x.change ? changeRequest(id) : null, branch_id: null,
  }
}
const SHOP_DAY = Array.from({ length: DAY_ORDERS.length }, (_, i) => dayOrder(i))
const withProfit = (o, i) => ({ ...o, net_profit: PROFITS[i % PROFITS.length] === null ? null : { ...EGP(PROFITS[i % PROFITS.length]), estimated: !['delivered', 'returned'].includes(o.status), costed: true } })
let orders = null
/** The whole list and the whole board, each made once: their numbers are counted from them (lists.mjs). */
const shopOrders = () => (orders ??= orderRows(SHOP_DAY, dayOrder).map(withProfit).map((o) => ({ ...o, branch_id: BRANCHES[{ ALX: 0, BH: 0, MT: 0, KFS: 0, FYM: 1, BNS: 1, GZ: /أكتوبر/.test(o.address?.area ?? '') ? 2 : 1 }[o.address?.governorate] ?? 3].id })))
let board = null
const shopBoard = () => (board ??= boardRows(SHOP_DAY, dayOrder))
const RESCUES = [
  ['needs_agent', 2, 'session', 'date', new Date(Date.now() + 40 * 3_600_000).toISOString().slice(0, 10), 'courier-unsupported', 4], ['needs_agent', 1, 'session', 'address', null, 'courier-unsupported', 20], ['sent', 1, 'template', null, null, null, 30],
  ['rescheduled', 1, 'session', 'date', new Date(Date.now() + 40 * 3_600_000).toISOString().slice(0, 10), 'ok', 0],
].map(([status, attempt, channel, answer, chosen_date, courier_result, closes], i) => ({
  id: uuid('rescue', i), attempt, status, reason: null, channel, answer, chosen_date, courier_result, due_at: ago(6), expires_at: closes ? new Date(Date.now() + closes * 3_600_000).toISOString() : null, answered_at: answer ? ago(2) : null, created_at: ago(6 + i),
  order_id: SHOP_DAY[9 + (i % 2)].id, order_number: SHOP_DAY[9 + (i % 2)].number, customer_name: SHOP_DAY[9 + (i % 2)].customer.name, courier: SHOP_DAY[9 + (i % 2)].delivery.courier,
}))
const RETURNS = [
  ['exchange', 'requested', 'size', 'ضيق عند الوسط، محتاجة المقاس الأكبر', 2], ['return', 'requested', 'damaged', null, 5], ['return', 'approved', 'wrong_item', null, 48], ['return', 'pickup_booked', 'late', null, 72], ['return', 'received', 'size', null, 96], ['return', 'refunded', 'changed_mind', null, 200],
].map(([kind, status, reason_code, reason, h], i) => ({
  id: uuid('return', i), order_id: SHOP_DAY[(10 + i) % SHOP_DAY.length].id, order_number: SHOP_DAY[(10 + i) % SHOP_DAY.length].number, customer_name: SHOP_DAY[(10 + i) % SHOP_DAY.length].customer.name, courier: i % 2 ? 'Mylerz' : 'Bosta', kind, status, reason_code, reason, items: [{ title: pick(PRODUCTS, i), quantity: 1 + (i % 2) }], photos: i === 0 ? [{ n: 1, url: '/x' }, { n: 2, url: '/x' }] : [],
  pickup: status === 'pickup_booked' ? { id: uuid('shipment', 9), provider: 'bosta', booking_state: 'booked', tracking_number: 'BST-R-1190', tracking_url: null, status: null } : null,
  refund: status === 'refunded' ? { amount: 48000, method: 'wallet', reference: null } : null, exchange_order_id: null, decision_note: null, requested_by: uuid('user', 1), decided_by: null, decided_at: i > 1 ? ago(h - 5) : null, received_at: i > 3 ? ago(h - 40) : null, resolved_at: i > 4 ? ago(20) : null, created_at: ago(h), updated_at: ago(h),
}))
const ORDER_TIMELINE = [['created', 1, null, {}], ['risk_flagged', 0.98, null, { score: 72 }], ['confirmation_sent', 0.95, null, {}], ['confirmation_reply', 0.6, null, { action: 'change' }], ['change_requested', 0.6, null, {}], ['deposit_requested', 0.5, uuid('user', 1), {}], ['owner_changed', 0.4, member(2), {}], ['status_changed', 0.3, null, { from: 'confirming', to: 'awaiting_deposit' }], ['deposit_reminder', 0.1, null, {}]].map(([type, h, actor_id, data]) => ({ type, at: ago(h), actor_id, data }))
const REASONS = [['refused_before', 34, 'رفض 2 من آخر 4 طلبات', 'Refused 2 of the last 4 orders'], ['high_value', 14, 'المبلغ أعلى من متوسطك بـ40%', 'Amount 40% above your average'], ['baseline', 30, 'المعدل الأساسي للمنطقة', 'Base rate for the area'], ['delivered_before', -6, 'استلم قبل كده', 'Accepted before']].map(([code, points, ar, en]) => ({ code, points, params: {}, text: { ar, en } }))
const PIXEL = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mN89+7dfwAJcgPhnGKyaAAAAABJRU5ErkJggg==', 'base64')

/** The orders screens. `empty` and `firstrun` fall through to the generator's empty lists. */
function ordersPack(pathname, method, state, url) {
  const q = new URL(url).searchParams
  const blank = state === 'empty' || state === 'firstrun'
  const mask = (o) => (state === 'masked' ? { ...o, customer: { ...o.customer, phone: `+${o.customer.phone.slice(0, 4)}••••${o.customer.phone.slice(-4)}` } } : o)
  const ok = (data, more = {}) => ({ status: 200, body: { data, ...more } })
  const list = (data) => ok(blank ? [] : data, { meta: { per_page: 20, next_cursor: null, prev_cursor: null } })
  if (method === 'GET' && !blank) {
    const one = pathname.match(/^\/orders\/([0-9a-f-]{36})$/)
    // the order page's own states (`shipped`, `book`) keep the story they had
    if (pathname === '/orders/by-ids') {
      const asked = (q.get('ids') ?? '').split(',')
      return ok(asked.flatMap((id) => { const o = SHOP_DAY.find((x) => x.id === id); return o ? [mask(o)] : [] }), { meta: { missing: asked.filter((id) => !SHOP_DAY.some((x) => x.id === id)) } })
    }
    if (one && state !== 'shipped' && state !== 'book') return ok(mask({ ...(SHOP_DAY.find((o) => o.id === one[1]) ?? SHOP_DAY[0]), branch_id: BRANCHES[3].id }))
    if (pathname === '/orders') { const p = ordersPage(shopOrders().filter((o) => !q.get('branch_id') || o.branch_id === q.get('branch_id')), q); return ok(p.data.map(mask), { meta: p.meta }) }
    if (pathname === '/orders/board') {
      const p = boardPage(shopBoard(), q)
      return { status: 200, body: { ...p, data: p.data.map((o) => ({ ...o, ladder: LADDERS[p.stage]?.(o) ?? null })).map(mask) } }
    }
    if (/^\/orders\/[^/]+\/change-requests$/.test(pathname) && state !== 'shipped' && state !== 'book' && pathname.split('/')[2] !== FIRST_ID) return ok([])
    if (/^\/orders\/[^/]+\/deposit$/.test(pathname)) return ok({ id: uuid('deposit', 1), order_id: FIRST_ID, status: 'requested', method: 'manual', amount: EGP(200), expires_at: new Date(Date.now() + 12 * 3_600_000).toISOString(), gateway: null, link_url: null, received_via: null, waive_reason: null, has_proof: false })
    if (/^\/orders\/[^/]+\/attempts$/.test(pathname)) return ok([['whatsapp', 'first', 'sent', 1], ['whatsapp', 'reminder', 'sent', 0.7], ['call', 'call', 'no_answer', 0.4]].map(([channel, step, outcome, h], i) => ({ id: uuid('attempt', i), channel, step, outcome, message_id: null, cost_micros: 3600, agent_id: null, note: null, callback_at: null, created_at: ago(h) })), { meta: { cost_micros: 7200, cost_egp: { currency: 'EGP', amount_minor: 36, estimate: true } } })
    if (pathname === '/addresses/governorates') return ok(GOVERNORATES)
    if (/^\/orders\/[^/]+\/timeline$/.test(pathname)) return ok(ORDER_TIMELINE)
    if (/^\/orders\/[^/]+\/risk$/.test(pathname)) return ok({ order_id: SHOP_DAY[0].id, score: 72, threshold: 60, flagged: true, top: REASONS.slice(0, 2), reasons: REASONS, model: 'rules-1', computed_at: ago(1) })
    if (/^\/orders\/[^/]+\/returns$/.test(pathname)) return ok([])
    if (/^\/orders\/[^/]+\/stock$/.test(pathname)) return ok({ order_id: SHOP_DAY[0].id, all_in_stock: true, lines: [{ title: SHOP_DAY[0].items[0].title, variant: SHOP_DAY[0].items[0].variant, quantity: 1, matched: true, available: true, in_stock: true, stock: 6 }] })
    if (/^\/orders\/[^/]+\/courier-suggestion$/.test(pathname)) {
      const c = (n, provider, label, finished, delivery_rate, avg_days_to_deliver) => ({ account_id: uuid('courier', n), provider, label, is_default: n === 0, level: 'area', finished, delivery_rate, refusal_rate: null, avg_days_to_deliver, avg_settlement_days: null, score: null })
      return ok({ order_id: SHOP_DAY[0].id, suggested: { account_id: uuid('courier', 0), provider: 'bosta' }, basis: 'area', candidates: [c(0, 'bosta', 'Bosta', 64, 0.91, 1.8), c(1, 'jt', 'J&T Express', 40, 0.86, 2.1), c(2, 'mylerz', 'Mylerz', 0, null, null)], decision: null })
    }
    if (/^\/profit\/orders\//.test(pathname)) return ok({ order_id: SHOP_DAY[0].id, day: dayOf(0), status: 'confirming', outcome: 'open', currency: 'EGP', revenue: 125000, product_cost: 70500, shipping_cost: 6500, return_cost: 0, cod_fee: 1600, payment_fee: 0, message_cost: 90, ad_cost: 14000, profit: 32310, estimated: true, costed: true, missing: ['payment_fee'], attribution: null, computed_at: ago(0.5) })
    if (pathname === '/calls') {
      const row = (o, n, over = {}) => ({ id: uuid('call', n), order_id: o.id, status: 'open', mine: false, reason: pick(['no_reply', 'risk_hold', 'change_requested', 'duplicate', 'deposit_expired', 'no_reply'], n), attempts: n % 3, last_outcome: n % 3 ? 'no_answer' : null, due_at: ago(1), claimed_by: null, order: { id: o.id, number: o.number, contact_id: o.contact_id, customer_name: o.customer.name, phone: mask(o).customer.phone, total: o.total, cod_amount: o.cod_amount, governorate: o.address.governorate, risk_score: o.risk_score, status: o.status }, ...over })
      return ok([row(SHOP_DAY[3], 0, { mine: true, status: 'claimed', attempts: 1, last_outcome: 'no_answer' }), row(SHOP_DAY[1], 1), row(SHOP_DAY[0], 2), row(SHOP_DAY[6], 3), row(SHOP_DAY[4], 4, { status: 'claimed' }), row(SHOP_DAY[5], 5)], { meta: { per_page: 50, next_cursor: null, due: 9, open: 14, reasons: { no_reply: 4, risk_hold: 2, change_requested: 1, duplicate: 1, deposit_expired: 1, team_request: 2 } } })
    }
  }
  if (pathname === '/couriers/rescues') return list(RESCUES.filter((r) => q.get('status') === r.status))
  if (pathname === '/returns' && method === 'GET') {
    const done = ['refunded', 'exchanged', 'closed', 'rejected', 'cancelled']
    const rows = RETURNS.filter((r) => (!q.get('status') || (q.get('status') === 'open' ? !done.includes(r.status) : r.status === q.get('status'))) && (!q.get('kind') || r.kind === q.get('kind')))
    const zero = (o) => (blank ? Object.fromEntries(Object.keys(o).map((k) => [k, 0])) : o)
    const counts = { open: blank ? 0 : 11, status: zero({ requested: 4, approved: 2, rejected: 3, pickup_booked: 3, picked_up: 0, received: 2, refunded: 14, exchanged: 7, closed: 0, cancelled: 2 }), kind: zero({ return: 8, exchange: 3 }), reason: zero({ damaged: 3, wrong_item: 1, not_as_described: 1, size: 4, changed_mind: 1, late: 1, other: 0 }), courier: blank ? [] : [{ courier: 'Bosta', count: 7 }, { courier: 'Mylerz', count: 4 }] }
    return { status: 200, body: { data: blank ? [] : rows, meta: { per_page: 20, next_cursor: null, prev_cursor: null }, counts } }
  }
  if (/^\/returns\/[^/]+\/photos\//.test(pathname)) return { png: PIXEL }
  if (/^\/returns\/[^/]+/.test(pathname)) return ok(RETURNS[0])
  if (pathname === '/risk/estimate') return ok({ score: 34, threshold: 60, flagged: false, top: REASONS.slice(0, 2), reasons: [REASONS[1], REASONS[2], REASONS[3]], history: { orders: 2, delivered: 2, refused: 0, cancelled: 0 }, model: 'rules-1', estimate: true })
  // the numbers above the board and on Home; the report's own page asks for a longer period and keeps its generated story
  if (pathname === '/analytics/confirmation' && q.get('from') === q.get('to') && !blank) return ok({ from: dayOf(0), to: dayOf(0), timezone: 'Africa/Cairo', totals: { placed: 84, confirmed: 61, cancelled: 10, open: 13 }, confirmation_rate: 0.86, cancellation_rate: 0.14, time_to_confirm: { median_minutes: 14, p90_minutes: 160, within_hour_share: 0.72 }, by_channel: { whatsapp: 44, agent: 17 }, cancellation_reasons: [], daily: [] })
  if (pathname === '/analytics/profit') {
    const totals = { orders: 214, delivered: 160, refused: 12, cancelled: 20, open: 22, estimated_orders: 22, units: 260, revenue: 21400000, product_cost: 9800000, shipping_cost: 1284000, return_cost: 72000, cod_fee: 214000, payment_fee: 0, message_cost: 41000, ad_cost: 2563000, unallocated_cost: 0, profit: blank ? 0 : 7426000, margin: 0.35 }
    return ok({ from: dayOf(20), to: dayOf(0), timezone: 'Africa/Cairo', by: 'day', currency: 'EGP', totals, groups: [], refreshed_at: ago(2) })
  }
  if (pathname === '/catalog/products' && !blank) return list(PRODUCTS.map((title, i) => ({ id: uuid('product', i), source: 'builtin', store_id: null, title, description: null, status: 'active', sku: `P-${i}`, price: (350 + i * 85) * 100, currency: 'EGP', stock: i === 2 ? 0 : 6 + i, in_stock: i !== 2, weight_grams: null, image_url: null, media_id: null, url: null, variants: i % 2 ? [] : ['M', 'L', 'XL'].map((v, n) => ({ id: uuid(`variant${i}`, n), title: v, sku: `P-${i}-${v}`, price: null, stock: n * 2 })), editable: true, created_at: ago(200), updated_at: ago(20) })))
  // the new order's phone: exactly one customer has it
  if (pathname === '/contacts' && q.get('phone') && !blank && q.get('per_page') === '2') return list([{ id: uuid('contact', 2), name: 'سارة محمود', phone: '201012345680', email: null, blocked: false, conversation_id: null, created_at: ago(900), value: { orders: 2, delivery_success_rate: 1, refusal_rate: 0, tier: 'regular' }, flags: [], tag_ids: [] }])
  return null
}

// ---------- API round 2: what the screens were joined to ----------
const ROW_ORDER = (n, status, over = {}) => ({ id: uuid('id', n), number: `#${1041 + n}`, status, delivery_status: null, courier: null, deposit: null, needs_deposit: false, needs_call: null, on_hold: false, risk: null, ...over })
const ROW_ORDERS = [
  ROW_ORDER(0, 'awaiting_deposit', { deposit: { status: 'requested', due: EGP(200) }, needs_deposit: true, risk: { score: 72, band: 'high' } }),
  ROW_ORDER(2, 'confirming', { risk: { score: 18, band: 'low' } }),
  ROW_ORDER(9, 'shipped', { courier: 'Bosta', delivery_status: 'out_for_delivery' }),
  null,
  ROW_ORDER(4, 'confirming', { deposit: { status: 'paid', due: EGP(150) }, risk: { score: 48, band: 'medium' }, needs_call: 'no_reply' }),
  ROW_ORDER(7, 'confirmed'),
  ROW_ORDER(10, 'shipped', { courier: 'Mylerz', delivery_status: 'failed_attempt' }),
]
/** The open chat's order story: lines between the messages, and the payment under the message that asked for it. */
const CHAT_EVENT = (i, type, data, h, actor = null) => ({ id: uuid('event', i), type, order_id: SHOP_DAY[0].id, order_number: '#1041', actor_id: actor, data, at: ago(h) })
function chatActivity(page) {
  const messages = [...page].sort((a, b) => Date.parse(b.created_at) - Date.parse(a.created_at))
  const at = (n) => (Date.now() - Date.parse(messages[Math.min(n, messages.length - 1)]?.created_at ?? ago(1))) / 3_600_000
  const item = (variant) => ({ items: [{ title: 'فستان كتان', variant, quantity: 1, unit_price: 119000 }], total: 125000 })
  return {
    order_events: [
      CHAT_EVENT(0, 'items_changed', { before: item('بيج · M'), after: item('بيج · L') }, at(1) - 0.01, member(2)),
      CHAT_EVENT(1, 'risk_action', { action: 'deposit', score: 72, threshold: 60 }, at(1) - 0.011),
      CHAT_EVENT(2, 'deposit_requested', { amount: 20000, channel: 'link' }, at(1) - 0.012),
    ],
    payments: [{ id: uuid('plink', 0), order_id: SHOP_DAY[0].id, method: 'link', purpose: 'deposit', provider: 'paymob', amount: EGP(200), status: 'open', message_id: messages.find((m) => m.direction === 'out')?.id ?? null, expires_at: new Date(Date.now() + 20 * 3_600_000).toISOString(), paid_at: null, at: ago(at(0)) }],
  }
}
const LADDERS = {
  awaiting_customer: (o) => ({ step: o.deposit ? 'deposit' : 'reminder', status: 'sent', reason: null, messages_sent: 2, reminders_sent: 1, max_reminders: 2, next_at: new Date(Date.now() + 2 * 3_600_000).toISOString() }),
  needs_call: (o) => ({ step: o.hold ? 'sms' : 'call', status: 'escalated', reason: o.hold ? 'not_on_whatsapp' : 'no_reply', messages_sent: o.hold ? 0 : 3, reminders_sent: o.hold ? 0 : 2, max_reminders: 2, next_at: ago(1) }),
  new: (o) => (o.address.needs_fix ? null : { step: 'whatsapp', status: 'sent', reason: null, messages_sent: 1, reminders_sent: 0, max_reminders: 2, next_at: new Date(Date.now() + 3_600_000).toISOString() }),
}
const PROFITS = [212, 604, 96, 351, 318, 260, -95, 41, 512, 188, 77, -210, null]
const EXPORT_ID = uuid('export', 40)
const ORDER_EXPORTS = [['orders', 'running', null, null, 0.02, null], ['board', 'ready', 23, 4100, 3, 69], ['orders', 'ready', 18240, 4_870_000, 28, 44], ['orders', 'expired', 1200, null, 120, null], ['orders', 'failed', null, null, 130, null]]
  .map(([kind, status, rows, size, h, left], i) => ({ id: i === 1 ? EXPORT_ID : uuid('export', 41 + i), kind, status, rows, size, error: null, created_at: ago(h), ready_at: left ? ago(h - 0.1) : null, expires_at: left ? new Date(Date.now() + left * 3_600_000).toISOString() : null }))

function roundTwo(pathname, method, state, url) {
  const q = new URL(url).searchParams
  const blank = state === 'empty' || state === 'firstrun'
  const ok = (data, more = {}) => ({ status: 200, body: { data, ...more } })
  if (pathname === '/inbox/counts' && blank) return ok({ queues: { open: 0, mine: 0, unassigned: 0, mentions: 0, snoozed: 0 }, total: 0, partial: false, channels: { whatsapp: 0, messenger: 0, instagram: 0, webchat: 0 }, numbers: [], teammates: [], orders: { any: 0, awaiting_confirmation: 0, awaiting_deposit: 0, high_risk: 0, no_reply: 0, delivery_issue: 0 }, comments: 0 }, { meta: { refresh_after: 5 } })
  if (pathname === '/inbox/counts') return ok(inboxCounts(shopInbox(), q, uuid('user', 1)), { meta: { refresh_after: q.size ? 10 : 5 } })
  if (pathname === '/orders/counts') return ok(ordersCounts(blank ? [] : shopOrders().filter((o) => !q.get('branch_id') || o.branch_id === q.get('branch_id')), q))
  if (pathname === '/orders/exports') return method === 'POST' ? { status: 202, body: { data: { ...ORDER_EXPORTS[0], status: 'queued' } } } : ok(blank ? [] : ORDER_EXPORTS)
  if (pathname === '/confirmation/summary') return ok(blank ? { ...boardSummary([]), deposits_today: [] } : boardSummary(shopBoard()))
  if (pathname === '/search') {
    const who = { id: SHOP_DAY[0].contact_id, name: 'منى أحمد', phone: '201012345678', conversation_id: FIRST_ID }
    return ok({
      customers: [who, { ...who, id: uuid('contact', 20), name: 'منى نبيل', phone: '201112340011', conversation_id: null }],
      orders: [SHOP_DAY[0], SHOP_DAY[11]].map((o) => ({ id: o.id, number: o.number, status: o.status, total: o.total.amount, currency: 'EGP', customer_name: 'منى أحمد', contact_id: who.id, placed_at: o.placed_at })),
      conversations: [{ id: FIRST_ID, contact_id: who.id, contact_name: 'منى أحمد', status: 'open', last_message_at: ago(0.2), unread_count: 3 }],
    })
  }
  return null
}

/** The inbox's conversations, as its list shows them: the generated ones first, the shop's others made from them (lists.mjs). */
function shopInbox(state = 'data') {
  const body = polish('/inbox/conversations', fromSpec('/inbox/conversations', 'GET').body, state)
  return inboxRows(body.data, { uuid, ago, names: NAMES, number: WA_NUMBER, member, me: uuid('user', 1), teams: TEAMS.map((t) => t.id), tags: TAGS })
}

/** The setup checklist (GET /workspace/setup): a shop that finished it, one with nothing yet, one whose email isn't confirmed, one without the stores feature. */
function setupAnswer(state) {
  const of = (states) => ['email', 'whatsapp', 'template', 'store', 'confirmation', 'first_order', 'team', 'two_factor'].map((id) => ({ id, optional: ['team', 'two_factor'].includes(id), state: states[id] ?? states.rest }))
  if (state === 'firstrun') return of({ email: 'todo', team: 'todo', two_factor: 'todo', rest: 'needs_email' })
  if (state === 'empty') return of({ email: 'done', rest: 'todo' })
  if (state === 'nostores') return of({ store: 'off', confirmation: 'todo', first_order: 'todo', team: 'pending', two_factor: 'todo', rest: 'done' })
  return of({ two_factor: 'todo', rest: 'done' })
}

/**
 * Answer every API request of a page from the contract.
 *
 * `state`: `data` (lists with rows), `empty` and `firstrun` (a new workspace), `error` (every load fails with a 500),
 * `loading` (nothing ever answers), `guest` (signed out), `closed` / `closedsheet` (inbox with the 24-hour window shut),
 * `featureoff` (Campaigns is not turned on for the workspace), `collision` (a teammate is typing, and a reply meets
 * 409 conversation-changed), `walegacy` (Connect WhatsApp is not turned on: the old WhatsApp settings), `waconnecting` /
 * `wafailed` / `walimit` / `waconnected` (the return from the provider: still connecting, refused, over the plan,
 * connected), `wasingle` (one number), `oaneeds` / `oawait` / `oamanual` / `oagreen` / `oaends` / `oarefused` (a number on the seller's own Meta app; `oaold…`: on the older page), `nostores` (the stores feature is off, confirmations not turned on yet), `down` (nothing answers: no session) and `updating` (503 to everything). `locale` is the signed-in person's language.
 */
export async function mockApi(page, app, state = 'data', locale = 'ar') {
  const hand = app === 'web' ? sellerHandlers(state, locale) : staffHandlers()
  const views = viewsStore({ uuid, ago, member, me: uuid('user', 1), tags: TAGS })
  await page.route(`${API_ORIGIN}/**`, async (route) => {
    const req = route.request()
    const pathname = new URL(req.url()).pathname.replace(/^\/v1/, '')
    const json = (status, body) => route.fulfill({ status, contentType: status >= 400 ? 'application/problem+json' : 'application/json', body: JSON.stringify(body) })

    if (pathname === '/sanctum/csrf-cookie') return route.fulfill({ status: 204 })
    if (state === 'guest' && pathname === '/auth/me') return json(401, { code: 'unauthenticated', status: 401, title: 'Unauthenticated' })
    if (app === 'web' && state === 'down') return route.abort('connectionrefused')
    if (app === 'web' && state === 'updating') return json(503, { code: 'unavailable', status: 503, title: 'Unavailable', request_id: 'req_demo_123' })
    const growthFeatures = app === 'web' ? featureStates(pathname, state, hand) : null
    if (growthFeatures) return json(200, growthFeatures)
    if (app === 'web' && pathname === '/workspace/setup' && !['loading', 'error'].includes(state)) return json(200, { data: setupAnswer(state) })
    if (state === 'nostores' && pathname === '/commerce/stores') return json(404, { code: 'not-found', status: 404, title: 'Not found' })
    if (state === 'nostores' && pathname === '/confirmation/settings') return json(200, { data: { enabled: false } })
    if (hand[pathname]) {
      const b = hand[pathname]()
      return b.__status ? json(b.__status, b) : json(200, b)
    }
    if (state === 'loading') return // never answers: the page stays on its skeletons
    if (state === 'error') return json(500, { type: 'about:blank', code: 'server-error', status: 500, title: 'Server error', request_id: 'req_demo_123' })

    if (app === 'web' && state !== 'empty' && state !== 'firstrun') {
      const q = new URL(req.url()).searchParams
      const saved = views(pathname, req.method(), q, ['POST', 'PATCH'].includes(req.method()) ? req.postDataJSON() : null)
      if (saved) return json(saved.status, saved.body)
      if (pathname === '/inbox/conversations' && req.method() === 'GET' && !q.get('contact_id') && !q.get('q')) return json(200, inboxPage(shopInbox(state), q, uuid('user', 1)))
    }
    const form = app === 'web' ? orderFormPack(pathname, req.method(), state, /\/order-form/.test(pathname) && req.method() === 'POST' ? req.postDataJSON() : {}, locale, SHOP_DAY[0], req.url()) : null
    if (form) return json(form.status, form.body)
    const round2 = app === 'web' ? roundTwo(pathname, req.method(), state, req.url()) : null
    if (round2) return json(round2.status, round2.body)
    const insights = app === 'web' ? insightsPack(pathname, req.method(), state, req.url()) : null
    if (insights) return json(insights.status, insights.body)
    // the products page has its own catalogue (customerScreens)
    const orders = app === 'web' && !(pathname.startsWith('/catalog') && new URL(page.url()).pathname === '/products') ? ordersPack(pathname, req.method(), state, req.url()) : null
    if (orders?.png) return route.fulfill({ status: 200, contentType: 'image/png', body: orders.png })
    if (orders) return json(orders.status, orders.body)
    const billing = app === 'web' ? sellerBilling(pathname, req.method(), state) : staffBilling(pathname, req.method())
    if (billing && app === 'admin') hqBilling(pathname, billing)
    if (billing?.__html) return route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: billing.__html })
    if (billing) {
      if (state === 'empty' && app === 'admin' && Array.isArray(billing.data)) billing.data = []
      return json(200, billing)
    }
    const access = app === 'web' ? accessPack(pathname, req.method(), state, new URL(page.url()).origin) : null
    if (access) return json(access.status, access.body)
    const hq = app === 'admin' ? hqPack(pathname, req.method(), state, req.url(), STAFF_PERMS, page.url()) : null
    if (hq) return json(hq.status, hq.body)
    const tools = app === 'web' ? (chatLinksPack(pathname, req.method(), state) ?? teamPack(pathname, req.method(), state, req.url()) ?? inboxTools(pathname, req.method(), state) ?? inboxScreens(pathname, req.method(), state, req.url())) : null
    if (tools) return json(tools.status, tools.body)
    const wa = app === 'web' ? whatsappPack(pathname, req.method(), state, req.url()) : null
    if (wa?.hang) return // the provider's answer never comes: the page stays on "Connecting your number…"
    if (wa) return json(wa.status, wa.body)
    const reports = app === 'web' ? reportsPack(pathname, req.method(), state, req.url()) : null
    if (reports) return json(reports.status, reports.body)
    const growth = app === 'web' ? growthPack(pathname, req.method(), state, page.url(), req.url()) : null
    if (growth) return json(growth.status, growth.body)
    const screens = app === 'web' ? settingsScreens(pathname, req.method(), state) : null
    // a new workspace: the same screens with nothing in their lists yet
    if (screens && (state === 'empty' || state === 'firstrun') && Array.isArray(screens.body.data) && !/catalog|governorates/.test(pathname)) { screens.body.data = []; if (screens.body.meta && 'next_cursor' in screens.body.meta) screens.body.meta.next_cursor = null }
    if (screens) return json(screens.status, screens.body)
    const customers = app === 'web' ? (contactsPack(pathname, req.method(), state) ?? customerScreens(pathname, req.method(), state, req.url())) : null
    if (customers) return json(customers.status, customers.body)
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
    body = polish(pathname, body, state, req.url(), page.url())
    return json(gen.status === 204 ? 200 : gen.status, body ?? {})
  })
}
