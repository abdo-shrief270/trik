import { describe, expect, it } from 'vitest'
import { accessRequestIn, filterTickets, isTicketView, ticketCounts, ticketFacts, type TicketStatus } from '../../app/utils/support'
import { guessFromPath } from '../../app/utils/notFound'
import { apiProblem, ApiError, cantLoadKind } from '../../app/utils/problem'

const list = (['new', 'open', 'waiting', 'solved', 'closed'] as TicketStatus[]).map((status, i) => ({ status, number: 2291 + i, subject: ['Invoice', 'رسالة التأكيد', 'Template rejected', 'Late', 'Old'][i]! }))

describe('requests to support', () => {
  it('puts each state in one view', () => {
    expect(ticketCounts(list)).toEqual({ all: 5, waiting: 1, open: 2, done: 2 })
    expect(filterTickets(list, 'done', '').map((t) => t.status)).toEqual(['solved', 'closed'])
    expect(isTicketView('waiting')).toBe(true)
    expect(isTicketView('constructor')).toBe(false)
  })

  it('searches the subject and the number, with Arabic digits too', () => {
    expect(filterTickets(list, 'all', 'TEMPLATE rej').map((t) => t.number)).toEqual([2293])
    expect(filterTickets(list, 'all', '٢٢٩٢').map((t) => t.number)).toEqual([2292])
    expect(filterTickets(list, 'all', '#2291').map((t) => t.number)).toEqual([2291])
    expect(filterTickets(list, 'waiting', 'invoice')).toEqual([])
  })

  it('reads the first answer and who answers from the conversation', () => {
    const event = (author_type: 'seller' | 'staff', author: string | null, at: string) => ({ id: at, kind: 'message' as const, author_type, author, body: 'x', at })
    const events = [event('seller', null, '2026-12-23T09:48:00Z'), event('staff', 'Amira', '2026-12-23T10:05:00Z'), event('staff', 'Dina', '2026-12-23T11:00:00Z')]
    expect(ticketFacts({ created_at: '2026-12-23T09:48:00Z', events })).toEqual({ firstAnswerMinutes: 17, answeredBy: 'Dina' })
    expect(ticketFacts({ created_at: '2026-12-23T09:48:00Z', events: events.slice(0, 1) })).toEqual({ firstAnswerMinutes: null, answeredBy: null })
  })

  it('finds an access request only in a link to this app', () => {
    const app = 'https://app.trik.example'
    const workspace = '0190a1b2-0000-7000-8000-000000000001'
    const token = 'aB3'.repeat(16)
    const link = (origin: string, path = '/settings/team') => `${origin}${path}?workspace=${workspace}&support_request=${token}`
    expect(accessRequestIn(`Please open ${link(app)}.`, app)).toEqual({ workspace, token, url: `${link(app)}.` })
    expect(accessRequestIn(link('https://app.trik.example.evil.test'), app)).toBeNull()
    expect(accessRequestIn(link(app, '/settings/privacy'), app)?.token).toBe(token) // where support access lives now
    expect(accessRequestIn(link(app, '/settings/billing'), app)).toBeNull()
    expect(accessRequestIn(`${app}/settings/team?workspace=x&support_request=${token}`, app)).toBeNull()
    expect(accessRequestIn(`${app}/settings/team?workspace=${workspace}&support_request=short`, app)).toBeNull()
    expect(accessRequestIn(null, app)).toBeNull()
  })
})

describe('an address that leads nowhere', () => {
  it('offers a number to look up, never an id or a word', () => {
    expect(guessFromPath('/orders/10480')).toBe('10480')
    expect(guessFromPath('/orders/%231048/')).toBe('1048')
    for (const p of ['/', '/orders', '/orders/0190a1b2-0000-7000-8000-000000000001', '/x/%E0%A4%A', '/orders/1']) expect(guessFromPath(p), p).toBe('')
  })
})

describe('when Trik cannot open', () => {
  it('says what is known, and no more', () => {
    expect(cantLoadKind({ status: 0, code: 'network' }, false)).toBe('offline')
    expect(cantLoadKind({ status: 0, code: 'network' }, true)).toBe('unreachable')
    expect(cantLoadKind({ status: 503, code: 'unavailable' }, true)).toBe('updating')
    expect(cantLoadKind({ status: 502, code: 'server-error' }, true)).toBe('unreachable')
    expect(cantLoadKind({ status: 429, code: 'rate-limited' }, true)).toBe('busy')
    expect(cantLoadKind({ status: 500, code: 'server-error' }, true)).toBe('fault')
  })

  it('finds the problem inside a wrapped error', () => {
    const e = new ApiError({ status: 404, code: 'not-found' })
    expect(apiProblem(e).code).toBe('not-found')
    expect(apiProblem(Object.assign(new Error('x'), { cause: e })).status).toBe(404)
    expect(apiProblem(new Error('x')).status).toBe(500)
  })
})
