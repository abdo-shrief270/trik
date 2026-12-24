/** Pure helpers for delivery rescue and returns (W9). Tested in tests/unit/returns.spec.ts. */
import type { ChipTone } from '../../ui/utils/kit'

export const RETURN_STATUSES = ['requested', 'approved', 'rejected', 'pickup_booked', 'picked_up', 'received', 'refunded', 'exchanged', 'closed', 'cancelled'] as const
export type ReturnStatus = (typeof RETURN_STATUSES)[number]
export const isReturnStatus = (v: unknown): v is ReturnStatus => typeof v === 'string' && (RETURN_STATUSES as readonly string[]).includes(v)

/** The returns list's views in the side panel: everything not settled yet (`open`), one status each, and all of them. */
export const RETURN_VIEWS = ['open', 'requested', 'approved', 'pickup_booked', 'received', 'refunded', 'exchanged', 'rejected', 'cancelled', 'all'] as const
export type ReturnView = (typeof RETURN_VIEWS)[number]
export const isReturnView = (v: unknown): v is ReturnView => typeof v === 'string' && (RETURN_VIEWS as readonly string[]).includes(v)

export const RETURN_REASONS = ['damaged', 'wrong_item', 'not_as_described', 'size', 'changed_mind', 'late', 'other'] as const

export const isReturnReason = (v: unknown): v is (typeof RETURN_REASONS)[number] => typeof v === 'string' && (RETURN_REASONS as readonly string[]).includes(v)

export interface ReturnFilters { kind: 'return' | 'exchange' | null; reason: (typeof RETURN_REASONS)[number] | null; courier: string | null }
/** What narrows the returns list, as the address has it (?kind=, ?reason=, ?courier=); anything else is left out. */
export function returnFiltersFrom(q: Record<string, unknown>): ReturnFilters {
  const courier = typeof q.courier === 'string' ? q.courier.trim() : ''
  return { kind: q.kind === 'return' || q.kind === 'exchange' ? q.kind : null, reason: isReturnReason(q.reason) ? q.reason : null, courier: courier && [...courier].length <= 60 ? courier : null }
}

/** How many returns a view holds, from the list's counts: every status for `all`. */
export function returnViewCount(view: ReturnView, counts: { open: number; status: Record<string, number> } | null | undefined): number | null {
  if (!counts) return null
  if (view === 'open') return counts.open
  return view === 'all' ? Object.values(counts.status).reduce((n, x) => n + x, 0) : counts.status[view] ?? 0
}

export function returnTone(status: string | undefined): ChipTone {
  if (status === 'requested') return 'warn'
  if (status === 'approved' || status === 'pickup_booked' || status === 'picked_up') return 'info'
  if (status === 'received' || status === 'refunded' || status === 'exchanged') return 'ok'
  if (status === 'rejected') return 'bad'
  return 'mute'
}

export type ReturnAction = 'approve' | 'reject' | 'cancel' | 'pickup' | 'receive' | 'resolve'

/** What can be done to a return now, the main action first (the API answers 409 `return-transition` for anything else). */
export function returnActions(status: string | undefined): ReturnAction[] {
  switch (status) {
    case 'requested': return ['approve', 'reject', 'cancel']
    case 'approved': return ['pickup', 'receive', 'cancel']
    case 'pickup_booked':
    case 'picked_up': return ['receive']
    case 'received': return ['resolve']
    default: return []
  }
}

/** Where a return stands on its way: requested, decided, pickup, received, settled. Each step is done, current or next. */
export function returnSteps(status: string | undefined): { id: 'requested' | 'decision' | 'pickup' | 'received' | 'settled'; state: 'done' | 'current' | 'next' | 'stopped' }[] {
  const at = { requested: 1, approved: 2, pickup_booked: 2, picked_up: 3, received: 4, refunded: 5, exchanged: 5, closed: 5 }[status ?? ''] ?? 0
  const stopped = status === 'rejected' || status === 'cancelled'
  return (['requested', 'decision', 'pickup', 'received', 'settled'] as const).map((id, n) => ({
    id,
    state: stopped ? (n === 0 ? 'done' : n === 1 ? 'stopped' : 'next') : n < at ? 'done' : n === at ? 'current' : 'next',
  }))
}

export const RESCUE_VIEWS = ['needs_agent', 'waiting', 'rescued'] as const
export type RescueView = (typeof RESCUE_VIEWS)[number]

/** Which side-panel view a rescue belongs to, or null (skipped, expired or closed: nothing to do). */
export function rescueView(status: string | undefined): RescueView | null {
  if (status === 'needs_agent') return 'needs_agent'
  if (status === 'scheduled' || status === 'sent' || status === 'awaiting_address') return 'waiting'
  if (status === 'rescheduled' || status === 'address_updated') return 'rescued'
  return null
}

/** The button a rescue that needs a person gets: a new day when the customer picked none, the address when they sent one. */
export function rescueAction(r: { status?: string; answer?: string | null }): 'reschedule' | 'fix_address' | null {
  if (r.status !== 'needs_agent') return null
  return r.answer === 'address' ? 'fix_address' : 'reschedule'
}

/** Is the deadline within the next 12 hours (shown in red)? */
export function closesSoon(iso: string | null | undefined, now: number = Date.now()): boolean {
  if (!iso) return false
  const at = new Date(iso).getTime()
  return Number.isFinite(at) && at - now < 12 * 3_600_000
}

interface OrderLine { title?: string; quantity?: number }
export interface ReturnDraft { kind: 'return' | 'exchange'; reason_code: (typeof RETURN_REASONS)[number]; reason: string; quantities: number[] }

/**
 * POST /orders/{order}/returns from the form: the items ticked with their quantities (never more than ordered), left
 * out when the whole order comes back (the API's default). Null when nothing is ticked.
 */
export function returnBody(d: ReturnDraft, items: readonly OrderLine[]): { kind: 'return' | 'exchange'; reason_code: ReturnDraft['reason_code']; reason: string | null; items?: { title: string; quantity: number }[] } | null {
  const lines = items.map((i, n) => ({ title: i.title ?? '', quantity: Math.min(i.quantity ?? 1, Math.max(0, Math.floor(d.quantities[n] ?? 0))) })).filter((i) => i.quantity > 0 && i.title)
  if (items.length && !lines.length) return null
  const whole = lines.length === items.length && lines.every((l, n) => l.quantity === (items[n]?.quantity ?? 1))
  return { kind: d.kind, reason_code: d.reason_code, reason: d.reason.trim() || null, ...(whole || !items.length ? {} : { items: lines }) }
}

const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/webp']
export const MAX_RETURN_PHOTOS = 5
/** Up to five JPEG, PNG or WebP photos (the API checks their bytes again). */
export const photosOk = (files: readonly { type: string }[]): boolean => files.length <= MAX_RETURN_PHOTOS && files.every((f) => PHOTO_TYPES.includes(f.type))

/** The days a courier can be asked for: tomorrow to 14 days ahead (the API's own limits), from today in the shop's zone. */
export function rescheduleDays(today: string): { min: string; max: string } {
  const day = (n: number) => new Date(Date.parse(`${today}T00:00:00Z`) + n * 86_400_000).toISOString().slice(0, 10)
  return { min: day(1), max: day(14) }
}

export interface PagedRow { id: string; created_at?: string; status?: string }
type Cursors = Record<string, string>

/**
 * A quiet refresh asks for each status's first page only: what was loaded after it stays, with the place to go on
 * from. A row that belongs in a first page and is not in it has left the list. Pure; tested in returns.spec.ts.
 */
export function laterPages<T extends PagedRow>(before: { rows: readonly T[]; cursors: Cursors }, fresh: { pages: readonly { status: string; data: readonly T[] }[]; next: Cursors }): { rows: T[]; cursors: Cursors } {
  const rows: T[] = []
  const cursors: Cursors = {}
  for (const { status, data } of fresh.pages) {
    const more = fresh.next[status]
    if (!more) continue // this status fits in its first page
    const end = data.map((x) => x.created_at ?? '').sort()[0] ?? ''
    const later = before.rows.filter((x) => (fresh.pages.length === 1 || x.status === status) && (x.created_at ?? '') < end)
    rows.push(...later)
    const next = later.length ? before.cursors[status] : more
    if (next) cursors[status] = next
  }
  return { rows, cursors }
}
