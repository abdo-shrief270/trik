/** The orders list's filters (W5): the address, the API's query and what is on. Pure; tested in tests/unit/ordersList.spec.ts. */
import type { components } from '~/types/api'
import { isDay, isPlaced, placedDays, type PlacedName, type PlacedDays } from '../../ui/utils/daterange'
import { toWesternDigits } from '../../ui/utils/format'
import { isOrderStatus, type OrderStatus } from './orders'

export const PAYMENTS = ['cod', 'prepaid', 'deposit'] as const
export type Payment = (typeof PAYMENTS)[number]
export const SOURCES = ['shopify', 'easyorders', 'woocommerce', 'custom', 'chat'] as const
export type OrderSource = (typeof SOURCES)[number]
export type ProfitSign = 'profitable' | 'loss'
const words = (v: unknown): string[] => (typeof v === 'string' ? [...new Set(v.split(',').map((x) => x.trim()).filter(Boolean))] : [])
/** The API takes this many couriers in one filter, of this many characters. */
export const COURIERS_MAX = 10
const COURIER_LENGTH = 60

/**
 * A region as the API names it: the ISO 3166-2:EG suffix (C, GZ, ALX…), as GET /addresses/governorates returns it, the whole code
 * of a Gulf region (SA-01, AE-DU), or `none`: the address names no region Trik knows.
 */
export const NO_REGION = 'none'
/** The API takes this many regions in one filter. */
export const REGIONS_MAX = 30
const REGION = /^(?:[A-Z]{1,3}|[A-Z]{2}-[A-Z0-9]{1,3}|none)$/
/** `C,GZ` as a clean list; what is no region is left out (the API would refuse the whole list). */
export const regionsFrom = (v: unknown): string[] => words(v).filter((c) => REGION.test(c)).slice(0, REGIONS_MAX)

/**
 * The regions to offer: those with orders, most first, then every other by name, and the orders without one last. `counts` null: not
 * known, so no numbers. A code `all` has no name for isn't offered (a Gulf region, which the list is refused for where the Gulf is off);
 * one that is chosen stays, to be taken off. `counted` false: the order they come in is still right, the numbers would not be this list's.
 */
export function regionChoices(counts: readonly { code: string | null; count: number }[] | null | undefined, all: readonly { value: string; label: string }[], chosen: readonly string[], none: string, counted = true): { value: string; label: string; count?: number }[] {
  const known = (counts ?? []).filter((c): c is { code: string; count: number } => !!c.code && c.code !== NO_REGION && (all.some((r) => r.value === c.code) || chosen.includes(c.code)))
  const n = (count: number) => (counts && counted ? { count } : {})
  const label = (code: string) => all.find((r) => r.value === code)?.label ?? code
  const busy = known.map((c) => ({ value: c.code, label: label(c.code), ...n(c.count) }))
  const rest = [...all, ...chosen.filter((c) => c !== NO_REGION && !all.some((r) => r.value === c)).map((c) => ({ value: c, label: c }))].filter((r) => !known.some((c) => c.code === r.value))
  return [...busy, ...rest.map((r) => ({ ...r, ...n(0) })), { value: NO_REGION, label: none, ...n(counts?.find((c) => !c.code || c.code === NO_REGION)?.count ?? 0) }]
}

export interface OrderFilters extends PlacedDays {
  status: OrderStatus | null
  /** Only orders whose address needs fixing. */
  fix: boolean
  payment: Payment[]
  courier: string[]
  source: OrderSource[]
  /** Region codes, and `none`. */
  governorate: string[]
  /** One branch's id (#291). */
  branch: string | null
  profit: ProfitSign | null
}
export const noOrderFilters = (): OrderFilters => ({ status: null, fix: false, payment: [], courier: [], source: [], governorate: [], branch: null, placed: null, from: null, to: null, profit: null })

const known = <T extends string>(all: readonly T[], v: unknown): T[] => { const asked = words(v); return all.filter((x) => asked.includes(x)) }

/** The days of an address: `placed=today` moves with the calendar, two dates don't; one date alone has no place on the screen. */
export const daysFrom = (q: Record<string, unknown>, from: string | null, to: string | null): PlacedDays =>
  (isPlaced(q.placed) ? { placed: q.placed, from: null, to: null } : { placed: null, ...(from && to && from <= to ? { from, to } : { from: null, to: null }) })

/** The filters in the address; anything malformed is left out. What is searched for is never there. */
export function orderFiltersFrom(q: Record<string, unknown>): OrderFilters {
  const [from, to] = [isDay(q.from) ? q.from : null, isDay(q.to) ? q.to : null]
  return {
    status: isOrderStatus(q.status) ? q.status : null,
    fix: q.fix === '1',
    payment: known(PAYMENTS, q.pay),
    courier: words(q.courier).filter((c) => [...c].length <= COURIER_LENGTH).slice(0, COURIERS_MAX),
    source: known(SOURCES, q.src),
    governorate: regionsFrom(q.gov),
    branch: typeof q.branch === 'string' && /^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(q.branch) ? q.branch.toLowerCase() : null,
    ...daysFrom(q, from, to),
    profit: q.profit === 'profitable' || q.profit === 'loss' ? q.profit : null,
  }
}
export function orderFiltersTo(f: OrderFilters): Record<string, string | undefined> {
  return {
    status: f.status ?? undefined, fix: f.fix ? '1' : undefined, pay: f.payment.join(',') || undefined, courier: f.courier.join(',') || undefined,
    src: f.source.join(',') || undefined, gov: f.governorate.join(',') || undefined, branch: f.branch ?? undefined, placed: f.placed ?? undefined, from: f.from ?? undefined, to: f.to ?? undefined, profit: f.profit ?? undefined,
  }
}

/** The days as the API takes them: one name, or two dates, never both. */
export const placedQuery = (p: PlacedDays): { placed?: PlacedName; placed_from?: string; placed_to?: string } =>
  (p.placed ? { placed: p.placed } : { ...(p.from ? { placed_from: p.from } : {}), ...(p.to ? { placed_to: p.to } : {}) })

export interface OrdersQuery { status?: OrderStatus; needs_address_fix?: boolean; payment?: string; courier?: string; source?: string; governorate?: string; branch_id?: string; placed?: PlacedName; placed_from?: string; placed_to?: string; profit?: ProfitSign; q?: string }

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
    ...(f.governorate.length ? { governorate: f.governorate.join(',') } : {}),
    ...(f.branch ? { branch_id: f.branch } : {}),
    ...placedQuery(f),
    ...(f.profit && sees.profit ? { profit: f.profit } : {}),
    ...(q ? { q } : {}),
  }
}

// ---------- saved views ----------

type ViewFilters = components['schemas']['OrderViewFilters']
/** The list's days as a view keeps them: today's two dates, from an old link, are "today" (`today`: the day it is where the shop is). */
export const lastingDays = <F extends PlacedDays>(f: F, today: string): F => ({ ...f, ...placedDays(f.from && f.to ? { from: f.from, to: f.to } : null, today), ...(f.placed ? { placed: f.placed } : {}) })
/** What a view of the orders list keeps: the list's own query. What is searched for is not in it. */
export const orderViewFilters = (f: OrderFilters, today: string, sees: { profit: boolean }): ViewFilters => ordersQuery(lastingDays(f, today), null, sees)
export function orderFiltersOf(filters: object): OrderFilters {
  const v = filters as ViewFilters
  return orderFiltersFrom({
    status: v.status, fix: v.needs_address_fix ? '1' : undefined, pay: v.payment, courier: v.courier, src: v.source, gov: v.governorate, branch: v.branch_id, placed: v.placed, from: v.placed_from, to: v.placed_to, profit: v.profit,
  })
}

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

/** The branches to offer (#291), by name, each with its orders. */
export const branchChoices = (counts: readonly { branch_id: string; count: number }[] | undefined, branches: readonly { id: string; name: string }[]): { value: string; label: string; count?: number }[] =>
  branches.map((b) => ({ value: b.id, label: b.name, ...(counts ? { count: counts.find((c) => c.branch_id === b.id)?.count ?? 0 } : {}) }))

// ---------- exports ----------

export interface ExportLike { status: string; expires_at?: string | null }
export const exportChip = (status: string): 'ok' | 'info' | 'bad' | 'mute' => (status === 'ready' ? 'ok' : status === 'failed' ? 'bad' : status === 'expired' ? 'mute' : 'info')
/** The words for a refused export or download (`orders.export.errors.*`), or null for the general ones. */
export function exportErrorKey(code: string | null | undefined): string | null {
  return code && ['export-limit', 'export-not-visible', 'export-unavailable', 'profit-not-visible'].includes(code) ? `orders.export.errors.${code}` : null
}
