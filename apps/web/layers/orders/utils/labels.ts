/** Pure helpers for the courier labels page (C6). Tested in tests/unit/labels.spec.ts. */

export const LABEL_MAX = 100

/** The order ids of `?ids=a,b,c` (or a repeated query), valid UUIDs only, no doubles, at most 100. */
export function labelIds(query: unknown): string[] {
  const raw = Array.isArray(query) ? query.join(',') : typeof query === 'string' ? query : ''
  const ids = raw.split(',').map((s) => s.trim().toLowerCase()).filter((s) => /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/.test(s))
  return [...new Set(ids)].slice(0, LABEL_MAX)
}

/**
 * The font size (mm) at which one bold line of `text` fits `width` mm, at most `base`: an amount or a number that ran
 * into the next cell would be read wrong at the door. A glyph of the label's fonts is about 0.62 of its size wide.
 */
export const fitMm = (text: string, width: number, base: number): number => Math.round(Math.min(base, width / (Math.max(1, text.length) * 0.62)) * 100) / 100

export interface LabelOrder {
  id: string
  number?: string
  payment_method?: 'cod' | 'prepaid'
  customer?: { name?: string | null; phone?: string }
  cod_amount?: { amount: number; currency: string }
  items?: { quantity?: number }[]
  address?: { governorate?: string | null; area?: string | null; street?: string | null; building?: string | null; floor?: string | null; apartment?: string | null; landmark?: string | null; line?: string | null; raw?: string | null } | null
  delivery?: { courier?: string | null; tracking_number?: string | null } | null
}

export interface Label {
  id: string
  number: string
  courier: string | null
  tracking: string | null
  cod: boolean
  amount: { amount: number; currency: string } | null
  pieces: number
  name: string
  phone: string
  area: string
  governorate: string | null
  lines: string[]
}

/** What one label prints, from the order. An order without a tracking number has no label (`tracking: null`). */
export function labelOf(o: LabelOrder, words: { building: string; floor: string; apartment: string; comma?: string }): Label {
  const a = o.address ?? {}
  const first = [a.building && `${words.building} ${a.building}`, a.street, a.floor && `${words.floor} ${a.floor}`, a.apartment && `${words.apartment} ${a.apartment}`].filter(Boolean).join(words.comma ?? ', ')
  const lines = [first, a.landmark ?? ''].filter(Boolean)
  return {
    id: o.id,
    number: o.number ?? '',
    courier: o.delivery?.courier ?? null,
    tracking: o.delivery?.tracking_number?.trim() || null,
    cod: o.payment_method !== 'prepaid' && (o.cod_amount?.amount ?? 0) > 0,
    amount: o.cod_amount ?? null,
    pieces: Math.max(1, (o.items ?? []).reduce((n, i) => n + (i.quantity ?? 1), 0)),
    name: o.customer?.name ?? '',
    phone: o.customer?.phone ?? '',
    area: a.area ?? '',
    governorate: a.governorate ?? null,
    lines: lines.length ? lines : [a.line ?? a.raw ?? ''].filter(Boolean),
  }
}
