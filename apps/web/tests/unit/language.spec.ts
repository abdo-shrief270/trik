import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { isAppLocale, resolveLocale, shouldFollowAccountLocale } from '../../app/utils/language'

const app = (file: string) => readFileSync(join(import.meta.dirname, '../..', file), 'utf8')

describe('the language after sign-in (#89)', () => {
  it('follows the account on every device', () => {
    expect(resolveLocale({ account: 'en', ui: 'ar' })).toEqual({ show: 'en', save: null })
    expect(resolveLocale({ account: 'ar', ui: 'en' })).toEqual({ show: 'ar', save: null })
    expect(resolveLocale({ account: 'ar', ui: 'ar' })).toEqual({ show: 'ar', save: null })
  })

  it('keeps a language picked on a signed-out page, and saves it to the account', () => {
    expect(resolveLocale({ account: 'ar', ui: 'en', picked: 'en' })).toEqual({ show: 'en', save: 'en' })
    expect(resolveLocale({ account: 'en', ui: 'en', picked: 'en' })).toEqual({ show: 'en', save: null })
    // junk in storage is not a choice
    expect(resolveLocale({ account: 'ar', ui: 'en', picked: 'fr' })).toEqual({ show: 'ar', save: null })
    expect(resolveLocale({ account: 'ar', ui: 'en', picked: null })).toEqual({ show: 'ar', save: null })
  })

  it('keeps what the device shows when the API sends no language', () => {
    expect(resolveLocale({ account: undefined, ui: 'en' })).toEqual({ show: 'en', save: null })
    expect(resolveLocale({ account: 'de', ui: 'xx' })).toEqual({ show: 'ar', save: null })
  })

  it('knows the two languages', () => {
    expect(isAppLocale('ar')).toBe(true)
    expect(isAppLocale('en')).toBe(true)
    expect(isAppLocale('AR')).toBe(false)
    expect(isAppLocale(null)).toBe(false)
  })

  it('every language switch goes through useLanguage(), and sign-up sends the language', () => {
    for (const f of ['app/components/AccountMenu.vue', 'app/components/AppMore.vue', 'app/components/AppCommandBar.vue', 'app/components/SiteHeader.vue', 'layers/settings/pages/settings/profile.vue']) {
      expect(app(f), f).toContain('useLanguage()')
      expect(app(f), f).not.toMatch(/\bsetLocale\(/)
    }
    expect(app('app/composables/useLanguage.ts')).toContain('session.saveLocale(code)')
    expect(app('app/stores/session.ts')).toContain("PATCH('/auth/me', { body: { locale: code } })")
    expect(app('layers/auth/components/SignUpForm.vue')).toMatch(/locale: isAppLocale\(locale\.value\)/)
  })
})

describe('a session poll and the language', () => {
  it('does not apply the account language while a change is pending or after it failed', () => {
    expect(shouldFollowAccountLocale({ saving: false, unsaved: false })).toBe(true)
    expect(shouldFollowAccountLocale({ saving: true, unsaved: false })).toBe(false)
    expect(shouldFollowAccountLocale({ saving: false, unsaved: true })).toBe(false)
  })

  it('the session store uses it and records a failed save', () => {
    const store = app('app/stores/session.ts')
    expect(store).toContain('shouldFollowAccountLocale')
    expect(store).toMatch(/catch \(e\) \{\s*this\.localeUnsaved = true/)
  })
})
