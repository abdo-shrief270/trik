/**
 * Pure logic of the billing screens (#147–#153, #292, #371), tested in tests/unit/billing.spec.ts.
 * API: packages/contracts/openapi/trik.v1.yaml, tag Billing. Money is integer piastres everywhere: shown with
 * `formatMoney()`, never divided or multiplied as a float here.
 */
import type { components } from '~/types/api'
import { problemMessageKey, type ApiProblem } from '../../../app/utils/problem'
import { formatMoney, formatNumber, toWesternDigits } from '../../ui/utils/format'

export type Subscription = components['schemas']['BillingSubscription']
export type Plan = components['schemas']['BillingPlan']
export type Invoice = components['schemas']['BillingInvoice']
export type InvoiceLine = components['schemas']['BillingInvoiceLine']
export type Usage = components['schemas']['BillingUsage']
export type Checkout = components['schemas']['BillingCheckout']
export type PaymentMethod = components['schemas']['BillingPaymentMethod']
export type DataExport = components['schemas']['BillingDataExport']
export type BillingContact = components['schemas']['BillingContact']
export type OrgWorkspace = components['schemas']['OrganizationBillingWorkspace']
export type Interval = 'month' | 'year'
type Tone = 'neutral' | 'info' | 'success' | 'warning' | 'danger'

// ---------- money ----------

/** Piastres → "EGP 1,499" / "EGP 1.50" in the UI language, Western digits; null → "—". */
export function money(amount: number | null | undefined, locale: string, currency = 'EGP'): string {
  return typeof amount === 'number' ? formatMoney({ amount, currency }, locale) : '—'
}

// ---------- the subscription ----------

export const SUBSCRIPTION_STATUSES = ['trialing', 'active', 'past_due', 'cancelled', 'expired'] as const

export function statusTone(status: Subscription['status']): Tone {
  return ({ trialing: 'info', active: 'success', past_due: 'warning', cancelled: 'neutral', expired: 'warning' } as const)[status] ?? 'neutral'
}

/** When a cancellation takes effect: the trial's end during a trial, otherwise the end of the paid term. */
export function cancelDate(sub: Pick<Subscription, 'status' | 'trial' | 'term_ends_at'>): string {
  return sub.status === 'trialing' && sub.trial ? sub.trial.ends_at : sub.term_ends_at
}

/**
 * The plan card's sentence: what the status means for this workspace, in plain words (`billing.status.<key>`), and
 * the date it mentions.
 */
export function statusLine(sub: Subscription): { key: string; date: string | null } {
  if (sub.cancel_at_period_end && (sub.status === 'active' || sub.status === 'trialing')) return { key: 'cancelling', date: cancelDate(sub) }
  switch (sub.status) {
    case 'trialing': return sub.plan_chosen ? { key: 'trialingChosen', date: sub.trial?.ends_at ?? null } : { key: 'trialing', date: sub.trial?.ends_at ?? null }
    case 'active': return { key: sub.interval === 'year' ? 'activeYear' : 'active', date: sub.term_ends_at }
    case 'past_due': return sub.access.state === 'limited' ? { key: 'pastDueLimited', date: null } : { key: 'pastDue', date: sub.access.grace_ends_at ?? null }
    case 'cancelled': return { key: 'cancelled', date: sub.ended_at ?? sub.cancelled_at ?? null }
    default: return { key: 'expired', date: sub.ended_at ?? null }
  }
}

export type AccessReason = 'trial_ended' | 'payment_overdue' | 'cancelled'
export const ACCESS_REASONS: readonly AccessReason[] = ['trial_ended', 'payment_overdue', 'cancelled']

export interface AccessNotice {
  /** `billing.banner.<key>` (and `<key>Member` for someone who cannot manage billing: "ask the owner"). */
  key: 'trial_ended' | 'payment_overdue' | 'cancelled' | 'grace'
  /** The day full access ends (only while a failed payment is in its grace days). */
  date: string | null
  /** What the owner can do about it, and where. Null for everyone else. */
  action: { key: 'choose' | 'pay'; to: string } | null
}

/**
 * The app-wide notice: a limited workspace (trial ended, payment overdue, cancelled), or a failed payment still in
 * its grace days. Null when there is nothing to say. Only someone who may manage billing gets the button.
 */
export function accessNotice(sub: Pick<Subscription, 'status' | 'access' | 'open_invoice'> | null | undefined, canManage: boolean): AccessNotice | null {
  if (!sub) return null
  const pay = { key: 'pay' as const, to: sub.open_invoice ? `/settings/billing?invoice=${sub.open_invoice.id}` : '/settings/billing' }
  const choose = { key: 'choose' as const, to: '/settings/billing#plans' }
  if (sub.access.state === 'limited') {
    const reason: AccessReason = ACCESS_REASONS.includes(sub.access.reason as AccessReason) ? (sub.access.reason as AccessReason) : sub.status === 'past_due' ? 'payment_overdue' : sub.status === 'cancelled' ? 'cancelled' : 'trial_ended'
    return { key: reason, date: null, action: canManage ? (reason === 'payment_overdue' ? pay : choose) : null }
  }
  if (sub.status === 'past_due') return { key: 'grace', date: sub.access.grace_ends_at ?? null, action: canManage ? pay : null }
  return null
}

// ---------- plans ----------

export function planPrice(plan: Pick<Plan, 'monthly_price' | 'annual_price'>, interval: Interval): number {
  return interval === 'year' ? plan.annual_price : plan.monthly_price
}

/** Piastres saved in a year by paying annually (twelve months minus the annual price). */
export function annualSaving(plan: Pick<Plan, 'monthly_price' | 'annual_price'>): number {
  return Math.max(0, plan.monthly_price * 12 - plan.annual_price)
}

/** The biggest annual discount in the catalogue, for the toggle's "save 15%" (0: say nothing). */
export function annualDiscount(plans: readonly Pick<Plan, 'annual_discount_percent'>[]): number {
  return plans.reduce((max, p) => Math.max(max, p.annual_discount_percent), 0)
}

/**
 * What choosing a plan would do, which decides the button and the sentence under it:
 * `start` (no paid term running: the first invoice), `current`, `pending` (already waiting for the term's end),
 * `keep` (the current plan while another is pending: drops the pending change), `upgrade` (now, charged for the rest
 * of the term), `downgrade` and `interval` (at the end of the term).
 */
export type PlanChange = 'start' | 'current' | 'pending' | 'keep' | 'upgrade' | 'downgrade' | 'interval'

export function planChange(sub: Pick<Subscription, 'status' | 'plan' | 'interval' | 'plan_chosen' | 'pending_change'> | null | undefined, plan: Pick<Plan, 'key' | 'monthly_price'>, interval: Interval): PlanChange {
  if (!sub) return 'start'
  const same = sub.plan.key === plan.key && sub.interval === interval
  if (sub.status === 'trialing') return sub.plan_chosen && same ? 'current' : 'start'
  if (sub.status === 'cancelled' || sub.status === 'expired') return 'start'
  if (sub.pending_change && sub.pending_change.plan === plan.key && sub.pending_change.interval === interval) return 'pending'
  if (same) return sub.pending_change ? 'keep' : 'current'
  if (sub.interval !== interval) return 'interval'
  return plan.monthly_price > sub.plan.monthly_price ? 'upgrade' : 'downgrade'
}

/** Can this choice be sent? Not the plan they already have, and not while an invoice is overdue (409 otherwise). */
export function canChoose(change: PlanChange, status: Subscription['status'] | undefined): boolean {
  return change !== 'current' && change !== 'pending' && status !== 'past_due'
}

/** The body of POST /billing/subscription: the code upper-cased and left out when empty, `start_now` only when asked. */
export function subscriptionBody(plan: string, interval: Interval, coupon: string, startNow = false): { plan: string; interval: Interval; coupon?: string; start_now?: boolean } {
  const code = coupon.trim().toUpperCase()
  return { plan, interval, ...(code ? { coupon: code } : {}), ...(startNow ? { start_now: true } : {}) }
}

/** How long to wait before asking about a checkout again (`tries`: how often it was asked): 2 s, then slower, at most 15 s. */
export const checkoutAskDelay = (tries: number): number => Math.min(15_000, Math.round(2000 * 1.4 ** tries))

/** After about ten minutes of asking, the page stops and leaves it to the person ("Check now"): a payment may never be decided. */
export const CHECKOUT_ASKS = 45

/** "20% off" or "EGP 100 off" for a code (`billing.coupon.percent` / `.fixed`), with what the message needs. */
export function couponLine(coupon: { kind: 'percent' | 'fixed'; value: number }, locale: string): { key: 'percent' | 'fixed'; value: string } {
  return coupon.kind === 'percent' ? { key: 'percent', value: formatNumber(coupon.value, locale) } : { key: 'fixed', value: money(coupon.value, locale) }
}

// ---------- usage ----------

/** How full the bundle is (0–100, whole percent, integer arithmetic), and whether it is used up. */
export function usageMeter(u: Pick<Usage, 'used' | 'included'>): { percent: number; over: boolean } {
  if (u.included <= 0) return { percent: u.used > 0 ? 100 : 0, over: u.used > 0 }
  return { percent: Math.min(100, Math.floor((u.used * 100) / u.included)), over: u.used > u.included }
}

/** A round top for the chart's scale: 1, 2 or 5 × a power of ten, at least 5. */
export function chartTop(max: number): number {
  if (max <= 5) return 5
  const pow = 10 ** Math.floor(Math.log10(max))
  return [1, 2, 5, 10].map((m) => m * pow).find((v) => v >= max) ?? max
}

/** The by-day bars: each day's height as a whole percent of the scale's top (a day with orders is never invisible). */
export function usageBars(days: readonly { date: string; orders: number }[]): { top: number; bars: { date: string; orders: number; height: number }[] } {
  const top = chartTop(Math.max(0, ...days.map((d) => d.orders)))
  return { top, bars: days.map((d) => ({ date: d.date, orders: d.orders, height: d.orders > 0 ? Math.max(2, Math.round((d.orders * 100) / top)) : 0 })) }
}

// ---------- invoices ----------

export const INVOICE_STATUSES = ['open', 'paid', 'void', 'uncollectible'] as const
export const INVOICE_KINDS = ['subscription', 'start', 'proration', 'overage'] as const
export const INVOICE_LINE_TYPES = ['plan', 'overage', 'proration', 'discount'] as const

export function invoiceTone(status: Invoice['status']): Tone {
  return ({ open: 'warning', paid: 'success', void: 'neutral', uncollectible: 'danger' } as const)[status] ?? 'neutral'
}

/** Can it be paid at a checkout? Only an open invoice with something left to pay. */
export function payable(invoice: Pick<Invoice, 'status' | 'amount_due'>): boolean {
  return invoice.status === 'open' && invoice.amount_due > 0
}

/** VAT as a percentage from basis points, without floats: 1400 → "14", 1450 → "14.5". */
export function taxPercent(basisPoints: number): string {
  const whole = Math.trunc(basisPoints / 100)
  const rest = basisPoints % 100
  return rest ? `${whole}.${String(rest).padStart(2, '0').replace(/0$/, '')}` : String(whole)
}

// ---------- checkout ----------

/** A checkout URL we are willing to send the browser to: http(s) only (never `javascript:` or `data:`). */
export function safeCheckoutUrl(url: string | null | undefined): string | null {
  try {
    const u = new URL(String(url ?? ''))
    return u.protocol === 'https:' || u.protocol === 'http:' ? u.toString() : null
  } catch {
    return null
  }
}

const CHECKOUT_KEY = 'trik.billing.checkout'
type Store = Pick<Storage, 'getItem' | 'setItem' | 'removeItem'>

/**
 * Remembers which gateway made a checkout, for this tab only. The fake checkout page shows only for a payment the
 * API said went through its fake gateway: the API has no way to ask about a payment afterwards.
 */
export function rememberCheckout(store: Store, checkout: Pick<Checkout, 'payment_id' | 'gateway'>): void {
  try {
    store.setItem(CHECKOUT_KEY, JSON.stringify({ payment_id: checkout.payment_id, gateway: checkout.gateway }))
  } catch { /* private mode: the page then says it is not available */ }
}

export function isFakeCheckout(store: Pick<Storage, 'getItem'>, paymentId: string | null | undefined): boolean {
  if (!paymentId) return false
  try {
    const saved = JSON.parse(store.getItem(CHECKOUT_KEY) ?? 'null') as { payment_id?: unknown; gateway?: unknown } | null
    return !!saved && saved.payment_id === paymentId && saved.gateway === 'fake'
  } catch {
    return false
  }
}

export function forgetCheckout(store: Store): void {
  try {
    store.removeItem(CHECKOUT_KEY)
  } catch { /* nothing to forget */ }
}

// ---------- data export ----------

export const EXPORT_STATUSES = ['queued', 'running', 'ready', 'failed', 'expired'] as const

export function exportTone(status: DataExport['status']): Tone {
  return ({ queued: 'info', running: 'info', ready: 'success', failed: 'danger', expired: 'neutral' } as const)[status] ?? 'neutral'
}

/** What the row shows: an export past its expiry reads as expired even before the hourly cycle marks it. */
export function exportStatus(e: Pick<DataExport, 'status' | 'expires_at'>, now: number = Date.now()): DataExport['status'] {
  if (e.status === 'ready' && e.expires_at && new Date(e.expires_at).getTime() <= now) return 'expired'
  return e.status
}

/** Still being built: the list is read again until none is. */
export function exportPending(list: readonly Pick<DataExport, 'status'>[]): boolean {
  return list.some((e) => e.status === 'queued' || e.status === 'running')
}

/** Bytes as "640 KB" / "12.4 MB" (Western digits; the unit stays Latin and is shown left-to-right). */
export function fileSize(bytes: number | null | undefined, locale: string): string {
  if (typeof bytes !== 'number' || bytes < 0) return ''
  if (bytes < 1024) return `${formatNumber(bytes, locale)} B`
  if (bytes < 1024 * 1024) return `${formatNumber(Math.round(bytes / 1024), locale)} KB`
  return `${formatNumber(bytes / (1024 * 1024), locale, { maximumFractionDigits: 1 })} MB`
}

// ---------- the organisation ----------

/** Organisation owners and its `billing` role see every workspace's billing (`organization.billing.manage`). */
export function mayOrganisationBilling(role: string | null | undefined): boolean {
  return role === 'owner' || role === 'billing'
}

export interface ContactForm { email: string; company_name: string; tax_id: string; address: string }

export function contactForm(c: BillingContact | null | undefined): ContactForm {
  return { email: c?.email ?? '', company_name: c?.company_name ?? '', tax_id: c?.tax_id ?? '', address: c?.address ?? '' }
}

/** The body of PUT /organization/billing/contact: empty optional fields are sent as null. */
export function contactBody(f: ContactForm): { email: string; company_name: string | null; tax_id: string | null; address: string | null } {
  const opt = (v: string) => v.trim() || null
  return { email: f.email.trim(), company_name: opt(f.company_name), tax_id: opt(f.tax_id), address: opt(f.address) }
}

// ---------- problems, in the seller's words ----------

export const COUPON_REASONS = ['unknown', 'expired', 'used_up', 'not_for_plan', 'already_used', 'wrong_currency'] as const

/** Problem codes of the Billing endpoints this app has its own copy for (`billing.errors.<code>`). */
export const BILLING_ERROR_CODES = [
  'billing-past-due', 'subscription-not-running', 'subscription-not-cancelling', 'invoice-not-open', 'gateway-unavailable',
  'export-limit', 'export-unavailable', 'billing-required',
  'idempotency-in-progress', 'idempotency-key-reused', 'idempotency-replay-unavailable', 'idempotency-budget-exceeded',
] as const

/**
 * Every refusal of the Billing endpoints as an i18n key (`billing.errors.*`), falling back to the app-wide messages
 * by status. A refused code says why (`billing.errors.coupon.<reason>`).
 */
export function billingErrorKey(p: ApiProblem): string {
  if (p.code === 'coupon-invalid') return `billing.errors.coupon.${(COUPON_REASONS as readonly string[]).includes(p.reason ?? '') ? p.reason : 'unknown'}`
  if ((BILLING_ERROR_CODES as readonly string[]).includes(p.code)) return `billing.errors.${p.code}`
  if (p.status === 422 && p.errors && Object.keys(p.errors).some((f) => f === 'coupon')) return 'billing.errors.coupon.unknown'
  if (p.status === 422 && p.errors && Object.keys(p.errors).some((f) => f === 'email')) return 'billing.errors.email'
  return problemMessageKey(p)
}

/** Is this refusal about the code the seller typed? Then it is shown under the code field. */
export function isCouponProblem(p: ApiProblem): boolean {
  return p.code === 'coupon-invalid' || (p.status === 422 && !!p.errors && 'coupon' in p.errors)
}

/**
 * Why a new campaign was refused (402 `billing-required`), as the suffix of `campaigns.errors.billing-required-*`:
 * `trial-ended`, `payment-overdue`, `cancelled`, or `other` for a reason this app does not know yet.
 */
export function billingRequiredReason(reason: string | null | undefined): 'trial-ended' | 'payment-overdue' | 'cancelled' | 'other' {
  return reason === 'trial_ended' ? 'trial-ended' : reason === 'payment_overdue' ? 'payment-overdue' : reason === 'cancelled' ? 'cancelled' : 'other'
}

/** A plan's name in the reader's language (Trik HQ edits both); the plain name when one is missing. */
export function planLabel(plan: { name: string; names?: { ar?: string; en?: string } | null }, locale: string): string {
  const named = locale === 'ar' ? plan.names?.ar : plan.names?.en
  return named && named.trim() !== '' ? named : plan.name
}

/** Is there something to cancel? Not a trial with no plan chosen (it simply ends), nor one that is already ending. */
export const canCancel = (sub: Pick<Subscription, 'status' | 'cancel_at_period_end' | 'plan_chosen'>): boolean =>
  !sub.cancel_at_period_end && (sub.status === 'active' || sub.status === 'past_due' || (sub.status === 'trialing' && sub.plan_chosen))

export type OverageMode = 'allow' | 'cap' | 'block'
/** What PUT /billing/overage takes: the cap only with `cap`. Null when the cap is not a whole number from 0 to 10,000,000. */
export function overageBody(mode: OverageMode, cap: string): { mode: OverageMode; cap?: number } | null {
  if (mode !== 'cap') return { mode }
  const n = Number(toWesternDigits(cap).replace(/[,\s]/g, ''))
  return cap.trim() && Number.isInteger(n) && n >= 0 && n <= 10_000_000 ? { mode, cap: n } : null
}

/** What changes between two plans, for the panel that confirms the change: only the lines that differ. */
export function planDifferences(from: Plan, to: Plan): { key: 'included_orders' | 'seats' | 'numbers' | 'daily_broadcast_limit'; from: number; to: number }[] {
  return (['included_orders', 'seats', 'numbers', 'daily_broadcast_limit'] as const).filter((k) => from[k] !== to[k]).map((key) => ({ key, from: from[key], to: to[key] }))
}
