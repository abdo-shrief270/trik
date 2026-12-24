/** The products screen (W17; #119, #199, #213): stock, variants, the product form. Pure, tested in tests/unit/products.spec.ts. */
import type { components } from '~/types/api'
import { minorUnitsToInput, parseMinorUnits } from '../../ui/utils/money'
import { toWesternDigits } from '../../ui/utils/format'

export type Product = components['schemas']['CatalogProduct']
export type Variant = Product['variants'][number]
export type ProductInput = components['schemas']['CatalogProductInput']
export type Collection = components['schemas']['CatalogCollection']
export type StockAlert = components['schemas']['StockAlert']
export type ProductStatus = Product['status']

/** Five pieces or fewer is "Low": a hint for the eye on this screen, not a setting. */
export const LOW_STOCK = 5
export type StockState = 'untracked' | 'out' | 'low' | 'in'
export function stockState(stock: number | null | undefined): StockState {
  if (stock === null || stock === undefined) return 'untracked'
  return stock <= 0 ? 'out' : stock <= LOW_STOCK ? 'low' : 'in'
}
export const statusChip = (status: ProductStatus): 'ok' | 'mute' | 'out' => (status === 'active' ? 'ok' : status === 'draft' ? 'mute' : 'out')
export const alertChip = (status: StockAlert['status']): 'info' | 'ok' | 'mute' => (status === 'waiting' ? 'info' : status === 'notified' ? 'ok' : 'mute')

/** The variants' names for one line of the table: the first few, and how many more. */
export function variantNames(variants: readonly Pick<Variant, 'title'>[], max = 3): { shown: string[]; more: number } {
  return { shown: variants.slice(0, max).map((v) => v.title), more: Math.max(0, variants.length - max) }
}
/** How many customers wait, per product and per variant (`<product>:<variant>`). */
export function countAlerts(alerts: readonly Pick<StockAlert, 'product_id' | 'variant_id'>[]): Map<string, number> {
  const out = new Map<string, number>()
  const add = (key: string) => out.set(key, (out.get(key) ?? 0) + 1)
  for (const a of alerts) {
    add(a.product_id)
    if (a.variant_id) add(`${a.product_id}:${a.variant_id}`)
  }
  return out
}

// ---- the form ----------------------------------------------------------------------------------------------------------------

export const VARIANTS_MAX = 50
const PRICE_MAX = 100_000_000
const STOCK_MAX = 1_000_000
export interface VariantRow { key: string; id: string | null; title: string; sku: string; price: string; stock: string }
export interface ProductForm { title: string; description: string; status: ProductStatus; sku: string; price: string; stock: string; weight: string; image: string; url: string; variants: VariantRow[] }

export function productForm(p: Product | null): ProductForm {
  const currency = p?.currency
  return {
    title: p?.title ?? '', description: p?.description ?? '', status: p?.status ?? 'active', sku: p?.sku ?? '',
    price: p ? minorUnitsToInput(p.price, currency) : '', stock: p?.stock == null ? '' : String(p.stock), weight: p?.weight_grams == null ? '' : String(p.weight_grams),
    image: p?.image_url ?? '', url: p?.url ?? '',
    variants: (p?.variants ?? []).map((v) => ({ key: v.id, id: v.id, title: v.title, sku: v.sku ?? '', price: minorUnitsToInput(v.price, currency), stock: v.stock === null ? '' : String(v.stock) })),
  }
}
export type ProductProblem = 'required' | 'tooLong' | 'money' | 'number' | 'https' | 'sku'
const whole = (text: string, max: number): number | null | undefined => {
  const v = toWesternDigits(text.trim())
  if (!v) return null
  return /^\d+$/.test(v) && Number(v) <= max ? Number(v) : undefined
}
const https = (text: string) => { try { return new URL(text).protocol === 'https:' && text.length <= 2000 } catch { return false } }
/** As the API takes it: letters and digits of any language, and . _ / - */
const SKU = /^[\p{L}\p{N}._/-]+$/u
const long = (text: string, max: number) => [...text.trim()].length > max

/** What is wrong with the form, by field (`variant:<key>:title` for a variant's). */
export function productProblems(f: ProductForm, currency = 'EGP'): Record<string, ProductProblem> {
  const out: Record<string, ProductProblem> = {}
  if (!f.title.trim()) out.title = 'required'
  else if (long(f.title, 255)) out.title = 'tooLong'
  if (!f.price.trim()) out.price = 'required'
  else if (parseMinorUnits(f.price, PRICE_MAX, currency) === null) out.price = 'money'
  if (long(f.description, 2000)) out.description = 'tooLong'
  if (long(f.sku, 100)) out.sku = 'tooLong'
  else if (f.sku.trim() && !SKU.test(f.sku.trim())) out.sku = 'sku'
  if (!f.variants.length && whole(f.stock, STOCK_MAX) === undefined) out.stock = 'number'
  if (whole(f.weight, STOCK_MAX) === undefined) out.weight = 'number'
  if (f.image.trim() && !https(f.image.trim())) out.image = 'https'
  if (f.url.trim() && !https(f.url.trim())) out.url = 'https'
  for (const v of f.variants) {
    if (!v.title.trim()) out[`variant:${v.key}:title`] = 'required'
    else if (long(v.title, 100)) out[`variant:${v.key}:title`] = 'tooLong'
    if (v.sku.trim() && (long(v.sku, 100) || !SKU.test(v.sku.trim()))) out[`variant:${v.key}:sku`] = 'sku'
    if (v.price.trim() && parseMinorUnits(v.price, PRICE_MAX, currency) === null) out[`variant:${v.key}:price`] = 'money'
    if (whole(v.stock, STOCK_MAX) === undefined) out[`variant:${v.key}:stock`] = 'number'
  }
  return out
}
/** The body of a create or an edit (call it on a form without problems). With variants, each keeps its own stock. */
export function productBody(f: ProductForm, currency = 'EGP'): Omit<ProductInput, 'currency'> {
  return {
    title: f.title.trim(), description: f.description.trim() || null, status: f.status, sku: f.sku.trim() || null,
    price: parseMinorUnits(f.price, PRICE_MAX, currency) ?? 0,
    ...(f.variants.length ? {} : { stock: whole(f.stock, STOCK_MAX) ?? null }),
    weight_grams: whole(f.weight, STOCK_MAX) ?? null, image_url: f.image.trim() || null, url: f.url.trim() || null,
    variants: f.variants.map((v) => ({ ...(v.id ? { id: v.id } : {}), title: v.title.trim(), sku: v.sku.trim() || null, price: v.price.trim() ? parseMinorUnits(v.price, PRICE_MAX, currency) : null, stock: whole(v.stock, STOCK_MAX) ?? null })),
  }
}
/**
 * An edit sends only what was changed: stock moves with every order, so the number that was on screen when the form
 * opened must not be written back. The variants go as one list; `now` is the product read again just before, and each
 * variant whose stock was not touched takes its stock from there.
 */
export function productPatch(before: Product, f: ProductForm, now: Product = before): Partial<ProductInput> {
  const was = productBody(productForm(before), before.currency)
  const next = productBody(f, before.currency)
  const patch = Object.fromEntries(Object.entries(next).filter(([k, v]) => JSON.stringify(v) !== JSON.stringify(was[k as keyof typeof was]))) as Partial<ProductInput>
  if (patch.variants) {
    patch.variants = patch.variants.map((v) => {
      const old = v.id ? before.variants.find((x) => x.id === v.id) : undefined
      const live = v.id ? now.variants.find((x) => x.id === v.id) : undefined
      return old && live && (old.stock ?? null) === (v.stock ?? null) ? { ...v, stock: live.stock } : v
    })
  }
  return patch
}
/** "Set stock": a typed number, null for "not tracked" (empty), undefined when it is not a number. */
export const stockInput = (text: string): number | null | undefined => whole(text, STOCK_MAX)

/** An address to open: only http(s), whatever a store sent. */
export const pageOf = (p: Pick<Product, 'url'>): string | null => { try { return p.url && ['https:', 'http:'].includes(new URL(p.url).protocol) ? p.url : null } catch { return null } }
