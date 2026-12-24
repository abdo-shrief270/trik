/**
 * Money typed by a person → integer minor units (piastres), with string arithmetic only: no floats, so "19.99" is
 * 1999 and never 1998. How many decimals there are is the currency's: pass it wherever the amount isn't surely in pounds
 * (KWD, BHD, OMR and JOD have three). Shared by the seller app and Trik HQ (auto-imported). Showing money is `formatMoney()`.
 */
import { currencyDigits, minorPerUnit, toWesternDigits } from './format'

/** The largest amount a field accepts: 10,000,000.00 (in minor units). */
export const MONEY_INPUT_MAX = 1_000_000_000

/**
 * "1,250.50", "1250", "١٢٥٠٫٥" → 125050, 125000, 125050. Null when it is not an amount: empty, negative, letters,
 * more decimals than the currency has ("1.250" is 1250 in KWD), or above `max`. Thousands separators (`,` `،` `٬` and spaces) are ignored.
 */
export function parseMinorUnits(text: string | null | undefined, max: number = MONEY_INPUT_MAX, currency: string = 'EGP'): number | null {
  const clean = toWesternDigits(String(text ?? '')).replace(/[\s,،٬‎‏]/g, '').replace(/٫/g, '.')
  const m = /^(\d{1,12})(?:\.(\d{1,3}))?$/.exec(clean)
  const digits = currencyDigits(currency)
  if (!m || (m[2] ?? '').length > digits) return null
  const minor = Number.parseInt(m[1]!, 10) * minorPerUnit(currency) + Number.parseInt((m[2] ?? '').padEnd(digits, '0'), 10)
  return Number.isSafeInteger(minor) && minor <= max ? minor : null
}

/** 125050 → "1250.50", 125000 → "1250" (1250 KWD fils → "1.250"): what an amount field shows for minor units (integer arithmetic only). */
export function minorUnitsToInput(minor: number | null | undefined, currency: string = 'EGP'): string {
  if (typeof minor !== 'number' || !Number.isSafeInteger(minor) || minor < 0) return ''
  const unit = minorPerUnit(currency)
  const rest = minor % unit
  const whole = (minor - rest) / unit
  return rest ? `${whole}.${String(rest).padStart(currencyDigits(currency), '0')}` : String(whole)
}
