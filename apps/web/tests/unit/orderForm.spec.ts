import { describe, expect, it } from 'vitest'
import {
  addressKnown, amount, areaMayTranslate, areaName, blocker, draftKeyOf, dropDraft, emptyDraft, estimate, fillFrom, isTouched, lineOf, MAX_LINES, pieces, placeBody, quoteBody, readDraft,
  sameMoney, saveDraft, swapLine, toggleLine, toWhom, typedErrors, typedLine, withQuote, type CatalogProduct, type OrderDraft, type OrderFormStart, type OrderQuote,
} from '../../layers/inbox/utils/orderForm'
import { clearTabDrafts } from '../../app/utils/tabDrafts'
import { eventLook, eventView, powerupFlags } from '../../layers/confirmations/utils/board'

const DRESS = {
  id: 'dress', source: 'builtin', title: 'فستان كتان', status: 'active', price: 119000, currency: 'EGP', stock: 12, in_stock: true, editable: true,
  variants: [{ id: 's', title: 'بيج · S', sku: null, price: null, stock: 4 }, { id: 'm', title: 'بيج · M', sku: null, price: null, stock: 0 }, { id: 'bm', title: 'أسود · M', sku: null, price: 125000, stock: 2 }],
} as CatalogProduct
const SCARF = { ...DRESS, id: 'scarf', title: 'طرحة شيفون', price: 18000, stock: 24, variants: [] } as CatalogProduct
const small = lineOf(DRESS, DRESS.variants[0])
const scarf = { ...lineOf(SCARF), quantity: 2 }

const quoteOf = (d: OrderDraft, over: Partial<OrderQuote> = {}): OrderQuote => {
  const subtotal = d.lines.reduce((n, l) => n + (l.price ?? 0) * l.quantity, 0)
  return {
    version: 'v1', currency: 'EGP', subtotal, discount: 0, total: subtotal + 6000, payment: d.payment, deposit: null, collect: subtotal + 6000, risk: null, short: false, problems: [], ready: true,
    shipping: { source: 'rate', reason: null, fee: 6000, min_days: 1, max_days: 2 },
    lines: d.lines.map((l) => ({ product_id: l.product_id, variant_id: l.variant_id, title: l.title, variant: l.variant, sku: null, source: 'builtin' as const, quantity: l.quantity, unit_price: l.price, total: (l.price ?? 0) * l.quantity, stock: l.stock, short: 0, problem: null, swaps: [] })),
    ...over,
  }
}
const withLines = (over: Partial<OrderDraft> = {}): OrderDraft => ({ ...emptyDraft('f-1'), lines: [small, scarf], ...over })

const memory = () => {
  const map = new Map<string, string>()
  return { getItem: (k: string) => map.get(k) ?? null, setItem: (k: string, v: string) => void map.set(k, v), removeItem: (k: string) => void map.delete(k), key: (i: number) => [...map.keys()][i] ?? null, get length() { return map.size } }
}

describe('the order form in a chat (#112)', () => {
  it('adds a size with a tap, takes it off with another, and keeps to the limit', () => {
    expect(toggleLine([], small)).toEqual([small])
    expect(toggleLine([small, scarf], small)).toEqual([scarf])
    const full = Array.from({ length: MAX_LINES }, (_, i) => ({ ...scarf, key: `k${i}` }))
    expect(toggleLine(full, small)).toHaveLength(MAX_LINES)
    expect(pieces([small, scarf])).toBe(3)
    expect(lineOf(DRESS, DRESS.variants[2])).toMatchObject({ price: 125000, stock: 2, variant: 'أسود · M' })
  })

  it('swaps a sold out size in its place, and joins one that is there already', () => {
    const gone = { ...lineOf(DRESS, DRESS.variants[1]), quantity: 2 }
    const swapped = swapLine([gone, scarf], gone.key, { variant_id: 'bm', title: 'أسود · M', price: 125000, stock: 2 })
    expect(swapped[0]).toMatchObject({ key: 'dress/bm', variant_id: 'bm', price: 125000, quantity: 2 })
    expect(swapLine([small, gone], gone.key, { variant_id: 's', title: 'بيج · S', price: 119000, stock: 4 })).toEqual([{ ...small, quantity: 3 }])
  })

  it('sends products without a price, typed lines with one, and always the address on the screen', () => {
    const typed = typedLine({ title: ' شنطة ', variant: '', price: '٣٢٠٫٥' }, 'EGP', 'x')!
    const d = withLines({ lines: [small, typed], discount: '50', fee: '', payment: 'cod' })
    const body = quoteBody(d, 'EGP')
    expect(body.items).toEqual([{ product_id: 'dress', variant_id: 's', quantity: 1 }, { title: 'شنطة', variant: null, unit_price: 32050, quantity: 1 }])
    expect(body).toMatchObject({ discount: 5000, shipping: null, payment: 'cod', address: { governorate: null } })
    expect(body).not.toHaveProperty('deposit')
    expect(JSON.stringify(body)).not.toContain('total')
    expect(placeBody({ ...d, name: ' منى ' }, quoteOf(d, { short: true }), 'EGP')).toMatchObject({ form_id: 'f-1', version: 'v1', sell_without_stock: true, customer_name: 'منى', note: null })
  })

  it('counts for a moment by itself, in whole minor units, as the API will', () => {
    const d = withLines({ discount: '50' })
    expect(estimate(d, null, 'EGP')).toEqual({ subtotal: 155000, fee: null, discount: 5000, total: 150000, deposit: 0, rest: 150000 })
    expect(estimate(d, quoteOf(d), 'EGP')).toMatchObject({ fee: 6000, total: 156000 })
    // a rate wins over what was typed before the address was known
    expect(estimate({ ...d, fee: '99' }, quoteOf(d), 'EGP').fee).toBe(6000)
    expect(estimate({ ...d, payment: 'deposit', deposit: '300' }, quoteOf(d), 'EGP')).toMatchObject({ deposit: 30000, rest: 126000 })
    expect(amount('19.99', 'EGP')).toEqual({ value: 1999, bad: false })
    expect(amount('abc', 'EGP')).toEqual({ value: null, bad: true })
    expect(amount(' ', 'EGP')).toEqual({ value: null, bad: false })
  })

  it('says what is missing, the first thing first; sold out is not one of them', () => {
    const d = withLines()
    expect(blocker(emptyDraft('f'), null, false, 'EGP')).toBe('no-items')
    expect(blocker({ ...d, typed: { title: 'x', variant: '', price: '' } }, null, false, 'EGP')).toBe('typing')
    expect(blocker({ ...d, discount: 'x' }, null, false, 'EGP')).toBe('amounts')
    expect(blocker(d, quoteOf(d, { short: true }), true, 'EGP')).toBeNull()
    const far = quoteOf(d, { shipping: { source: 'missing', reason: 'not-covered', fee: null, min_days: null, max_days: null }, problems: ['needs-fee'], ready: false })
    expect(blocker(d, far, true, 'EGP')).toBe('needs-fee')
    expect(blocker({ ...d, fee: '0' }, far, false, 'EGP')).toBeNull()
    expect(blocker({ ...d, discount: '9000' }, quoteOf(d), false, 'EGP')).toBe('discount-too-large')
    expect(blocker({ ...d, payment: 'deposit', deposit: '9000' }, quoteOf(d), false, 'EGP')).toBe('deposit-too-large')
    const gone = quoteOf(d)
    gone.lines[0]!.problem = 'unavailable'
    expect(blocker(d, gone, true, 'EGP')).toBe('line')
    expect(blocker(d, gone, false, 'EGP')).toBeNull() // the line may be gone from the form already
  })

  it('shows a price that moved before anything is sent', () => {
    const d = withLines()
    const seen = { total: 161000, deposit: 0, short: false }
    expect(sameMoney(seen, quoteOf(d))).toBe(true)
    expect(sameMoney(seen, quoteOf(d, { total: 162000 }))).toBe(false)
    expect(sameMoney(seen, quoteOf(d, { short: true }))).toBe(false)
    const q = quoteOf(d)
    q.lines[0] = { ...q.lines[0]!, unit_price: 100000, stock: 1, title: 'فستان كتان جديد' }
    expect(withQuote(d.lines, q)[0]).toMatchObject({ price: 100000, stock: 1, title: 'فستان كتان جديد' })
    expect(withQuote([scarf], q)[0]).toEqual(scarf) // an answer to another list of products changes nothing
  })

  it('keeps an unfinished form in this tab, for its person and chat, until it is saved, too old, or they sign out', () => {
    const store = memory()
    const key = draftKeyOf('u1', 'w1', 'c1')
    saveDraft(store, key, withLines({ note: 'بعد العصر' }), 1000)
    expect(readDraft(store, key, 2000)).toMatchObject({ formId: 'f-1', note: 'بعد العصر', lines: [small, scarf] })
    expect(readDraft(store, draftKeyOf('u2', 'w1', 'c1'), 2000)).toBeNull()
    expect(readDraft(store, key, 1000 + 13 * 3_600_000)).toBeNull()
    saveDraft(store, key, emptyDraft('f-1'))
    expect(store.length).toBe(0)
    saveDraft(store, key, withLines())
    store.setItem('trik.theme', 'dark')
    clearTabDrafts(store, 'u1') // still theirs after a reload; gone when somebody else signs in here
    expect(readDraft(store, key)).not.toBeNull()
    clearTabDrafts(store, 'u2')
    expect(readDraft(store, key)).toBeNull()
    saveDraft(store, key, withLines())
    clearTabDrafts(store)
    expect(readDraft(store, key)).toBeNull()
    expect(store.getItem('trik.theme')).toBe('dark')
    store.setItem(key, '{broken')
    expect(readDraft(store, key)).toBeNull()
    dropDraft(store, key)
    expect(isTouched(emptyDraft('f'))).toBe(false)
    const blocked = { ...store, setItem: () => { throw new Error('QuotaExceededError') } }
    expect(() => saveDraft(blocked, key, withLines())).not.toThrow()
  })

  it('opens with the customer and their last address, over nothing that was typed', () => {
    const start = {
      customer_name: 'منى أحمد', customer_phone: '2010', address: { governorate: 'C', area: 'المعادي', street: 'شارع 9' }, address_source: 'previous_order', currency: 'EGP',
      catalogue: { available: true, has_products: true, can_add: false }, rates: { available: true, can_add: false }, payments: ['cod', 'paid'], confirmation: { asks: true, reason: null },
    } as unknown as OrderFormStart
    const d = fillFrom(emptyDraft('f'), start)
    expect(d).toMatchObject({ name: 'منى أحمد', typing: false, address: { area: 'المعادي' } })
    expect(addressKnown(d.address)).toBe(true)
    const mine = fillFrom({ ...emptyDraft('f'), name: 'أم يوسف', addressTouched: true, payment: 'deposit' }, start)
    expect(mine).toMatchObject({ name: 'أم يوسف', address: { area: '' }, payment: 'cod' }) // deposits went off meanwhile
    // no products to pick from: the first thing on the screen is where to type one
    expect(fillFrom(emptyDraft('f'), { ...start, catalogue: { available: true, has_products: false, can_add: true } }).typing).toBe(true)
    expect(typedErrors({ title: '', variant: '', price: 'x' }, 'EGP')).toEqual({ title: 'required', price: 'money' })
  })

  it('asks for the deposit the shop suggests, as the total moves, until somebody types one', () => {
    const d = withLines({ payment: 'deposit' })
    const suggests = (suggested: number) => quoteOf(d, { deposit: { amount: suggested, rest: 0, suggested, method: 'manual', instructions: true } })
    expect(d.deposit).toBeNull()
    expect(quoteBody(d, 'EGP')).toMatchObject({ deposit: null, form_id: 'f-1' })
    expect(estimate(d, suggests(32200), 'EGP')).toMatchObject({ deposit: 32200, rest: 161000 - 32200 })
    expect(estimate(d, suggests(40000), 'EGP').deposit).toBe(40000)
    expect(estimate({ ...d, deposit: '300' }, suggests(40000), 'EGP').deposit).toBe(30000)
    expect(quoteBody({ ...d, deposit: '300' }, 'EGP').deposit).toBe(30000)
    expect(blocker({ ...d, deposit: '' }, suggests(40000), true, 'EGP')).toBeNull() // emptied to type another one
    expect(isTouched({ ...emptyDraft('f'), deposit: null })).toBe(false)
  })

  it('a kept form whose deposit was emptied follows the suggestion again; a typed one stays', () => {
    const kept: Record<string, string> = {}
    const store = { getItem: (k: string) => kept[k] ?? null, setItem: (k: string, v: string) => { kept[k] = v }, removeItem: (k: string) => { Reflect.deleteProperty(kept, k) }, key: () => null, length: 0 }
    saveDraft(store, 'k', withLines({ payment: 'deposit', deposit: '' }))
    expect(readDraft(store, 'k')?.deposit).toBeNull()
    saveDraft(store, 'k', withLines({ payment: 'deposit', deposit: '٣٠٠' }))
    expect(readDraft(store, 'k')?.deposit).toBe('٣٠٠')
    expect(quoteBody(readDraft(store, 'k')!, 'EGP').deposit).toBe(30000)
  })

  it('names an area in the reader\'s language when Trik has it, and as it was written when not', () => {
    const list = [{ code: 'C-MAADI', governorate: 'C', name_ar: 'المعادي', name_en: 'Maadi' }]
    expect([areaName('المعادي', list, 'en'), areaName('maadi', list, 'ar'), areaName(' عزبة النخل ', list, 'en'), areaName('المعادي', [], 'en')]).toEqual(['Maadi', 'المعادي', 'عزبة النخل', 'المعادي'])
    expect([areaMayTranslate('المعادي', 'en'), areaMayTranslate('المعادي', 'ar'), areaMayTranslate('Maadi', 'ar'), areaMayTranslate(' ', 'en')]).toEqual([true, false, true, false])
  })

  it('writes "to" with the name, as Arabic does', () => {
    expect([toWhom('منى', 'ar'), toWhom('المعادي', 'ar'), toWhom('Mona', 'ar'), toWhom('Maadi', 'en')]).toEqual(['لمنى', 'للمعادي', 'لـ Mona', 'Maadi'])
  })

  it('tells the order\'s history who gave what away', () => {
    expect(eventView({ type: 'discount_typed', data: { amount: 5000, currency: 'EGP' } })).toEqual({ key: 'board.event.discount_typed', params: { amount: '5000', currency: 'EGP' } })
    expect(eventView({ type: 'sold_without_stock', data: { items: [{ title: 'فستان', variant: 'M', quantity: 2, missing: 1 }] } })).toEqual({ key: 'board.event.sold_without_stock', params: { items: 'فستان · M' } })
    expect(eventLook('sold_without_stock').tone).toBe('warning')
    expect(powerupFlags({ checks: ['sold_without_stock', 'new-one'] }, () => '')).toEqual([{ key: 'powerups.check.sold_without_stock', tone: 'warning' }])
  })
})
