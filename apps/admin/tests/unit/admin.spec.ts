import { describe, expect, it } from 'vitest'
import { baseCompile } from '@intlify/message-compiler'
import { auditSummary, drillDuration, drillResult, failureKind, groupScenarios, hasPermission, labRunning, labTone, navActive, relativeTime, timelineDetail, timelineTone, toProblem } from '../../app/utils/admin'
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

describe('system lab', () => {
  it('never shows a run in lime, and polls only moving runs', () => {
    expect([labTone('passed'), labTone('failed'), labTone('sent'), labTone('queued')]).toEqual(['success', 'danger', 'warning', 'warning'])
    expect([labRunning('queued'), labRunning('sent'), labRunning('passed'), labRunning('failed')]).toEqual([true, true, false, false])
  })

  it('groups scenarios by source in a fixed order, unknown sources last', () => {
    const groups = groupScenarios([{ source: 'easyorders' }, { source: 'beon' }, { source: 'whatsapp' }, { source: 'shopify' }, { source: 'whatsapp' }])
    expect(groups.map((g) => g.source)).toEqual(['whatsapp', 'shopify', 'easyorders', 'beon'])
    expect(groups[0]!.items).toHaveLength(2)
  })
})

describe('accounts screens', () => {
  it('marks a nav item active on its own page and the pages below it, never "/" for everything', () => {
    expect([navActive('/workspaces', '/workspaces'), navActive('/workspaces/01a2', '/workspaces'), navActive('/workspaces-x', '/workspaces')]).toEqual([true, true, false])
    expect([navActive('/', '/'), navActive('/users', '/')]).toEqual([true, false])
  })

  it('says how long ago, in both languages', () => {
    const now = Date.parse('2026-11-29T12:00:00Z')
    expect(relativeTime('2026-11-29T11:48:00Z', 'en', now)).toBe('12 minutes ago')
    expect(relativeTime('2026-11-26T12:00:00Z', 'en', now)).toBe('3 days ago')
    expect(relativeTime('2026-11-29T12:00:00Z', 'en', now)).toBe('this minute')
    // Western digits in Arabic too (the brand book)
    expect(relativeTime('2026-11-26T12:00:00Z', 'ar', now)).toContain('3')
    expect(relativeTime('2026-11-26T12:00:00Z', 'ar', now)).not.toMatch(/[٠-٩]/)
  })
})

describe('restore drills (#352)', () => {
  it('says whether each repository restored, failed or was never drilled', () => {
    expect(drillResult({ at: '2026-12-01T02:00:00+00:00', ok: true })).toEqual({ key: 'drillPassed', tone: 'success' })
    expect(drillResult({ at: '2026-12-01T02:00:00+00:00', ok: false })).toEqual({ key: 'drillFailed', tone: 'danger' })
    expect(drillResult({ at: null, ok: null })).toEqual({ key: 'drillNever', tone: 'neutral' })
    for (const r of [drillResult({ at: null, ok: null }), drillResult({ at: 'x', ok: true })]) expect(en.ops[r.key]).toBeTruthy()
  })

  it('shows a short drill in seconds and a long one in minutes', () => {
    expect(drillDuration(12.34)).toEqual({ key: 'took', m: 0, s: 12.3 })
    expect(drillDuration(119.96)).toEqual({ key: 'took', m: 0, s: 120 })
    expect(drillDuration(301.1)).toEqual({ key: 'tookMin', m: 5, s: 1 })
    expect(drillDuration(3600)).toEqual({ key: 'tookMin', m: 60, s: 0 })
    expect([drillDuration(null), drillDuration(-1), drillDuration(Number.NaN)]).toEqual([null, null, null])
  })
})

describe('timeline', () => {
  it('colours problems and staff actions', () => {
    expect([timelineTone('messages.failed'), timelineTone('store.problems'), timelineTone('staff.flags.changed'), timelineTone('number.connected')]).toEqual(['danger', 'danger', 'staff', 'plain'])
  })

  it('says what an event carries, in one line', () => {
    expect(timelineDetail('messages.failed', { count: 12, code: '131026' })).toBe('×12 · 131026')
    expect(timelineDetail('staff.flags.changed', { actor: 'abdo@trik', reason: 'pilot week 1' })).toBe('“pilot week 1” · abdo@trik')
    expect(timelineDetail('team.member.invited', { actor_id: 'u1', subject_user_id: 'u2' })).toBe('')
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
