/**
 * Pure helpers for the order-ops screens: orders created from a chat (#112), customers' change requests (#111), the
 * shipping timeline and delivery updates (#113, #114) and the order card's next step (#105). Tested in
 * tests/unit/ops.spec.ts. Money is in minor units.
 */
import { minorUnitsToInput, parseMinorUnits } from '../../ui/utils/money'
import { addressForm, validateDraft, type AddressForm, type DraftErrors, type DraftItem } from './orders'

// ---------- errors ----------

/** Problem codes these screens have their own words for (i18n: `ops.errors.<code>`). */
export const OPS_ERROR_CODES = [
  'order-not-editable', 'change-request-closed', 'items-required', 'discount-too-large',
  'order-not-ready', 'courier-unavailable',
  'idempotency-in-progress', 'idempotency-key-reused',
] as const

export interface OpsProblem { status: number; code: string; errors?: Record<string, string[]> }

/**
 * The i18n keys to try for a failed order-ops call, most specific first. The caller shows the first one that has a
 * message and falls back to `problemMessageKey()`:
 *
 *   opsErrorKeys(e.problem).find((k) => te(k)) ?? problemMessageKey(e.problem)
 */
export function opsErrorKeys(p: OpsProblem): string[] {
  const keys: string[] = []
  if ((OPS_ERROR_CODES as readonly string[]).includes(p.code)) keys.push(`ops.errors.${p.code}`)
  if (p.status === 422 && p.errors) {
    const fields = Object.keys(p.errors)
    if (fields.some((f) => f === 'provider')) keys.push('ops.errors.unknown-provider')
    if (fields.some((f) => f === 'items' || f.startsWith('items.'))) keys.push('ops.errors.items-invalid')
    if (fields.some((f) => f === 'discount')) keys.push('ops.errors.discount-too-large')
    if (fields.some((f) => f.startsWith('review.link'))) keys.push('ops.errors.review-link')
    if (fields.some((f) => f.includes('template_name'))) keys.push('ops.errors.template-name')
  }
  // Codes the orders and inbox screens already explain (address-incomplete, window-closed, no-number…).
  keys.push(`orders.errors.${p.code}`, `inbox.errors.${p.code}`)
  return keys
}

/**
 * Whether the same Idempotency-Key must be kept after a failure: the request may have reached the server (no
 * answer, a gateway error, a rate limit, or the first attempt still running), so a retry has to be recognisable as
 * the same attempt. A definite answer (4xx, 500) ends the attempt: the next try is a new one.
 */
export function keepsKey(p: { status: number; code: string }): boolean {
  return p.status === 0 || p.status === 429 || (p.status >= 502 && p.status <= 504) || p.code === 'idempotency-in-progress'
}

/**
 * One Idempotency-Key per attempt. `keyFor(payload)` gives the same key while the payload is the same (a double
 * click, a retry after a timeout) and a new one when it changes; `done()` ends the attempt (success, or a definite
 * refusal: see `keepsKey`).
 */
export function attemptKeys(make: () => string = () => crypto.randomUUID()) {
  let key: string | null = null
  let print = ''
  return {
    keyFor(payload: unknown): string {
      const p = JSON.stringify(payload ?? null)
      if (key === null || p !== print) {
        key = make()
        print = p
      }
      return key
    },
    done() {
      key = null
      print = ''
    },
    /** After a failure: keep the key only when the attempt may still be running on the server. */
    failed(p: { status: number; code: string } | null) {
      if (!p || !keepsKey(p)) this.done()
    },
  }
}

/** One `attemptKeys` per id (an order): a retry of the same reminder keeps its key, another order gets its own. */
export function keyedAttempts(make?: () => string) {
  const all = new Map<string, ReturnType<typeof attemptKeys>>()
  return (id: string) => {
    let k = all.get(id)
    if (!k) all.set(id, (k = attemptKeys(make)))
    return k
  }
}

// ---------- items ----------

/** 125050 → "1250.50", 125000 → "1250": what an amount field shows for minor units. */
export const minorToText = (minor: number | null | undefined, currency = 'EGP'): string => minorUnitsToInput(minor, currency)

export interface ItemLike { title?: string | null; variant?: string | null; sku?: string | null; quantity?: number | null; unit_price?: number | { amount?: number | null } | null }

const priceOf = (v: ItemLike['unit_price']): number | null => (typeof v === 'number' ? v : v && typeof v === 'object' && typeof v.amount === 'number' ? v.amount : null)

/** Items from the API (an order's, or a change request's proposal) → the editor's rows. */
export function draftItems(items: readonly ItemLike[] | null | undefined, currency = 'EGP'): DraftItem[] {
  return (items ?? []).map((i) => ({ title: i.title ?? '', variant: i.variant ?? '', quantity: String(i.quantity ?? 1), price: minorToText(priceOf(i.unit_price), currency) }))
}

export const emptyItem = (): DraftItem => ({ title: '', variant: '', quantity: '1', price: '' })

/** The editor's rows → the API's items (call after `validateItems` passed). */
export function itemsBody(items: readonly DraftItem[], currency = 'EGP') {
  return items.map((i) => ({ title: i.title.trim(), variant: i.variant.trim() || null, quantity: Number(i.quantity), unit_price: parseMinorUnits(i.price, undefined, currency) ?? 0 }))
}

/** The item, shipping and discount mistakes of a form (the same rules as a new order, without the phone). */
export function validateItems(items: DraftItem[], shipping = '', discount = '', currency = 'EGP'): DraftErrors {
  const e = validateDraft({ phone: '00000000', items, shipping, discount }, currency)
  delete e.phone
  return e
}

// ---------- change requests (#111) ----------

export const CHANGE_KINDS = ['items', 'address', 'other'] as const
export const CHANGE_STATUSES = ['collecting', 'pending', 'approved', 'rejected', 'cancelled'] as const
export type ChangeStatus = (typeof CHANGE_STATUSES)[number]

export interface ChangeLike { id?: string; kind?: string | null; status?: string | null; customer_text?: string | null; proposed?: unknown; applied?: unknown; reason?: string | null }

/** Still waiting for a person (or for the customer's words): approve and reject work on it. */
export const isOpenChange = (c: ChangeLike | null | undefined): boolean => c?.status === 'collecting' || c?.status === 'pending'
/** A person has to decide now: the badge on the board and in the inbox. */
export const needsDecision = (c: ChangeLike | null | undefined): boolean => c?.status === 'pending'

export const changeKind = (k: unknown): (typeof CHANGE_KINDS)[number] => ((CHANGE_KINDS as readonly unknown[]).includes(k) ? (k as (typeof CHANGE_KINDS)[number]) : 'other')
export const changeStatus = (s: unknown): ChangeStatus | null => ((CHANGE_STATUSES as readonly unknown[]).includes(s) ? (s as ChangeStatus) : null)

export function changeTone(status: unknown): 'warning' | 'success' | 'danger' | 'neutral' | 'info' {
  switch (status) {
    case 'pending': return 'warning'
    case 'collecting': return 'info'
    case 'approved': return 'success'
    case 'rejected': return 'danger'
    default: return 'neutral'
  }
}

/** The items of a request's `proposed` or `applied` object (the contract leaves both open), or null. */
export function itemsOf(box: unknown): ItemLike[] | null {
  const items = box && typeof box === 'object' ? (box as { items?: unknown }).items : null
  if (!Array.isArray(items)) return null
  const list = items.filter((i): i is ItemLike => !!i && typeof i === 'object' && typeof (i as ItemLike).title === 'string')
  return list.length ? list : null
}

/** What the items editor starts with: the customer's proposal when Trik has one, else the order's items. */
export function changeDraft(change: ChangeLike | null | undefined, orderItems: readonly ItemLike[] | null | undefined, currency = 'EGP'): { items: DraftItem[]; fromProposal: boolean } {
  const proposed = itemsOf(change?.proposed)
  const items = draftItems(proposed ?? orderItems, currency)
  return { items: items.length ? items : [emptyItem()], fromProposal: !!proposed }
}

/**
 * The body of "approve". Items go only when they were edited or the request has no proposal of its own (the API
 * applies its proposal without a body; an items change without one needs them: 422 items-required).
 */
export function approveBody(o: { items: DraftItem[]; touched: boolean; fromProposal: boolean; kind: string | null | undefined; shipping: string; discount: string; notify: boolean }, currency = 'EGP') {
  const body: { items?: ReturnType<typeof itemsBody>; shipping?: number; discount?: number; notify: boolean } = { notify: o.notify }
  if (o.touched || (!o.fromProposal && o.kind === 'items')) body.items = itemsBody(o.items, currency)
  const shipping = o.shipping.trim() ? parseMinorUnits(o.shipping, undefined, currency) : null
  const discount = o.discount.trim() ? parseMinorUnits(o.discount, undefined, currency) : null
  if (shipping !== null) body.shipping = shipping
  if (discount !== null) body.discount = discount
  return body
}

// ---------- delivery (#113, #114) ----------

export const DELIVERY_STATUSES = ['picked_up', 'in_transit', 'out_for_delivery', 'failed_attempt', 'delivered', 'returned'] as const
export type DeliveryStatus = (typeof DELIVERY_STATUSES)[number]
export const isDeliveryStatus = (v: unknown): v is DeliveryStatus => typeof v === 'string' && (DELIVERY_STATUSES as readonly string[]).includes(v)

/** Does the parcel's status add anything to the order's? "Delivered, Delivered" says the same thing twice. */
export const deliveryAdds = (orderStatus: string | null | undefined, delivery: string | null | undefined): boolean => isDeliveryStatus(delivery) && delivery !== orderStatus

/** Chip tone: on its way is information, delivered is good news, a failed attempt needs attention, a return is a problem. */
export function deliveryTone(status: unknown): 'info' | 'success' | 'warning' | 'danger' {
  if (status === 'delivered') return 'success'
  if (status === 'failed_attempt') return 'warning'
  if (status === 'returned') return 'danger'
  return 'info'
}

export interface DeliveryStep { id: DeliveryStatus; state: 'done' | 'current' | 'upcoming' | 'problem'; at: string | null }

const ROUTE = ['picked_up', 'in_transit', 'out_for_delivery', 'delivered'] as const

/**
 * The steps of the shipping timeline: picked up → in transit → out for delivery → delivered. A failed attempt shows
 * as its own step after "out for delivery" (once it happened), and a return takes the place of "delivered". `at` is
 * the first time the courier reported the step.
 */
export function deliverySteps(status: unknown, events: readonly { status?: string | null; occurred_at?: string | null }[] = []): DeliveryStep[] {
  const at = (id: DeliveryStatus): string | null => events.filter((e) => e.status === id && e.occurred_at).map((e) => e.occurred_at as string).sort()[0] ?? null
  const current = isDeliveryStatus(status) ? status : null
  const failed = current === 'failed_attempt' || events.some((e) => e.status === 'failed_attempt')
  const ids: DeliveryStatus[] = ['picked_up', 'in_transit', 'out_for_delivery', ...(failed ? ['failed_attempt' as const] : []), current === 'returned' ? 'returned' : 'delivered']
  // How far the parcel got along the route (a failed attempt or a return means it went out for delivery).
  const reached = current === null ? -1 : current === 'failed_attempt' ? 2 : current === 'returned' ? 3 : ROUTE.indexOf(current as (typeof ROUTE)[number])
  return ids.map((id) => {
    let state: DeliveryStep['state']
    if (id === 'failed_attempt') state = current === 'failed_attempt' ? 'problem' : 'done'
    else if (id === 'returned') state = 'problem'
    else {
      const i = ROUTE.indexOf(id as (typeof ROUTE)[number])
      state = i < reached || (i === reached && id === 'delivered') ? 'done' : i === reached && current !== 'failed_attempt' ? 'current' : i <= reached ? 'done' : 'upcoming'
    }
    return { id, state, at: at(id) }
  })
}

/** Only http(s) links are shown as links (a tracking URL comes from a courier or a store). */
export function safeUrl(url: unknown): string | null {
  if (typeof url !== 'string') return null
  try {
    const u = new URL(url)
    return u.protocol === 'https:' || u.protocol === 'http:' ? u.href : null
  } catch {
    return null
  }
}

export const MESSAGE_KINDS = [...DELIVERY_STATUSES, 'review'] as const
export const MESSAGE_STATUSES = ['scheduled', 'sent', 'skipped', 'failed', 'answered'] as const
/** Why a delivery message was skipped or failed, as the UI names it (`ops.shipment.reason.<code>`); others read "another reason". */
export const MESSAGE_REASONS = ['opted_out', 'window_closed', 'no_number', 'disabled', 'not_delivered', 'no_marketing_consent', 'template-not-approved', 'send_failed'] as const
export const RATINGS = ['good', 'okay', 'bad'] as const

export interface DeliveryMessageLike { kind?: string | null; status?: string | null; channel?: string | null; reason?: string | null; rating?: string | null; due_at?: string | null; answered_at?: string | null; created_at?: string | null; updated_at?: string | null }

/** What a row of "messages to the customer" shows: i18n keys (never a raw code), a tone, and the time that matters. */
export function deliveryMessageView(m: DeliveryMessageLike): { kindKey: string; statusKey: string; tone: 'success' | 'info' | 'neutral' | 'danger'; reasonKey: string | null; at: string | null; rating: (typeof RATINGS)[number] | null } {
  const kind = (MESSAGE_KINDS as readonly string[]).includes(m.kind ?? '') ? m.kind : 'other'
  const status = (MESSAGE_STATUSES as readonly string[]).includes(m.status ?? '') ? (m.status as (typeof MESSAGE_STATUSES)[number]) : 'other'
  const tone = status === 'sent' || status === 'answered' ? 'success' : status === 'scheduled' ? 'info' : status === 'failed' ? 'danger' : 'neutral'
  const explains = status === 'skipped' || status === 'failed'
  const reasonKey = explains && m.reason ? `ops.shipment.reason.${(MESSAGE_REASONS as readonly string[]).includes(m.reason) ? m.reason : 'other'}` : null
  const at = status === 'scheduled' ? m.due_at ?? null : status === 'answered' ? m.answered_at ?? m.updated_at ?? null : m.updated_at ?? m.created_at ?? null
  const rating = (RATINGS as readonly string[]).includes(m.rating ?? '') ? (m.rating as (typeof RATINGS)[number]) : null
  return { kindKey: `ops.shipment.kind.${kind}`, statusKey: `ops.shipment.messageStatus.${status}`, tone, reasonKey, at, rating }
}

export const ratingTone = (r: unknown): 'success' | 'neutral' | 'danger' => (r === 'good' ? 'success' : r === 'bad' ? 'danger' : 'neutral')

/** May a shipment be booked for this order (the API answers 409 order-not-ready otherwise)? */
export const readyToShip = (o: { status?: string | null } | null | undefined): boolean => o?.status === 'confirmed' || o?.status === 'ready_to_ship'

// ---------- the order card's next step (#105) ----------

export type NextStep = 'review_change' | 'fix_address' | 'confirm' | 'resend_deposit_link' | 'book_shipment'

export interface StepOrder { status?: string | null; next_action?: string | null; change_request?: ChangeLike | null; delivery?: { tracking_number?: string | null; status?: string | null } | null; address?: { needs_fix?: boolean | null } | null }

/**
 * What the team should do next on an order: decide the customer's change first (confirming the old items would be
 * wrong), then the API's `next_action`, then booking the shipment once it is confirmed and has no tracking yet.
 */
export function nextStep(o: StepOrder | null | undefined): NextStep | null {
  if (!o) return null
  if (needsDecision(o.change_request)) return 'review_change'
  if (o.next_action === 'fix_address') return 'fix_address'
  if (o.next_action === 'confirm') return 'confirm'
  if (o.next_action === 'resend_deposit_link') return 'resend_deposit_link'
  if (readyToShip(o) && !o.delivery?.tracking_number && !o.delivery?.status) return 'book_shipment'
  return null
}

/** The confirmation message can be sent again while the order waits for the customer's answer. */
export const canResendConfirmation = (o: StepOrder | null | undefined): boolean => !!o && o.status === 'confirming' && o.next_action === 'confirm'

/** Can the order still be cancelled (the API's own rule: until it is on its way)? */
export const canCancel = (o: { status?: string } | null | undefined): boolean => ['new', 'confirming', 'awaiting_deposit', 'confirmed', 'ready_to_ship'].includes(o?.status ?? '')

// ---------- an order from a chat (#112) ----------

export interface OrderDraftLike { customer_name?: string | null; customer_phone?: string | null; address?: Record<string, unknown> | null; address_source?: string | null }

/** GET …/order-draft → what the form starts with, and where the address came from (said next to it). */
export function draftPrefill(d: OrderDraftLike | null | undefined): { name: string; phone: string; address: AddressForm; hasAddress: boolean; source: 'fixed' | 'previous_order' | null; confidence: number | null; orderNumber: string | null; line: string | null } {
  const a = d?.address && typeof d.address === 'object' ? d.address : null
  const text = (k: string) => (a && typeof a[k] === 'string' ? (a[k] as string) : null)
  const address = addressForm(a ? { raw: text('raw'), governorate: text('governorate'), area: text('area'), street: text('street'), building: text('building'), floor: text('floor'), apartment: text('apartment'), landmark: text('landmark') } : null)
  const hasAddress = Object.values(address).some((v) => v.trim() !== '')
  const source = hasAddress && (d?.address_source === 'fixed' || d?.address_source === 'previous_order') ? d.address_source : null
  return {
    name: d?.customer_name ?? '',
    phone: d?.customer_phone ?? '',
    address,
    hasAddress,
    source,
    confidence: a && typeof a.confidence === 'number' ? a.confidence : null,
    orderNumber: text('order_number'),
    line: text('line'),
  }
}

// ---------- shipping updates (settings, #113, #114) ----------

export interface CourierSettingsLike {
  updates?: Partial<Record<string, { enabled?: boolean; template_name?: string | null } | undefined>>
  language?: string
  number_id?: string | null
  review?: { enabled?: boolean; delay_hours?: number; template_name?: string | null; link?: string | null }
  providers?: readonly string[]
}

export interface CourierForm {
  updates: Record<DeliveryStatus, { enabled: boolean; template: string }>
  language: string
  numberId: string
  review: { enabled: boolean; delayHours: string; template: string; link: string }
}

/** The API's defaults until a seller changes them: "out for delivery" and "delivered" on, Arabic, a review after 24 hours (off). */
const UPDATES_ON_BY_DEFAULT: readonly DeliveryStatus[] = ['out_for_delivery', 'delivered']

export function courierForm(s: CourierSettingsLike | null | undefined): CourierForm {
  const updates = {} as CourierForm['updates']
  for (const id of DELIVERY_STATUSES) updates[id] = { enabled: s?.updates?.[id]?.enabled ?? UPDATES_ON_BY_DEFAULT.includes(id), template: s?.updates?.[id]?.template_name ?? '' }
  return {
    updates,
    language: s?.language ?? 'ar',
    numberId: s?.number_id ?? '',
    review: { enabled: s?.review?.enabled ?? false, delayHours: String(s?.review?.delay_hours ?? 24), template: s?.review?.template_name ?? '', link: s?.review?.link ?? '' },
  }
}

export type CourierErrors = Partial<Record<'delay' | 'link' | 'language' | `template.${DeliveryStatus | 'review'}`, 'delayRange' | 'https' | 'language' | 'template'>>

const TEMPLATE_NAME = /^[a-z0-9_]+$/
const LANGUAGE = /^[a-z]{2,3}(_[A-Z]{2})?$/

/** Mirrors PUT /couriers/settings: a delay of 1–168 whole hours, an https link, template names and a language code. */
export function validateCourierForm(f: CourierForm): CourierErrors {
  const e: CourierErrors = {}
  // a type=number field hands v-model a number once edited: read it as text
  const delay = String(f.review.delayHours ?? '').trim()
  if (!/^\d+$/.test(delay) || Number(delay) < 1 || Number(delay) > 168) e.delay = 'delayRange'
  const link = f.review.link.trim()
  if (link && (!/^https:\/\//i.test(link) || link.length > 500 || safeUrl(link) === null)) e.link = 'https'
  if (!LANGUAGE.test(f.language)) e.language = 'language'
  for (const id of DELIVERY_STATUSES) if (f.updates[id].template && !TEMPLATE_NAME.test(f.updates[id].template)) e[`template.${id}`] = 'template'
  if (f.review.template && !TEMPLATE_NAME.test(f.review.template)) e['template.review'] = 'template'
  return e
}

/** Form → PUT body. An empty template name removes it (null); the read-only `providers` never go back. */
export function courierBody(f: CourierForm) {
  const updates = {} as Record<DeliveryStatus, { enabled: boolean; template_name: string | null }>
  for (const id of DELIVERY_STATUSES) updates[id] = { enabled: f.updates[id].enabled, template_name: f.updates[id].template || null }
  return {
    updates,
    language: f.language,
    number_id: f.numberId || null,
    review: { enabled: f.review.enabled, delay_hours: Number(f.review.delayHours), template_name: f.review.template || null, link: f.review.link.trim() || null },
  }
}
