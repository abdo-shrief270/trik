/**
 * Pure logic of HQ's Plans page (owner staff, `platform.plans.manage`): the edit form, the request with only the fields
 * that changed, and the before/after list the confirm step shows. Money is integer piastres, typed as EGP text
 * (`parseMinorUnits`), never multiplied as a float. Tested in tests/unit/plans.spec.ts.
 */
import type { components } from '../types/api'
import { formatNumber, toWesternDigits } from '../../../web/layers/ui/utils/format'
import { minorUnitsToInput, parseMinorUnits } from '../../../web/layers/ui/utils/money'
import { hqMoney } from './billing'

export type AdminPlan = components['schemas']['AdminBillingPlan']

/** The fields HQ edits, in the order the form and the confirm step show them. */
export const PLAN_FIELDS = [
  'name_ar', 'name_en', 'monthly_price', 'included_orders', 'overage_price', 'seats', 'numbers', 'daily_broadcast_limit',
  'annual_discount_percent', 'active', 'sort_order',
] as const
export type PlanField = (typeof PLAN_FIELDS)[number]

/** Bounds of the whole-number fields (the API's and the table's). Money fields are piastres. */
export const PLAN_BOUNDS: Record<Exclude<PlanField, 'name_ar' | 'name_en' | 'active'>, [number, number]> = {
  monthly_price: [0, 100_000_000],
  included_orders: [0, 10_000_000],
  overage_price: [0, 100_000],
  seats: [1, 10_000],
  numbers: [1, 1_000],
  daily_broadcast_limit: [0, 1_000_000],
  annual_discount_percent: [0, 100],
  sort_order: [0, 10_000],
}
const MONEY: readonly PlanField[] = ['monthly_price', 'overage_price']

/** What the form holds: text for every number (an Arabic keyboard types Arabic-Indic digits), EGP for money. */
export type PlanForm = Record<Exclude<PlanField, 'active'>, string> & { active: boolean; reason: string }

export function planForm(p: AdminPlan): PlanForm {
  return {
    name_ar: p.names.ar, name_en: p.names.en,
    monthly_price: minorUnitsToInput(p.monthly_price), overage_price: minorUnitsToInput(p.overage_price),
    included_orders: String(p.included_orders), seats: String(p.seats), numbers: String(p.numbers),
    daily_broadcast_limit: String(p.daily_broadcast_limit), annual_discount_percent: String(p.annual_discount_percent),
    sort_order: String(p.sort_order), active: p.active, reason: '',
  }
}

/** The plan's value of a field, as the API has it. */
export function planValue(p: AdminPlan, f: PlanField): string | number | boolean {
  if (f === 'name_ar') return p.names.ar
  if (f === 'name_en') return p.names.en
  return p[f]
}

const whole = (text: string, [min, max]: [number, number]): number | null => {
  const clean = toWesternDigits(text).replace(/[\s,٬]/g, '').trim()
  if (!/^\d{1,9}$/.test(clean)) return null
  const n = Number.parseInt(clean, 10)
  return n >= min && n <= max ? n : null
}

export type PlanBody = Partial<{ name_ar: string; name_en: string; monthly_price: number; included_orders: number; overage_price: number; seats: number; numbers: number; daily_broadcast_limit: number; annual_discount_percent: number; active: boolean; sort_order: number }> & { reason: string }

/**
 * The PATCH body with only the fields that differ from the plan, or which fields need a look
 * (`plans.invalid.<field>`). `changed` is empty when nothing differs (the page says so instead of saving).
 */
export function planChanges(p: AdminPlan, f: PlanForm): { ok: true; body: PlanBody; changed: PlanField[] } | { ok: false; fields: (PlanField | 'reason')[] } {
  const fields: (PlanField | 'reason')[] = []
  const body: PlanBody = { reason: f.reason.trim() }
  const changed: PlanField[] = []
  for (const field of PLAN_FIELDS) {
    let value: string | number | boolean | null
    if (field === 'active') value = f.active
    else if (field === 'name_ar' || field === 'name_en') {
      value = f[field].trim()
      if (!value || value.length > 60) value = null
    } else if (MONEY.includes(field)) {
      value = parseMinorUnits(f[field], PLAN_BOUNDS[field][1])
    } else {
      value = whole(f[field], PLAN_BOUNDS[field])
    }
    if (value === null) { fields.push(field); continue }
    if (value !== planValue(p, field)) {
      changed.push(field)
      ;(body as Record<string, unknown>)[field] = value
    }
  }
  if (body.reason.length < 3 || body.reason.length > 500) fields.push('reason')
  if (fields.length) return { ok: false, fields }
  return { ok: true, body, changed }
}

/** A field's value as the confirm step and the list show it: money as EGP, counts grouped, Western digits. */
export function planFieldText(f: PlanField, v: string | number | boolean | undefined, locale: string, yes: string, no: string): string {
  if (typeof v === 'boolean') return v ? yes : no
  if (typeof v === 'string') return v
  if (v === undefined) return '–'
  if (MONEY.includes(f)) return hqMoney(v, locale)
  if (f === 'annual_discount_percent') return `${formatNumber(v, locale)}%`
  return formatNumber(v, locale)
}

// ---------- prices in the other currencies (#147): EGP is the plan's own price above ----------

export const OTHER_CURRENCIES = ['SAR', 'AED', 'USD'] as const
export type OtherCurrency = (typeof OTHER_CURRENCIES)[number]
/** What the form holds per currency: both empty means "not sold in it". */
export type PriceForm = Record<OtherCurrency, { monthly: string; overage: string }>
export type PriceBody = Partial<Record<OtherCurrency, { monthly_price: number; overage_price: number } | null>>
type Prices = Record<string, { monthly_price: number; overage_price: number } | null | undefined> | null | undefined

export function priceForm(prices: Prices): PriceForm {
  return Object.fromEntries(OTHER_CURRENCIES.map((c) => {
    const p = prices?.[c]
    return [c, { monthly: p ? minorUnitsToInput(p.monthly_price) : '', overage: p ? minorUnitsToInput(p.overage_price) : '' }]
  })) as PriceForm
}

/** Only the currencies that differ; null stops selling the plan in one. A price without its overage price (or the other way) is refused by name. */
export function priceChanges(prices: Prices, form: PriceForm): { body: PriceBody; invalid: OtherCurrency[] } {
  const body: PriceBody = {}
  const invalid: OtherCurrency[] = []
  for (const c of OTHER_CURRENCIES) {
    const before = prices?.[c] ?? null
    const { monthly, overage } = form[c]
    if (!monthly.trim() && !overage.trim()) {
      if (before) body[c] = null
      continue
    }
    const m = parseMinorUnits(monthly, PLAN_BOUNDS.monthly_price[1])
    const o = parseMinorUnits(overage, PLAN_BOUNDS.overage_price[1])
    if (m === null || o === null) { invalid.push(c); continue }
    if (before?.monthly_price !== m || before?.overage_price !== o) body[c] = { monthly_price: m, overage_price: o }
  }
  return { body, invalid }
}

/** Before and after for each changed field, for the confirm step. */
export function planDiff(p: AdminPlan, body: PlanBody, changed: readonly PlanField[]): { field: PlanField; before: string | number | boolean; after: string | number | boolean }[] {
  return changed.map((field) => ({ field, before: planValue(p, field), after: (body as Record<string, string | number | boolean>)[field]! }))
}

/** The yearly price the API will show: twelve months less the discount, rounded down to the piastre. */
export function annualPrice(monthly: number, discountPercent: number): number {
  return Math.floor((monthly * 12 * (100 - discountPercent)) / 100)
}

/** Problems of the Plans page as i18n keys (null: show the API's text or the generic message). */
export function planErrorKey(p: { code?: string; status?: number }): string | null {
  if (p.code === 'step-up-required') return 'plans.errors.stepUp'
  if (p.code === 'plan-trial-hidden') return 'plans.errors.trialHidden'
  if (p.status === 403) return 'plans.errors.forbidden'
  if (p.status === 404) return 'plans.errors.notFound'
  return null
}
