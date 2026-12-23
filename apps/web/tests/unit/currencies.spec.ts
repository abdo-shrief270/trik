import { describe, expect, it } from 'vitest'
import { currencyDigits, dayBounds, formatDate, formatMoney, minorToMajor } from '../../layers/ui/utils/format'
import { minorUnitsToInput, parseMinorUnits } from '../../layers/ui/utils/money'
import { draftTotals, itemTotal, parsePounds, pickedItem, validateDraft } from '../../layers/orders/utils/orders'
import { itemsBody, minorToText } from '../../layers/orders/utils/ops'
import { productBody, productForm, type Product } from '../../layers/products/utils/products'
import { rateBody, rateForm, updatesBody, updatesForm, type ShippingRate } from '../../layers/settings/utils/shipping'
import { discountBody, discountForm, endOfDay, startOfDay, dayOf, type Discount } from '../../layers/settings/utils/selling'
import { costsBody, costsForm, type ProfitSettings } from '../../layers/settings/utils/profitCosts'
import { depositBody, depositForm } from '../../layers/settings/utils/payments'
import { fromDefinition, toDefinition } from '../../layers/crm/utils/segments'
import { activeFilters, boardQuery, emptyFilters } from '../../layers/confirmations/utils/board'
import { otherCurrencies } from '../../layers/analytics/utils/charts'

const plain = (s: string) => s.replace(/[\u2066-\u2069]/g, '').replace(/\u00a0/g, ' ')

describe('a currency\'s own decimals', () => {
  it('KWD, BHD, OMR and JOD have three, the others two', () => {
    expect(['KWD', 'BHD', 'OMR', 'JOD'].map(currencyDigits)).toEqual([3, 3, 3, 3])
    expect(['EGP', 'SAR', 'AED', 'QAR', 'USD', undefined].map(currencyDigits)).toEqual([2, 2, 2, 2, 2, 2])
    expect(minorToMajor(12_500, 'KWD')).toBe(12.5)
  })
  it('an amount is written with them, whole ones without', () => {
    expect(plain(formatMoney({ amount: 1_250, currency: 'KWD' }, 'en'))).toBe('KWD 1.250')
    expect(plain(formatMoney({ amount: 12_000, currency: 'OMR' }, 'ar'))).toBe('OMR 12')
    expect(plain(formatMoney({ amount: 1_100, currency: 'BHD' }, 'ar'))).toBe('BHD 1.100') // 1,100 is whole in piastres, not in fils
    expect(plain(formatMoney({ amount: -1_250, currency: 'JOD' }, 'en'))).toBe('JOD -1.250')
    expect(plain(formatMoney({ amount: 1_250, currency: 'EGP' }, 'en'))).toBe('EGP 12.50')
  })
  it('an amount is typed with them and comes back as it was', () => {
    expect(parseMinorUnits('1.25', undefined, 'KWD')).toBe(1250)
    expect(parseMinorUnits('١٫٢٥٠', undefined, 'KWD')).toBe(1250)
    expect(parseMinorUnits('1.2505', undefined, 'KWD')).toBeNull()
    expect(parseMinorUnits('1.250')).toBeNull() // pounds have two
    expect(parsePounds('1.250')).toBeNull()
    for (const v of [0, 5, 50, 999, 1000, 12_345]) for (const c of ['EGP', 'KWD']) expect(parseMinorUnits(minorUnitsToInput(v, c), undefined, c), `${v} ${c}`).toBe(v)
  })
})

describe('forms in a shop that sells in KWD', () => {
  it('an order: lines, totals, the body and an item from the catalogue', () => {
    const items = [{ title: 'Abaya', variant: '', quantity: '2', price: '12.500' }]
    expect(itemTotal(items[0]!, 'KWD')).toBe(25_000)
    expect(draftTotals(items, '1.250', '0.5', 'cod', 'KWD')).toMatchObject({ subtotal: 25_000, shipping: 1_250, discount: 500, total: 25_750 })
    expect(validateDraft({ phone: '96550001234', items, shipping: '', discount: '' }, 'KWD')).toEqual({})
    expect(itemsBody(items, 'KWD')[0]!.unit_price).toBe(12_500)
    expect(pickedItem({ title: 'Abaya', price: 12_500, currency: 'KWD', stock: 1, variants: [] }).price).toBe('12.5')
    expect(minorToText(12_505, 'KWD')).toBe('12.505')
  })
  it('a product, a delivery rate, a discount, a deposit, costs and a segment save what was there', () => {
    const p = { title: 'x', price: 12_505, currency: 'KWD', stock: 1, variants: [{ id: 'v', title: 'L', price: 9_250, stock: null }] } as unknown as Product
    expect(productForm(p).price).toBe('12.505')
    expect(productBody(productForm(p), 'KWD')).toMatchObject({ price: 12_505, variants: [{ price: 9_250 }] })
    const rate = { base_fee: 1_250, per_kg_fee: 250, free_over: 20_000, included_grams: 1000, min_days: 1, max_days: 2, active: true } as ShippingRate
    expect(rateBody(rateForm(rate, 'KWD'), 'KWD')).toMatchObject({ base_fee: 1_250, per_kg_fee: 250, free_over: 20_000 })
    const d = { name: 'x', code: 'EID', kind: 'fixed', value: 2_750, min_subtotal: 10_500, active: true, used_count: 0 } as Discount
    expect(discountForm(d, 'KWD')).toMatchObject({ amount: '2.750', min: '10.500' })
    expect(discountBody(discountForm(d, 'KWD'), d, 'KWD')).toMatchObject({ value: 2_750, min_subtotal: 10_500 })
    expect(depositBody(depositForm({ mode: 'fixed', value: 5_250 } as never, 'KWD'), 'KWD').value).toBe(5_250)
    const costs = { currency: 'KWD', shipping_cost: 1_250, return_cost: null, cod_fee_bps: null, cod_fee_fixed: 75, payment_fee_bps: null, include_message_costs: true } as ProfitSettings
    expect(costsForm(costs)).toMatchObject({ shipping: '1.250', codFixed: '0.075' })
    expect(costsBody(costsForm(costs), 'KWD')).toMatchObject({ shipping_cost: 1_250, cod_fee_fixed: 75 })
    const def = { match: 'all', rules: [{ field: 'orders.total_value', op: 'gte', value: 100_500 }] }
    expect(JSON.stringify(toDefinition(fromDefinition(def, 'KWD'), [], 'KWD'))).toContain('100500')
  })
})

describe('the board in a shop that sells in KWD', () => {
  it('reads an amount with three decimals, and counts it as a filter', () => {
    const f = { ...emptyFilters(), minTotal: '١٢٫٥٠٠' }
    expect(boardQuery(f, null, 'KWD').min_total).toBe(12_500)
    expect(activeFilters(f, 'KWD')).toBe(1)
    expect(activeFilters(f)).toBe(0) // no such amount in pounds: nothing is filtered
  })
})

describe('the shop\'s days', () => {
  it('a day without a time is that day in every zone', () => {
    for (const zone of ['America/New_York', 'Africa/Cairo', 'Pacific/Auckland', undefined]) expect(formatDate('2026-12-05', 'en', 'medium', zone)).toBe('5 Dec 2026')
    expect(formatDate('2026-12-05T01:00:00Z', 'en', 'medium', 'America/New_York')).toBe('4 Dec 2026') // a moment is not
  })
  const hours = (day: string, zone: string) => { const b = dayBounds(day, zone)!; return (Date.parse(b.to) + 1 - Date.parse(b.from)) / 3_600_000 }
  it('the day Cairo\'s clocks go forward starts at 01:00 and has 23 hours; the day they go back has 25', () => {
    expect(dayBounds('2026-04-24', 'Africa/Cairo')!.from).toBe('2026-04-23T22:00:00.000Z')
    expect(hours('2026-04-24', 'Africa/Cairo')).toBe(23)
    expect(hours('2026-10-29', 'Africa/Cairo')).toBe(25)
    expect(hours('2026-12-23', 'Africa/Cairo')).toBe(24)
    // no gap and no overlap between one day and the next
    for (const [a, b] of [['2026-04-23', '2026-04-24'], ['2026-04-24', '2026-04-25'], ['2026-10-29', '2026-10-30']]) expect(Date.parse(dayBounds(a!, 'Africa/Cairo')!.to) + 1).toBe(Date.parse(dayBounds(b!, 'Africa/Cairo')!.from))
  })
  it('a discount runs on the shop\'s days, whatever this computer\'s zone', () => {
    expect(startOfDay('2026-04-24')).toBe('2026-04-23T22:00:00.000Z')
    expect(startOfDay('2026-12-05', 'Asia/Dubai')).toBe('2026-12-04T20:00:00.000Z')
    expect(endOfDay('2026-12-05', 'Asia/Dubai')).toBe('2026-12-05T19:59:59.999Z')
    for (const day of ['2026-04-24', '2026-10-29', '2026-12-05']) for (const z of ['Africa/Cairo', 'Asia/Dubai']) expect([dayOf(startOfDay(day, z), z), dayOf(endOfDay(day, z), z)]).toEqual([day, day])
    expect(startOfDay('')).toBeNull()
  })
})

describe('what couriers settled in another currency', () => {
  it('is added up per currency, never with the shop\'s', () => {
    const o = (currency: string, cod_collected: number, fees: number) => ({ currency, cod_collected, fees })
    expect(otherCurrencies([{ other_currencies: [o('SAR', 100, 10), o('AED', 5, 1)] }, {}, { other_currencies: [o('SAR', 50, 5)] }])).toEqual([o('AED', 5, 1), o('SAR', 150, 15)])
    expect(otherCurrencies([{}])).toEqual([])
  })
})

describe('the tracking link of delivery messages', () => {
  it('is the courier\'s page unless the shop chose Trik\'s', () => {
    expect(updatesBody(updatesForm(null)).tracking_link).toBe('courier')
    expect(updatesBody(updatesForm({ tracking_link: 'trik' } as never)).tracking_link).toBe('trik')
  })
})
