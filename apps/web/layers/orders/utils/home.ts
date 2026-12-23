/**
 * Home's "Do next" (W2): one list of the work that is waiting, built from what the API already says about orders,
 * delivery rescues and conversations, sorted by what loses money first. Pure; tested in tests/unit/home.spec.ts.
 */
import { minorToMajor } from '../../ui/utils/format'

interface Money { amount: number; currency: string }

export interface NextOrder {
  id: string
  number?: string
  status?: string
  stage?: string
  next_action?: string | null
  contact_id?: string
  conversation_id?: string | null
  customer?: { name?: string | null; phone?: string }
  total?: Money
  risk_score?: number | null
  waiting_seconds?: number
  needs_call?: { since?: string; reason?: string } | null
  change_request?: { status?: string } | null
  hold?: { reason?: string } | null
  deposit?: { status?: string; due?: Money; paid?: Money | null } | null
  address?: { needs_fix?: boolean } | null
}
export interface NextRescue { id: string; order_id?: string; order_number?: string | null; customer_name?: string | null; status?: string; reason?: string | null; attempt?: number; expires_at?: string | null }
export interface NextConversation { id?: string; unread_count?: number; contact?: { id?: string; name?: string | null; phone?: string | null } | null; last_message?: { preview?: string | null; at?: string } | null }

export type NextKind = 'rescue' | 'review_change' | 'deposit_paid' | 'call' | 'fix_address' | 'held' | 'confirm' | 'deposit_due' | 'reply'

export interface NextItem {
  id: string
  kind: NextKind
  orderId?: string
  conversationId?: string
  contactId?: string
  number?: string
  name: string
  phone?: string
  total?: Money
  risk?: number | null
  /** Seconds the order has waited, or when the rescue closes. */
  waiting?: number
  closesAt?: string | null
  reason?: string | null
  preview?: string | null
  deposit?: Money
  weight: number
}

/** What each kind of work is worth, before the order's own value and risk break ties. Higher loses money sooner. */
export const NEXT_WEIGHT: Record<NextKind, number> = { rescue: 900, review_change: 800, deposit_paid: 700, call: 600, fix_address: 500, held: 400, confirm: 300, deposit_due: 200, reply: 100 }

const OPEN = ['new', 'confirming', 'awaiting_deposit']

/** The one thing an open order needs from a person now, or null (it is waiting for the customer). */
export function orderNeeds(o: NextOrder): NextKind | null {
  if (!o.status || !OPEN.includes(o.status)) return null
  if (o.change_request?.status === 'pending') return 'review_change'
  if (o.hold) return 'held'
  if (o.next_action === 'fix_address' || o.address?.needs_fix) return 'fix_address'
  if (o.deposit?.status === 'paid') return 'deposit_paid'
  if (o.stage === 'needs_call' || o.needs_call) return 'call'
  if (o.deposit?.status === 'requested') return 'deposit_due'
  if (o.stage === 'new') return 'confirm'
  return null
}

/** Money at stake in an order, for sorting: its total weighted by its refusal risk (unknown risk counts as middling). */
const stake = (o: NextOrder) => minorToMajor(o.total?.amount ?? 0, o.total?.currency) * (0.5 + (o.risk_score ?? 50) / 100)

/**
 * The list: every order that needs a person, open delivery rescues and unread conversations of one's own, at most
 * `limit`. Within a kind the order with more money at stake comes first, then the one that has waited longest.
 */
export function doNext(input: { orders: NextOrder[]; rescues?: NextRescue[]; conversations?: NextConversation[] }, limit = 7): NextItem[] {
  const items: NextItem[] = []
  const seen = new Set<string>()
  for (const r of input.rescues ?? []) {
    if (r.status !== 'needs_agent' || !r.order_id || seen.has(r.order_id)) continue
    seen.add(r.order_id)
    items.push({ id: `rescue:${r.id}`, kind: 'rescue', orderId: r.order_id, number: r.order_number ?? undefined, name: r.customer_name ?? '', reason: r.reason, closesAt: r.expires_at, waiting: r.attempt, weight: NEXT_WEIGHT.rescue })
  }
  for (const o of input.orders) {
    const kind = orderNeeds(o)
    if (!kind || seen.has(o.id)) continue
    seen.add(o.id)
    items.push({
      id: `order:${o.id}`, kind, orderId: o.id, conversationId: o.conversation_id ?? undefined, contactId: o.contact_id, number: o.number, name: o.customer?.name ?? '', phone: o.customer?.phone,
      total: o.total, risk: o.risk_score ?? null, waiting: o.waiting_seconds, reason: o.needs_call?.reason ?? o.hold?.reason ?? null,
      deposit: o.deposit?.paid ?? o.deposit?.due, weight: NEXT_WEIGHT[kind] + Math.min(99, stake(o) / 100),
    })
  }
  for (const c of input.conversations ?? []) {
    if (!c.id || !(c.unread_count ?? 0)) continue
    items.push({ id: `chat:${c.id}`, kind: 'reply', conversationId: c.id, contactId: c.contact?.id, name: c.contact?.name ?? '', phone: c.contact?.phone ?? undefined, preview: c.last_message?.preview ?? null, weight: NEXT_WEIGHT.reply })
  }
  return items
    .sort((a, b) => b.weight - a.weight || (b.waiting ?? 0) - (a.waiting ?? 0) || a.id.localeCompare(b.id))
    .slice(0, limit)
}

/** Morning until noon, afternoon until 17:00, then evening: the greeting's key. */
export function dayPart(hour: number): 'morning' | 'afternoon' | 'evening' {
  return hour >= 5 && hour < 12 ? 'morning' : hour >= 12 && hour < 17 ? 'afternoon' : 'evening'
}

/** A wait as one or two units, "2 h 5 min": the number and its unit key (`board.unit.*`), for any list that shows it. */
export function waitParts(seconds: number | null | undefined): { n: number; unit: 'd' | 'h' | 'm' }[] {
  const s = Math.max(0, Math.floor(seconds ?? 0))
  const d = Math.floor(s / 86_400)
  const h = Math.floor((s % 86_400) / 3_600)
  const m = Math.floor((s % 3_600) / 60)
  const parts: { n: number; unit: 'd' | 'h' | 'm' }[] = d ? [{ n: d, unit: 'd' }, { n: h, unit: 'h' }] : h ? [{ n: h, unit: 'h' }, { n: m, unit: 'm' }] : [{ n: m, unit: 'm' }]
  return parts.filter((p, i) => i === 0 || p.n > 0)
}

/** The hour now in a time zone (0 to 23), for the greeting: the shop's clock, not the laptop's. */
export function hourIn(timeZone: string, now: Date = new Date()): number {
  const h = Number(new Intl.DateTimeFormat('en-GB', { hour: '2-digit', hourCycle: 'h23', timeZone }).format(now))
  return Number.isFinite(h) ? h : now.getHours()
}

interface TeamAgent { user_id: string; name?: string | null; status: string; open_conversations: number }

/** "Team now": yourself first, then who is online, away, offline; the busiest first within each; at most `limit`. */
export function teamNow<T extends TeamAgent>(agents: readonly T[], me: string | null | undefined, limit = 6): T[] {
  const rank = (a: T) => (a.user_id === me ? 0 : a.status === 'online' ? 1 : a.status === 'away' ? 2 : 3)
  return [...agents].sort((a, b) => rank(a) - rank(b) || b.open_conversations - a.open_conversations || (a.name ?? '').localeCompare(b.name ?? '')).slice(0, limit)
}
