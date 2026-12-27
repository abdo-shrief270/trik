import type { components } from '../../../app/types/api'
import { TAB_DRAFT_PREFIX, type DraftStore } from '../../../app/utils/tabDrafts'
import { districtName, matchDistrict, type DistrictLike } from '../../orders/utils/address'
import { addressBody, addressForm, emptyAddress, type AddressForm } from '../../orders/utils/orders'
import { parseMinorUnits } from '../../ui/utils/money'
import { toWesternDigits } from '../../ui/utils/format'

/**
 * The order form inside a chat (#112), without the screen: what the agent has filled in, what goes to the API, and the draft
 * that survives a closed panel, a reload and a phone that threw the tab away. Tested in tests/unit/orderForm.spec.ts.
 *
 * Prices, the fee and the totals are the API's (`POST …/order-form/quote`). `estimate()` only fills the moment until its
 * answer comes, on a slow connection, and an order is never sent on it.
 */
export type OrderFormStart = components['schemas']['OrderForm']
export type OrderQuote = components['schemas']['OrderQuote']
export type QuoteLine = components['schemas']['OrderQuoteLine']
export type PlacedOrder = components['schemas']['PlacedChatOrder']
export type CatalogProduct = components['schemas']['CatalogProduct']
export type Payment = 'cod' | 'deposit' | 'paid'

/** The most lines one order takes (the API's limit), and the most pieces of one. */
export const MAX_LINES = 30
export const MAX_QUANTITY = 1000

export interface FormLine {
  key: string
  /** Null: typed by hand. */
  product_id: string | null
  variant_id: string | null
  title: string
  variant: string | null
  /** Minor units, as last seen: the quote has the last word. */
  price: number | null
  stock: number | null
  quantity: number
}
/** The fields of a line being typed, as text. */
export interface TypedLine { title: string; variant: string; price: string }

export interface OrderDraft {
  /** One form is one order: sent twice, the API answers with the same order. */
  formId: string
  lines: FormLine[]
  typed: TypedLine
  typing: boolean
  name: string
  address: AddressForm
  /** Somebody changed the address: it isn't filled in again from the customer's last order. */
  addressTouched: boolean
  fee: string
  discount: string
  payment: Payment
  /** Null: nobody typed one, so it is what the shop's settings say of the total, as the total moves. */
  deposit: string | null
  note: string
  noteOpen: boolean
}

export const emptyTyped = (): TypedLine => ({ title: '', variant: '', price: '' })
export const emptyDraft = (formId: string = crypto.randomUUID()): OrderDraft => ({
  formId, lines: [], typed: emptyTyped(), typing: false, name: '', address: emptyAddress(), addressTouched: false, fee: '', discount: '', payment: 'cod', deposit: null, note: '', noteOpen: false,
})

/** Has anybody put anything in it? */
export const isTouched = (d: OrderDraft): boolean => !!(d.lines.length || d.typed.title.trim() || d.typed.price.trim() || d.addressTouched || d.fee.trim() || d.discount.trim() || d.deposit?.trim() || d.note.trim() || d.payment !== 'cod')

// ---------- lines ----------

export const lineKey = (productId: string | null, variantId: string | null): string => `${productId}/${variantId ?? ''}`

export function lineOf(p: CatalogProduct, variant?: CatalogProduct['variants'][number]): FormLine {
  return {
    key: lineKey(p.id, variant?.id ?? null), product_id: p.id, variant_id: variant?.id ?? null, title: p.title, variant: variant?.title ?? null,
    price: variant?.price ?? p.price, stock: variant ? variant.stock : p.stock, quantity: 1,
  }
}

/** Taps on a size add it, and take it off again. */
export function toggleLine(lines: readonly FormLine[], line: FormLine): FormLine[] {
  return lines.some((l) => l.key === line.key) ? lines.filter((l) => l.key !== line.key) : lines.length >= MAX_LINES ? [...lines] : [...lines, line]
}

/** Another size or colour in the line's place, with its quantity; one that is in the order already takes the pieces over. */
export function swapLine(lines: readonly FormLine[], key: string, to: { variant_id: string; title: string; price: number | null; stock: number | null }): FormLine[] {
  const at = lines.find((l) => l.key === key)
  if (!at) return [...lines]
  const next: FormLine = { ...at, key: lineKey(at.product_id, to.variant_id), variant_id: to.variant_id, variant: to.title, price: to.price, stock: to.stock }
  const there = lines.find((l) => l.key === next.key)
  if (!there) return lines.map((l) => (l.key === key ? next : l))
  return lines.filter((l) => l.key !== key).map((l) => (l.key === next.key ? { ...l, quantity: Math.min(MAX_QUANTITY, l.quantity + at.quantity) } : l))
}

export type TypedErrors = Partial<Record<'title' | 'price', 'required' | 'money'>>
export function typedErrors(t: TypedLine, currency: string): TypedErrors {
  const e: TypedErrors = {}
  if (!t.title.trim()) e.title = 'required'
  if (!t.price.trim()) e.price = 'required'
  else if (minor(t.price, currency) === null) e.price = 'money'
  return e
}
export const typedStarted = (t: TypedLine): boolean => !!(t.title.trim() || t.variant.trim() || t.price.trim())
export function typedLine(t: TypedLine, currency: string, id: string = crypto.randomUUID()): FormLine | null {
  if (Object.keys(typedErrors(t, currency)).length) return null
  return { key: `typed/${id}`, product_id: null, variant_id: null, title: t.title.trim(), variant: t.variant.trim() || null, price: minor(t.price, currency), stock: null, quantity: 1 }
}

export const pieces = (lines: readonly FormLine[]): number => lines.reduce((n, l) => n + l.quantity, 0)

// ---------- money ----------

const minor = (text: string, currency: string): number | null => parseMinorUnits(text, 100_000_000, currency)
/** What an amount field says: nothing typed is null, and so is something that isn't an amount (`bad`). */
export function amount(text: string, currency: string): { value: number | null; bad: boolean } {
  if (!toWesternDigits(text).trim()) return { value: null, bad: false }
  const value = minor(text, currency)
  return { value, bad: value === null }
}

/** The totals from what is on the screen, until the API's answer is there: the same integer sums it makes. */
export function estimate(d: OrderDraft, quote: OrderQuote | null, currency: string): { subtotal: number; fee: number | null; discount: number; total: number; deposit: number; rest: number } {
  const subtotal = d.lines.reduce((n, l) => n + (l.price ?? 0) * l.quantity, 0)
  const typed = amount(d.fee, currency).value
  const fee = quote?.shipping.source === 'rate' ? quote.shipping.fee : typed
  const discount = amount(d.discount, currency).value ?? 0
  const total = Math.max(0, subtotal + (fee ?? 0) - discount)
  const deposit = Math.min(total, amount(d.deposit ?? '', currency).value ?? quote?.deposit?.suggested ?? 0)
  return { subtotal, fee, discount, total, deposit, rest: total - deposit }
}

// ---------- the API's body ----------

const hasAddress = (a: AddressForm): boolean => Object.values(a).some((v) => v.trim() !== '')

/**
 * What is priced: everything that changes the money. `address` always goes, so what is shown is what is priced; `form_id`, so
 * a form whose answer was lost isn't told that the piece it took itself ran out.
 */
export function quoteBody(d: OrderDraft, currency: string) {
  return {
    form_id: d.formId,
    items: d.lines.map((l) => (l.product_id
      ? { product_id: l.product_id, variant_id: l.variant_id, quantity: l.quantity }
      : { title: l.title, variant: l.variant, unit_price: l.price ?? 0, quantity: l.quantity })),
    address: addressBody(d.address),
    shipping: amount(d.fee, currency).value,
    discount: amount(d.discount, currency).value,
    payment: d.payment,
    ...(d.payment === 'deposit' ? { deposit: amount(d.deposit ?? '', currency).value } : {}),
  }
}

export function placeBody(d: OrderDraft, quote: OrderQuote, currency: string) {
  return {
    ...quoteBody(d, currency),
    version: quote.version, sell_without_stock: quote.short,
    customer_name: d.name.trim() || null, note: d.note.trim() || null,
  }
}

/** Did the numbers the agent was looking at survive the new quote? Otherwise they look again before anything is sent. */
export function sameMoney(seen: { total: number; deposit: number; short: boolean }, quote: OrderQuote): boolean {
  return seen.total === quote.total && seen.short === quote.short && (quote.payment !== 'deposit' || seen.deposit === (quote.deposit?.amount ?? 0))
}

/** The lines as the API has them now: a name, price or stock that changed since the product was picked. */
export function withQuote(lines: readonly FormLine[], quote: OrderQuote): FormLine[] {
  return lines.map((l, i) => {
    const q = quote.lines[i]
    if (!l.product_id || !q || q.product_id !== l.product_id || (l.variant_id ?? q.variant_id) !== q.variant_id) return l
    return { ...l, title: q.title ?? l.title, variant: q.variant ?? l.variant, price: q.unit_price ?? l.price, stock: q.stock, variant_id: q.variant_id }
  })
}

/** Why the order can't be sent yet, the first thing first. A sold out product isn't one of them. */
export type Blocker = 'no-items' | 'typing' | 'amounts' | 'line' | 'needs-fee' | 'discount-too-large' | 'deposit-too-large' | 'deposit-unavailable'
export function blocker(d: OrderDraft, quote: OrderQuote | null, fresh: boolean, currency: string): Blocker | null {
  if (typedStarted(d.typed)) return 'typing'
  if (!d.lines.length) return 'no-items'
  if (amount(d.fee, currency).bad || amount(d.discount, currency).bad || (d.payment === 'deposit' && amount(d.deposit ?? '', currency).bad)) return 'amounts'
  // said by the answer to exactly what is on the screen; the rest is known here, without waiting for it
  if (fresh && quote?.lines.some((l) => l.problem)) return 'line'
  if (quote && quote.shipping.source !== 'rate' && amount(d.fee, currency).value === null) return 'needs-fee'
  const sums = estimate(d, quote, currency)
  if (sums.discount > sums.subtotal + (sums.fee ?? 0)) return 'discount-too-large'
  if (d.payment === 'deposit') {
    if (fresh && quote?.problems.includes('deposit-unavailable')) return 'deposit-unavailable'
    const typed = amount(d.deposit ?? '', currency).value
    if (typed !== null && (typed > sums.total || typed < 1)) return 'deposit-too-large'
  }
  return null
}

// ---------- the draft ----------

/** A form left for longer starts again: the customer, the prices and the stock have moved on. */
export const DRAFT_HOURS = 12

export const draftKeyOf = (user: string, workspace: string, conversation: string): string => `${TAB_DRAFT_PREFIX}order.${user}.${workspace}.${conversation}`

/** Kept in this tab only (sessionStorage), under the person who typed it, until they sign out. */
export function saveDraft(store: DraftStore | null, key: string, draft: OrderDraft, now: number = Date.now()): void {
  try {
    if (isTouched(draft)) store?.setItem(key, JSON.stringify({ at: now, draft }))
    else store?.removeItem(key)
  } catch {
    // a full or blocked storage: the form still works
  }
}
export function dropDraft(store: DraftStore | null, key: string): void {
  try { store?.removeItem(key) } catch { /* nothing was kept */ }
}
export function readDraft(store: DraftStore | null, key: string, now: number = Date.now()): OrderDraft | null {
  try {
    const kept = JSON.parse(store?.getItem(key) ?? 'null') as { at?: number; draft?: Partial<OrderDraft> } | null
    if (!kept?.draft || typeof kept.at !== 'number' || now - kept.at > DRAFT_HOURS * 3_600_000 || typeof kept.draft.formId !== 'string' || !Array.isArray(kept.draft.lines)) return null
    const base = emptyDraft(kept.draft.formId)
    // an emptied deposit was nobody's amount: the shop's suggestion again
    return { ...base, ...kept.draft, deposit: kept.draft.deposit?.trim() ? kept.draft.deposit : null, address: { ...base.address, ...kept.draft.address }, typed: { ...base.typed, ...kept.draft.typed } }
  } catch {
    return null
  }
}
/** The draft of a chat, filled from the customer where nobody typed anything. */
export function fillFrom(d: OrderDraft, start: OrderFormStart): OrderDraft {
  const address = d.addressTouched ? d.address : addressForm(start.address as Record<string, string | null> | null)
  const payment = start.payments.includes(d.payment) ? d.payment : 'cod'
  return { ...d, name: d.name || (start.customer_name ?? ''), address, payment, typing: d.typing || !start.catalogue.available || !start.catalogue.has_products }
}

export const addressKnown = (a: AddressForm): boolean => hasAddress(a)

/** "to Mona", "to Maadi" as Arabic writes it: one word with the name (لمنى، للمعادي), and apart from a Latin one (لـ Mona). */
export function toWhom(name: string, locale: string): string {
  const n = name.trim()
  if (locale !== 'ar' || !n) return n
  return n.startsWith('ال') ? `لل${n.slice(2)}` : /^[\u0621-\u064A]/.test(n) ? `ل${n}` : `لـ ${n}`
}

/** The area in the reader's language when Trik has it in its list; otherwise as the customer wrote it. */
export const areaName = (area: string, districts: readonly DistrictLike[], locale: string): string => {
  const known = matchDistrict(area, districts)
  return known ? districtName(known, locale) : area.trim()
}
/** Is the list worth asking for? In Arabic an area is Arabic already, as a rule: only a Latin one may have another name. */
export const areaMayTranslate = (area: string, locale: string): boolean => !!area.trim() && (locale !== 'ar' || !/[\u0621-\u064A]/.test(area))
