/** The orders list's filters (W5): the address, the API's query and what is on. Pure; tested in tests/unit/ordersList.spec.ts. */
import { isDay } from '../../ui/utils/daterange'
import { toWesternDigits } from '../../ui/utils/format'
import { isOrderStatus, type OrderStatus } from './orders'

export const PAYMENTS = ['cod', 'prepaid', 'deposit'] as const
export type Payment = (typeof PAYMENTS)[number]
export const SOURCES = ['shopify', 'easyorders', 'woocommerce', 'custom', 'chat'] as const
export type OrderSource = (typeof SOURCES)[number]
export type ProfitSign = 'profitable' | 'loss'
/** The API takes this many couriers in one filter, of this many characters. */
export const COURIERS_MAX = 10
const COURIER_LENGTH = 60

export interface OrderFilters {
  status: OrderStatus | null
  /** Only orders whose address needs fixing. */
  fix: boolean
  payment: Payment[]
  courier: string[]
  source: OrderSource[]
  /** Whole days where the shop is, both included. */
  from: string | null
  to: string | null
  profit: ProfitSign | null
}
export const noOrderFilters = (): OrderFilters => ({ status: null, fix: false, payment: [], courier: [], source: [], from: null, to: null, profit: null })

const words = (v: unknown): string[] => (typeof v === 'string' ? [...new Set(v.split(',').map((x) => x.trim()).filter(Boolean))] : [])
const known = <T extends string>(all: readonly T[], v: unknown): T[] => { const asked = words(v); return all.filter((x) => asked.includes(x)) }

/** The filters in the address; anything malformed is left out. What is searched for is never there. */
export function orderFiltersFrom(q: Record<string, unknown>): OrderFilters {
  const [from, to] = [isDay(q.from) ? q.from : null, isDay(q.to) ? q.to : null]
  return {
    status: isOrderStatus(q.status) ? q.status : null,
    fix: q.fix === '1',
    payment: known(PAYMENTS, q.pay),
    courier: words(q.courier).filter((c) => [...c].length <= COURIER_LENGTH).slice(0, COURIERS_MAX),
    source: known(SOURCES, q.src),
    ...(from && to && from <= to ? { from, to } : { from: null, to: null }), // one end alone has no place on the screen
    profit: q.profit === 'profitable' || q.profit === 'loss' ? q.profit : null,
  }
}
export function orderFiltersTo(f: OrderFilters): Record<string, string | undefined> {
  return {
    status: f.status ?? undefined, fix: f.fix ? '1' : undefined, pay: f.payment.join(',') || undefined, courier: f.courier.join(',') || undefined,
    src: f.source.join(',') || undefined, from: f.from ?? undefined, to: f.to ?? undefined, profit: f.profit ?? undefined,
  }
}

export interface OrdersQuery { status?: OrderStatus; needs_address_fix?: boolean; payment?: string; courier?: string; source?: string; placed_from?: string; placed_to?: string; profit?: ProfitSign; q?: string }

/**
 * The query of GET /orders, its counts and its export. `sees.profit` false leaves the profit filter out (the API answers
 * 403 to the whole list otherwise). The three payment kinds together are every order: no filter.
 */
export function ordersQuery(f: OrderFilters, q: string | null, sees: { profit: boolean }): OrdersQuery {
  return {
    ...(f.status ? { status: f.status } : {}),
    ...(f.fix ? { needs_address_fix: true } : {}),
    ...(f.payment.length && f.payment.length < PAYMENTS.length ? { payment: f.payment.join(',') } : {}),
    ...(f.courier.length ? { courier: f.courier.join(',') } : {}),
    ...(f.source.length && f.source.length < SOURCES.length ? { source: f.source.join(',') } : {}),
    ...(f.from ? { placed_from: f.from } : {}),
    ...(f.to ? { placed_to: f.to } : {}),
    ...(f.profit && sees.profit ? { profit: f.profit } : {}),
    ...(q ? { q } : {}),
  }
}

/** How many filters are on, the status aside (it has its own place). */
export const orderFilterCount = (f: OrderFilters): number => [f.fix, f.payment.length, f.courier.length, f.source.length, f.from || f.to, f.profit].filter(Boolean).length

/**
 * What was typed in the orders search, as the API takes it: an order number with or without `#`, a tracking number, a
 * name or the start of a phone; Western digits, 2 to 100 characters. Null: too short to ask.
 */
export function orderSearchTerm(typed: string | null | undefined): string | null {
  const text = [...toWesternDigits(typed ?? '').trim().replace(/\s+/g, ' ')].slice(0, 100).join('')
  return [...text].length >= 2 ? text : null
}
/** Is it a phone number that is being looked for? (Six digits or more, and nothing but a number: shorter ones are order numbers.) */
export const looksLikePhone = (text: string | null): boolean => !!text && /^[+\d\s()-]+$/.test(text) && text.replace(/\D/g, '').length >= 6

/** The couriers to offer: the workspace's own, most orders first, with the chosen ones always among them. */
export function courierChoices(counts: readonly { courier: string; count: number }[] | undefined, chosen: readonly string[], max = 8): { value: string; label: string; count?: number }[] {
  const list = (counts ?? []).filter((c) => c.courier.trim() && !c.courier.includes(','))
  const shown = list.filter((c, i) => i < max || chosen.includes(c.courier)).map((c) => ({ value: c.courier, label: c.courier, count: c.count }))
  return [...shown, ...chosen.filter((c) => !list.some((x) => x.courier === c)).map((c) => ({ value: c, label: c }))]
}

// ---------- exports ----------

export interface ExportLike { status: string; expires_at?: string | null }
/** Still being built: worth asking again. */
export const exportBuilding = (status: string): boolean => status === 'queued' || status === 'running'
export const exportChip = (status: string): 'ok' | 'info' | 'bad' | 'mute' => (status === 'ready' ? 'ok' : status === 'failed' ? 'bad' : status === 'expired' ? 'mute' : 'info')
/** The words for a refused export or download (`orders.export.errors.*`), or null for the general ones. */
export function exportErrorKey(code: string | null | undefined): string | null {
  return code && ['export-limit', 'export-not-visible', 'export-unavailable', 'profit-not-visible'].includes(code) ? `orders.export.errors.${code}` : null
}
