import { describe, expect, it, vi } from 'vitest'
import {
  NUMBER_COLORS,
  ONBOARDING_FAILURES,
  accountTone,
  clearPending,
  firstChannel,
  healthLevel,
  limitReached,
  nameTone,
  numberColor,
  numberName,
  onboardingFailure,
  parseMetaMessage,
  qualityTone,
  openAlerts,
  readOnboardingReturn,
  readPending,
  runMetaSignup,
  savePending,
  sortNumbers,
  tierLimit,
  tierUsage,
  type FacebookSdk,
  type PendingOnboarding,
} from '../../layers/settings/utils/whatsappSetup'
import { optInEnabled } from '../../app/utils/shell'
import { toProblem } from '../../app/utils/problem'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

function memory(): Pick<Storage, 'getItem' | 'setItem' | 'removeItem'> {
  const m = new Map<string, string>()
  return { getItem: (k) => m.get(k) ?? null, setItem: (k, v) => void m.set(k, v), removeItem: (k) => void m.delete(k) }
}

const STATE = 'a'.repeat(48)
const pending: PendingOnboarding = { id: 'ob-1', state: STATE, provider: '360dialog', expiresAt: '2026-12-15T11:00:00Z' }
const NOW = Date.parse('2026-12-15T10:10:00Z')

describe('the signup kept while the person is at the provider', () => {
  it('is kept per workspace and cleared when done', () => {
    const store = memory()
    savePending(store, 'ws-1', pending)
    expect(readPending(store, 'ws-1')).toEqual(pending)
    expect(readPending(store, 'ws-2')).toBeNull()
    clearPending(store, 'ws-1')
    expect(readPending(store, 'ws-1')).toBeNull()
  })

  it('ignores a broken or tampered entry, and a missing store', () => {
    const store = memory()
    store.setItem('trik.wa.onboarding.ws-1', '{not json')
    expect(readPending(store, 'ws-1')).toBeNull()
    store.setItem('trik.wa.onboarding.ws-1', JSON.stringify({ id: 'x' }))
    expect(readPending(store, 'ws-1')).toBeNull()
    expect(readPending(null, 'ws-1')).toBeNull()
    expect(() => savePending(null, 'ws-1', pending)).not.toThrow()
  })
})

describe('readOnboardingReturn', () => {
  it('is nothing on a plain visit', () => {
    expect(readOnboardingReturn({}, pending, NOW)).toEqual({ kind: 'none' })
    expect(readOnboardingReturn({ tab: 'templates' }, null, NOW)).toEqual({ kind: 'none' })
  })

  it('completes a 360dialog return that carries the state this browser kept', () => {
    expect(readOnboardingReturn({ state: STATE, client: 'cl_123', channels: '[ch_456]' }, pending, NOW)).toEqual({
      kind: 'complete', id: 'ob-1', body: { state: STATE, client_id: 'cl_123', channel_id: 'ch_456' },
    })
    expect(firstChannel('[a1,b2]')).toBe('a1')
    expect(firstChannel('a1')).toBe('a1')
  })

  it('refuses a forged state without building a request', () => {
    expect(readOnboardingReturn({ state: 'b'.repeat(48), client: 'cl_123', channels: '[ch_456]' }, pending, NOW)).toEqual({ kind: 'forged' })
  })

  it('refuses a return with no state, or when this browser started nothing', () => {
    expect(readOnboardingReturn({ client: 'cl_123', channels: '[ch_456]' }, pending, NOW)).toEqual({ kind: 'missing' })
    expect(readOnboardingReturn({ state: STATE, client: 'cl_123', channels: '[ch_456]' }, null, NOW)).toEqual({ kind: 'missing' })
    // repeated parameters (an array from the router) use the first value
    expect(readOnboardingReturn({ state: [STATE, 'x'], client: 'cl_123', channels: '[ch_456]' }, pending, NOW).kind).toBe('complete')
  })

  it('refuses ids that are not ids', () => {
    expect(readOnboardingReturn({ state: STATE, client: '../x', channels: '[ch_456]' }, pending, NOW)).toEqual({ kind: 'missing' })
    expect(readOnboardingReturn({ state: STATE, client: 'cl_123', channels: '[<script>]' }, pending, NOW)).toEqual({ kind: 'missing' })
  })

  it('closes the signup as cancelled when the provider sent no number back', () => {
    expect(readOnboardingReturn({ state: STATE }, pending, NOW)).toEqual({ kind: 'cancelled', id: 'ob-1', body: { state: STATE, error: 'cancelled' } })
    expect(readOnboardingReturn({ state: STATE, error: 'access_denied', client: 'cl_123', channels: '[ch_456]' }, pending, NOW).kind).toBe('cancelled')
  })

  it('says so when the hour has passed', () => {
    expect(readOnboardingReturn({ state: STATE, client: 'cl_123', channels: '[ch_456]' }, pending, Date.parse('2026-12-15T11:00:01Z'))).toEqual({ kind: 'expired' })
  })
})

describe('onboardingFailure', () => {
  const problem = (status: number, body: Record<string, unknown>) => toProblem(status, body)

  it('gives every stable code its next step', () => {
    expect(onboardingFailure(problem(409, { code: 'onboarding-cancelled' }))).toMatchObject({ code: 'onboarding-cancelled', action: 'restart' })
    expect(onboardingFailure(problem(422, { code: 'onboarding-rejected' })).action).toBe('restart')
    expect(onboardingFailure(problem(409, { code: 'number-registered-elsewhere' })).action).toBe('restart')
    expect(onboardingFailure(problem(409, { code: 'number-connected-elsewhere' })).action).toBe('restart')
    expect(onboardingFailure(problem(422, { code: 'onboarding-token-invalid' })).action).toBe('restart')
    expect(onboardingFailure(problem(410, { code: 'onboarding-expired' })).action).toBe('restart')
    expect(onboardingFailure(problem(403, { code: 'onboarding-state-invalid' })).action).toBe('restart')
    expect(onboardingFailure(problem(409, { code: 'number-limit' })).action).toBe('support')
    expect(onboardingFailure(problem(503, { code: 'onboarding-unavailable' })).action).toBe('support')
  })

  it('sends a plan limit to billing with what the plan allows', () => {
    expect(onboardingFailure(problem(402, { code: 'plan-number-limit', limit: 2, plan: 'Growth' }))).toEqual({ code: 'plan-number-limit', action: 'billing', limit: 2, plan: 'Growth', retryAfter: undefined })
  })

  it('retries the same signup when the provider is down', () => {
    expect(onboardingFailure(problem(503, { code: 'onboarding-provider-unavailable', retry_after: 30 }))).toMatchObject({ code: 'onboarding-provider-unavailable', action: 'retry', retryAfter: 30 })
    expect(onboardingFailure(toProblem(0, null))).toMatchObject({ code: 'network', action: 'retry' })
    expect(onboardingFailure(toProblem(502, '<html>')).code).toBe('server')
  })

  it('shows how a closed signup ended', () => {
    expect(onboardingFailure(problem(409, { code: 'onboarding-closed', failure_code: 'number-registered-elsewhere' })).code).toBe('number-registered-elsewhere')
    expect(onboardingFailure(problem(409, { code: 'onboarding-closed', failure_code: 'something-new' })).code).toBe('onboarding-closed')
    expect(onboardingFailure(problem(418, { code: 'teapot' }))).toMatchObject({ code: 'unknown', action: 'restart' })
  })

  it('has Arabic and English copy (what happened, why, what to do) for every failure', () => {
    for (const locale of [ar, en]) {
      const copy = locale.whatsapp.onboard.failures as Record<string, { title: string; body: string; next: string }>
      for (const code of Object.keys(ONBOARDING_FAILURES)) {
        expect(copy[code], code).toBeTruthy()
        expect(copy[code]!.title && copy[code]!.body && copy[code]!.next, code).toBeTruthy()
      }
    }
  })
})

describe('Meta Embedded Signup', () => {
  const finish = { type: 'WA_EMBEDDED_SIGNUP', event: 'FINISH', data: { phone_number_id: '1234567890', waba_id: '9876543210' } }

  it('reads the chosen number only from facebook.com', () => {
    expect(parseMetaMessage('https://www.facebook.com', JSON.stringify(finish))).toEqual({ event: 'finish', waba_id: '9876543210', phone_number_id: '1234567890' })
    expect(parseMetaMessage('https://web.facebook.com', finish)?.event).toBe('finish')
    expect(parseMetaMessage('https://facebook.com.evil.test', finish)).toBeNull()
    expect(parseMetaMessage('https://evil.test', finish)).toBeNull()
    expect(parseMetaMessage('http://www.facebook.com', finish)).toBeNull()
  })

  it('ignores other messages and bad ids, and reads a cancel', () => {
    expect(parseMetaMessage('https://www.facebook.com', 'not json')).toBeNull()
    expect(parseMetaMessage('https://www.facebook.com', { type: 'other' })).toBeNull()
    expect(parseMetaMessage('https://www.facebook.com', { ...finish, data: { phone_number_id: '12; drop', waba_id: '9876543210' } })).toBeNull()
    expect(parseMetaMessage('https://www.facebook.com', { type: 'WA_EMBEDDED_SIGNUP', event: 'CANCEL', data: { current_step: 'PHONE' } })).toEqual({ event: 'cancel' })
  })

  // Meta's SDK is never loaded from the network in tests: a fake stands in for it.
  function fakeSdk(code: string | null, message?: unknown) {
    let handler: ((origin: string, data: unknown) => void) | null = null
    const stop = vi.fn()
    const sdk: FacebookSdk = {
      init: vi.fn(),
      login: vi.fn((cb) => {
        if (message) handler?.('https://www.facebook.com', message)
        cb({ authResponse: code ? { code } : null })
      }),
    }
    return { sdk, stop, deps: { loadSdk: () => Promise.resolve(sdk), listen: (h: (origin: string, data: unknown) => void) => ((handler = h), stop) } }
  }
  const config = { app_id: '111', config_id: '222', graph_version: 'v24.0', extras: { sessionInfoVersion: '3', setup: {} } }

  it('runs the signup with the API config and answers the code and ids', async () => {
    const { sdk, stop, deps } = fakeSdk('auth-code', finish)
    expect(await runMetaSignup(config, deps)).toEqual({ code: 'auth-code', waba_id: '9876543210', phone_number_id: '1234567890' })
    expect(sdk.init).toHaveBeenCalledWith(expect.objectContaining({ appId: '111', version: 'v24.0' }))
    expect(sdk.login).toHaveBeenCalledWith(expect.any(Function), expect.objectContaining({ config_id: '222', response_type: 'code', override_default_response_type: true }))
    expect(stop).toHaveBeenCalled()
  })

  it('is cancelled without a code, without a number, or after a cancel message', async () => {
    expect(await runMetaSignup(config, fakeSdk(null, finish).deps)).toBeNull()
    expect(await runMetaSignup(config, fakeSdk('auth-code').deps)).toBeNull()
    expect(await runMetaSignup(config, fakeSdk('auth-code', { type: 'WA_EMBEDDED_SIGNUP', event: 'CANCEL' }).deps)).toBeNull()
  })

  it('fails when the SDK is blocked', async () => {
    await expect(runMetaSignup(config, { loadSdk: () => Promise.reject(new Error('blocked')), listen: () => () => {} })).rejects.toThrow('blocked')
  })
})

describe('numbers', () => {
  it('names a number by its label, else its phone', () => {
    expect(numberName({ label: ' Sales ', display_phone_number: '+20 10 1234 5678', external_id: 'x' })).toBe('Sales')
    expect(numberName({ label: null, display_phone_number: '+20 10 1234 5678', external_id: 'x' })).toBe('+20 10 1234 5678')
    expect(numberName({ label: '', display_phone_number: null, external_id: 'ch_1' })).toBe('ch_1')
  })

  it('only puts a stored hex colour in a style, and has no lime in the palette', () => {
    expect(numberColor('#1D6FD8')).toBe('#1D6FD8')
    expect(numberColor('red; background:url(x)')).toBe('#5B6170')
    expect(numberColor(null)).toBe('#5B6170')
    expect(NUMBER_COLORS.map((c) => c.id)).not.toContain('lime')
    expect(NUMBER_COLORS.every((c) => /^#[0-9A-F]{6}$/.test(c.hex))).toBe(true)
  })

  it('lists connected numbers first, the test number after the real ones', () => {
    const list = [{ id: 'd', status: 'disconnected' }, { id: 't', status: 'active', test: true }, { id: 'a', status: 'active' }]
    expect(sortNumbers(list).map((n) => n.id)).toEqual(['a', 't', 'd'])
  })

  it('knows when the plan is full', () => {
    expect(limitReached({ used: 2, limit: 2, plan: 'Growth', source: 'plan' })).toBe(true)
    expect(limitReached({ used: 1, limit: 2 })).toBe(false)
    expect(limitReached(null)).toBe(false)
  })

  it('turns the opt-in screen on only when the workspace has the feature', () => {
    expect(optInEnabled({ whatsapp_onboarding: true }, 'whatsapp_onboarding')).toBe(true)
    expect(optInEnabled({ whatsapp_onboarding: false }, 'whatsapp_onboarding')).toBe(false)
    expect(optInEnabled({ inbox: true }, 'whatsapp_onboarding')).toBe(false)
    expect(optInEnabled(null, 'whatsapp_onboarding')).toBe(false)
  })
})

describe('number health', () => {
  it('maps quality, account and name to success, warning and danger', () => {
    expect([qualityTone('GREEN'), qualityTone('YELLOW'), qualityTone('RED'), qualityTone('UNKNOWN'), qualityTone(null)]).toEqual(['success', 'warning', 'danger', 'neutral', 'neutral'])
    expect([accountTone('CONNECTED'), accountTone('FLAGGED'), accountTone('RESTRICTED'), accountTone('DISABLED'), accountTone(undefined)]).toEqual(['success', 'warning', 'danger', 'danger', 'neutral'])
    expect([nameTone('APPROVED'), nameTone('PENDING_REVIEW'), nameTone('DECLINED')]).toEqual(['success', 'warning', 'danger'])
  })

  it('reads the tier and today\'s use of it', () => {
    expect(tierLimit('TIER_1K')).toBe(1000)
    expect(tierLimit('TIER_UNLIMITED')).toBeNull()
    expect(tierLimit('TIER_NEW')).toBeUndefined()
    expect(tierUsage({ tier_usage: { tier: 'TIER_1K', limit: 1000, used: 820, share: 0.82 } })).toEqual({ used: 820, limit: 1000, share: 0.82, level: 'near' })
    expect(tierUsage({ tier_usage: { tier: 'TIER_250', limit: 250, used: 250 } }).level).toBe('full')
    expect(tierUsage({ tier_usage: { tier: 'TIER_10K', limit: 10000, used: 120 } }).level).toBe('ok')
    expect(tierUsage({ messaging_tier: 'TIER_UNLIMITED', tier_usage: { used: 40 } })).toEqual({ used: 40, limit: null, share: null, level: 'none' })
    expect(tierUsage(null).level).toBe('none')
  })

  it('sums a card up by its worst part', () => {
    const ok = { quality_rating: 'GREEN', account_status: 'CONNECTED', name_status: 'APPROVED', policy_flags: [] }
    expect(healthLevel(ok)).toBe('ok')
    expect(healthLevel({ ...ok, quality_rating: 'YELLOW' })).toBe('warning')
    expect(healthLevel(ok, tierUsage({ tier_usage: { limit: 1000, used: 900 } }))).toBe('warning')
    expect(healthLevel({ ...ok, account_status: 'RESTRICTED' })).toBe('danger')
    expect(healthLevel({ ...ok, policy_flags: ['ACCOUNT_VIOLATION'] })).toBe('danger')
    expect(healthLevel({})).toBe('unknown')
    expect(healthLevel(null)).toBe('unknown')
  })

  it('lists the alerts of every number that this person has not dismissed, newest first (#556)', () => {
    const alert = (id: string, at: string, dismissed = false) => ({ id, number_id: 'n', kind: 'quality_dropped' as const, created_at: at, dismissed })
    const health = { n1: { alerts: [alert('a1', '2026-12-20T10:00:00Z'), alert('a2', '2026-12-21T10:00:00Z', true)] }, n2: { alerts: [alert('b1', '2026-12-22T10:00:00Z')] } }
    expect(openAlerts([{ id: 'n1' }, { id: 'n2' }, { id: 'n3' }], health).map((x) => [x.number.id, x.alert.id])).toEqual([['n2', 'b1'], ['n1', 'a1']])
    expect(openAlerts([{ id: 'n1' }], {})).toEqual([])
  })
})
