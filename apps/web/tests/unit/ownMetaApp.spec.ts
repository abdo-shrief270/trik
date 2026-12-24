import { describe, expect, it } from 'vitest'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'
import { OWN_APP_ERRORS, OWN_APP_FIELDS, canUseOwnApp, checkOwnApp, cleanOwnApp, emptyOwnApp, needsPin, ownAppFields, ownAppMode, tokenDaysLeft } from '../../layers/settings/utils/ownMetaApp'

const own = { app_id: '1', callback_url: 'x', state: 'waiting', callback: 'manual' } as const
const filled = { app_id: '4440001', app_secret: 'a1b2c3d4e5f60718293a4b5c6d7e8f90', external_id: '5550001', waba_id: '7770001', access_token: 'EAABsellerSystemUserToken', pin: '' }

describe('the seller\'s own Meta app', () => {
  it('knows what the form is for, and asks only for what is needed', () => {
    expect(ownAppMode(null)).toBe('new')
    expect(ownAppMode({ own_app: own, needs_own_app: false })).toBe('change')
    expect(ownAppMode({ own_app: null, needs_own_app: true })).toBe('add')
    expect(ownAppMode({ own_app: null, needs_own_app: false })).toBe('move')
    expect(ownAppFields('new', undefined, false)).toEqual(['app_id', 'app_secret', 'external_id', 'waba_id', 'access_token'])
    expect(ownAppFields('add', 'meta_cloud', false)).toEqual(['app_id', 'app_secret', 'access_token'])
    expect(ownAppFields('move', '360dialog', false)).toContain('external_id')
    expect(ownAppFields('add', 'meta_cloud', false, true)).toEqual(['app_id', 'app_secret', 'waba_id', 'access_token'])
    expect(ownAppFields('new', undefined, false, true)).toEqual(ownAppFields('new', undefined, false))
    expect(ownAppFields('move', 'meta_cloud', true)).toEqual(['app_id', 'app_secret', 'access_token', 'pin'])
  })

  it('checks the values before sending them, and forgives a copy\'s spaces and Arabic digits', () => {
    const fields = ownAppFields('new', undefined, false)
    expect(checkOwnApp(filled, fields, 'new')).toEqual({})
    expect(checkOwnApp(emptyOwnApp(), fields, 'new')).toEqual({ app_id: 'required', app_secret: 'required', external_id: 'required', waba_id: 'required', access_token: 'required' })
    expect(checkOwnApp({ ...filled, external_id: '+20 100', app_secret: 'short' }, fields, 'new')).toEqual({ external_id: 'format', app_secret: 'format' })
    // details missing: the token Trik has is enough; a change: everything is
    expect(checkOwnApp({ ...emptyOwnApp(), app_id: '4440001' }, ownAppFields('add', 'meta_cloud', false), 'add')).toEqual({ app_secret: 'required' })
    expect(checkOwnApp(emptyOwnApp(), ownAppFields('change', 'meta_cloud', false), 'change')).toEqual({})
    const western = (s: string) => s.replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x660))
    expect(cleanOwnApp({ ...filled, app_id: ' ٤٤٤ 0001 ', access_token: ' EAAB\n12 ' }, western)).toMatchObject({ app_id: '4440001', access_token: 'EAAB12' })
  })

  it('has words and a fix for every refusal, in both languages', () => {
    for (const locale of [en, ar]) {
      expect(Object.keys(locale.whatsapp.ownApp.errors).sort()).toEqual(Object.keys(OWN_APP_ERRORS).sort())
      for (const e of Object.values(locale.whatsapp.ownApp.errors)) expect(e.title && e.fix).toBeTruthy()
      expect(Object.keys(locale.whatsapp.ownApp.fields).sort()).toEqual([...OWN_APP_FIELDS].sort())
      expect(locale.whatsapp.ownApp.errors['own-app-token-permissions'].fix).toContain('{missing}')
    }
    expect(Object.keys(OWN_APP_ERRORS).filter(needsPin)).toEqual(['own-app-number-not-registered', 'own-app-pin-wrong', 'own-app-pin-wait'])
  })

  it('counts the days a token has left, and offers the app only to a real connected number', () => {
    const now = Date.parse('2026-12-24T12:00:00Z')
    expect(tokenDaysLeft(null, now)).toBeNull()
    expect(tokenDaysLeft('2027-01-02T12:00:00Z', now)).toBe(9)
    expect(tokenDaysLeft('2026-12-01T00:00:00Z', now)).toBe(0)
    expect(canUseOwnApp({ status: 'active', test: false, provider: '360dialog' })).toBe(true)
    for (const n of [{ status: 'disconnected', test: false, provider: 'meta_cloud' }, { status: 'active', test: true, provider: 'lab' }, { status: 'active', test: false, provider: 'fake' }]) expect(canUseOwnApp(n)).toBe(false)
  })
})
