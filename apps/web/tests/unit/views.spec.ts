import { describe, expect, it } from 'vitest'
import en from '../../i18n/locales/en.json'
import { inViewOrder, plainViewName, sameFilters, staleViews, viewErrorKey, viewOnScreen } from '../../app/utils/views'

describe('saved views', () => {
  it('yours by name, then the team\'s by name', () => {
    const views = [{ name: 'Zed', mine: false }, { name: 'b', mine: true }, { name: 'Alex', mine: false }, { name: 'a', mine: true }]
    expect(inViewOrder(views).map((v) => v.name)).toEqual(['a', 'b', 'Alex', 'Zed'])
  })
  it('a name is one plain line, whatever was pasted', () => {
    expect(plainViewName(' Cairo\n\u202Etoday\u0000 ')).toBe('Cairo today')
    expect(plainViewName('\u2068\u2069 ')).toBe('')
  })
  it('two sets of filters are the same whatever the order of the keys or of the values', () => {
    expect(sameFilters({ governorate: 'C,GZ', status: 'new' }, { status: 'new', governorate: 'GZ,C', payment: undefined, needs_address_fix: false })).toBe(true)
    expect(sameFilters({ governorate: 'C,GZ' }, { governorate: 'C' })).toBe(false)
    expect(sameFilters({ min_total: 0 }, {})).toBe(false)
  })
  it('of two views with the same filters, the one that was opened', () => {
    const views = [{ id: 'mine' }, { id: 'team' }, { id: 'other' }]
    const fits = (v: { id: string }) => v.id !== 'other'
    expect(viewOnScreen(views, fits, 'team')?.id).toBe('team')
    expect(viewOnScreen(views, fits, 'other')?.id).toBe('mine')
    expect(viewOnScreen(views, () => false, 'team')).toBeNull()
  })
  it('every refusal of the API has its own words, and a view that is gone is read again', () => {
    for (const [status, code] of [[409, 'view-exists'], [422, 'too-many-views'], [422, 'too-many-shared-views'], [422, 'search-not-shareable'], [403, 'not-your-view']] as const) {
      expect(viewErrorKey({ status, code })).toBe(`views.errors.${code}`)
      expect(en.views.errors[code]).toBeTruthy()
    }
    expect(viewErrorKey({ status: 404, code: 'not-found' })).toBe('views.errors.gone')
    expect(viewErrorKey({ status: 422, code: 'validation-failed' })).toBe('views.errors.invalid')
    expect(viewErrorKey({ status: 422, code: 'validation-failed', errors: { name: ['x'] } })).toBe('views.errors.name')
    expect(viewErrorKey({ status: 500, code: 'server-error' })).toBeNull()
    expect([staleViews({ status: 404 }), staleViews({ status: 403, code: 'not-your-view' }), staleViews({ status: 409, code: 'view-exists' })]).toEqual([true, true, false])
  })
})
