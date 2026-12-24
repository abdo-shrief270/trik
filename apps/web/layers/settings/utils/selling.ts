/**
 * Pure logic of Settings › Selling in chat (S19): a discount's form and where it stands today. Tested in
 * tests/unit/sellingSettings.spec.ts. Dates are typed as the workspace's days and sent as instants.
 */
import type { components } from '~/types/api'
import { dayBounds, todayIn } from '../../ui/utils/format'
import { minorUnitsToInput, parseMinorUnits } from '../../ui/utils/money'

export type Discount = components['schemas']['Discount']
export interface DiscountForm {
  name: string; automatic: boolean; code: string; kind: Discount['kind']; percent: string; amount: string; max: string; min: string; uses: string; perCustomer: string; starts: string; ends: string; active: boolean
}

/** The day of an instant, as a date field shows it (YYYY-MM-DD), where the shop is. */
export function dayOf(iso: string | null | undefined, timeZone = 'Africa/Cairo'): string {
  if (!iso) return ''
  const d = new Date(iso)
  return Number.isNaN(d.getTime()) ? '' : todayIn(timeZone, d)
}
/** A day → its first or last moment there. Not every day starts at 00:00: Cairo's clocks jump to 01:00 in April. */
export const startOfDay = (day: string, timeZone = 'Africa/Cairo'): string | null => dayBounds(day, timeZone)?.from ?? null
export const endOfDay = (day: string, timeZone = 'Africa/Cairo'): string | null => dayBounds(day, timeZone)?.to ?? null

export const discountForm = (d: Discount | null, currency = 'EGP', timeZone?: string): DiscountForm => ({
  name: d?.name ?? '', automatic: d?.automatic ?? false, code: d?.code ?? '', kind: d?.kind ?? 'percent', percent: d?.kind === 'percent' ? String(d.value) : '10', amount: d?.kind === 'fixed' ? minorUnitsToInput(d.value, currency) : '',
  max: minorUnitsToInput(d?.max_discount ?? null, currency), min: d?.min_subtotal ? minorUnitsToInput(d.min_subtotal, currency) : '', uses: d?.usage_limit ? String(d.usage_limit) : '', perCustomer: d?.per_customer_limit ? String(d.per_customer_limit) : '',
  starts: dayOf(d?.starts_at, timeZone), ends: dayOf(d?.ends_at, timeZone), active: d?.active ?? true,
})

export type DiscountErrors = Partial<Record<keyof DiscountForm, 'required' | 'code' | 'percent' | 'money' | 'count' | 'dates'>>
const count = (v: string, max: number) => !v.trim() || (/^\d+$/.test(v.trim()) && Number(v) >= 1 && Number(v) <= max)
export function validateDiscount(f: DiscountForm, currency = 'EGP'): DiscountErrors {
  const money = (v: string, min = 0) => { if (!v.trim()) return true; const n = parseMinorUnits(v, 100_000_000, currency); return n !== null && n >= min }
  const e: DiscountErrors = {}
  if (!f.name.trim()) e.name = 'required'
  if (!f.automatic && !/^[A-Za-z0-9_-]{3,40}$/.test(f.code.trim())) e.code = 'code'
  if (f.kind === 'percent') {
    if (!/^\d+$/.test(String(f.percent).trim()) || Number(f.percent) < 1 || Number(f.percent) > 100) e.percent = 'percent'
    if (!money(f.max, 1)) e.max = 'money'
  }
  if (f.kind === 'fixed' && (!f.amount.trim() || !money(f.amount, 1))) e.amount = 'money'
  if (!money(f.min)) e.min = 'money'
  if (!count(f.uses, 10_000_000)) e.uses = 'count'
  if (!count(f.perCustomer, 1000)) e.perCustomer = 'count'
  if (f.starts && f.ends && f.ends < f.starts) e.ends = 'dates'
  return e
}
export function discountBody(f: DiscountForm, before: Discount | null, currency = 'EGP', timeZone?: string) {
  // an unchanged day keeps its saved moment (it may not be midnight)
  const starts = before && dayOf(before.starts_at, timeZone) === f.starts ? before.starts_at ?? null : startOfDay(f.starts, timeZone)
  const ends = before && dayOf(before.ends_at, timeZone) === f.ends ? before.ends_at ?? null : endOfDay(f.ends, timeZone)
  return {
    name: f.name.trim(), code: f.automatic ? null : f.code.trim().toUpperCase(), kind: f.kind, value: f.kind === 'percent' ? Number(f.percent) : f.kind === 'fixed' ? parseMinorUnits(f.amount, undefined, currency) ?? 0 : 0,
    max_discount: f.kind === 'percent' && f.max.trim() ? parseMinorUnits(f.max, undefined, currency) : null, min_subtotal: f.min.trim() ? parseMinorUnits(f.min, undefined, currency) ?? 0 : 0,
    usage_limit: f.uses.trim() ? Number(f.uses) : null, per_customer_limit: f.perCustomer.trim() ? Number(f.perCustomer) : null, starts_at: starts, ends_at: ends, active: f.active,
  }
}
/** A used discount keeps its code and kind (409 `discount-used`): they are not sent. */
export function discountPatch(f: DiscountForm, before: Discount, currency = 'EGP', timeZone?: string) {
  const { active, ...fields } = discountBody(f, before, currency, timeZone)
  // the list has a switch of its own: sent only when it was changed here
  const body = { ...fields, ...(active === before.active ? {} : { active }) }
  if (!before.used_count) return body
  const { code: _code, kind: _kind, ...rest } = body
  return rest
}

export type DiscountState = 'archived' | 'ended' | 'scheduled' | 'used_up' | 'on' | 'off'
export function discountState(d: Pick<Discount, 'archived' | 'active' | 'starts_at' | 'ends_at' | 'usage_limit' | 'used_count'>, now = Date.now()): DiscountState {
  if (d.archived) return 'archived'
  if (d.ends_at && new Date(d.ends_at).getTime() <= now) return 'ended'
  if (d.usage_limit && d.used_count >= d.usage_limit) return 'used_up'
  if (!d.active) return 'off'
  return d.starts_at && new Date(d.starts_at).getTime() > now ? 'scheduled' : 'on'
}
