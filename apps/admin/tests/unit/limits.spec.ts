import { describe, expect, it } from 'vitest'
import { toProblem } from '../../app/utils/admin'
import { aboveCeiling, raisesAboveCeiling, formatLimit, LIMIT_KEYS, limitBody, limitError, limitReasonValid, limitSource, limitText, parseLimitInput, sortLimits, type LimitView } from '../../app/utils/limits'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

const limit = (over: Partial<LimitView> = {}): LimitView => ({
  key: 'max_open_invitations', scope: 'workspace', value: 20, default: 20, ceiling: 100, source: 'default',
  overridden_by: null, reason: null, updated_at: null, ...over,
})

describe('limits: labels and order', () => {
  it('lists one scope, known keys in order, unknown keys after by name', () => {
    const list = [
      limit({ key: 'zeta_new', scope: 'workspace' }),
      limit({ key: 'broadcast_daily_cap' }),
      limit({ key: 'max_workspaces_per_organization', scope: 'organization' }),
      limit({ key: 'alpha_new' }),
      limit({ key: 'max_open_invitations' }),
    ]
    expect(sortLimits(list, 'workspace').map((l) => l.key)).toEqual(['max_open_invitations', 'broadcast_daily_cap', 'alpha_new', 'zeta_new'])
    expect(sortLimits(list, 'organization').map((l) => l.key)).toEqual(['max_workspaces_per_organization'])
  })

  it('has a label and an explanation for every known key, in both languages; none for an unknown key', () => {
    expect(limitText('broadcast_daily_cap')).toEqual({ label: 'limits.keys.broadcast_daily_cap.label', hint: 'limits.keys.broadcast_daily_cap.hint' })
    expect(limitText('something_new')).toBeNull()
    const at = (o: unknown, path: string) => path.split('.').reduce<unknown>((n, k) => (n as Record<string, unknown> | undefined)?.[k], o)
    for (const key of [...LIMIT_KEYS.workspace, ...LIMIT_KEYS.organization]) {
      for (const locale of [ar, en]) {
        expect(typeof at(locale, limitText(key)!.label)).toBe('string')
        expect(typeof at(locale, limitText(key)!.hint)).toBe('string')
      }
    }
  })
})

describe('limits: values', () => {
  it('formats with Western digits in both languages', () => {
    expect(formatLimit(1_000_000, 'en')).toBe('1,000,000')
    expect(formatLimit(1_000_000, 'ar')).toMatch(/^1.000.000$/)
    expect(formatLimit(1_000_000, 'ar')).not.toMatch(/[٠-٩]/)
    expect(formatLimit(0, 'ar')).toBe('0')
    expect(formatLimit(null, 'en')).toBe('–')
  })

  it('reads what staff typed: whole numbers 0 to 1,000,000, Arabic digits and separators too', () => {
    expect(parseLimitInput('250')).toEqual({ ok: true, value: 250 })
    expect(parseLimitInput(' 0 ')).toEqual({ ok: true, value: 0 })
    expect(parseLimitInput('1,000,000')).toEqual({ ok: true, value: 1_000_000 })
    expect(parseLimitInput('٢٥٠')).toEqual({ ok: true, value: 250 })
    expect(parseLimitInput('۳۰')).toEqual({ ok: true, value: 30 })
    expect(parseLimitInput('')).toEqual({ ok: false, error: 'empty' })
    expect(parseLimitInput('1000001')).toEqual({ ok: false, error: 'range' })
    expect(parseLimitInput('-5')).toEqual({ ok: false, error: 'range' })
    expect(parseLimitInput('2.5')).toEqual({ ok: false, error: 'integer' })
    expect(parseLimitInput('1e3')).toEqual({ ok: false, error: 'integer' })
    expect(parseLimitInput('ten')).toEqual({ ok: false, error: 'integer' })
  })

  it('warns above the ceiling only', () => {
    expect([raisesAboveCeiling(150, 120, 100), raisesAboveCeiling(110, 120, 100), raisesAboveCeiling(120, 120, 100), raisesAboveCeiling(90, 80, 100), raisesAboveCeiling(null, 80, 100)]).toEqual([true, false, false, false, false])
    expect([aboveCeiling(101, 100), aboveCeiling(100, 100), aboveCeiling(null, 100)]).toEqual([true, false, false])
  })
})

describe('limits: the change sent', () => {
  it('sends the value or null (reset), with the reason trimmed', () => {
    expect(limitBody(250, '  pilot week 1 ')).toEqual({ value: 250, reason: 'pilot week 1' })
    expect(limitBody(null, 'back to normal')).toEqual({ value: null, reason: 'back to normal' })
    expect(limitBody(0, 'abuse, ticket 42')).toEqual({ value: 0, reason: 'abuse, ticket 42' })
  })

  it('needs a reason of 3 to 500 characters', () => {
    expect([limitReasonValid('ab'), limitReasonValid('  ab  '), limitReasonValid('abc'), limitReasonValid('x'.repeat(500)), limitReasonValid('x'.repeat(501))])
      .toEqual([false, false, true, true, false])
  })

  it('says who set an override and when, or that it is the default', () => {
    const ago = (iso: string) => `ago(${iso})`
    expect(limitSource(limit(), ago)).toEqual({ key: 'limits.source.defaultLine', params: {} })
    // the daily broadcast limit of the workspace's plan (billing on)
    expect(limitSource(limit({ key: 'broadcast_daily_cap', source: 'plan', plan: 'starter' }), ago)).toEqual({ key: 'limits.source.planLine', params: { plan: 'starter' } })
    expect(limitSource(limit({ source: 'override', overridden_by: { id: 'u1', email: 'salma@trik.chat' }, updated_at: '2026-12-12T10:00:00Z' }), ago))
      .toEqual({ key: 'limits.source.overrideBy', params: { by: 'salma@trik.chat', when: 'ago(2026-12-12T10:00:00Z)' } })
    // the staff account was deleted since: both fields null
    expect(limitSource(limit({ source: 'override', overridden_by: { id: null, email: null }, updated_at: null }), ago))
      .toEqual({ key: 'limits.source.overrideByDeleted', params: { when: '–' } })
  })
})

describe('limits: errors', () => {
  it('explains the ceiling, a cancelled step-up, an unknown key and a missing permission', () => {
    expect(limitError(toProblem(403, { code: 'limit-above-ceiling', detail: 'x' }), '100')).toEqual({ key: 'limits.errors.aboveCeiling', params: { c: '100' } })
    expect(limitError(toProblem(401, { code: 'step-up-required' }))).toEqual({ key: 'limits.errors.stepUp' })
    expect(limitError(toProblem(404, { code: 'unknown-limit-key' }))).toEqual({ key: 'limits.errors.unknownKey' })
    expect(limitError(toProblem(403, { code: 'forbidden' }))).toEqual({ key: 'limits.errors.forbidden' })
    expect(limitError(toProblem(403, { code: 'missing-permission' }))).toEqual({ key: 'limits.errors.forbidden' })
  })

  it('shows the API’s first validation message, then its detail, then a generic line', () => {
    expect(limitError(toProblem(422, { code: 'validation-failed', detail: 'd', errors: { reason: ['The reason is too short.'] } }))).toEqual({ text: 'The reason is too short.' })
    expect(limitError(toProblem(422, { code: 'validation-failed', detail: 'The value is invalid.' }))).toEqual({ text: 'The value is invalid.' })
    expect(limitError(toProblem(422, { code: 'validation-failed' }))).toEqual({ key: 'limits.errors.invalid' })
  })

  it('falls back to the network and generic messages', () => {
    expect(limitError(toProblem(0, null))).toEqual({ key: 'errors.network' })
    expect(limitError(toProblem(500, { code: 'server-error' }))).toEqual({ key: 'errors.generic' })
  })
})
