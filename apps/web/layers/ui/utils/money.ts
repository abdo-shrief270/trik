/**
 * Money typed by a person → integer minor units (piastres), with string arithmetic only: no floats, so "19.99" is
 * 1999 and never 1998. Shared by the seller app and Trik HQ (auto-imported). Showing money is `formatMoney()`.
 */
import { toWesternDigits } from './format'

/** The largest amount a field accepts: 10,000,000.00 (in minor units). */
export const MONEY_INPUT_MAX = 1_000_000_000

/**
 * "1,250.50", "1250", "١٢٥٠٫٥" → 125050, 125000, 125050. Null when it is not an amount: empty, negative, letters,
 * more than two decimals, or above `max`. Thousands separators (`,` `٬` and spaces) are ignored.
 */
export function parseMinorUnits(text: string | null | undefined, max: number = MONEY_INPUT_MAX): number | null {
  const clean = toWesternDigits(String(text ?? '')).replace(/[\s,٬‎‏]/g, '').replace(/٫/g, '.')
  const m = /^(\d{1,12})(?:\.(\d{1,2}))?$/.exec(clean)
  if (!m) return null
  const minor = Number.parseInt(m[1]!, 10) * 100 + Number.parseInt((m[2] ?? '').padEnd(2, '0') || '0', 10)
  return Number.isSafeInteger(minor) && minor <= max ? minor : null
}

/** 125050 → "1250.50", 125000 → "1250": what an amount field shows for minor units (integer arithmetic only). */
export function minorUnitsToInput(minor: number | null | undefined): string {
  if (typeof minor !== 'number' || !Number.isSafeInteger(minor) || minor < 0) return ''
  const rest = minor % 100
  const whole = (minor - rest) / 100
  return rest ? `${whole}.${String(rest).padStart(2, '0')}` : String(whole)
}
