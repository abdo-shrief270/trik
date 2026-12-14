import { describe, expect, it } from 'vitest'
import { COMMON_ZONES, CURRENCIES, searchZones, settingsPatch, timeZones, zoneName } from '../../layers/settings/utils/workspace'
import { phoneFromQuery, phoneSearch } from '../../layers/contacts/utils/contacts'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

const ZONES = ['Africa/Cairo', 'Asia/Riyadh', 'Asia/Dubai', 'America/New_York', 'Europe/London', 'Asia/Kolkata']
const label = (z: string) => ({ 'Africa/Cairo': 'UTC+2', 'Asia/Riyadh': 'UTC+3', 'Asia/Dubai': 'UTC+4', 'America/New_York': 'UTC−5', 'Europe/London': 'UTC+0', 'Asia/Kolkata': 'UTC+5:30' })[z] ?? ''

describe('workspace settings (#92)', () => {
  it('lists the zones of Trik\'s sellers first, then the rest, and keeps the saved one', () => {
    const all = timeZones('Africa/Cairo', () => ['Africa/Abidjan', 'Africa/Cairo', 'Europe/Paris'])
    expect(all.slice(0, COMMON_ZONES.length)).toEqual([...COMMON_ZONES])
    expect(all[0]).toBe('Africa/Cairo')
    expect(all.filter((z) => z === 'Africa/Cairo')).toHaveLength(1)
    expect(all).toContain('Europe/Paris')
    expect(timeZones('Mars/Olympus', () => [])[0]).toBe('Mars/Olympus')
    expect(timeZones(null, () => { throw new Error('old browser') })).toEqual([...COMMON_ZONES])
    expect(timeZones().length).toBeGreaterThan(100) // the real list
  })

  it('searches by any part of the name, however it is typed, or by offset', () => {
    expect(searchZones(ZONES, 'cairo', label)).toEqual(['Africa/Cairo'])
    expect(searchZones(ZONES, 'New York', label)).toEqual(['America/New_York'])
    expect(searchZones(ZONES, 'asia/du', label)).toEqual(['Asia/Dubai'])
    expect(searchZones(ZONES, '+3', label)).toEqual(['Asia/Riyadh'])
    expect(searchZones(ZONES, 'UTC-5', label)).toEqual(['America/New_York'])
    expect(searchZones(ZONES, '+٣', label)).toEqual(['Asia/Riyadh']) // typed on an Arabic keyboard
    expect(searchZones(ZONES, '', label)).toEqual(ZONES)
    expect(searchZones(ZONES, 'atlantis', label)).toEqual([])
  })

  it('never drops the selected zone from the list', () => {
    expect(searchZones(ZONES, 'london', label, 'Africa/Cairo')).toEqual(['Africa/Cairo', 'Europe/London'])
    expect(searchZones(ZONES, 'cairo', label, 'Africa/Cairo')).toEqual(['Africa/Cairo'])
  })

  it('sends only what changed, and only a currency the API takes', () => {
    const saved = { timezone: 'Africa/Cairo', currency: 'EGP' }
    expect(settingsPatch(saved, { timezone: 'Africa/Cairo', currency: 'EGP' })).toBeNull()
    expect(settingsPatch(saved, { timezone: 'Asia/Riyadh', currency: 'EGP' })).toEqual({ timezone: 'Asia/Riyadh' })
    expect(settingsPatch(saved, { timezone: 'Asia/Riyadh', currency: 'SAR' })).toEqual({ timezone: 'Asia/Riyadh', currency: 'SAR' })
    expect(settingsPatch(saved, { timezone: 'Africa/Cairo', currency: 'XXX' })).toBeNull()
    expect(settingsPatch({}, { timezone: 'Africa/Cairo', currency: 'EGP' })).toEqual({ timezone: 'Africa/Cairo', currency: 'EGP' })
  })

  it('names every currency in both languages, EGP first', () => {
    expect(CURRENCIES[0]).toBe('EGP')
    for (const c of CURRENCIES) {
      expect((ar.workspaceSettings.currencies as Record<string, string>)[c], c).toBeTruthy()
      expect((en.workspaceSettings.currencies as Record<string, string>)[c], c).toBeTruthy()
    }
    expect(zoneName('America/New_York')).toBe('America / New York')
  })
})

describe('phone search for contacts and orders (#91)', () => {
  it('waits for 4 digits', () => {
    expect(phoneSearch('')).toEqual({ state: 'empty' })
    expect(phoneSearch('   ')).toEqual({ state: 'empty' })
    expect(phoneSearch(null)).toEqual({ state: 'empty' })
    expect(phoneSearch('010')).toEqual({ state: 'short', digits: 3 })
    expect(phoneSearch('abc')).toEqual({ state: 'short', digits: 0 })
    expect(phoneSearch('0101')).toEqual({ state: 'ready', phone: '0101' })
  })

  it('accepts Arabic-Indic and Persian digits, spaces, dashes and a leading +', () => {
    expect(phoneSearch('٠١٠١٢٣٤')).toEqual({ state: 'ready', phone: '0101234' })
    expect(phoneSearch('۰۱۰۱۲۳۴')).toEqual({ state: 'ready', phone: '0101234' })
    expect(phoneSearch('+20 10-1234 5678')).toEqual({ state: 'ready', phone: '+201012345678' })
    expect(phoneSearch('(010) 1234')).toEqual({ state: 'ready', phone: '0101234' })
    expect(phoneSearch('0020 10')).toEqual({ state: 'ready', phone: '002010' })
  })

  it('never sends more than the API takes, and reads only a string from the address bar', () => {
    expect((phoneSearch('1'.repeat(60)) as { phone: string }).phone).toHaveLength(40)
    expect(phoneFromQuery('201012345678')).toBe('201012345678')
    expect(phoneFromQuery(['a', 'b'])).toBe('')
    expect(phoneFromQuery(undefined)).toBe('')
  })
})
