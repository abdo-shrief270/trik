import { afterEach, describe, expect, it, vi } from 'vitest'
import { mountSuspended, mockNuxtImport } from '@nuxt/test-utils/runtime'
import ConfirmEmail from '../../layers/auth/pages/account/email/confirm.vue'

const post = vi.fn()
mockNuxtImport('useApi', () => () => ({ POST: post, GET: vi.fn() }))
const answer = (status: number, body: object) => ({ response: new Response(null, { status }), ...(status < 300 ? { data: body } : { error: body }) })

/** The link in "Confirm your new email": the API writes it, this page has to be there. */
describe('confirming a new email', () => {
  afterEach(() => post.mockReset())
  const open = (query: string) => mountSuspended(ConfirmEmail, { route: `/account/email/confirm${query}` })

  it('sends the token of the link and shows the new address', async () => {
    post.mockResolvedValue(answer(200, { data: { email: 'new@example.test' } }))
    const w = await open('?token=abc')
    await vi.waitFor(() => expect(w.text()).toContain('new@example.test'))
    expect(post).toHaveBeenCalledWith('/auth/email/confirm', { body: { token: 'abc' } })
  })

  it('offers no retry for a used link, one when the API did not answer, and asks nothing without a token', async () => {
    post.mockResolvedValue(answer(422, { code: 'email-link-invalid', status: 422 }))
    const used = await open('?token=old')
    await vi.waitFor(() => expect(used.find('a[href="/settings/profile"]').exists()).toBe(true))
    post.mockResolvedValue(answer(503, { code: 'unavailable', status: 503 }))
    const down = await open('?token=abc')
    await vi.waitFor(() => expect(down.find('button').exists()).toBe(true))
    post.mockReset()
    await open('')
    expect(post).not.toHaveBeenCalled()
  })
})
