/** Pure helpers for the orders screens (tested in tests/unit/orders.spec.ts). Money is in minor units, as many as its currency has. */
import { minorToMajor, minorPerUnit, currencyDigits } from '../../ui/utils/format'

export const ORDER_STATUSES = ['new', 'confirming', 'awaiting_deposit', 'confirmed', 'ready_to_ship', 'shipped', 'delivered', 'returned', 'cancelled'] as const
export type OrderStatus = (typeof ORDER_STATUSES)[number]
export const isOrderStatus = (v: unknown): v is OrderStatus => typeof v === 'string' && (ORDER_STATUSES as readonly string[]).includes(v)

/** "1,250.50" or "١٢٥٠" (Arabic digits typed on a phone keyboard) → 125050 piastres; null if it isn't a sum of money. */
export function parsePounds(input: string, currency = 'EGP'): number | null {
  const western = input.replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660)).replace(/[٫]/g, '.').replace(/[,،٬\s]/g, '')
  if (!/^\d+(\.\d{1,3})?$/.test(western) || (western.split('.')[1]?.length ?? 0) > currencyDigits(currency)) return null
  return Math.round(Number(western) * minorPerUnit(currency))
}

export interface DraftItem {
  title: string
  variant: string
  quantity: string
  price: string
  /** Set when the item was picked from the catalogue: its SKU goes with the order, its stock shows under the row. */
  sku?: string
  stock?: number | null
}

export function itemTotal(i: DraftItem, currency = 'EGP'): number {
  const q = Number.parseInt(i.quantity, 10)
  const p = parsePounds(i.price, currency)
  return Number.isFinite(q) && q > 0 && p !== null ? q * p : 0
}

/** Subtotal, total and what's collected on delivery, as the API will compute them. */
export function draftTotals(items: DraftItem[], shipping: string, discount: string, method: 'cod' | 'prepaid', currency = 'EGP') {
  const subtotal = items.reduce((n, i) => n + itemTotal(i, currency), 0)
  const ship = parsePounds(shipping || '0', currency) ?? 0
  const disc = parsePounds(discount || '0', currency) ?? 0
  const total = Math.max(0, subtotal + ship - disc)
  return { subtotal, shipping: ship, discount: disc, total, cod: method === 'cod' ? total : 0 }
}

export type DraftErrors = Partial<Record<'phone' | 'items' | 'shipping' | 'discount' | `item.${number}.${'title' | 'quantity' | 'price'}`, string>>

/** Mirrors POST /orders: a phone, at least one item with a title, a whole quantity ≥ 1 and a price. */
export function validateDraft(d: { phone: string; items: DraftItem[]; shipping: string; discount: string }, currency = 'EGP'): DraftErrors {
  const e: DraftErrors = {}
  const digits = d.phone.replace(/[٠-٩]/g, (c) => String(c.charCodeAt(0) - 0x0660)).replace(/[^\d]/g, '')
  if (!digits) e.phone = 'required'
  else if (digits.length < 8 || digits.length > 15) e.phone = 'phone'
  if (!d.items.length) e.items = 'required'
  d.items.forEach((i, n) => {
    if (!i.title.trim()) e[`item.${n}.title`] = 'required'
    if (!/^\d+$/.test(i.quantity.trim()) || Number(i.quantity) < 1) e[`item.${n}.quantity`] = 'quantity'
    if (parsePounds(i.price, currency) === null) e[`item.${n}.price`] = 'money'
  })
  if (d.shipping.trim() && parsePounds(d.shipping, currency) === null) e.shipping = 'money'
  if (d.discount.trim() && parsePounds(d.discount, currency) === null) e.discount = 'money'
  return e
}

export interface AddressForm { raw: string; governorate: string; area: string; street: string; building: string; floor: string; apartment: string; landmark: string }

export const emptyAddress = (): AddressForm => ({ raw: '', governorate: '', area: '', street: '', building: '', floor: '', apartment: '', landmark: '' })

/** Form → API body: trimmed, empty strings as null (so clearing a field clears it). */
export function addressBody(a: AddressForm) {
  const v = (s: string) => (s.trim() ? s.trim() : null)
  return { raw: v(a.raw), governorate: v(a.governorate), area: v(a.area), street: v(a.street), building: v(a.building), floor: v(a.floor), apartment: v(a.apartment), landmark: v(a.landmark) }
}

/** API address → form. */
export function addressForm(a: Partial<Record<keyof AddressForm, string | null>> | null | undefined): AddressForm {
  const f = emptyAddress()
  for (const k of Object.keys(f) as (keyof AddressForm)[]) f[k] = a?.[k] ?? ''
  return f
}

/** The fields the API's Address::isDeliverable() needs that are still empty (governorate, area, street). */
export function missingAddressFields(a: AddressForm): ('governorate' | 'area' | 'street')[] {
  return (['governorate', 'area', 'street'] as const).filter((k) => !a[k].trim())
}

/** Deliverable as the API sees it: governorate, area and street (PATCH /orders rejects less with address-incomplete). */
export function addressLooksComplete(a: AddressForm): boolean {
  return missingAddressFields(a).length === 0
}

/** "2 items: Linen dress, Cotton shirt" style summary for the list. */
export function itemsSummary(items: { title?: string; quantity?: number }[] | undefined, max = 2): { titles: string[]; more: number; count: number } {
  const list = items ?? []
  const count = list.reduce((n, i) => n + (i.quantity ?? 1), 0)
  return { titles: list.slice(0, max).map((i) => i.title ?? ''), more: Math.max(0, list.length - max), count }
}

/** Why an agent cancels an order (#142): grouped in the confirmation report. The customer's own Cancel button on WhatsApp is recorded by the engine. */
export const CANCEL_REASONS = ['unreachable', 'wrong_address', 'changed_mind', 'duplicate', 'fake', 'out_of_stock', 'price', 'other'] as const
export type CancelReasonCode = (typeof CANCEL_REASONS)[number]

/** The chip tone of an order status (UiChip): amber waits on money, green is on its way or done, red came back. Confirmed is the lime Trik'd chip. */
export function statusTone(status: string | undefined): 'ok' | 'warn' | 'bad' | 'info' | 'mute' | 'out' | 'trik' {
  switch (status) {
    case 'new': return 'out'
    case 'confirming': return 'info'
    case 'awaiting_deposit': return 'warn'
    case 'confirmed': return 'trik'
    case 'ready_to_ship':
    case 'delivered': return 'ok'
    case 'returned': return 'bad'
    default: return 'mute'
  }
}

/** How an order is paid, as the list says it: on delivery, online, or a deposit now and the rest on delivery. */
export function paymentKind(o: { payment_method?: string; deposit?: { status?: string } | null }): 'cod' | 'prepaid' | 'deposit_cod' {
  if (o.payment_method === 'prepaid') return 'prepaid'
  return o.deposit && o.deposit.status !== 'waived' ? 'deposit_cod' : 'cod'
}

/** Can the order be handed to a courier from the list ("Ship ready orders")? Confirmed, and not booked yet. */
export function needsCourier(o: { status?: string; delivery?: { tracking_number?: string | null; status?: string | null } | null }): boolean {
  return (o.status === 'confirmed' || o.status === 'ready_to_ship') && !o.delivery?.tracking_number && !o.delivery?.status
}

/** Has the order a shipment whose label can be printed? */
export function hasLabel(o: { delivery?: { tracking_number?: string | null } | null }): boolean {
  return !!o.delivery?.tracking_number
}

/** The most orders one handoff (and one page of labels) takes. */
export const HANDOFF_MAX = 100

interface HandoffResult { order_id: string; status: string; tracking_number?: string; provider?: string; error?: string }
/**
 * The orders after a handoff, as its results say: a booked one has its tracking number at once, so it can't be handed
 * over again and its label can be printed. (Filtered by status, the list itself no longer returns it.)
 */
export function withBookings<T extends { id: string; delivery?: { courier?: string | null; tracking_number?: string | null } | null }>(rows: readonly T[], results: readonly HandoffResult[] | null | undefined): T[] {
  const booked = new Map((results ?? []).filter((r) => (r.status === 'booked' || r.status === 'existing') && r.tracking_number).map((r) => [r.order_id, r]))
  if (!booked.size) return [...rows]
  return rows.map((o) => {
    const r = booked.get(o.id)
    return r && !o.delivery?.tracking_number ? { ...o, delivery: { ...o.delivery, courier: o.delivery?.courier ?? r.provider ?? null, tracking_number: r.tracking_number! } } as T : o
  })
}

/** Why some orders of a handoff were not booked: each problem code once, the most common first. */
export function handoffErrors(results: readonly HandoffResult[] | null | undefined): string[] {
  const n = new Map<string, number>()
  for (const r of results ?? []) if (r.status === 'failed') n.set(r.error ?? 'error', (n.get(r.error ?? 'error') ?? 0) + 1)
  return [...n].sort((a, b) => b[1] - a[1]).map(([code]) => code)
}

/**
 * A quiet refresh of a list that is sorted newest first: the fresh first page over what is loaded. A row that belongs
 * in that page and is not there any more has left the list (its status changed under a status filter), unless `keep`.
 */
export function mergeFirstPage<T extends { id: string; placed_at?: string }>(rows: readonly T[], page: readonly T[], more: boolean, keep: (id: string) => boolean): T[] {
  const fresh = new Map(page.map((o) => [o.id, o]))
  const known = new Set(rows.map((o) => o.id))
  const end = more ? Date.parse(page.at(-1)?.placed_at ?? '') : -Infinity
  const stays = (o: T) => fresh.has(o.id) || keep(o.id) || !(Date.parse(o.placed_at ?? '') > end)
  return [...page.filter((o) => !known.has(o.id)), ...rows.filter(stays).map((o) => fresh.get(o.id) ?? o)]
}

export interface PickedVariant { title?: string; sku?: string | null; price?: number | null; stock?: number | null }
export interface PickedProduct { title: string; sku?: string | null; price: number | null; currency?: string; stock: number | null; variants: PickedVariant[] }

/** A catalogue product (or one of its variants) as an order line: a variant without its own price or SKU has the product's. */
export function pickedItem(p: PickedProduct, v?: PickedVariant | null): DraftItem {
  const price = v?.price ?? p.price
  const sku = v?.sku ?? p.sku
  return { title: p.title, variant: v?.title ?? '', quantity: '1', price: price === null || price === undefined ? '' : String(minorToMajor(price, p.currency)), ...(sku ? { sku } : {}), stock: v ? v.stock ?? null : p.stock }
}

/** The list after picking: the same line again is one more of it, and the first empty row is filled before a new one is added. */
export function addPicked(items: readonly DraftItem[], picked: DraftItem): DraftItem[] {
  const same = items.findIndex((i) => i.title === picked.title && i.variant === picked.variant && i.price === picked.price)
  if (same >= 0) return items.map((i, n) => (n === same ? { ...i, quantity: String((Number.parseInt(i.quantity, 10) || 0) + 1) } : i))
  const empty = items.findIndex((i) => !i.title.trim() && !i.price.trim() && !i.variant.trim())
  return empty >= 0 ? items.map((i, n) => (n === empty ? picked : i)) : [...items, picked]
}

/** Digits of a typed phone (Arabic digits too), with its leading +, as the API takes it. */
export const phoneBody = (typed: string): string => typed.replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660)).replace(/[^\d+]/g, '')

/** Enough of a phone to look its customer up or to score its risk (POST /orders' own limits). */
export const phoneComplete = (typed: string): boolean => { const n = phoneBody(typed).replace(/\D/g, '').length; return n >= 10 && n <= 15 }

/** A name inside a sentence of the other direction: Unicode isolates keep the words around it in their places. */
export const isolate = (text: string | null | undefined): string => (text ? `\u2068${text}\u2069` : '')
