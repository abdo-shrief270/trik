import { describe, expect, it } from 'vitest'
import { addPicked, addressBody, addressForm, addressLooksComplete, draftTotals, emptyAddress, itemsSummary, missingAddressFields, needsCourier, parsePounds, paymentKind, phoneBody, phoneComplete, pickedItem, statusTone, validateDraft } from '../../layers/orders/utils/orders'

describe('parsePounds', () => {
  it.each([
    ['1250', 125000], ['1,250.50', 125050], ['١٢٥٠', 125000], ['٣٥٠٫٥', 35050], ['0', 0], [' 99 ', 9900],
  ])('%s → %s piastres', (input, out) => expect(parsePounds(input)).toBe(out))

  it.each(['', 'abc', '-5', '1.234', '1e3'])('rejects %j', (input) => expect(parsePounds(input)).toBeNull())
})

describe('draft order', () => {
  const items = [{ title: 'فستان كتان', variant: 'M', quantity: '2', price: '1,250' }, { title: 'شنطة', variant: '', quantity: '1', price: '890.50' }]

  it('computes totals like the API (COD collects the total)', () => {
    expect(draftTotals(items, '60', '100', 'cod')).toEqual({ subtotal: 339050, shipping: 6000, discount: 10000, total: 335050, cod: 335050 })
    expect(draftTotals(items, '', '', 'prepaid').cod).toBe(0)
    expect(draftTotals([{ title: 'x', variant: '', quantity: '1', price: '10' }], '0', '999', 'cod').total).toBe(0)
  })

  it('validates like POST /orders', () => {
    expect(validateDraft({ phone: '01012345678', items, shipping: '60', discount: '' })).toEqual({})
    expect(validateDraft({ phone: '', items: [], shipping: 'x', discount: '' })).toEqual({ phone: 'required', items: 'required', shipping: 'money' })
    expect(validateDraft({ phone: '٠١٠١٢٣٤٥٦٧٨', items: [{ title: ' ', variant: '', quantity: '0', price: 'free' }], shipping: '', discount: '' })).toEqual({
      'item.0.title': 'required', 'item.0.quantity': 'quantity', 'item.0.price': 'money',
    })
    expect(validateDraft({ phone: '123', items, shipping: '', discount: '' }).phone).toBe('phone')
  })
})

describe('address', () => {
  it('round-trips and clears empty fields to null', () => {
    const f = addressForm({ raw: 'المعادي', governorate: 'C', street: 'شارع ٩', building: null })
    expect(f.building).toBe('')
    expect(addressBody({ ...f, area: '  ' })).toEqual({ raw: 'المعادي', governorate: 'C', area: null, street: 'شارع ٩', building: null, floor: null, apartment: null, landmark: null })
  })

  it('knows when there is enough to deliver, by the API rule (governorate, area, street)', () => {
    expect(addressLooksComplete(emptyAddress())).toBe(false)
    expect(addressLooksComplete({ ...emptyAddress(), governorate: 'C', area: 'المعادي', street: 'شارع ٩' })).toBe(true)
    expect(missingAddressFields({ ...emptyAddress(), governorate: 'GZ', area: 'الدقي' })).toEqual(['street'])
    expect(missingAddressFields({ ...emptyAddress(), raw: 'المعادي، شارع ٩، عمارة ١٤', area: '  ' })).toEqual(['governorate', 'area', 'street'])
  })
})

describe('itemsSummary', () => {
  it('counts pieces and lists the first titles', () => {
    expect(itemsSummary([{ title: 'A', quantity: 2 }, { title: 'B', quantity: 1 }, { title: 'C', quantity: 1 }])).toEqual({ titles: ['A', 'B'], more: 1, count: 4 })
  })
})

describe('cancellation reasons (#142)', () => {
  it('has a label for every reason, and for the engine\'s and older ones, in both languages', async () => {
    const { CANCEL_REASONS } = await import('../../layers/orders/utils/orders')
    for (const lang of ['ar', 'en']) {
      const labels = (await import(`../../i18n/locales/${lang}.json`)).default.cancelReasons as Record<string, string>
      for (const code of [...CANCEL_REASONS, 'customer_cancelled', 'unspecified']) expect(labels[code], `${lang}.${code}`).toBeTruthy()
    }
  })
})

describe('the orders list', () => {
  it('only a confirmed order is lime', () => {
    expect(statusTone('confirmed')).toBe('trik')
    for (const s of ['new', 'confirming', 'awaiting_deposit', 'ready_to_ship', 'shipped', 'delivered', 'returned', 'cancelled', undefined]) expect(statusTone(s)).not.toBe('trik')
  })
  it('says how it is paid', () => {
    expect(paymentKind({ payment_method: 'cod' })).toBe('cod')
    expect(paymentKind({ payment_method: 'cod', deposit: { status: 'requested' } })).toBe('deposit_cod')
    expect(paymentKind({ payment_method: 'cod', deposit: { status: 'waived' } })).toBe('cod')
    expect(paymentKind({ payment_method: 'prepaid', deposit: { status: 'paid' } })).toBe('prepaid')
  })
  it('hands over only confirmed orders without a shipment', () => {
    expect(needsCourier({ status: 'confirmed', delivery: null })).toBe(true)
    expect(needsCourier({ status: 'confirmed', delivery: { tracking_number: 'X' } })).toBe(false)
    expect(needsCourier({ status: 'confirming' })).toBe(false)
  })
})

describe('a new order from the catalogue', () => {
  const dress = { title: 'Dress', sku: 'D', price: 119000, stock: 6, variants: [] }
  it('fills the first empty row, then counts the same line up', () => {
    const empty = { title: '', variant: '', quantity: '1', price: '' }
    const one = addPicked([empty], pickedItem(dress))
    expect(one).toEqual([{ title: 'Dress', variant: '', quantity: '1', price: '1190', sku: 'D', stock: 6 }])
    expect(addPicked(one, pickedItem(dress))[0]!.quantity).toBe('2')
    expect(addPicked(one, pickedItem(dress, { title: 'L', sku: null, price: 99950, stock: 0 }))[1]).toEqual({ title: 'Dress', variant: 'L', quantity: '1', price: '999.5', sku: 'D', stock: 0 })
  })
  it('reads a typed phone', () => {
    expect(phoneBody('+٢٠ ١٠ 1234-5678')).toBe('+201012345678')
    expect(phoneComplete('0101234567')).toBe(true)
    expect(phoneComplete('01012')).toBe(false)
  })
})
