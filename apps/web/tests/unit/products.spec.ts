import { describe, expect, it } from 'vitest'
import { countAlerts, pageOf, productBody, productForm, productPatch, productProblems, stockInput, stockState, variantNames, type Product } from '../../layers/products/utils/products'

const product = (over: Partial<Product> = {}): Product => ({ id: 'p', source: 'builtin', title: 'Scarf', status: 'active', price: 42050, currency: 'EGP', stock: null, in_stock: true, variants: [], editable: true, sku: 'GB-01', ...over })

describe('products', () => {
  it('names the stock', () => {
    expect([null, 0, 1, 5, 6].map(stockState)).toEqual(['untracked', 'out', 'low', 'low', 'in'])
    expect(stockInput('')).toBeNull()
    expect(stockInput('٦٢')).toBe(62)
    expect(stockInput('-1')).toBeUndefined()
    expect(stockInput('2.5')).toBeUndefined()
  })
  it('goes to a form and back', () => {
    const p = product({ description: null, weight_grams: 300, image_url: null, url: null, variants: [{ id: 'v1', title: 'Red', sku: 'R', price: null, stock: 0 }] })
    const form = productForm(p)
    expect(form.price).toBe('420.50')
    expect(productProblems(form)).toEqual({})
    const body = productBody(form)
    expect(body).toMatchObject({ title: 'Scarf', price: 42050, weight_grams: 300, variants: [{ id: 'v1', title: 'Red', sku: 'R', price: null, stock: 0 }] })
    expect(body).not.toHaveProperty('stock') // each variant keeps its own
    expect(productBody(productForm(product({ stock: 7 }))).stock).toBe(7)
  })
  it('says what is wrong, field by field', () => {
    const form = { ...productForm(null), price: 'abc', image: 'http://x.test/a.png', url: 'javascript:alert(1)', variants: [{ key: 'n', id: null, title: '', sku: 'a b', price: '-2', stock: 'x' }] }
    expect(productProblems(form)).toEqual({ title: 'required', price: 'money', image: 'https', url: 'https', 'variant:n:title': 'required', 'variant:n:sku': 'sku', 'variant:n:price': 'money', 'variant:n:stock': 'number' })
  })
  it('takes a SKU in any language, as the API does', () => {
    expect(productProblems({ ...productForm(null), title: 'x', price: '1', sku: 'فستان-٢' })).toEqual({})
    expect(productProblems({ ...productForm(null), title: 'x', price: '1', sku: 'a b' })).toEqual({ sku: 'sku' })
  })
  it('an edit never writes back stock it did not change', () => {
    const variant = (id: string, stock: number | null) => ({ id, title: id, sku: null, price: null, stock })
    const plain = product({ stock: 10, variants: [] })
    expect(productPatch(plain, productForm(plain))).toEqual({})
    expect(productPatch(plain, { ...productForm(plain), title: 'New' })).toEqual({ title: 'New' })
    expect(productPatch(plain, { ...productForm(plain), stock: '4' })).toEqual({ stock: 4 })

    // the form opened at 5 and 7; an order took two of "a" since, and the seller only renamed "b"
    const before = product({ variants: [variant('a', 5), variant('b', 7)] })
    const form = productForm(before)
    form.variants[1]!.title = 'Blue'
    const now = product({ variants: [variant('a', 3), variant('b', 7)] })
    expect(productPatch(before, form, now).variants).toEqual([{ id: 'a', title: 'a', sku: null, price: null, stock: 3 }, { id: 'b', title: 'Blue', sku: null, price: null, stock: 7 }])
    form.variants[0]!.stock = '9' // typed: that is what the seller counted
    expect(productPatch(before, form, now).variants?.[0]).toMatchObject({ id: 'a', stock: 9 })
  })
  it('opens only web addresses a store sent', () => {
    expect(pageOf({ url: 'https://shop.example.test/p/1' })).toBe('https://shop.example.test/p/1')
    expect(pageOf({ url: 'javascript:alert(1)' })).toBeNull()
    expect(pageOf({ url: null })).toBeNull()
  })
  it('counts who waits, per product and per variant', () => {
    const counts = countAlerts([{ product_id: 'a', variant_id: 'm' }, { product_id: 'a', variant_id: 'm' }, { product_id: 'a', variant_id: null }, { product_id: 'b', variant_id: null }])
    expect([...counts]).toEqual([['a', 3], ['a:m', 2], ['b', 1]])
  })
  it('shortens the list of variants', () => expect(variantNames([{ title: 'S' }, { title: 'M' }, { title: 'L' }, { title: 'XL' }])).toEqual({ shown: ['S', 'M', 'L'], more: 1 }))
})
