import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { KNOWN_CHECKS, SECURITY_ACTIONS, auditFiltersFromQuery, auditParams, auditQuery, auditTargetLink, checkLabelKey, dateTime, networkOf, securityActionKey, securityAuditLink, securityChanges, securityHistoryMode, shortId, summaryParts, targetTypeKey } from '../../app/utils/security'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

const USER = '0193a7c2-1111-7222-8333-444455556666'
const OWNER = ['platform.audit.view', 'platform.users.audit', 'platform.users.view', 'platform.workspaces.view']
const SUPPORT = ['platform.users.audit', 'platform.users.view', 'platform.workspaces.view']

describe('dates (#515)', () => {
  it('prints a date and time in Cairo time with Western digits in both languages', () => {
    expect(dateTime('2026-12-14T12:30:00Z', 'en')).toBe('14 Dec 2026, 14:30')
    const arabic = dateTime('2026-12-14T12:30:00Z', 'ar')
    expect(arabic).toMatch(/14/)
    expect(arabic).toMatch(/2026/)
    expect(arabic).not.toMatch(/[٠-٩۰-۹]/)
  })

  it('is empty for no date or a broken one', () => {
    expect(dateTime(null, 'en')).toBe('')
    expect(dateTime(undefined, 'ar')).toBe('')
    expect(dateTime('not a date', 'en')).toBe('')
  })
})

describe('audit details', () => {
  it('turns a summary into labelled parts, in a fixed order', () => {
    expect(summaryParts({ status: 'active', role: 'support', identity_checks: 'email_code, whatsapp_code', to: 'b@example.com', from: 'a@example.com' })).toEqual([
      { kind: 'change', from: 'a@example.com', to: 'b@example.com' },
      { kind: 'checks', checks: ['email_code', 'whatsapp_code'] },
      { kind: 'role', value: 'support' },
      { kind: 'status', value: 'active' },
    ])
  })

  it('keeps a lone from or to, and drops blanks', () => {
    expect(summaryParts({ from: 'a@example.com' })).toEqual([{ kind: 'from', value: 'a@example.com' }])
    expect(summaryParts({ to: ' b@example.com ' })).toEqual([{ kind: 'to', value: 'b@example.com' }])
    expect(summaryParts({ identity_checks: ' , ', role: '' })).toEqual([])
    expect(summaryParts(null)).toEqual([])
    expect(summaryParts(undefined)).toEqual([])
  })

  it('ignores keys it does not know and values that are not strings', () => {
    const odd = { password: 'secret', from: 5, status: { a: 1 }, role: 'admin' } as unknown as Parameters<typeof summaryParts>[0]
    expect(summaryParts(odd)).toEqual([{ kind: 'role', value: 'admin' }])
  })

  it('keeps markup as plain text (the page never renders it as HTML)', () => {
    expect(summaryParts({ to: '<img src=x onerror=alert(1)>' })).toEqual([{ kind: 'to', value: '<img src=x onerror=alert(1)>' }])
  })

  it('has words for the checks, parts and target types it names, in both languages', () => {
    expect(checkLabelKey('email_code')).toBe('audit.checks.email_code')
    expect(checkLabelKey('passport')).toBeNull()
    expect(targetTypeKey('user')).toBe('audit.targets.user')
    expect(targetTypeKey('store')).toBeNull()
    expect(targetTypeKey(null)).toBeNull()
    for (const messages of [en, ar]) {
      for (const check of KNOWN_CHECKS) expect(messages.audit.checks[check]).toBeTruthy()
      for (const kind of ['change', 'from', 'to', 'checks', 'role', 'status', 'sep'] as const) expect(messages.audit.detail[kind]).toBeTruthy()
      expect(messages.audit.detail.change).toContain('{from}')
      expect(messages.audit.detail.change).toContain('{to}')
      expect(messages.audit.targets.user).toBeTruthy()
      expect(messages.audit.targets.workspace).toBeTruthy()
    }
  })
})

const NO_FILTERS = { action: '', targetType: '', targetId: '', staff: '', workspace: '', days: '', stepUp: false, everything: false }

describe('audit targets and filters', () => {
  it('links a user or workspace target to its page, for staff who may open it', () => {
    expect(auditTargetLink({ type: 'user', id: USER }, OWNER)).toBe(`/users/${USER}`)
    expect(auditTargetLink({ type: 'workspace', id: USER }, OWNER)).toBe(`/workspaces/${USER}`)
    expect(auditTargetLink({ type: 'user', id: USER }, ['platform.audit.view'])).toBeNull()
    expect(auditTargetLink({ type: 'workspace', id: USER }, ['platform.users.view'])).toBeNull()
  })

  it('links nothing for an unknown type, a missing id or no target', () => {
    expect(auditTargetLink({ type: 'announcement', id: USER }, OWNER)).toBeNull()
    expect(auditTargetLink({ type: 'user' }, OWNER)).toBeNull()
    expect(auditTargetLink(null, OWNER)).toBeNull()
    expect(auditTargetLink({ type: 'user', id: USER }, undefined)).toBeNull()
  })

  it('keeps an odd id inside its path segment', () => {
    expect(auditTargetLink({ type: 'user', id: '../audit?x=1' }, OWNER)).toBe('/users/..%2Faudit%3Fx%3D1')
  })

  it('shortens a long id and leaves a short one', () => {
    expect(shortId(USER)).toBe('0193a7c2…')
    expect(shortId('42')).toBe('42')
  })

  it('reads the filters from the URL and writes them back under the API names', () => {
    const filters = auditFiltersFromQuery({ target_type: 'user', target_id: USER, action: ' user.password_reset ', page: '2' })
    expect(filters).toEqual({ ...NO_FILTERS, action: 'user.password_reset', targetType: 'user', targetId: USER })
    expect(auditQuery(filters)).toEqual({ action: 'user.password_reset', target_type: 'user', target_id: USER })
  })

  it('drops empty filters, takes the first of a repeated one and caps their length', () => {
    expect(auditFiltersFromQuery({})).toEqual(NO_FILTERS)
    expect(auditQuery({ action: ' ', targetType: '', targetId: '' })).toEqual({})
    expect(auditFiltersFromQuery({ target_id: [USER, 'other'], action: null }).targetId).toBe(USER)
    const long = auditFiltersFromQuery({ action: 'a'.repeat(200), target_type: 't'.repeat(200), target_id: 'i'.repeat(200) })
    expect([long.action.length, long.targetType.length, long.targetId.length]).toEqual([80, 40, 64])
  })

  it('carries staff, workspace, period and step-up in the URL, and refuses a period it does not offer', () => {
    const f = auditFiltersFromQuery({ staff_user_id: USER, workspace_id: 'w1', days: '7', step_up: '1', requests: '1' })
    expect(f).toEqual({ ...NO_FILTERS, staff: USER, workspace: 'w1', days: '7', stepUp: true, everything: true })
    expect(auditFiltersFromQuery(auditQuery(f))).toEqual(f)
    expect(auditFiltersFromQuery({ days: '9999', step_up: 'yes' })).toEqual(NO_FILTERS)
  })

  it('asks the API for actions only unless page views are wanted, and turns a period into its start', () => {
    const now = new Date('2026-12-23T10:00:00Z')
    expect(auditParams(NO_FILTERS, now)).toEqual({ actions_only: true })
    expect(auditParams({ ...NO_FILTERS, everything: true, stepUp: true, days: '7', staff: USER }, now)).toEqual({ step_up: true, from: '2026-12-16T10:00:00.000Z', staff_user_id: USER })
  })

  it('shows a network, never a whole address', () => {
    expect(networkOf('203.0.113.7')).toBe('203.0.*.*')
    expect(networkOf('2001:db8::1')).toBe('2001:db8:*')
    for (const odd of ['', null, undefined, 'localhost', 7]) expect(networkOf(odd)).toBeNull()
  })
})

describe("a user's security changes", () => {
  it('lists the three last changes with their audit action, null when none is recorded', () => {
    expect(securityChanges({ password_reset_at: '2026-12-01T10:00:00Z', email_changed_at: null })).toEqual([
      { key: 'passwordReset', action: 'user.password_reset', at: '2026-12-01T10:00:00Z' },
      { key: 'emailChange', action: 'user.email_changed', at: null },
      { key: 'twoFactorReset', action: 'user.two_factor_reset', at: null },
    ])
  })

  it('sends audit viewers to the log, Support to the inline list, and anyone else to neither', () => {
    expect(securityHistoryMode(OWNER)).toBe('audit')
    expect(securityHistoryMode(['platform.audit.view'])).toBe('audit')
    expect(securityHistoryMode(SUPPORT)).toBe('inline')
    expect(securityHistoryMode(['platform.users.view'])).toBe('none')
    expect(securityHistoryMode(undefined)).toBe('none')
  })

  it('links to the filtered audit log only with platform.audit.view', () => {
    expect(securityAuditLink(USER, 'user.password_reset', OWNER)).toEqual({ path: '/audit', query: { target_type: 'user', target_id: USER, action: 'user.password_reset' } })
    expect(securityAuditLink(USER, null, OWNER)).toEqual({ path: '/audit', query: { target_type: 'user', target_id: USER } })
    expect(securityAuditLink(USER, 'user.password_reset', SUPPORT)).toBeNull()
    expect(securityAuditLink(USER, 'user.password_reset', undefined)).toBeNull()
    expect(securityAuditLink('', null, OWNER)).toBeNull()
  })

  it('a link made for a user reads back as the same filters on the audit page', () => {
    const link = securityAuditLink(USER, 'user.two_factor_reset', OWNER)!
    expect(auditFiltersFromQuery(link.query)).toEqual({ ...NO_FILTERS, action: 'user.two_factor_reset', targetType: 'user', targetId: USER })
  })

  it('has words for every security action and line, in both languages', () => {
    expect(securityActionKey('user.password_reset')).toBe('secActions.password_reset')
    expect(securityActionKey('staff.granted')).toBeNull()
    for (const messages of [en, ar]) {
      for (const action of SECURITY_ACTIONS) {
        const key = securityActionKey(action)!.split('.')[1] as keyof typeof en.secActions
        expect(messages.secActions[key]).toBeTruthy()
      }
      for (const c of securityChanges({})) expect(messages.users.sec[c.key]).toBeTruthy()
      expect(messages.users.sec.none).toBeTruthy()
    }
  })
})

describe('HQ support views: gaps closed in QA (#515)', () => {
  const read = (f: string) => readFileSync(join(__dirname, '../../app/pages', f), 'utf8')

  it('the clear button keeps the action and drops the target; a reload reads the same filters back', () => {
    const f = auditFiltersFromQuery({ target_type: 'user', target_id: USER, action: 'user.email_changed' })
    expect(auditQuery({ action: f.action })).toEqual({ action: 'user.email_changed' })
    expect(auditFiltersFromQuery(auditQuery({ action: f.action }))).toEqual({ ...NO_FILTERS, action: 'user.email_changed' })
    expect(auditFiltersFromQuery(auditQuery(f))).toEqual(f)
    expect(auditQuery({ action: '', targetType: '', targetId: '' })).toEqual({})
  })

  it('engineer and finance (users.view only) get dates but no history and no audit link', () => {
    const finance = ['platform.users.view']
    expect(securityHistoryMode(finance)).toBe('none')
    expect(securityAuditLink(USER, 'user.password_reset', finance)).toBeNull()
  })

  it('shows the translated System for a system actor in both the audit table and the user history', () => {
    for (const messages of [en, ar]) expect(messages.users.sec.system).toBeTruthy()
    expect(ar.users.sec.system).toBe('النظام')
    // both print the actor through HqPerson, which has the word for it
    expect(readFileSync(join(__dirname, '../../app/components/HqPerson.vue'), 'utf8')).toContain("t('users.sec.system')")
    for (const f of ['audit.vue', 'users/[id].vue']) expect(read(f)).toMatch(/<HqPerson :name="e\.actor"/)
  })

  it('isolates old → new emails from the Arabic text around them (bidi)', () => {
    for (const f of ['audit.vue', 'users/[id].vue']) {
      expect(read(f)).toMatch(/<bdi[^>]*dir="ltr"[^>]*>\{\{ p\.from \}\} → \{\{ p\.to \}\}<\/bdi>/)
    }
    expect(summaryParts({ from: 'a@x.com', to: 'ب@x.com' })).toContainEqual({ kind: 'change', from: 'a@x.com', to: 'ب@x.com' })
  })

  it('both pages ignore an older response that arrives last', () => {
    // the guard lives in the list both use; useCursorList is tested in tests/unit/screens.spec.ts
    for (const f of ['audit.vue', 'users/[id].vue']) expect(read(f)).toContain('useCursorList<')
  })
})
