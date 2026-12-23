import { describe, expect, it } from 'vitest'
import { countAlerts, pageOf, productBody, productForm, productProblems, stockInput, stockState, variantNames, type Product } from '../../layers/products/utils/products'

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
