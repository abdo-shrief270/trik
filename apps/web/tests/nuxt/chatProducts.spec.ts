import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mountSuspended, mockNuxtImport } from '@nuxt/test-utils/runtime'
import ChatProducts from '../../layers/inbox/components/ChatProducts.vue'

const post = vi.fn()
const product = (id: string, title: string) => ({ id, title, price: 95000, currency: 'EGP', stock: 5, in_stock: true, variants: [] })
const answer = (status: number, body: object) => ({ response: new Response(null, { status }), ...(status < 300 ? { data: body } : { error: body }) })
const get = vi.fn(async (path: string) => answer(200, { data: path === '/catalog/collections' ? [{ id: 'c1', name: 'Summer', product_ids: ['a', 'b'] }] : [product('a', 'Sneakers'), product('b', 'Cap')], meta: { next_cursor: null } }))
mockNuxtImport('useApi', () => () => ({ GET: get, POST: post }))
mockNuxtImport('inWorkspace', () => () => ({ header: { 'X-Workspace-Id': 'w' } }))

describe('sending products in a chat', () => {
  beforeEach(() => { post.mockReset(); post.mockResolvedValue(answer(202, { data: {} })) })
  const open = async (language = 'ar') => {
    const w = await mountSuspended(ChatProducts, { props: { modelValue: true, conversationId: 'chat', language } })
    await vi.waitFor(() => expect(w.findAll('input[type=checkbox]')).toHaveLength(2))
    return w
  }
  const body = () => post.mock.calls[0]![1].body

  it('sends one as a card, several as a list with words in the customer\'s language, a collection by its id', async () => {
    const w = await open('en')
    await w.findAll('input[type=checkbox]')[0]!.setValue(true)
    await w.get('[data-send-products]').trigger('click')
    await vi.waitFor(() => expect(post).toHaveBeenCalledOnce())
    expect(body()).toEqual({ language: 'en', type: 'product', product: { product_id: 'a' } })

    post.mockClear()
    const two = await open()
    for (const box of two.findAll('input[type=checkbox]')) await box.setValue(true)
    await two.get('[data-send-products]').trigger('click')
    await vi.waitFor(() => expect(post).toHaveBeenCalledOnce())
    expect(body()).toMatchObject({ language: 'ar', type: 'products', body: expect.stringMatching(/[ء-ي]/), products: { product_ids: ['a', 'b'] } })

    post.mockClear()
    const all = await open()
    await all.get('ul button').trigger('click')
    await vi.waitFor(() => expect(post).toHaveBeenCalledOnce())
    expect(body()).toMatchObject({ type: 'products', products: { collection_id: 'c1' } })
  })

  it('stays open and says why when the product cannot be sold', async () => {
    post.mockResolvedValue(answer(422, { status: 422, code: 'out-of-stock' }))
    const w = await open()
    await w.findAll('input[type=checkbox]')[0]!.setValue(true)
    await w.get('[data-send-products]').trigger('click')
    await vi.waitFor(() => expect(w.find('[role=alert]').exists()).toBe(true))
    expect(w.emitted('update:modelValue')).toBeUndefined()
  })
})
