/**
 * Pure logic of Settings › Payments (S18): the deposit's terms and the "pay now" offer as text fields. Tested in
 * tests/unit/paymentSettings.spec.ts. Fixed amounts are minor units, the offer's percentage is basis points (500 = 5%).
 */
import type { components } from '~/types/api'
import { minorUnitsToInput, parseMinorUnits } from '../../ui/utils/money'

type Deposits = NonNullable<components['schemas']['ConfirmationSettings']['deposits']>
type PaymentsSettings = components['schemas']['PaymentsSettings']

export interface DepositForm { mode: 'percent' | 'fixed'; percent: string; amount: string; link: boolean; instructions: string; expiry: string }
export const depositForm = (d: Deposits | null | undefined, currency = 'EGP'): DepositForm => ({
  mode: d?.mode === 'fixed' ? 'fixed' : 'percent', percent: String(d && d.mode !== 'fixed' ? d.value : 20), amount: d?.mode === 'fixed' ? minorUnitsToInput(d.value, currency) : '',
  link: d?.methods?.includes('link') ?? false, instructions: d?.instructions ?? '', expiry: String(d?.expiry_hours ?? 24),
})
export type DepositErrors = Partial<Record<'percent' | 'amount', 'percent' | 'money'>>
const whole = (v: string, min: number, max: number) => /^\d+$/.test(String(v).trim()) && Number(v) >= min && Number(v) <= max
export function validateDeposit(f: DepositForm, currency = 'EGP'): DepositErrors {
  if (f.mode === 'percent') return whole(f.percent, 1, 100) ? {} : { percent: 'percent' }
  const amount = parseMinorUnits(f.amount, undefined, currency)
  return amount !== null && amount > 0 ? {} : { amount: 'money' }
}
/** Transfers are always possible (an agent marks them received); the link is on top. */
export const depositBody = (f: DepositForm, currency = 'EGP'): Deposits => ({
  mode: f.mode, value: f.mode === 'fixed' ? parseMinorUnits(f.amount, undefined, currency) ?? 0 : Number(f.percent), methods: f.link ? ['manual', 'link'] : ['manual'], instructions: f.instructions.trim() || null, expiry_hours: Number(f.expiry),
})

export interface OfferForm { enabled: boolean; onConfirm: boolean; type: 'percent' | 'fixed'; percent: string; amount: string; hours: string; language: 'ar' | 'en' }
export const offerForm = (s: PaymentsSettings, currency = 'EGP'): OfferForm => {
  const { discount_type: type, discount_value: value = 0 } = s.prepaid
  return {
    enabled: s.prepaid.enabled ?? false, onConfirm: s.prepaid.on_confirm ?? false, type: type === 'fixed' ? 'fixed' : 'percent',
    percent: type === 'fixed' ? '0' : String(value / 100), amount: type === 'fixed' ? minorUnitsToInput(value, currency) : '', hours: String(s.link_hours), language: s.language,
  }
}
/** "5" or "2.5" percent → basis points; at most half the amount. */
export function percentToBasis(text: string): number | null {
  const clean = String(text ?? '').trim().replace(',', '.')
  if (!/^\d{1,2}(\.\d{1,2})?$/.test(clean)) return null
  const basis = Math.round(Number(clean) * 100)
  return basis <= 5000 ? basis : null
}
export type OfferErrors = Partial<Record<'percent' | 'amount', 'half' | 'money'>>
export function validateOffer(f: OfferForm, currency = 'EGP'): OfferErrors {
  if (f.type === 'percent') return percentToBasis(f.percent || '0') === null ? { percent: 'half' } : {}
  return parseMinorUnits(f.amount || '0', undefined, currency) === null ? { amount: 'money' } : {}
}
export const offerBody = (f: OfferForm, currency = 'EGP') => ({
  prepaid: { enabled: f.enabled, on_confirm: f.onConfirm, discount_type: f.type, discount_value: f.type === 'fixed' ? parseMinorUnits(f.amount || '0', undefined, currency) ?? 0 : percentToBasis(f.percent || '0') ?? 0 },
  link_hours: Number(f.hours), language: f.language,
})
