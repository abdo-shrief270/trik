/**
 * The phone search of the contacts list and the orders list (#91). The API takes the number as typed (local 010…,
 * +20…, 0020…, Arabic-Indic or Persian digits, spaces or dashes) and needs at least 4 digits. Pure, tested in
 * tests/unit/contacts.spec.ts.
 */
import { toWesternDigits } from '../../ui/utils/format'

export const PHONE_SEARCH_MIN = 4

export type PhoneSearch =
  | { state: 'empty' }
  /** Fewer than 4 digits (or no digit at all): nothing is asked yet, the hint says why. */
  | { state: 'short'; digits: number }
  | { state: 'ready'; phone: string }

/** What to send as `?phone=`: Western digits, with a leading + kept; spaces, dashes and brackets dropped. */
export function phoneSearch(typed: string | null | undefined): PhoneSearch {
  const text = toWesternDigits((typed ?? '').trim())
  if (!text) return { state: 'empty' }
  const digits = text.replace(/\D/g, '')
  if (digits.length < PHONE_SEARCH_MIN) return { state: 'short', digits: digits.length }
  return { state: 'ready', phone: `${text.startsWith('+') ? '+' : ''}${digits}`.slice(0, 40) }
}

/** A `?phone=` from the address bar, as the search box shows it (never longer than the API takes). */
export function phoneFromQuery(value: unknown): string {
  return typeof value === 'string' ? value.slice(0, 40) : ''
}
