import { describe, expect, it } from 'vitest'
import { baseCompile } from '@intlify/message-compiler'
import { auditSummary, failureKind, hasPermission, toProblem } from '../../app/utils/admin'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

describe('failures', () => {
  it('treats a hidden 404 and an ended session as signed out, a step-up as a step-up', () => {
    expect(failureKind(toProblem(404, { code: 'not-found' }))).toBe('signed-out')
    expect(failureKind(toProblem(401, { code: 'admin-session-expired' }))).toBe('signed-out')
    expect(failureKind(toProblem(401, { code: 'step-up-required' }))).toBe('step-up')
    expect(failureKind(toProblem(403, { code: 'missing-permission' }))).toBe('other')
    expect(failureKind(toProblem(422, { code: 'validation-failed' }))).toBe('other')
  })

  it('reads problem+json, and anything else from a proxy', () => {
    expect(toProblem(422, { code: 'invalid-credentials', detail: 'x' })).toMatchObject({ status: 422, code: 'invalid-credentials', detail: 'x' })
    expect(toProblem(502, '<html>bad gateway</html>').code).toBe('server-error')
    expect(toProblem(0, null).code).toBe('network')
  })
})

describe('permissions and audit lines', () => {
  it('checks a permission in the staff list', () => {
    expect(hasPermission(['platform.audit.view'], 'platform.audit.view')).toBe(true)
    expect(hasPermission(['platform.audit.view'], 'platform.staff.view')).toBe(false)
    expect(hasPermission(undefined, 'platform.audit.view')).toBe(false)
  })

  it('summarises an audit event', () => {
    expect(auditSummary({ action: 'request', request: { method: 'GET', path: '/v1/admin/me' }, data: { status: 200 } })).toBe('GET /v1/admin/me · 200')
    expect(auditSummary({ action: 'staff.granted' })).toBe('staff.granted')
  })
})

describe('locale files', () => {
  const messages = (node: unknown, prefix = ''): [string, string][] =>
    typeof node === 'string'
      ? [[prefix, node]]
      : node && typeof node === 'object'
        ? Object.entries(node).flatMap(([k, v]) => messages(v, prefix ? `${prefix}.${k}` : k))
        : []

  it.each([['ar', ar], ['en', en]] as const)('every %s message compiles', (_lang, locale) => {
    const broken: string[] = []
    for (const [key, text] of messages(locale)) baseCompile(text, { onError: () => broken.push(key) })
    expect(broken).toEqual([])
  })

  it('has the same keys in both languages', () => {
    const keys = (l: unknown) => messages(l).map(([k]) => k).sort()
    expect(keys(ar)).toEqual(keys(en))
  })
})
