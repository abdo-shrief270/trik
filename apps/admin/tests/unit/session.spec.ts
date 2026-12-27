import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ref, type Ref } from 'vue'
import { failureKind, hasPermission } from '../../app/utils/admin'

// Nuxt's auto-imports, played: what matters is when the session ends.
class ApiError extends Error { constructor(readonly problem: { status: number; code: string }) { super(problem.code) } get status() { return this.problem.status } }
const states: Record<string, Ref<unknown>> = {}
const navigateTo = vi.fn()
const answers: Record<string, number> = {}
const asked: string[] = []
Object.assign(globalThis, {
  ApiError, failureKind, hasPermission, navigateTo,
  useState: (key: string, init?: () => unknown) => (states[key] ??= ref(init?.())),
  useRuntimeConfig: () => ({ public: { apiBase: 'https://hq.test/v1' } }),
  toProblem: (status: number, body: { code?: string }) => ({ status, code: body?.code ?? `http-${status}` }),
  useHqCounts: () => ({ clear: () => {} }), useHqCommand: () => ({ forget: () => {} }),
  sessionStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
  fetch: async (r: Request) => {
    const path = new URL(r.url).pathname.replace('/v1', '')
    asked.push(path)
    if (answers[path] === 0) throw new TypeError('offline')
    return Response.json({ code: 'not-found', data: {} }, { status: answers[path] ?? 200 })
  },
})
const { adminCall, useAdminApi, useAdminSession } = await import('../../app/composables/useAdmin')

describe('when a read finds nothing', () => {
  const read = () => adminCall(() => useAdminApi().GET('/admin/overview')).then(() => 'ok', (e: unknown) => (e as ApiError).status)
  beforeEach(() => {
    for (const key of Object.keys(answers)) Reflect.deleteProperty(answers, key)
    asked.length = 0
    navigateTo.mockClear()
    useAdminSession().set('token', { id: 'u1' } as never)
  })

  it('keeps the session while /admin/me still knows who it is: the thing is gone, not the person', async () => {
    answers['/admin/overview'] = 404
    expect(await read()).toBe(404)
    expect(asked).toEqual(['/admin/overview', '/admin/me'])
    expect([useAdminSession().token.value, navigateTo.mock.calls.length]).toEqual(['token', 0])
    answers['/admin/me'] = 0 // no answer says nothing
    expect(await read()).toBe(404)
    expect(useAdminSession().token.value).toBe('token')
  })

  it('ends it for somebody who is no longer staff, and when the session is over', async () => {
    answers['/admin/overview'] = answers['/admin/me'] = 404
    expect(await read()).toBe(404)
    expect([useAdminSession().token.value, navigateTo.mock.calls]).toEqual([null, [['/sign-in']]])

    useAdminSession().set('token', { id: 'u1' } as never)
    asked.length = 0
    answers['/admin/overview'] = 401
    expect(await read()).toBe(401)
    expect([useAdminSession().token.value, asked]).toEqual([null, ['/admin/overview']])
  })
})
