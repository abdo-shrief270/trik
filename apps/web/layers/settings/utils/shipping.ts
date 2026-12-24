/**
 * Pure logic of Settings › Shipping (S16, S17): a delivery rate's form, the delivery updates with the rescue, the
 * credential fields of a courier or gateway, and the courier scorecard. Tested in tests/unit/shippingSettings.spec.ts.
 * Money is in minor units, weights in grams; a person types pounds and kilograms.
 */
import type { components } from '~/types/api'
import { minorUnitsToInput, parseMinorUnits } from '../../ui/utils/money'
import { courierBody, courierForm, type CourierForm } from '../../orders/utils/ops'

export type ShippingRate = components['schemas']['ShippingRate']
export type CouriersSettings = components['schemas']['CouriersSettings']
export type ScorecardRow = components['schemas']['CourierScorecardRow']

// ---------- rates ----------
export interface RateForm { governorate: string; district: string; name: string; fee: string; includedKg: string; perKg: string; freeOver: string; minDays: string; maxDays: string; active: boolean }
export type RateErrors = Partial<Record<keyof RateForm, 'money' | 'weight' | 'days' | 'daysOrder'>>

/** 1500 → "1.5" (grams as kilograms, three decimals at most). */
export const gramsToKg = (g: number): string => String(Math.round(g) / 1000)
/** "1.5" → 1500; null when it isn't a weight from 0 to 1,000 kg. */
export function kgToGrams(text: string | number): number | null {
  const clean = String(text ?? '').trim().replace(',', '.')
  if (!/^\d+(\.\d{1,3})?$/.test(clean)) return null
  const g = Math.round(Number(clean) * 1000)
  return g <= 1_000_000 ? g : null
}

export const rateForm = (r: ShippingRate | null, currency = 'EGP'): RateForm => ({
  governorate: r?.governorate ?? '', district: r?.district ?? '', name: r?.name ?? '', fee: r ? minorUnitsToInput(r.base_fee, currency) : '', includedKg: r ? gramsToKg(r.included_grams) : '1',
  perKg: r ? minorUnitsToInput(r.per_kg_fee, currency) : '0', freeOver: minorUnitsToInput(r?.free_over ?? null, currency), minDays: String(r?.min_days ?? 1), maxDays: String(r?.max_days ?? 3), active: r?.active ?? true,
})

const days = (v: string): number | null => (/^\d{1,2}$/.test(String(v).trim()) && Number(v) <= 60 ? Number(v) : null)
/** The most a fee may be: one million pounds (the API's limit). */
const FEE_MAX = 100_000_000

export function validateRate(f: RateForm, currency = 'EGP'): RateErrors {
  const e: RateErrors = {}
  if (parseMinorUnits(f.fee, FEE_MAX, currency) === null) e.fee = 'money'
  if (parseMinorUnits(f.perKg || '0', FEE_MAX, currency) === null) e.perKg = 'money'
  if (f.freeOver.trim() && parseMinorUnits(f.freeOver, FEE_MAX, currency) === null) e.freeOver = 'money'
  if (kgToGrams(f.includedKg) === null) e.includedKg = 'weight'
  const [min, max] = [days(f.minDays), days(f.maxDays)]
  if (min === null) e.minDays = 'days'
  if (max === null) e.maxDays = 'days'
  else if (min !== null && max < min) e.maxDays = 'daysOrder'
  return e
}

export const rateBody = (f: RateForm, currency = 'EGP') => ({
  governorate: f.governorate || null, district: (f.governorate && f.district) || null, name: f.name.trim() || null, base_fee: parseMinorUnits(f.fee, FEE_MAX, currency) ?? 0, included_grams: kgToGrams(f.includedKg) ?? 0,
  per_kg_fee: parseMinorUnits(f.perKg || '0', FEE_MAX, currency) ?? 0, free_over: f.freeOver.trim() ? parseMinorUnits(f.freeOver, FEE_MAX, currency) : null, min_days: Number(f.minDays), max_days: Number(f.maxDays), active: f.active,
})

/** The most precise place first, as the API picks them: districts beside their governorate, everywhere else last. */
export function sortRates<R extends Pick<ShippingRate, 'governorate' | 'district' | 'name'>>(rates: readonly R[], place: (r: R) => string): R[] {
  const rank = (r: R) => (r.governorate ? 0 : 1)
  return [...rates].sort((a, b) => rank(a) - rank(b) || (a.governorate ?? '').localeCompare(b.governorate ?? '') || (a.district ? 1 : 0) - (b.district ? 1 : 0) || place(a).localeCompare(place(b)))
}

// ---------- customer updates, with the delivery rescue (#208) ----------
export type UpdatesForm = CourierForm & { trackingLink: 'courier' | 'trik'; rescue: { enabled: boolean; template: string; days: string } }
export const updatesForm = (s: CouriersSettings | null | undefined): UpdatesForm => ({
  ...courierForm(s), trackingLink: s?.tracking_link ?? 'courier', rescue: { enabled: s?.rescue?.enabled ?? false, template: s?.rescue?.template_name ?? '', days: String(s?.rescue?.days ?? 3) },
})
export const updatesBody = (f: UpdatesForm) => ({ ...courierBody(f), tracking_link: f.trackingLink, rescue: { enabled: f.rescue.enabled, template_name: f.rescue.template || null, days: Number(f.rescue.days) } })

// ---------- a courier's or gateway's credentials ----------
/** Identifiers are typed in the open; everything else is a secret (a password field). */
export const isOpenCredential = (key: string): boolean => /(_id|public_key)$/.test(key)
/** What still has no value, of the fields a provider asks for. */
export const missingCredentials = (fields: readonly string[], values: Readonly<Record<string, string>>): string[] => fields.filter((f) => !values[f]?.trim())

// ---------- the scorecard ----------
export function scoreTone(score: number | null | undefined): 'ok' | 'warn' | 'bad' | 'mute' {
  if (score == null) return 'mute'
  return score >= 80 ? 'ok' : score >= 65 ? 'warn' : 'bad'
}
/** Money per delivery (the courier's fee), in minor units; null when nothing was settled. */
export const feePerDelivery = (r: Pick<ScorecardRow, 'fees' | 'delivered' | 'refused'>): number | null => {
  const n = r.delivered + r.refused
  return r.fees && n ? Math.round(r.fees / n) : null
}
