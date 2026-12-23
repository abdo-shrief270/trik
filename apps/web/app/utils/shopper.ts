import type { components } from '~/types/api'
import { currencyLabel, formatMoney, orderNo } from '../../layers/ui/utils/format'

/**
 * The two pages a shop's customer opens from a chat: paying a link (A14, C2, C3) and following an order (C1). Pure
 * parts, tested in tests/unit/shopper.spec.ts.
 */
export type PaymentPage = components['schemas']['PaymentPage']
export type TrackingPage = components['schemas']['OrderTrackingPage']

/** The router ignores case, so this does too: /Pay/… must not load a seller's session either. */
export const isShopperPath = (path: string): boolean => /^\/(pay|track)\/[^/]+\/?$/i.test(path)

/** The tokens as the API makes them: anything else is a mistyped link, and is not worth a request. */
export const PAY_TOKEN = /^[A-Za-z0-9]{40}$/
export const TRACK_TOKEN = /^[A-Za-z0-9_-]{59}$/

/**
 * An address from the API that a customer may be sent to: https only, plain http only on this machine (the fake
 * gateway of local work). Null for anything else, so a wrong value never becomes a link.
 */
export function outsideUrl(value: string | null | undefined): string | null {
  if (!value) return null
  try {
    const url = new URL(value)
    if (url.username || url.password) return null
    if (url.protocol === 'https:') return url.href
    return url.protocol === 'http:' && ['localhost', '127.0.0.1'].includes(url.hostname) ? url.href : null
  } catch {
    return null
  }
}

/** An order number as text ("#1048"), kept left to right inside an Arabic sentence (invisible isolates). */
export const orderTag = (number: string | number | null | undefined): string => `\u2066#${orderNo(number)}\u2069`

/**
 * What the payment page shows. A link that runs out while it is on screen is expired, without asking. `readAt`: when
 * the API said "open" by this phone's clock. Already past the link's time then, the phone's clock is wrong (old phones
 * are) and the API is right.
 */
export function payView(page: Pick<PaymentPage, 'status' | 'expires_at'>, now: number = Date.now(), readAt: number = 0): PaymentPage['status'] {
  const ends = Date.parse(page.expires_at)
  return page.status === 'open' && ends <= now && ends > readAt ? 'expired' : page.status
}

/** Currencies with three digits after the point (ISO 4217, as Modules\Addresses\Domain\Currency): 1250 is 1.250 KWD. */
const THREE_DIGITS = new Set(['KWD', 'BHD', 'OMR', 'JOD', 'TND', 'LYD', 'IQD'])

/** What a customer owes, in minor units, written with their currency's own number of digits. */
export function shopperMoney(amount: number | null, currency: string, locale: string): string {
  if (amount === null) return '—'
  if (!THREE_DIGITS.has(currency)) return formatMoney({ amount, currency }, locale)
  const digits = amount % 1000 === 0 ? 0 : 3
  const n = new Intl.NumberFormat('en-GB', { minimumFractionDigits: digits, maximumFractionDigits: digits }).format(amount / 1000)
  return `\u2066${currencyLabel(currency, locale)} ${n}\u2069`
}

export type TrackHead = 'placed' | 'confirmed' | 'shipped' | 'out_for_delivery' | 'failed_attempt' | 'delivered' | 'cancelled' | 'returned'
export interface TrackStep { key: string; at: string | null; state: 'done' | 'current' | 'next' }

/**
 * The order's steps as the page draws them. The last one reached is where the parcel is now ("current"), except at the
 * end of the road (delivered, cancelled, returned), where everything is done. A step before it without a time (a
 * courier that never reported "shipped") counts as done: it must have happened.
 */
export function trackSteps(steps: readonly { key: string; at: string | null }[]): TrackStep[] {
  const last = steps.reduce((found, s, i) => (s.at ? i : found), -1)
  const over = last >= 0 && ['delivered', 'cancelled', 'returned'].includes(steps[last]!.key)
  return steps.map((s, i) => ({ key: s.key, at: s.at, state: i > last ? 'next' : i === last && !over ? 'current' : 'done' }))
}

/** The page's headline: the last step reached, or that the courier's last try failed. */
export function trackHead(page: Pick<TrackingPage, 'delivery_status' | 'status'>, steps: readonly TrackStep[]): TrackHead {
  const reached = [...steps].reverse().find((s) => s.at)?.key as TrackHead | undefined
  if (page.delivery_status === 'failed_attempt' && !['delivered', 'cancelled', 'returned'].includes(reached ?? '')) return 'failed_attempt'
  return reached ?? 'placed'
}
