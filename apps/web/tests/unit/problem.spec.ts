import { describe, expect, it } from 'vitest'
import { ApiError, isSuspension, maintenanceMessage, problemMessageKey, signInFailureKey, toProblem } from '../../app/utils/problem'

describe('toProblem', () => {
  it('reads RFC 9457 problem+json from the API', () => {
    const body = { type: 'x', title: 'x', status: 422, code: 'validation-failed', detail: 'Bad', errors: { email: ['Taken'] }, request_id: 'r1' }
    expect(toProblem(422, body)).toEqual({
      status: 422, code: 'validation-failed', detail: 'Bad', errors: { email: ['Taken'] }, requestId: 'r1', extra: body,
    })
  })

  it('keeps a code\'s own fields (a plan limit, how a closed signup ended)', () => {
    expect(toProblem(402, { code: 'plan-number-limit', limit: 2, plan: 'Growth' }).extra).toMatchObject({ limit: 2, plan: 'Growth' })
    expect(toProblem(409, { code: 'onboarding-closed', failure_code: 'onboarding-cancelled' }).extra?.failure_code).toBe('onboarding-cancelled')
    expect(toProblem(502, '<html>').extra).toBeUndefined()
  })

  it('copes with anything else (proxy HTML, empty body, no network)', () => {
    expect(toProblem(502, '<html>bad gateway</html>').code).toBe('server-error')
    expect(toProblem(0, null).code).toBe('network')
    expect(toProblem(418, undefined).code).toBe('http-418')
  })

  it('ignores a malformed errors map', () => {
    expect(toProblem(422, { code: 'validation-failed', errors: { email: 'not an array' } }).errors).toBeUndefined()
  })
})

describe('problemMessageKey', () => {
  it.each([
    [{ status: 0, code: 'network' }, 'errors.network'],
    [{ status: 503, code: 'unavailable' }, 'errors.unavailable'],
    [{ status: 403, code: 'cannot-assign' }, 'errors.forbidden'],
    [{ status: 403, code: 'owner-only' }, 'errors.owner-only'],
    [{ status: 409, code: 'already-a-member' }, 'errors.already-a-member'],
    [{ status: 404, code: 'member-not-found' }, 'errors.not-found'],
    [{ status: 429, code: 'whatever' }, 'errors.rate-limited'],
    [{ status: 500, code: 'boom' }, 'errors.server-error'],
    [{ status: 409, code: 'window-closed' }, 'errors.generic'],
    [{ status: 423, code: 'workspace-suspended' }, 'ui.problem.suspended.body'],
  ])('%j → %s', (p, key) => expect(problemMessageKey(p)).toBe(key))
})

describe('signInFailureKey', () => {
  it('shows our own copy for wrong credentials and for the lockout', () => {
    expect(signInFailureKey({ status: 422, code: 'validation-failed', errors: { email: ['These credentials do not match our records.'] } })).toBe('auth.errors.failed')
    expect(signInFailureKey({ status: 422, code: 'validation-failed', errors: { email: ['Too many login attempts. Please try again in 58 seconds.'] } })).toBe('auth.errors.throttled')
    expect(signInFailureKey({ status: 0, code: 'network' })).toBe('errors.network')
  })
})

describe('ApiError', () => {
  it('exposes status, code and the first field message', () => {
    const e = new ApiError({ status: 422, code: 'validation-failed', errors: { name: ['Required', 'Also'] } })
    expect([e.status, e.code, e.field('name'), e.field('email')]).toEqual([422, 'validation-failed', 'Required', undefined])
    expect(e).toBeInstanceOf(Error)
  })
})

describe('workspace suspension (#423)', () => {
  it('recognises only Trik suspending the workspace', () => {
    expect(isSuspension(423, { code: 'workspace-suspended' })).toBe(true)
    expect(isSuspension(423, { code: 'locked' })).toBe(false)
    expect(isSuspension(403, { code: 'workspace-suspended' })).toBe(false)
    expect(isSuspension(423, null)).toBe(false)
  })
})

describe('maintenance mode (#434)', () => {
  it('reads the message from a 503 maintenance answer only', () => {
    expect(maintenanceMessage(503, { code: 'maintenance', message: { ar: 'صيانة', en: 'Maintenance' } })).toEqual({ ar: 'صيانة', en: 'Maintenance' })
    expect(maintenanceMessage(503, { code: 'maintenance' })).toEqual({})
    expect(maintenanceMessage(503, { code: 'server-error' })).toBeNull()
    expect(maintenanceMessage(500, { code: 'maintenance' })).toBeNull()
  })

  it('has its own error text', () => {
    expect(problemMessageKey({ status: 503, code: 'maintenance' })).toBe('errors.maintenance')
  })
})
