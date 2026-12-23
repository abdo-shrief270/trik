/**
 * Pure logic of Settings › Costs › Products and profit (S22): the assumed costs as text fields, percentages as basis
 * points, exchange rates as decimal strings, and which row of a SKU or a currency is in effect. Tested in
 * tests/unit/profitCosts.spec.ts.
 */
import type { components } from '~/types/api'
import { minorUnitsToInput, parseMinorUnits } from '../../ui/utils/money'

export type ProfitSettings = components['schemas']['ProfitSettings']
export interface AssumedCosts { shipping: string; returns: string; codPercent: string; codFixed: string; payment: string; messages: boolean }

export const bpsToText = (bps: number | null): string => (bps === null ? '' : String(bps / 100))
/** "2.75" → 275; '' → null (not set); undefined: not a percentage from 0 to 100 with two decimals. */
export function textToBps(text: string): number | null | undefined {
  const clean = String(text ?? '').trim().replace(',', '.')
  if (!clean) return null
  if (!/^\d{1,3}(\.\d{1,2})?$/.test(clean) || Number(clean) > 100) return undefined
  return Math.round(Number(clean) * 100)
}
export const costsForm = (s: ProfitSettings): AssumedCosts => ({
  shipping: minorUnitsToInput(s.shipping_cost, s.currency), returns: minorUnitsToInput(s.return_cost, s.currency), codPercent: bpsToText(s.cod_fee_bps), codFixed: minorUnitsToInput(s.cod_fee_fixed, s.currency), payment: bpsToText(s.payment_fee_bps), messages: s.include_message_costs,
})
const amount = (text: string, currency: string) => (text.trim() ? parseMinorUnits(text, undefined, currency) ?? undefined : null)
export function costsProblems(f: AssumedCosts, currency = 'EGP'): Partial<Record<keyof AssumedCosts, 'money' | 'percent'>> {
  const e: Partial<Record<keyof AssumedCosts, 'money' | 'percent'>> = {}
  for (const k of ['shipping', 'returns', 'codFixed'] as const) if (amount(f[k], currency) === undefined) e[k] = 'money'
  for (const k of ['codPercent', 'payment'] as const) if (textToBps(f[k]) === undefined) e[k] = 'percent'
  return e
}
export const costsBody = (f: AssumedCosts, currency = 'EGP') => ({
  shipping_cost: amount(f.shipping, currency) ?? null, return_cost: amount(f.returns, currency) ?? null, cod_fee_bps: textToBps(f.codPercent) ?? null, cod_fee_fixed: amount(f.codFixed, currency) ?? null, payment_fee_bps: textToBps(f.payment) ?? null, include_message_costs: f.messages,
})

/** An exchange rate as typed: positive, at most six decimals. */
export const rateOk = (text: string): boolean => /^\d{1,9}(\.\d{1,6})?$/.test(text.trim()) && Number(text) > 0
/** "50.000000" → "50", "13.300000" → "13.3". */
export const shortRate = (rate: string): string => (rate.includes('.') ? rate.replace(/0+$/, '').replace(/\.$/, '') : rate)

/** For each key, the row that counts today: the newest one that already started. */
export function inEffect<R extends { effective_from: string }>(rows: readonly R[], key: (r: R) => string, today: string): Set<R> {
  const best = new Map<string, R>()
  for (const r of rows) {
    if (r.effective_from > today) continue
    const k = key(r)
    const b = best.get(k)
    if (!b || r.effective_from > b.effective_from) best.set(k, r)
  }
  return new Set(best.values())
}
