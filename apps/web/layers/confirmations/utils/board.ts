import { waitParts } from '../../orders/utils/home'
import { isDay } from '../../ui/utils/daterange'
import { toWesternDigits } from '../../ui/utils/format'
import { parseMinorUnits } from '../../ui/utils/money'

/** Pure helpers for the confirmation board (tested in tests/unit/board.spec.ts). */

export const STAGES = ['new', 'awaiting_customer', 'needs_call', 'confirmed', 'cancelled'] as const
export type Stage = (typeof STAGES)[number]
export const isStage = (v: unknown): v is Stage => typeof v === 'string' && (STAGES as readonly string[]).includes(v)

export const RISK_BANDS = ['high', 'medium', 'low'] as const
export type RiskBand = (typeof RISK_BANDS)[number]
export interface BandLimits { high_from: number; medium_from: number }

export interface BoardFilters {
  stage: Stage
  owner: '' | 'me' | 'unassigned'
  governorate: string
  /** The refusal-risk bands to show, high first; empty: every order. */
  risk: RiskBand[]
  minTotal: string
  maxTotal: string
  from: string
  to: string
}

export const emptyFilters = (stage: Stage = 'new'): BoardFilters => ({
  stage, owner: '', governorate: '', risk: [], minTotal: '', maxTotal: '', from: '', to: '',
})

/** Amounts are typed in pounds (or the shop's own currency, whose name may come along); the API takes minor units. Bad input is ignored. */
function minor(v: string, currency: string): number | undefined {
  return parseMinorUnits(toWesternDigits(v).replace(/[^\d.٫]/g, '').replace(/\.$/, ''), Number.MAX_SAFE_INTEGER, currency) ?? undefined
}
/** The API uses the ISO 3166-2:EG suffix (C, GZ, ALX…), as GET /addresses/governorates returns it, and the whole code for a Gulf region (SA-01, AE-DU), which the summary's cities can hold. */
const REGION = /^(?:[A-Z]{1,3}|[A-Z]{2}-[A-Z0-9]{1,3})$/
const isDate = (v: string) => /^\d{4}-\d{2}-\d{2}$/.test(v)

export interface BoardQuery {
  stage: Stage
  owner?: string
  governorate?: string
  min_risk?: number
  risk?: RiskBand
  min_total?: number
  max_total?: number
  placed_from?: string
  placed_to?: string
}

/**
 * GET /orders/board query for the filters (only what's set). The two days go out as they are, like the orders list's: the
 * API reads them as whole days of the shop, the last one included.
 *
 * Risk: the API takes one band, or a lowest score. High and medium together are every order from the medium band up
 * (`bands`: the seller's own limits).
 */
export function boardQuery(f: BoardFilters, bands: BandLimits | null = null, currency: string | null = 'EGP'): BoardQuery {
  const q: BoardQuery = { stage: f.stage }
  if (f.owner) q.owner = f.owner
  if (REGION.test(f.governorate)) q.governorate = f.governorate
  if (f.risk.length === 1) q.risk = f.risk[0]
  else if (f.risk.length === 2) q.min_risk = bands?.medium_from ?? 40
  // null: the shop's currency isn't known (yet), so nobody can say how much was typed
  const min = currency ? minor(f.minTotal, currency) : undefined
  const max = currency ? minor(f.maxTotal, currency) : undefined
  if (min !== undefined) q.min_total = min
  if (max !== undefined && (min === undefined || max >= min)) q.max_total = max
  if (isDate(f.from)) q.placed_from = f.from
  if (isDate(f.to) && (!isDate(f.from) || f.to >= f.from)) q.placed_to = f.to
  return q
}

/**
 * The bands after ticking or unticking one. High and medium can be on together; the API has no way to ask for low with
 * another one, so low stands alone, and all three are no filter.
 */
export function toggleBand(on: readonly RiskBand[], next: readonly string[]): RiskBand[] {
  const added = RISK_BANDS.find((b) => next.includes(b) && !on.includes(b))
  if (added === 'low') return ['low']
  return RISK_BANDS.filter((b) => next.includes(b) && (b !== 'low' || !added))
}

const text = (v: unknown, max = 20) => (typeof v === 'string' ? v.slice(0, max) : '')
/** The board's address (`?stage=&owner=&gov=&risk=&min=&max=&from=&to=`) as filters; anything malformed is left out. */
export function boardFiltersFrom(q: Record<string, unknown>): BoardFilters {
  const [from, to] = [isDay(q.from) ? q.from : '', isDay(q.to) ? q.to : '']
  const bands = text(q.risk).split(',')
  const risk = RISK_BANDS.filter((b) => bands.includes(b))
  return {
    stage: isStage(q.stage) ? q.stage : 'new',
    owner: q.owner === 'me' || q.owner === 'unassigned' ? q.owner : '',
    governorate: REGION.test(text(q.gov)) ? text(q.gov) : '',
    risk: risk.includes('low') && risk.length > 1 ? [] : risk, // the API can't ask for low with another band
    minTotal: text(q.min),
    maxTotal: text(q.max),
    ...(from && to && from <= to ? { from, to } : { from: '', to: '' }),
  }
}
export function boardFiltersTo(f: BoardFilters): Record<string, string | undefined> {
  return { stage: f.stage, owner: f.owner || undefined, gov: f.governorate || undefined, risk: f.risk.join(',') || undefined, min: f.minTotal || undefined, max: f.maxTotal || undefined, from: f.from || undefined, to: f.to || undefined }
}

/** The ageing timer: "12 min", "7 h 12 min", "2 d 3 h"; amber after an hour, red after six. */
export function waiting(seconds: number | null | undefined): { parts: { n: number; unit: 'd' | 'h' | 'm' }[]; tone: 'muted' | 'warning' | 'danger' } {
  const s = Math.max(0, Math.floor(seconds ?? 0))
  return { parts: waitParts(s), tone: s >= 6 * 3_600 ? 'danger' : s >= 3_600 ? 'warning' : 'muted' }
}

export interface BulkResult { order_id?: string; result?: string; code?: string }

/** The most orders one bulk request takes (POST /confirmation/bulk). */
export const BULK_MAX = 100
export const inChunks = <T>(list: readonly T[], size: number): T[][] => Array.from({ length: Math.ceil(list.length / size) }, (_, n) => list.slice(n * size, (n + 1) * size))

/** One line per outcome for the toast after a bulk action: done, skipped, failed (by reason). */
export function summarizeBulk(results: BulkResult[]): { done: number; skipped: number; notFound: number; errors: Record<string, number> } {
  const out = { done: 0, skipped: 0, notFound: 0, errors: {} as Record<string, number> }
  for (const r of results) {
    if (r.result === 'ok' || r.result === 'sent' || r.result === 'started' || r.result === 'queued') out.done++
    else if (r.result === 'skipped') out.skipped++
    else if (r.result === 'not_found') out.notFound++
    else {
      const code = r.code || 'unknown'
      out.errors[code] = (out.errors[code] ?? 0) + 1
    }
  }
  return out
}

/** Which orders in a selection a bulk action applies to; the API skips the rest anyway. */
export type BulkAction = 'confirm' | 'cancel' | 'remind' | 'call'
export function eligibleFor(action: BulkAction, stage: Stage): boolean {
  // an order in "Needs a call" is in the queue already
  if (action === 'call') return stage === 'new' || stage === 'awaiting_customer'
  if (stage === 'cancelled') return false
  if (stage === 'confirmed') return action === 'cancel'
  return true
}

const DELIVERY_EVENT = ['picked_up', 'in_transit', 'out_for_delivery', 'failed_attempt', 'delivered', 'returned']

/** What Trik told a store beyond the status (`store_updated.what`), and why a change stayed out of it (`store_update_failed.reason`). */
const STORE_WRITES = ['items', 'items-note', 'payment', 'payment-note']
const STORE_REFUSALS = ['changed-in-store', 'total-differs', 'not-editable', 'product-not-found', 'missing-scope', 'disconnected', 'no-answer', 'no-webhook']

/** i18n key and params for a timeline event. */
export function eventView(e: { type?: string; data?: Record<string, unknown> | null }): { key: string; params: Record<string, string> } {
  const data = e.data ?? {}
  const s = (v: unknown) => (typeof v === 'string' ? v : '')
  switch (e.type) {
    case 'status_changed':
      return { key: 'board.event.status_changed', params: { from: s(data.from), to: s(data.to) } }
    case 'created':
    case 'updated':
    case 'address_fixed':
    case 'address_flagged':
    case 'address_unflagged':
    case 'address_requested':
    case 'address_reply':
    case 'address_captured':
    case 'note_changed':
    case 'owner_changed':
    case 'confirmation_sent':
    case 'confirmation_reminder':
    case 'confirmation_escalated':
    case 'needs_call':
    case 'needs_call_cleared':
    case 'confirmation_reask':
    case 'items_changed':
    case 'change_requested':
    case 'change_request_details':
    case 'change_menu_sent':
    case 'change_approved':
    case 'change_rejected':
    case 'change_notice_sent':
    case 'change_notice_skipped':
    case 'shipment_created':
    case 'shipping_update_sent':
    case 'shipping_update_skipped':
    case 'review_requested':
    case 'review_answered':
    case 'review_skipped':
    case 'order_held': // the confirmation power-ups (#188, #190–#194, #198), to upsell_failed
    case 'hold_released':
    case 'deposit_requested':
    case 'deposit_paid':
    case 'deposit_waived':
    case 'deposit_expired':
    case 'deposit_failed':
    case 'deposit_reminder':
    case 'payment_on_closed_link': // money nobody expected: the team gives it back or keeps it on purpose
    case 'payment_mismatch':
    case 'order_checks':
    case 'stock_short': // the customer said yes to something that isn't there (#199)
    case 'stock_accepted':
    case 'confirmed_short':
    case 'upsell_offered':
    case 'upsell_accepted':
    case 'upsell_declined':
    case 'upsell_failed':
    case 'return_requested': // couriers (#196, #197)
    case 'delivery_rescheduled':
    case 'delivery_address_sent':
      return { key: `board.event.${e.type}`, params: {} }
    case 'risk_action':
      return ['deposit', 'call', 'hold'].includes(s(data.action))
        ? { key: `board.event.risk_action_${s(data.action)}`, params: { score: typeof data.score === 'number' ? String(data.score) : '' } }
        : { key: 'board.event.other', params: {} }
    case 'confirmation_reply':
      return { key: 'board.event.confirmation_reply', params: { action: s(data.action) } }
    case 'confirmation_failed':
      return { key: 'board.event.confirmation_failed', params: {} }
    case 'store_updated': {
      // where a store has no field for it, the seller hears what is left to do there
      const what = (Array.isArray(data.what) ? data.what : []).find((w): w is string => STORE_WRITES.includes(w))
      return { key: what ? `board.event.store_wrote.${what}` : 'board.event.store_updated', params: { store: s(data.store) } }
    }
    case 'store_update_failed':
      return { key: STORE_REFUSALS.includes(s(data.reason)) ? `board.event.store_refused.${s(data.reason)}` : 'board.event.store_update_failed', params: { store: s(data.store) } }
    case 'courier_amount_differs':
      return { key: 'board.event.courier_amount_differs', params: {} }
    case 'delivery_status': {
      const status = s(data.status) || s(data.to)
      return DELIVERY_EVENT.includes(status) ? { key: `board.event.delivery.${status}`, params: {} } : { key: 'board.event.delivery.other', params: {} }
    }
    case 'discount_typed': // what an agent decided in the order form (#112): who is on the entry, how much is in it
    case 'shipping_typed':
      return { key: `board.event.${e.type}`, params: { amount: typeof data.amount === 'number' ? String(data.amount) : '', currency: s(data.currency) } }
    case 'sold_without_stock':
      return { key: 'board.event.sold_without_stock', params: { items: (Array.isArray(data.items) ? data.items : []).map((i: { title?: unknown; variant?: unknown }) => [s(i?.title), s(i?.variant)].filter(Boolean).join(' · ')).filter(Boolean).join('، ') } }
    case 'risk_flagged':
      return { key: 'board.event.risk_flagged', params: { score: typeof data.score === 'number' ? String(data.score) : '' } }
    default:
      return { key: 'board.event.other', params: {} }
  }
}

/** Why an order needs a call, as the board's Step column says it (`board.callReason.<reason>`); unknown reasons read "Needs a call". */
export const CALL_REASONS = ['no_reply', 'change_requested', 'send_failed', 'no_number', 'address_unclear', 'address_no_reply', 'risk_hold', 'risk_call', 'customer_replied', 'not_on_whatsapp', 'invalid_number', 'duplicate', 'deposit_expired', 'out_of_stock', 'team_request'] as const
export const isCallReason = (v: unknown): v is (typeof CALL_REASONS)[number] => typeof v === 'string' && (CALL_REASONS as readonly string[]).includes(v)

/**
 * The call queue's reasons with how many calls each has (`meta.reasons`), in the order the app lists them. Codes this build has no
 * words for are one line, `other`; `codes` is what to ask the API for.
 */
export function callReasons(counts: Record<string, number> | null | undefined): { key: string; codes: string[]; count: number }[] {
  const out = new Map<string, { key: string; codes: string[]; count: number }>()
  for (const [code, n] of Object.entries(counts ?? {})) {
    if (!n) continue
    const key = isCallReason(code) ? code : 'other'
    const at = out.get(key) ?? { key, codes: [], count: 0 }
    out.set(key, { key, codes: [...at.codes, code], count: at.count + n })
  }
  const order = [...CALL_REASONS, 'other'] as string[]
  return [...out.values()].sort((a, b) => order.indexOf(a.key) - order.indexOf(b.key))
}

/** A confirmation run's statuses and outcomes the UI has names for (`board.run.statusName`, `board.run.outcomeName`). */
export const RUN_STATUSES = ['pending', 'sent', 'resolved', 'escalated', 'awaiting_address', 'awaiting_change', 'failed', 'skipped'] as const
export const RUN_OUTCOMES = ['confirmed', 'cancelled', 'change_requested', 'no_reply', 'settled_elsewhere', 'address-needs-fix', 'address_requested', 'address_unclear', 'address_no_reply', 'no_number', 'send_failed', 'deposit_requested', 'customer_replied', 'not_on_whatsapp', 'invalid_number', 'duplicate', 'risk_hold', 'risk_call', 'out_of_stock'] as const

/** Optimistic move: the list without an order that just left the stage, and the stage counts after it (never below 0). */
export function withoutOrder<T extends { id: string }>(rows: readonly T[], counts: Partial<Record<Stage, number>>, id: string, from: Stage, to: Stage | null): { rows: T[]; counts: Partial<Record<Stage, number>>; index: number } {
  const index = rows.findIndex((o) => o.id === id)
  if (index === -1) return { rows: [...rows], counts: { ...counts }, index }
  const next = { ...counts, [from]: Math.max(0, (counts[from] ?? 0) - 1) }
  if (to && to !== from) next[to] = (counts[to] ?? 0) + 1
  return { rows: rows.filter((o) => o.id !== id), counts: next, index }
}

/** The flags an order can carry from the confirmation power-ups (#190, #191, #198), in the order the UI shows them. */
export const ORDER_CHECKS = ['duplicate_phone', 'duplicate_address', 'invalid_number', 'not_on_whatsapp', 'sold_without_stock'] as const
export type OrderCheck = (typeof ORDER_CHECKS)[number]
export const isOrderCheck = (v: unknown): v is OrderCheck => typeof v === 'string' && (ORDER_CHECKS as readonly string[]).includes(v)

export interface PowerupFlag { key: string; tone: 'warning' | 'danger' | 'info' | 'success' | 'neutral'; params?: Record<string, string> }

/**
 * The chips an order shows on the board and its page: held, a deposit due or paid, its risk action, and the checks it
 * failed. `money` formats the deposit. Unknown values are skipped, never shown as codes.
 */
export function powerupFlags(o: { hold?: { reason?: string } | null; deposit?: { status?: string; due?: { amount: number; currency: string }; paid?: { amount: number; currency: string } | null } | null; checks?: string[] | null; risk_action?: string | null } | null | undefined, money: (m: { amount: number; currency: string }) => string): PowerupFlag[] {
  if (!o) return []
  const flags: PowerupFlag[] = []
  if (o.hold) flags.push({ key: 'powerups.flag.held', tone: 'danger' })
  if (o.deposit?.status === 'requested' && o.deposit.due) flags.push({ key: 'powerups.flag.depositDue', tone: 'warning', params: { amount: money(o.deposit.due) } })
  else if (o.deposit?.status === 'paid' && (o.deposit.paid ?? o.deposit.due)) flags.push({ key: 'powerups.flag.depositPaid', tone: 'success', params: { amount: money((o.deposit.paid ?? o.deposit.due)!) } })
  else if (o.deposit?.status === 'waived') flags.push({ key: 'powerups.flag.depositWaived', tone: 'neutral' })
  if (o.risk_action === 'call' && !o.hold) flags.push({ key: 'powerups.flag.riskCall', tone: 'warning' })
  for (const c of o.checks ?? []) if (isOrderCheck(c)) flags.push({ key: `powerups.check.${c}`, tone: c === 'invalid_number' ? 'danger' : 'warning' })
  return flags
}

const OPEN_STATUSES = ['new', 'confirming', 'awaiting_deposit']

/**
 * Why an order cannot be confirmed from the board right now, or null when it can: it is not open any more, a change is
 * waiting for a decision, it is held, its deposit is not in yet, or its address needs fixing. The API refuses all of
 * these too (409) except a waiting change: confirming then would confirm what the customer no longer wants.
 */
export function confirmBlock(o: { status?: string; next_action?: string | null; change_request?: { status?: string } | null; hold?: unknown; deposit?: { status?: string } | null } | null | undefined): 'closed' | 'address' | 'change' | 'held' | 'deposit' | null {
  if (!o || !o.status || !OPEN_STATUSES.includes(o.status)) return 'closed'
  if (o.change_request?.status === 'pending') return 'change'
  if (o.hold) return 'held'
  if (o.deposit?.status === 'requested') return 'deposit'
  if (o.next_action === 'fix_address') return 'address'
  return null
}

/** A selection split by what Confirm would do: the orders it can confirm, and the others by reason (W8's note under the bar). */
export function splitForConfirm<T extends { id: string; number?: string }>(orders: (T & Parameters<typeof confirmBlock>[0])[]): { ok: T[]; change: T[]; held: T[]; deposit: T[]; address: T[] } {
  const out = { ok: [] as T[], change: [] as T[], held: [] as T[], deposit: [] as T[], address: [] as T[] }
  for (const o of orders) {
    const why = confirmBlock(o)
    if (why === null) out.ok.push(o)
    else if (why !== 'closed') out[why].push(o)
  }
  return out
}

/**
 * The rows to draw while the confirm signature plays (M6): an order just confirmed has left the server's list, and
 * stays on screen at its place until its chip has been read. `pinned` holds it with the index it had.
 */
export function withPinned<T extends { id: string }>(rows: readonly T[], pinned: ReadonlyMap<string, { row: T; index: number }>): T[] {
  if (!pinned.size) return rows as T[]
  const out = rows.filter((r) => !pinned.has(r.id))
  for (const { row, index } of [...pinned.values()].sort((a, b) => a.index - b.index)) out.splice(Math.min(index, out.length), 0, row)
  return out
}

/**
 * The stage counts as the page shows them while rows are pinned: the count moves when the row leaves, not at the press.
 * `pinned`: the pinned rows that the counts have already moved (a bulk action's rows are still counted until the refresh).
 */
export function countsWithPinned(counts: Partial<Record<Stage, number>>, stage: Stage, pinned: number): Partial<Record<Stage, number>> {
  if (!pinned || stage === 'confirmed') return counts
  return { ...counts, [stage]: (counts[stage] ?? 0) + pinned, confirmed: Math.max(0, (counts.confirmed ?? 0) - pinned) }
}

/** The icon and tone of a timeline event (UiTimeline): messages are chats, money is a card, a problem is red. */
export function eventLook(type: string | undefined, data?: Record<string, unknown> | null): { icon: 'orders' | 'chat' | 'call' | 'card' | 'alert' | 'edit' | 'truck' | 'check' | 'x' | 'flag' | 'user' | 'store' | 'star' | 'undo' | 'clock'; tone: 'neutral' | 'info' | 'success' | 'warning' | 'danger' } {
  const kind = type ?? ''
  if (kind === 'created') return { icon: 'orders', tone: 'neutral' }
  if (kind === 'status_changed') {
    const to = data?.to
    if (to === 'confirmed' || to === 'delivered') return { icon: 'check', tone: 'success' }
    if (to === 'cancelled' || to === 'returned') return { icon: 'x', tone: 'danger' }
    return { icon: 'clock', tone: 'info' }
  }
  if (/failed$/.test(kind) || ['deposit_expired', 'payment_on_closed_link', 'payment_mismatch', 'courier_amount_differs'].includes(kind)) return { icon: 'alert', tone: 'danger' }
  if (kind === 'discount_typed' || kind === 'shipping_typed') return { icon: 'card', tone: 'neutral' }
  if (kind === 'sold_without_stock') return { icon: 'alert', tone: 'warning' }
  if (kind.startsWith('deposit_')) return { icon: 'card', tone: kind === 'deposit_paid' ? 'success' : 'warning' }
  if (kind === 'delivery_status') {
    const s = data?.status ?? data?.to
    return { icon: 'truck', tone: s === 'delivered' ? 'success' : s === 'failed_attempt' || s === 'returned' ? 'danger' : 'info' }
  }
  if (kind.startsWith('shipment_') || kind.startsWith('shipping_') || kind.startsWith('delivery_')) return { icon: 'truck', tone: 'info' }
  if (kind.startsWith('return_')) return { icon: 'undo', tone: 'warning' }
  if (kind.startsWith('review_')) return { icon: 'star', tone: 'neutral' }
  if (kind === 'needs_call' || kind === 'needs_call_cleared' || kind === 'confirmation_escalated') return { icon: 'call', tone: kind === 'needs_call_cleared' ? 'success' : 'warning' }
  if (/^(risk_|order_held|order_checks|address_flagged|stock_short|confirmed_short)/.test(kind)) return { icon: 'alert', tone: 'warning' }
  if (kind === 'address_captured' || kind === 'address_fixed' || kind === 'hold_released' || kind === 'change_approved') return { icon: 'check', tone: 'success' }
  if (kind === 'owner_changed') return { icon: 'user', tone: 'neutral' }
  // a note only: somebody still has to act on it in the store
  if (kind === 'store_updated') return { icon: 'store', tone: Array.isArray(data?.what) && data.what.some((w) => w === 'items-note' || w === 'payment-note') ? 'warning' : 'neutral' }
  if (/^(confirmation_|address_re|change_|upsell_)/.test(kind)) return { icon: 'chat', tone: 'success' }
  return { icon: 'edit', tone: 'neutral' }
}
