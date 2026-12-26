/** Pure helpers for the stores settings page (tested in tests/unit/stores.spec.ts). */

export type Platform = 'shopify' | 'easyorders' | 'woocommerce' | 'sheets' | 'custom'

/** The feature flag each newer connector sits behind (Shopify and EasyOrders need only `commerce`). */
export const CONNECTOR_FEATURE: Partial<Record<Platform, string>> = {
  woocommerce: 'commerce_woocommerce',
  sheets: 'commerce_sheets',
  custom: 'commerce_custom',
}

export interface BackfillLike {
  status?: string
  imported?: number
  skipped?: number
  since?: string | null
  error?: string | null
}

export type Tone = 'neutral' | 'success' | 'warning' | 'danger' | 'info'

/** The write-back switches each platform has, in display order (the API refuses the others). */
export const STORE_SETTINGS: Record<Platform, string[]> = {
  shopify: ['tag_orders', 'write_address', 'write_items', 'write_payment', 'cancel_in_store', 'write_fulfillment'],
  easyorders: ['write_status', 'write_address', 'write_items', 'write_payment'],
  woocommerce: ['write_status', 'write_address', 'write_items', 'write_payment'],
  sheets: ['write_orders', 'read_status'],
  custom: [],
}

const NAMES: Record<string, string> = { shopify: 'Shopify', easyorders: 'EasyOrders', woocommerce: 'WooCommerce', sheets: 'Google Sheets' }

/** Brand names stay in Latin letters in both languages; a custom store has no brand (the page translates it). */
export const platformName = (p: string | undefined) => NAMES[p ?? ''] ?? (p ?? '')

/** The store API's scopes, in display order. */
export const KEY_SCOPES = ['orders:write', 'orders:read', 'products:write', 'customers:write', 'carts:write', 'pages:read', 'pages:write'] as const

/** The events a webhook endpoint can receive, in display order. */
export const WEBHOOK_EVENTS = ['order.created', 'order.status_changed', 'order.address_fixed', 'order.items_changed', 'order.payment_changed', 'order.delivery_changed'] as const

/** The sheet's fields, in display order; the first two are required. */
export const SHEET_FIELDS = ['order_number', 'status', 'placed_at', 'customer_name', 'phone', 'address', 'governorate', 'items', 'total', 'payment', 'tracking'] as const

/** Columns A to Z for the mapping selects. */
export const SHEET_LETTERS = Array.from({ length: 26 }, (_, i) => String.fromCharCode(65 + i))

/** A first mapping: one field per column, in order. */
export function defaultSheetColumns(): Record<string, string> {
  return Object.fromEntries(SHEET_FIELDS.slice(0, 6).map((f, i) => [f, SHEET_LETTERS[i]!]))
}

/** What is wrong with a mapping (an i18n key under stores.sheet), or null. */
export function sheetColumnsProblem(columns: Record<string, string | undefined>): string | null {
  if (!columns.order_number || !columns.status) return 'needsNumberAndStatus'
  const used = Object.values(columns).filter(Boolean)
  return new Set(used).size === used.length ? null : 'sameColumn'
}

/** The spreadsheet id in a link (or the id itself), or null. */
export function spreadsheetId(input: string): string | null {
  const s = input.trim()
  const m = s.match(/\/spreadsheets\/d\/([A-Za-z0-9_-]{20,})/)
  if (m) return m[1]!
  return /^[A-Za-z0-9_-]{20,}$/.test(s) ? s : null
}

const HEALTH = [
  'credentials-rejected', 'rate-limited', 'store-unreachable', 'store-redirected', 'permission-missing', 'store-error', 'unsafe-url',
  'webhooks-not-registered', 'sheet-not-found', 'sheet-access-denied', 'sheet-invalid-status', 'sheet-columns-invalid', 'secret-unreadable',
  'response-too-large',
]

/** The store's last problem in plain words: an i18n key under stores.health, or null when all is well. */
export function healthKey(health: { last_error?: string | null } | undefined): string | null {
  const code = health?.last_error
  if (!code) return null
  return `stores.health.${HEALTH.includes(code) ? code : 'store-error'}`
}

/** A webhook delivery's badge. */
export function deliveryTone(status: string): Tone {
  return status === 'delivered' ? 'success' : status === 'failed' ? 'danger' : 'info'
}

/** Why a delivery failed, as an i18n key under stores.dev.error (http-NNN keeps its number). */
export function deliveryError(error: string | null | undefined): { key: string; params: Record<string, string> } | null {
  if (!error) return null
  const http = error.match(/^http-(\d{3})$/)
  if (http) return { key: 'stores.dev.error.http', params: { status: http[1]! } }
  const known = ['timeout', 'connection-failed', 'redirect-not-followed', 'unsafe-url', 'endpoint-disabled', 'secret-unreadable', 'response-too-large']
  return { key: `stores.dev.error.${known.includes(error) ? error : 'connection-failed'}`, params: {} }
}

/** What the import line says: an i18n key under stores.backfill, its params and a tone. */
export function backfillView(b: BackfillLike | undefined): { key: string; params: Record<string, number>; tone: Tone; busy: boolean } {
  const imported = b?.imported ?? 0
  const skipped = b?.skipped ?? 0
  switch (b?.status) {
    case 'queued':
    case 'running':
      return { key: 'preparing', params: {}, tone: 'info', busy: true }
    case 'importing':
      return { key: 'importing', params: { n: imported }, tone: 'info', busy: true }
    case 'done':
      return { key: skipped ? 'doneSkipped' : 'done', params: { n: imported, skipped }, tone: 'success', busy: false }
    case 'failed':
      return { key: 'failed', params: {}, tone: 'danger', busy: false }
    case 'unsupported':
      return { key: 'unsupported', params: {}, tone: 'neutral', busy: false }
    default:
      return { key: 'none', params: {}, tone: 'neutral', busy: false }
  }
}

export type ReturnNotice =
  | { kind: 'success'; key: string }
  | { kind: 'error'; key: string }
  | { kind: 'connect'; shop: string; claim: boolean }
  | { kind: 'link'; shop: string; link: string }
  | { kind: 'sheet'; store: string }
  | { kind: 'opened'; shop: string }
  | null

const ERRORS = ['invalid-signature', 'invalid-shop', 'expired', 'shop-mismatch', 'forbidden', 'store-connected-elsewhere', 'denied', 'shopify-error']
const SHEETS_ERRORS = ['expired', 'denied', 'forbidden', 'google-error']
const WOO_ERRORS = ['expired', 'denied', 'not-received', 'forbidden', 'store-connected-elsewhere']

/**
 * What the query says when the browser comes back from a store platform:
 * ?shopify=connected, ?shopify_error=<code>, ?connect=shopify&shop=<domain> (arrived from Shopify; with &claim=1 the
 * install waits in this browser to be claimed; with &link=<code> the page inside Shopify asks to link its shop), ?easyorders=connected, ?woocommerce=connected, ?woocommerce_error=<code>,
 * ?sheets=connected&store=<id> (next: choose the spreadsheet), ?sheets_error=<code>.
 */
const SHOP = /^[a-z0-9][a-z0-9-]*\.myshopify\.com$/
export function returnNotice(q: Record<string, unknown>): ReturnNotice {
  const str = (v: unknown) => (Array.isArray(v) ? v[0] : v)
  if (str(q.shopify) === 'connected') return { kind: 'success', key: 'stores.connected.shopify' }
  if (str(q.easyorders) === 'connected') return { kind: 'success', key: 'stores.connected.easyorders' }
  if (str(q.woocommerce) === 'connected') return { kind: 'success', key: 'stores.connected.woocommerce' }
  const sheetStore = str(q.store)
  if (str(q.sheets) === 'connected' && typeof sheetStore === 'string' && /^[0-9a-f-]{36}$/i.test(sheetStore)) return { kind: 'sheet', store: sheetStore }
  const sheetsErr = str(q.sheets_error)
  if (typeof sheetsErr === 'string') return { kind: 'error', key: `stores.sheetsErrors.${SHEETS_ERRORS.includes(sheetsErr) ? sheetsErr : 'google-error'}` }
  const wooErr = str(q.woocommerce_error)
  if (typeof wooErr === 'string') return { kind: 'error', key: `stores.wooErrors.${WOO_ERRORS.includes(wooErr) ? wooErr : 'expired'}` }
  const err = str(q.shopify_error)
  if (typeof err === 'string') return { kind: 'error', key: `stores.errors.${ERRORS.includes(err) ? err : 'shopify-error'}` }
  const shop = str(q.shop)
  if (str(q.notice) === 'shopify-opened' && typeof shop === 'string' && SHOP.test(shop)) return { kind: 'opened', shop }
  const link = str(q.link)
  if (str(q.connect) === 'shopify' && typeof shop === 'string' && SHOP.test(shop) && typeof link === 'string' && /^[A-Za-z0-9]{40}$/.test(link)) return { kind: 'link', shop, link }
  if (str(q.connect) === 'shopify' && typeof shop === 'string' && SHOP.test(shop)) return { kind: 'connect', shop, claim: str(q.claim) === '1' }
  return null
}

/** Why claiming a Shopify install failed (POST /commerce/shopify/claim): a key under stores.claim, and whether to offer a fresh connect. */
export function claimProblem(code: string | undefined): { key: string; retry: boolean } {
  switch (code) {
    case 'shop-mismatch':
      return { key: 'stores.claim.wrongShop', retry: true }
    case 'store-connected-elsewhere':
      return { key: 'stores.claim.elsewhere', retry: false }
    case 'forbidden':
      return { key: 'stores.claim.forbidden', retry: false }
    default: // install-not-found: expired, or installed in another browser
      return { key: 'stores.claim.expired', retry: true }
  }
}

/** Why agreeing to link a shop from inside Shopify failed (POST /commerce/shopify/link): a key under stores. */
export function linkProblem(code: string | undefined): string {
  switch (code) {
    case 'store-connected-elsewhere':
      return 'stores.claim.elsewhere'
    case 'forbidden':
      return 'stores.claim.forbidden'
    case 'not-found': // the pages inside the store aren't switched on for this workspace
      return 'stores.link.off'
    default: // link-not-found, shop-mismatch
      return 'stores.link.expired'
  }
}

/** The platform's own name; null for a store built by hand (the app names it in the reader's language). */
export const storeBrand = (platform: string): string | null => (platform === 'custom' ? null : platformName(platform))

/** Can past orders (or the sheet) be read again now? */
export const canImport = (s: { platform: string; capabilities: readonly string[]; sheet?: unknown }): boolean => s.capabilities.includes('backfill') || (s.platform === 'sheets' && !!s.sheet)
