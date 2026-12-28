// The mock's lists that can be filtered: the inbox, orders and the confirmation board. Each is a small invented shop kept here, and
// every answer is counted from it: a number beside a filter is what the list shows after a press on it, and an empty list is really
// empty. Saved views are kept for as long as the page is open (viewsStore).
const pick = (list, i) => list[i % list.length]
/** Another one for each `i`, without a pattern anybody sees, and always the same. */
const mixed = (list, i, salt = 1) => list[((Math.imul(i + 1, 2654435761) ^ Math.imul(salt + 3, 1597334677)) >>> 11) % list.length]
const values = (v) => (v ? v.split(',') : [])
const count = (rows, of) => rows.reduce((n, r) => { const k = of(r); if (k !== undefined && k !== null) n[k] = (n[k] ?? 0) + 1; return n }, {})
const PER_PAGE = 30
function paged(rows, q, size) {
  const from = Number(q.get('cursor') ?? 0) || 0
  return { data: rows.slice(from, from + size), meta: { per_page: size, next_cursor: from + size < rows.length ? String(from + size) : null, prev_cursor: null } }
}

// ---------- the inbox ----------
/** `rows`: the generated conversations the screens knew before; the shop's others are made from them. `x`: the mock's ids and samples. */
export function inboxRows(rows, x) {
  const order = (i, status, over = {}) => ({ id: x.uuid('id', i), number: `#${1041 + i}`, status, delivery_status: null, courier: null, deposit: null, needs_deposit: false, needs_call: null, on_hold: false, risk: { score: 22, band: 'low' }, ...over })
  const orders = [(i) => order(i, 'confirming'), (i) => order(i, 'confirming', { needs_call: 'no_reply' }), (i) => order(i, 'new'), (i) => order(i, 'shipped', { courier: 'Bosta' }), (i) => order(i, 'awaiting_deposit', { needs_deposit: true, deposit: { status: 'requested', due: { amount: 15000, currency: 'EGP' } } }), () => null,
    (i) => order(i, 'confirming', { risk: { score: 71, band: 'high' } }), (i) => order(i, 'confirmed'), (i) => order(i, 'shipped', { courier: 'Mylerz', delivery_status: 'failed_attempt' })]
  const all = rows.map((r, i) => ({ ...r, snoozed: false, number_id: r.channel === 'whatsapp' ? r.number_id : null, assignee_id: i === 3 ? null : x.member([2, 1, 0, 0, 1, 3, 1][i]) }))
  for (let i = rows.length; i < 47 + 4 + 40; i++) {
    const base = rows[i % rows.length]
    const channel = mixed(['whatsapp', 'whatsapp', 'whatsapp', 'instagram', 'whatsapp', 'whatsapp', 'messenger', 'whatsapp', 'whatsapp'], i, 1)
    const [closed, snoozed] = [i >= 51, i >= 47 && i < 51]
    const name = `${pick(x.names, i * 7 + 3).split(' ')[0]} ${pick(x.names, i * 3 + 1).split(' ')[1]}`
    all.push({
      ...base, id: x.uuid('id', i), channel, number_id: channel === 'whatsapp' ? x.number(i % 6 === 5 ? 1 : 0) : null, status: closed ? 'closed' : 'open', snoozed,
      contact_id: x.uuid('contact', i), contact: base.contact && { ...base.contact, id: x.uuid('contact', i), name, blocked: false, flags: [] },
      assignee_id: i % 16 === 9 ? null : mixed([x.member(1), x.member(0), x.member(1), x.me, x.member(2), x.member(1), x.member(3)], i, 2), team_id: pick([x.teams[1], x.teams[0], null, x.teams[2]], i),
      tags: i % 5 === 2 ? [x.tags[i % 3 ? 2 : 0]] : i % 11 === 4 ? [x.tags[3]] : [], priority: pick(['none', 'none', 'high', 'none', 'none', 'urgent', 'none', 'low'], i), unread_count: i % 3 ? 0 : 1 + (i % 4),
      order: mixed([...orders, orders[0], orders[0]], i, 3)(i), last_message_at: x.ago(20 + i * 1.7), snoozed_until: snoozed ? new Date(Date.now() + 26 * 3_600_000).toISOString() : null, snoozed_by: null, response: { awaiting_since: null, due_at: null, overdue: false, breached_at: null },
    })
  }
  return all
}
const TO_CONFIRM = ['new', 'confirming']
const GROUPS = {
  any: (o) => !!o, awaiting_confirmation: (o) => TO_CONFIRM.includes(o?.status), awaiting_deposit: (o) => o?.status === 'awaiting_deposit', high_risk: (o) => [...TO_CONFIRM, 'awaiting_deposit'].includes(o?.status) && o.risk?.band === 'high',
  no_reply: (o) => o?.needs_call === 'no_reply', delivery_issue: (o) => o?.delivery_status === 'failed_attempt',
}
/** Is a conversation in the list this query asks for? `but`: without one group's own filter, as the numbers beside it are counted. */
function inInbox(r, q, me, but) {
  const [status, snoozed] = [q.get('status') ?? 'open', q.get('snoozed') ?? 'exclude']
  if (status !== 'all' && r.status !== status) return false
  if (snoozed === 'exclude' ? r.snoozed : snoozed === 'only' ? !r.snoozed : false) return false
  if (q.get('mentioned') === 'true' && r.id.slice(-2) !== '04') return false
  if (q.get('unread') === 'true' && !r.unread_count) return false
  if (q.get('overdue') === 'true' && !r.response?.overdue) return false
  if (q.get('q') && !JSON.stringify([r.contact?.name, r.last_message?.preview, r.match]).toLowerCase().includes(q.get('q').toLowerCase())) return false
  const some = (key, is) => { const v = values(q.get(key)); return !v.length || v.some(is) }
  if (!some('tag', (t) => r.tags?.some((x) => x.id === t)) || !some('team', (t) => (t === 'none' ? !r.team_id : r.team_id === t)) || !some('priority', (p) => r.priority === p)) return false
  if (but !== 'assignee' && !some('assignee', (a) => (a === 'unassigned' ? !r.assignee_id : r.assignee_id === (a === 'me' ? me : a)))) return false
  if (but !== 'order' && !some('order', (o) => (o === 'none' ? !r.order : GROUPS[o]?.(r.order)))) return false
  if (but === 'place') return true
  const [numbers, channels] = [values(q.get('number')), values(q.get('channel'))]
  return numbers.length ? numbers.includes(r.number_id) || (r.channel !== 'whatsapp' && channels.includes(r.channel)) : !channels.length || channels.includes(r.channel)
}
export const inboxPage = (rows, q, me) => paged(rows.filter((r) => inInbox(r, q, me)), q, Math.min(PER_PAGE, Number(q.get('per_page')) || PER_PAGE))
export function inboxCounts(rows, q, me) {
  const n = (params) => rows.filter((r) => inInbox(r, new URLSearchParams(params), me)).length
  const [place, people, orders] = ['place', 'assignee', 'order'].map((but) => rows.filter((r) => inInbox(r, q, me, but)))
  return {
    queues: { open: n({}), mine: n({ assignee: 'me' }), unassigned: n({ assignee: 'unassigned' }), mentions: n({ status: 'all', snoozed: 'include', mentioned: 'true' }), snoozed: n({ snoozed: 'only' }) },
    total: rows.filter((r) => inInbox(r, q, me)).length, partial: false,
    channels: { whatsapp: 0, messenger: 0, instagram: 0, webchat: 0, ...count(place, (r) => r.channel) },
    numbers: Object.entries(count(place, (r) => r.number_id)).map(([number_id, c]) => ({ number_id, count: c })), teammates: Object.entries(count(people, (r) => r.assignee_id)).map(([user_id, c]) => ({ user_id, count: c })),
    orders: Object.fromEntries(Object.entries(GROUPS).map(([k, is]) => [k, orders.filter((r) => is(r.order)).length])), comments: 12,
  }
}

// ---------- orders ----------
/** Egypt's 27 governorates, as GET /addresses/governorates gives them. */
export const GOVERNORATES = [['C', 'القاهرة', 'Cairo'], ['GZ', 'الجيزة', 'Giza'], ['ALX', 'الإسكندرية', 'Alexandria'], ['DK', 'الدقهلية', 'Dakahlia'], ['SHR', 'الشرقية', 'Sharqia'], ['GH', 'الغربية', 'Gharbia'], ['KB', 'القليوبية', 'Qalyubia'], ['MNF', 'المنوفية', 'Monufia'], ['BH', 'البحيرة', 'Beheira'],
  ['KFS', 'كفر الشيخ', 'Kafr El Sheikh'], ['DT', 'دمياط', 'Damietta'], ['PTS', 'بورسعيد', 'Port Said'], ['IS', 'الإسماعيلية', 'Ismailia'], ['SUZ', 'السويس', 'Suez'], ['FYM', 'الفيوم', 'Faiyum'], ['BNS', 'بني سويف', 'Beni Suef'], ['MN', 'المنيا', 'Minya'], ['AST', 'أسيوط', 'Asyut'], ['SHG', 'سوهاج', 'Sohag'],
  ['KN', 'قنا', 'Qena'], ['LX', 'الأقصر', 'Luxor'], ['ASN', 'أسوان', 'Aswan'], ['BA', 'البحر الأحمر', 'Red Sea'], ['WAD', 'الوادي الجديد', 'New Valley'], ['MT', 'مطروح', 'Matrouh'], ['SIN', 'شمال سيناء', 'North Sinai'], ['JS', 'جنوب سيناء', 'South Sinai']].map(([code, name_ar, name_en]) => ({ code, name_ar, name_en }))
const WHERE = [['C', 'المعادي'], ['GZ', 'الدقي'], ['C', 'مدينة نصر'], ['ALX', 'سموحة'], ['C', 'مصر الجديدة'], ['DK', 'المنصورة'], ['GZ', '6 أكتوبر'], ['C', 'شبرا'], ['SHR', 'الزقازيق'], ['GH', 'طنطا'], [null, null], ['ALX', 'العجمي'], ['KB', 'بنها'], ['C', 'التجمع الخامس'], ['AST', 'أسيوط الجديدة'], ['SUZ', 'الأربعين']]
const STATUS = { new: 6, confirming: 23, awaiting_deposit: 5, confirmed: 23, ready_to_ship: 18, shipped: 118, delivered: 942, returned: 74, cancelled: 75 }
const COURIERS = ['Bosta', 'J&T Express', 'Bosta', 'Mylerz', 'Aramex', 'Bosta', 'J&T Express']
const DAY_MS = 86_400_000
/** Midnight where the shop is, `n` days ago. */
const midnight = (n) => { const [h, m] = new Date().toLocaleTimeString('en-GB', { timeZone: 'Africa/Cairo', hour: '2-digit', minute: '2-digit' }).split(':').map(Number); return Date.now() - ((h % 24) * 60 + m) * 60_000 - n * DAY_MS }
const daysAgo = (o) => Math.max(0, Math.ceil((midnight(0) - Date.parse(o.placed_at)) / DAY_MS))
/** The shop's 1,284 orders: `day` first (its own stories), then plain ones made with `make(i)`. */
export function orderRows(day, make) {
  const left = { ...STATUS }
  for (const o of day) left[o.status]--
  const rest = []
  let i = day.length
  for (const [status, n] of Object.entries(left)) {
    for (let k = 0; k < n; k++, i++) {
      const [governorate, area] = mixed(WHERE, i, 4)
      const days = ['new', 'confirming', 'awaiting_deposit'].includes(status) ? [0, 0, 1][k % 3] : ['confirmed', 'ready_to_ship'].includes(status) ? k % 3 : status === 'shipped' ? 1 + (k % 6) : 2 + (k % 80)
      const start = midnight(days)
      const placed = days ? start + ((k * 37) % 24) * 3_600_000 : Date.now() - ((Date.now() - start) * ((k % 20) + 1)) / 21
      const base = make(i % 13 === 5 ? i + 1 : i)
      rest.push({
        ...base, id: make(i).id, number: `#${1041 + i}`, status, source: pick(['shopify', 'shopify', 'shopify', 'chat', 'shopify', 'shopify', 'easyorders', 'shopify'], i), next_action: status === 'new' || status === 'confirming' ? 'confirm' : null, placed_at: new Date(placed).toISOString(),
        payment_method: mixed([0, 0, 0, 0, 0, 0, 1], i, 6) ? 'prepaid' : 'cod', deposit: status === 'awaiting_deposit' || mixed([0, 0, 0, 0, 0, 0, 0, 1], i, 7) ? { status: status === 'awaiting_deposit' ? 'requested' : 'paid', due: { amount: 20000, currency: 'EGP' }, paid: null } : null, needs_call: null, hold: null, checks: [], change_request: null,
        address: { ...base.address, governorate, region: governorate, area, needs_fix: false }, delivery: { courier: ['shipped', 'delivered', 'returned'].includes(status) ? pick(COURIERS, k) : null, tracking_number: null, tracking_url: null, status: null, status_at: null },
      })
    }
  }
  return [...day, ...rest.sort((a, b) => Date.parse(b.placed_at) - Date.parse(a.placed_at))]
}
const kind = (o) => (o.payment_method === 'prepaid' ? 'prepaid' : o.deposit && o.deposit.status !== 'waived' ? 'deposit' : 'cod')
function placedIn(o, q) {
  const [named, from, to] = [q.get('placed'), q.get('placed_from'), q.get('placed_to')]
  const days = daysAgo(o)
  if (named) return named === 'today' ? days === 0 : named === 'yesterday' ? days === 1 : days < 7
  const day = new Date(o.placed_at).toLocaleDateString('sv', { timeZone: 'Africa/Cairo' })
  return (!from || day >= from) && (!to || day <= to)
}
const region = (o) => o.address?.governorate ?? 'none'
const sign = (o) => (!o.net_profit ? null : o.net_profit.amount < 0 ? 'loss' : 'profitable')
const FACETS = { status: (o) => o.status, payment: kind, courier: (o) => o.delivery?.courier, source: (o) => o.source, governorate: region, branch_id: (o) => o.branch_id, profit: sign }
const inOrders = (o, q, but) => (q.get('needs_address_fix') !== 'true' || o.address.needs_fix) && placedIn(o, q)
  && (!q.get('q') || JSON.stringify([o.number, o.customer.name, o.customer.phone]).toLowerCase().includes(q.get('q').toLowerCase()))
  && Object.entries(FACETS).every(([key, of]) => { const v = key === but ? [] : values(q.get(key)); return !v.length || v.includes(of(o)) })
export const ordersPage = (rows, q) => paged(rows.filter((o) => inOrders(o, q)), q, Number(q.get('per_page')) || 50)
export function ordersCounts(rows, q) {
  const by = (key) => count(rows.filter((o) => inOrders(o, q, key)), FACETS[key])
  const most = (o) => Object.entries(o).sort((a, b) => b[1] - a[1])
  const all = (keys, o) => Object.fromEntries(keys.map((k) => [k, o[k] ?? 0]))
  return {
    total: rows.filter((o) => inOrders(o, q)).length, status: all(Object.keys(STATUS), by('status')), payment: all(['cod', 'prepaid', 'deposit'], by('payment')), courier: most(by('courier')).map(([courier, c]) => ({ courier, count: c })),
    source: all(['chat', 'shopify', 'easyorders', 'woocommerce', 'custom'], by('source')), profit: all(['profitable', 'loss'], by('profit')), governorate: most(by('governorate')).map(([code, c]) => ({ code, count: c })), branch: Object.entries(by('branch_id')).map(([branch_id, c]) => ({ branch_id, count: c })),
  }
}

// ---------- the confirmation board ----------
const STAGES = { new: 6, awaiting_customer: 14, needs_call: 9, confirmed: 61, cancelled: 7 }
const BANDS = { high: (n) => n >= 60, medium: (n) => n >= 40 && n < 60, low: (n) => n < 40 }
export function boardRows(day, make) {
  const all = [...day]
  let i = 40
  for (const [stage, n] of Object.entries(STAGES)) {
    const known = day.filter((o) => o.stage === stage)
    for (let k = known.length; k < n; k++, i++) {
      const [governorate, area] = mixed(WHERE, i, 5)
      const plain = known.find((o) => !o.address.needs_fix && !o.change_request) ?? known[0]
      const own = make(i)
      all.push({ ...plain, id: own.id, number: `#${1041 + i}`, source: pick(['shopify', 'chat', 'easyorders'], i), customer: own.customer, contact_id: own.contact_id, items: own.items, total: own.total, cod_amount: own.total, payment_method: 'cod', checks: [], waiting_seconds: stage === 'new' ? 300 + k * 240 : stage === 'awaiting_customer' ? 900 + k * 900 : 5400 + k * 2400,
        risk_score: k % 6 === 5 ? null : pick([18, 30, 44, 23, 12, 52, 35], i), address: { ...plain.address, governorate, region: governorate, area, needs_fix: false }, placed_at: new Date(Math.max(midnight(mixed([0, 0, 0, 1, 2], i, 8)), Date.now() - (k + 1) * 1_500_000 - mixed([0, 0, 0, 1, 2], i, 8) * DAY_MS)).toISOString(), owner_id: k % 4 === 1 ? 'me' : null })
    }
  }
  return all
}
function onBoard(o, q) {
  const [owner, places, bands] = [q.get('owner'), values(q.get('governorate')), values(q.get('risk'))]
  const least = Number(q.get('min_risk') ?? -1)
  return placedIn(o, q) && (!owner || (owner === 'unassigned' ? !o.owner_id : o.owner_id === owner)) && (!places.length || places.includes(region(o)))
    && (!bands.length || (o.risk_score !== null && bands.some((b) => BANDS[b](o.risk_score)))) && (least < 0 || (o.risk_score ?? -1) >= least)
    && o.total.amount >= Number(q.get('min_total') ?? 0) && o.total.amount <= Number(q.get('max_total') ?? Infinity)
}
export function boardPage(rows, q) {
  const [stage, here] = [q.get('stage') ?? 'new', rows.filter((o) => onBoard(o, q))]
  return { stage, counts: Object.fromEntries(Object.keys(STAGES).map((s) => [s, here.filter((o) => o.stage === s).length])), ...paged(here.filter((o) => o.stage === stage).sort((a, b) => b.waiting_seconds - a.waiting_seconds), q, Number(q.get('per_page')) || 50) }
}
export function boardSummary(rows) {
  const open = rows.filter((o) => ['new', 'awaiting_customer', 'needs_call'].includes(o.stage))
  const band = (b) => open.filter((o) => o.risk_score !== null && BANDS[b](o.risk_score)).length
  return { open: open.length, risk: { high: band('high'), medium: band('medium'), low: band('low'), unscored: open.filter((o) => o.risk_score === null).length }, risk_bands: { high_from: 60, medium_from: 40 },
    governorates: Object.entries(count(open, region)).sort((a, b) => b[1] - a[1]).map(([code, c]) => ({ code: code === 'none' ? null : code, count: c })), deposits_today: [{ amount: 340000, currency: 'EGP', orders: 17 }] }
}

// ---------- saved views ----------
/** The three lists' views, with the API's own rules: the signed-in person is the shop's owner. */
export function viewsStore(x) {
  const view = (n, name, filters, over = {}) => ({ id: x.uuid('view', n), name, filters, created_at: x.ago(300 - n), shared: false, author_id: x.me, mine: true, can_change: true, can_delete: true, author_left: false, usable: true, ...over })
  const theirs = { shared: true, mine: false, can_change: false, author_id: x.member(1) }
  const left = { shared: true, mine: false, author_left: true, author_id: x.uuid('user', 77) }
  const lists = {
    inbox: [view(0, 'شكاوى عاجلة', { status: 'open', tag: x.tags[2].id, priority: 'urgent,high' }), view(1, 'واتساب مستني تأكيد', { status: 'open', channel: 'whatsapp', order: 'awaiting_confirmation' }, theirs), view(2, 'Unassigned returns', { status: 'open', assignee: 'unassigned', tag: x.tags[0].id }, left)].map((v) => ({ ...v, sort: 'newest' })),
    orders: [view(10, 'عربون متأخر', { status: 'awaiting_deposit', payment: 'deposit' }), view(11, 'القاهرة النهارده', { status: 'confirming', placed: 'today', governorate: 'C' }, theirs)].map((v) => ({ ...v, kind: 'orders' })),
    board: [view(20, 'الجيزة خطر عالي', { stage: 'needs_call', governorate: 'GZ', risk: 'high,medium' }), view(21, 'القاهرة النهارده', { stage: 'awaiting_customer', placed: 'today', governorate: 'C' }, theirs)].map((v) => ({ ...v, kind: 'board' })),
  }
  const problem = (status, code) => ({ status, body: { type: 'about:blank', code, status, title: code } })
  let n = 100
  return (pathname, method, q, body) => {
    const [, path, id] = /^\/(inbox\/views|order-views)(?:\/([^/]+))?$/.exec(pathname) ?? []
    if (!path) return null
    const key = path === 'inbox/views' ? 'inbox' : Object.keys(lists).find((k) => id && lists[k].some((v) => v.id === id)) ?? body?.kind ?? q.get('kind') ?? 'orders'
    const list = lists[key]
    if (method === 'GET') return { status: 200, body: { data: list } }
    const have = id && list.find((v) => v.id === id)
    if (id && !have) return problem(404, 'not-found')
    if (method === 'DELETE') {
      if (!have.can_delete) return problem(403, 'not-your-view')
      list.splice(list.indexOf(have), 1)
      return { status: 204, body: null }
    }
    if (have && !have.can_change) return problem(403, 'not-your-view')
    const next = { ...(have || view(n++, '', {}, key === 'inbox' ? { sort: 'newest' } : { kind: key })), ...body, created_at: x.ago(0) }
    if (list.some((v) => v.mine && v.id !== next.id && v.name === next.name)) return problem(409, 'view-exists')
    if (next.shared && next.filters.q) return problem(422, 'search-not-shareable')
    if (have) list.splice(list.indexOf(have), 1, Object.assign(next, { mine: true, author_id: x.me, author_left: false }))
    else list.push(next)
    return { status: have ? 200 : 201, body: { data: next } }
  }
}
