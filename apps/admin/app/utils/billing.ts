/**
 * Pure logic of HQ's billing screens (the workspace's Billing tab and the Codes page), tested in
 * tests/unit/billing.spec.ts. Money is integer piastres: typed EGP is parsed as text (`parseMinorUnits`), never
 * multiplied as a float.
 */
import type { components } from '../types/api'
import { formatMoney, formatNumber, toWesternDigits } from '../../../web/layers/ui/utils/format'
import { parseMinorUnits } from '../../../web/layers/ui/utils/money'
import type { ApiProblem } from './admin'

export type AdminBilling = components['schemas']['AdminBilling']
export type BillingCoupon = components['schemas']['BillingCoupon']
type Tone = 'neutral' | 'info' | 'success' | 'warning' | 'danger'

/** Piastres → "EGP 1,499" in the UI language, Western digits; null → "—". */
export function hqMoney(amount: number | null | undefined, locale: string, currency = 'EGP'): string {
  return typeof amount === 'number' ? formatMoney({ amount, currency }, locale) : '—'
}

export const BILLING_STATUSES = ['trialing', 'active', 'past_due', 'cancelled', 'expired'] as const
export const HQ_INVOICE_STATUSES = ['open', 'paid', 'void', 'uncollectible'] as const
export const PAYMENT_STATUSES = ['pending', 'paid', 'failed'] as const

export function subscriptionTone(status: string): Tone {
  return ({ trialing: 'info', active: 'success', past_due: 'warning', cancelled: 'neutral', expired: 'warning' } as Record<string, Tone>)[status] ?? 'neutral'
}
export function hqInvoiceTone(status: string): Tone {
  return ({ open: 'warning', paid: 'success', void: 'neutral', uncollectible: 'danger' } as Record<string, Tone>)[status] ?? 'neutral'
}
export function paymentTone(status: string): Tone {
  return ({ pending: 'info', paid: 'success', failed: 'danger' } as Record<string, Tone>)[status] ?? 'neutral'
}

/** A trial can be extended while it runs, or reopened after it ended without a plan (409 `not-in-trial` otherwise). */
export function canExtendTrial(sub: { status: string } | null | undefined): boolean {
  return !!sub && (sub.status === 'trialing' || sub.status === 'expired')
}

// ---------- the three money actions: what was typed → the request's value, or null ----------

export const TRIAL_DAYS_MAX = 90
/** The API takes at most EGP 100,000 of credit at a time (10,000,000 piastres). */
export const CREDIT_MAX = 10_000_000
export const CODE_PATTERN = /^[A-Za-z0-9_-]{3,40}$/

/** "14" → 14; whole days from 1 to 90 only. */
export function parseTrialDays(text: string): number | null {
  const clean = toWesternDigits(text).trim()
  if (!/^\d{1,3}$/.test(clean)) return null
  const n = Number.parseInt(clean, 10)
  return n >= 1 && n <= TRIAL_DAYS_MAX ? n : null
}

/** "250" or "250.50" EGP → 25000 / 25050 piastres; more than zero, at most `CREDIT_MAX`. */
export function parseCredit(text: string): number | null {
  const minor = parseMinorUnits(text, CREDIT_MAX)
  return minor !== null && minor > 0 ? minor : null
}

/** A code as the API stores it (upper-case), or null when it is not one. */
export function parseCode(text: string): string | null {
  const clean = text.trim()
  return CODE_PATTERN.test(clean) ? clean.toUpperCase() : null
}

// ---------- codes ----------

export interface CouponForm {
  code: string
  kind: 'percent' | 'fixed'
  /** Percent (1–100), or EGP for a fixed amount. */
  value: string
  duration: 'once' | 'repeating' | 'forever'
  months: string
  maxUses: string
  /** `YYYY-MM-DDTHH:mm` in the browser's time zone (HqDateTimeField), or empty: never. */
  expires: string
  /** Empty: every plan. */
  plans: string[]
  partner: string
  reason: string
}

export const emptyCoupon = (): CouponForm => ({ code: '', kind: 'percent', value: '', duration: 'once', months: '', maxUses: '', expires: '', plans: [], partner: '', reason: '' })

export type CouponField = 'code' | 'value' | 'months' | 'maxUses' | 'expires' | 'reason'
export type CouponBody = {
  code: string; kind: 'percent' | 'fixed'; value: number; duration: 'once' | 'repeating' | 'forever'
  duration_months: number | null; plans: string[] | null; partner: string | null; expires_at: string | null; max_uses: number | null; reason: string
}

const wholeNumber = (text: string, min: number, max: number): number | null => {
  const clean = toWesternDigits(text).trim()
  if (!/^\d{1,9}$/.test(clean)) return null
  const n = Number.parseInt(clean, 10)
  return n >= min && n <= max ? n : null
}

/**
 * The create request from the form, or which fields need a look (`billing.coupons.invalid.<field>`). `expiresIso` is
 * the form's local time as an instant (the page converts it), and `now` is for the "in the future" rule.
 */
export function couponBody(f: CouponForm, expiresIso: string | null, now: number = Date.now()): { ok: true; body: CouponBody } | { ok: false; fields: CouponField[] } {
  const fields: CouponField[] = []
  const code = parseCode(f.code)
  if (!code) fields.push('code')
  const value = f.kind === 'percent' ? wholeNumber(f.value, 1, 100) : parseMinorUnits(f.value, 100_000_000)
  if (value === null || value < 1) fields.push('value')
  const months = f.duration === 'repeating' ? wholeNumber(f.months, 1, 36) : null
  if (f.duration === 'repeating' && months === null) fields.push('months')
  const maxUses = f.maxUses.trim() ? wholeNumber(f.maxUses, 1, 1_000_000) : null
  if (f.maxUses.trim() && maxUses === null) fields.push('maxUses')
  if (f.expires.trim() && (!expiresIso || !(new Date(expiresIso).getTime() > now))) fields.push('expires')
  const reason = f.reason.trim()
  if (reason.length < 3 || reason.length > 500) fields.push('reason')
  if (fields.length) return { ok: false, fields }
  return {
    ok: true,
    body: {
      code: code!, kind: f.kind, value: value!, duration: f.duration, duration_months: months,
      plans: f.plans.length ? [...f.plans] : null, partner: f.partner.trim() || null,
      expires_at: f.expires.trim() ? expiresIso : null, max_uses: maxUses, reason,
    },
  }
}

/** "20%" or "EGP 100": what a code takes off the plan price. */
export function couponValue(c: Pick<BillingCoupon, 'kind' | 'value'>, locale: string): string {
  return c.kind === 'percent' ? `${formatNumber(c.value, locale)}%` : hqMoney(c.value, locale)
}

/** Why a code cannot be redeemed any more, for its badge: `stopped`, `expired`, `usedUp`, or `active`. */
export function couponState(c: Pick<BillingCoupon, 'active' | 'expires_at' | 'max_uses' | 'used_count'>, now: number = Date.now()): 'active' | 'stopped' | 'expired' | 'usedUp' {
  if (!c.active) return 'stopped'
  if (c.expires_at && new Date(c.expires_at).getTime() <= now) return 'expired'
  if (c.max_uses !== null && c.max_uses !== undefined && c.used_count >= c.max_uses) return 'usedUp'
  return 'active'
}

// ---------- problems ----------

export const HQ_COUPON_REASONS = ['unknown', 'expired', 'used_up', 'not_for_plan', 'already_used'] as const

/**
 * The i18n key for a billing refusal HQ has its own words for, or null (the dialog then shows the server's detail,
 * as for every other HQ action).
 */
export function hqBillingErrorKey(p: ApiProblem): string | null {
  if (p.code === 'coupon-invalid') return `billing.errors.coupon.${(HQ_COUPON_REASONS as readonly string[]).includes(p.reason ?? '') ? p.reason : 'unknown'}`
  if (p.code === 'not-in-trial') return 'billing.errors.not-in-trial'
  if (p.status === 422 && p.errors?.code) return 'billing.errors.code-taken'
  if (p.code === 'step-up-required') return 'billing.errors.step-up'
  if (p.status === 403) return 'billing.errors.forbidden'
  return null
}
