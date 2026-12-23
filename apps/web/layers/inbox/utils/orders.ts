/**
 * The customer's orders inside the inbox (W1): the order's chips of a conversation row, the lines of what happened to
 * an order between the messages, and the payment card. Pure; tested in tests/unit/inboxOrders.spec.ts.
 */
import type { components } from '~/types/api'
import type { ChipTone } from '../../ui/utils/kit'
import type { IconName } from '../../ui/utils/icons'

export type ConversationOrder = components['schemas']['ConversationOrder']
export type OrderEvent = components['schemas']['ConversationOrderEvent']
export type ConversationPayment = components['schemas']['ConversationPayment']
type Money = { amount: number; currency: string }

// ---------- the `order` filter ----------

/** What a customer's open order waits for: the side panel's Orders group, in its order. */
export const ORDER_GROUPS = ['awaiting_confirmation', 'awaiting_deposit', 'high_risk', 'no_reply', 'delivery_issue'] as const
export type OrderGroup = (typeof ORDER_GROUPS)[number]
export type OrderFilter = 'any' | 'none' | OrderGroup
export const ORDER_FILTERS: readonly OrderFilter[] = ['any', 'none', ...ORDER_GROUPS]
export const isOrderFilter = (v: unknown): v is OrderFilter => typeof v === 'string' && (ORDER_FILTERS as readonly string[]).includes(v)

export const ORDER_GROUP_ICON: Record<OrderGroup, IconName> = { awaiting_confirmation: 'confirm', awaiting_deposit: 'coin', high_risk: 'alert', no_reply: 'clock', delivery_issue: 'truck' }

/**
 * The order filter this person may ask for: none without the orders permission (403), and not the refusal risk where
 * it is off (422). An address or a saved view from before may still name one.
 */
export function allowedOrder(filter: OrderFilter | null | undefined, may: { orders: boolean; risk: boolean }): OrderFilter | null {
  if (!filter || !may.orders) return null
  return filter === 'high_risk' && !may.risk ? null : filter
}

// ---------- the row's chips ----------

/** One order chip: an i18n key with its values, except `text`, which is shown as it is (the order's number). */
export interface OrderChip { id: string; tone: ChipTone; icon?: IconName; key?: string; params?: Record<string, string>; text?: string }

const TO_CONFIRM = ['new', 'confirming', 'awaiting_deposit']
const STATUS_TONE: Record<ConversationOrder['status'], ChipTone> = { new: 'info', confirming: 'info', awaiting_deposit: 'warn', confirmed: 'trik', ready_to_ship: 'ok', shipped: 'mute' }

/**
 * The chips of a row's order, most useful first: its number, where it stands, then what needs a person (a deposit, a
 * high or medium refusal risk while it can still be refused, a call, a hold). `undefined`: this person may not see
 * orders, so nothing is shown; `null`: no open order.
 */
export function orderChips(order: ConversationOrder | null | undefined, f: { number: (n: string) => string; money: (m: Money) => string; callReason: (reason: string) => string }): OrderChip[] {
  if (order === undefined) return []
  if (order === null) return [{ id: 'order-none', tone: 'mute', key: 'inbox.row.noOrder' }]
  const open = TO_CONFIRM.includes(order.status)
  const chips: OrderChip[] = [{ id: 'order', tone: 'out', text: `#${f.number(order.number)}` }]
  if (order.status === 'shipped' && order.delivery_status === 'failed_attempt') chips.push({ id: 'order-delivery', tone: 'bad', icon: 'truck', key: 'inbox.byOrder.delivery_issue' })
  else if (open && order.deposit?.status === 'paid') chips.push({ id: 'order-paid', tone: 'ok', key: 'inbox.row.depositPaid' })
  else if (order.status === 'confirmed') chips.push({ id: 'order-status', tone: 'trik', key: 'ui.trikd' })
  else if (order.status === 'shipped' && order.courier) chips.push({ id: 'order-status', tone: 'mute', key: 'inbox.row.shippedBy', params: { courier: order.courier } })
  else chips.push({ id: 'order-status', tone: STATUS_TONE[order.status] ?? 'mute', key: `order.status.${order.status}` })
  if (order.needs_deposit && order.status !== 'awaiting_deposit' && order.deposit) chips.push({ id: 'order-deposit', tone: 'warn', key: 'powerups.flag.depositDue', params: { amount: f.money(order.deposit.due) } })
  if (open && order.risk && order.risk.band !== 'low') chips.push({ id: 'order-risk', tone: order.risk.band === 'high' ? 'bad' : 'warn', key: 'inbox.row.risk', params: { n: String(order.risk.score) } })
  // "Held: high risk" says both
  if (order.needs_call) chips.push({ id: 'order-call', tone: 'warn', icon: 'call', key: f.callReason(order.needs_call) })
  if (order.on_hold && order.needs_call !== 'risk_hold') chips.push({ id: 'order-held', tone: 'bad', key: 'powerups.flag.held' })
  return chips
}

// ---------- what happened to an order, between the messages ----------

export interface EventLine { key: string; params: Record<string, string>; tone: 'muted' | 'danger' | 'success'; icon: IconName | null }

interface Item { title: string; variant: string; quantity: number }
const text = (v: unknown): string => (typeof v === 'string' || typeof v === 'number' ? String(v) : '')
const amountOf = (v: unknown): number | null => (typeof v === 'number' && Number.isFinite(v) ? v : null)
function itemsOf(v: unknown): Item[] {
  const list = Array.isArray(v) ? v : (v as { items?: unknown } | null | undefined)?.items
  return (Array.isArray(list) ? list : []).filter((i): i is Record<string, unknown> => !!i && typeof i === 'object').map((i) => ({ title: text(i.title), variant: text(i.variant), quantity: Number(i.quantity) || 0 }))
}

/** The one thing an items change did, when it did one thing: another variant, or another quantity, of one item. */
export function itemsChange(before: unknown, after: unknown): { kind: 'variant' | 'quantity'; title: string; from: string; to: string } | null {
  const a = itemsOf(before)
  const b = itemsOf(after)
  if (!a.length || a.length !== b.length || a.some((i, n) => i.title !== b[n]!.title)) return null
  const changed = a.map((i, n) => ({ was: i, now: b[n]! })).filter(({ was, now }) => was.variant !== now.variant || was.quantity !== now.quantity)
  const one = changed[0]
  if (changed.length !== 1 || !one) return null
  if (one.was.quantity === one.now.quantity && one.was.variant && one.now.variant) return { kind: 'variant', title: one.was.title, from: one.was.variant, to: one.now.variant }
  if (one.was.variant === one.now.variant) return { kind: 'quantity', title: one.was.title, from: String(one.was.quantity), to: String(one.now.quantity) }
  return null
}

const PLAIN: Partial<Record<OrderEvent['type'], [EventLine['tone'], IconName | null]>> = {
  created: ['muted', 'orders'], order_held: ['danger', 'alert'], hold_released: ['muted', null], needs_call: ['muted', 'call'], address_fixed: ['muted', null], address_captured: ['muted', null],
  deposit_waived: ['muted', null], deposit_expired: ['danger', 'alert'], payment_link_sent: ['muted', 'card'], payment_link_cancelled: ['muted', null], payment_link_expired: ['muted', null], return_requested: ['muted', 'undo'],
}
const PAID: Partial<Record<OrderEvent['type'], EventLine['tone']>> = { deposit_requested: 'muted', deposit_paid: 'success', paid_online: 'success', payment_refunded: 'muted' }
const STATUSES = ['confirmed', 'cancelled', 'shipped', 'delivered', 'returned']
const DELIVERY = ['picked_up', 'in_transit', 'out_for_delivery', 'failed_attempt', 'delivered', 'returned']

/** A line of the chat for an order event (`inbox.event.*`), or null for a kind or a value this build has no words for. */
export function eventLine(e: OrderEvent, money: (amount: number) => string): EventLine | null {
  const data = (e.data ?? {}) as Record<string, unknown>
  const line = (key: string, tone: EventLine['tone'] = 'muted', icon: IconName | null = null, params: Record<string, string> = {}): EventLine => ({ key: `inbox.event.${key}`, params, tone, icon })
  const plain = PLAIN[e.type]
  if (plain) return line(e.type, ...plain)
  const paid = PAID[e.type]
  if (paid) {
    const amount = amountOf(data.amount)
    return amount === null ? line(e.type, paid, 'card') : line(`${e.type}_amount`, paid, 'card', { amount: money(amount) })
  }
  switch (e.type) {
    case 'status_changed': {
      const to = text(data.to)
      if (!STATUSES.includes(to)) return null
      return line(`status.${to}`, to === 'confirmed' || to === 'delivered' ? 'success' : to === 'returned' ? 'danger' : 'muted', to === 'confirmed' || to === 'delivered' ? 'check' : null)
    }
    case 'items_changed': {
      const one = itemsChange(data.before, data.after)
      return one ? line(`items_${one.kind}`, 'muted', null, { title: one.title, from: one.from, to: one.to }) : line('items_changed')
    }
    case 'risk_action': {
      const action = text(data.action)
      if (!['deposit', 'call', 'hold'].includes(action)) return null
      const [score, limit] = [amountOf(data.score), amountOf(data.threshold)]
      return score !== null && limit !== null ? line(`risk_${action}`, 'danger', 'alert', { score: String(score), limit: String(limit) }) : line(`risk_${action}_plain`, 'danger', 'alert')
    }
    case 'shipment_created':
      return text(data.courier) ? line('shipment_courier', 'muted', 'truck', { courier: text(data.courier) }) : line('shipment_created', 'muted', 'truck')
    case 'delivery_status': {
      const status = text(data.status)
      return DELIVERY.includes(status) ? line(`delivery.${status}`, status === 'failed_attempt' || status === 'returned' ? 'danger' : 'muted', 'truck') : null
    }
    default:
      return null
  }
}

export interface EventMark { id: string; created_at: string; event: OrderEvent }
export interface PaymentMark { id: string; created_at: string; payment: ConversationPayment }
export const isEventMark = (e: unknown): e is EventMark => !!e && typeof e === 'object' && 'event' in e && String((e as { id?: unknown }).id).startsWith('event-')
export const isPaymentMark = (e: unknown): e is PaymentMark => !!e && typeof e === 'object' && 'payment' in e && String((e as { id?: unknown }).id).startsWith('payment-')

/** The state an event says its payment link is in now: a link asked for long ago is on a page that is not read again. */
const SETTLES: Partial<Record<OrderEvent['type'], ConversationPayment['status']>> = { paid_online: 'paid', payment_link_cancelled: 'cancelled', payment_link_expired: 'expired', payment_refunded: 'refunded' }
export function settledPayments(payments: readonly ConversationPayment[], events: readonly OrderEvent[]): ConversationPayment[] {
  const now = new Map<string, ConversationPayment['status']>()
  for (const e of [...events].sort((a, b) => Date.parse(a.at) - Date.parse(b.at))) {
    const status = SETTLES[e.type]
    const link = text((e.data as Record<string, unknown> | null)?.link_id)
    if (status && link) now.set(link, status)
  }
  return payments.map((p) => (p.status === 'open' && now.has(p.id) ? { ...p, status: now.get(p.id)! } : p))
}

/**
 * The order events and payments among the timeline's entries, newest first like them. Left out: what the chat shows
 * already (`marked`: orders whose "created from this chat" line is there), a request whose payment card is there, and
 * kinds this build has no words for. A payment whose message is loaded (`carried`) sits under that message instead.
 */
export function withOrderActivity<E extends { id?: string; created_at?: string }>(entries: readonly E[], events: readonly OrderEvent[], payments: readonly ConversationPayment[], shown: { marked: ReadonlySet<string>; carried: ReadonlySet<string> }): (E | EventMark | PaymentMark)[] {
  const links = new Set(payments.map((p) => p.id))
  const deposits = new Set(payments.filter((p) => p.purpose === 'deposit').map((p) => p.order_id))
  const marks: (EventMark | PaymentMark)[] = []
  for (const e of events) {
    if (e.type === 'created' && shown.marked.has(e.order_id)) continue
    if (e.type === 'payment_link_sent' && links.has(text((e.data as Record<string, unknown> | null)?.link_id))) continue
    if (e.type === 'deposit_requested' && deposits.has(e.order_id)) continue
    if (!eventLine(e, String)) continue
    marks.push({ id: `event-${e.id}`, created_at: e.at, event: e })
  }
  for (const p of payments) if (!p.message_id || !shown.carried.has(p.message_id)) marks.push({ id: `payment-${p.id}`, created_at: p.at, payment: p })
  if (!marks.length) return [...entries]
  return [...entries, ...marks].sort((a, b) => Date.parse(b.created_at ?? '') - Date.parse(a.created_at ?? ''))
}

/**
 * Events or payments after a refresh of the newest page: that page's answer replaces its own time span, older pages stay
 * (as the notes do). `from`: the page's oldest message, or null when the page is the whole conversation.
 */
export function mergeActivity<T extends { id: string; at: string }>(loaded: readonly T[], fresh: readonly T[], from: string | null): T[] {
  const ids = new Set(fresh.map((x) => x.id))
  const kept = from ? loaded.filter((x) => !ids.has(x.id) && Date.parse(x.at) < Date.parse(from)) : []
  return [...fresh, ...kept].sort((a, b) => Date.parse(b.at) - Date.parse(a.at))
}

export const PAYMENT_TONE: Record<ConversationPayment['status'], ChipTone> = { open: 'warn', paid: 'ok', failed: 'bad', expired: 'mute', cancelled: 'mute', refunded: 'mute', waived: 'mute' }

// ---------- the numbers of the side panel ----------

/**
 * When to ask for the counts again. The API keeps an answer for `gap` ms, so an answer is only sure to include an event
 * when it was asked for `gap` after it: ask once soon after the event, and once more when the gap has passed. One request at
 * a time, and never two within the gap, however many events arrive.
 */
export function createCountsFeed(ask: () => Promise<number | null>, opts: { soon?: number; gap?: number; now?: () => number } = {}) {
  const soon = opts.soon ?? 300
  const now = opts.now ?? Date.now
  let gap = opts.gap ?? 5_000
  let timer: ReturnType<typeof setTimeout> | undefined
  let busy = false
  let stopped = false
  let afresh = false
  let askedAt = -Infinity
  let eventAt = -Infinity

  function plan(at: number) {
    clearTimeout(timer)
    timer = setTimeout(run, Math.max(0, at - now()))
  }
  async function run() {
    timer = undefined
    if (busy || stopped) return
    busy = true
    askedAt = now()
    try {
      const next = await ask()
      if (next !== null) gap = Math.max(1_000, next)
    } finally {
      busy = false
      if (stopped) afresh = false
      else if (afresh) {
        afresh = false
        plan(now())
      } else if (askedAt < eventAt + gap) plan(Math.max(askedAt, eventAt) + gap)
    }
  }
  return {
    /** Something the counts depend on changed. */
    poke() {
      eventAt = now()
      if (!busy && timer === undefined && !stopped) plan(Math.max(eventAt + soon, askedAt + gap))
    },
    /** Another workspace: ask at once, whatever was asked for the last one. */
    restart() {
      askedAt = -Infinity
      eventAt = -Infinity
      if (busy) afresh = true
      else plan(now())
    },
    stop() {
      stopped = true
      clearTimeout(timer)
    },
  }
}
