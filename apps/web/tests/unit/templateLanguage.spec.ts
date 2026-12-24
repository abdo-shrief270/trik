import { describe, expect, it } from 'vitest'
import { ApiError } from '../../app/utils/problem'
import { approvedLanguages, changedOutOfLanguage, missingIn, pickLanguage, refusedTemplates, updatesOutOfLanguage } from '../../layers/settings/utils/templateLanguage'
import { blockingTemplates, templateGone, templateProblems, wrongLanguage } from '../../layers/confirmations/utils/rules'

const rows = [{ name: 'order_en', language: 'en' }, { name: 'both', language: 'en' }, { name: 'both', language: 'ar' }, { name: 'us', language: 'en_US' }, { name: 'reminder', language: 'ar' }]
const form = (over = {}) => ({ template_name: 'both', template_language: 'ar', reminder_template_name: null, address_template_name: null, max_reminders: 1, ...over })

describe('the language of a template', () => {
  it('lists each approved language once', () => {
    expect(approvedLanguages([...rows, rows[1]!], 'both')).toEqual(['en', 'ar'])
    expect(approvedLanguages(rows, null)).toEqual([])
  })
  it('keeps the saved language, else Arabic, else the only one', () => {
    expect(pickLanguage(['en', 'ar'], 'en')).toBe('en')
    expect(pickLanguage(['en', 'ar'], 'fr')).toBe('ar')
    expect(pickLanguage(['en', 'ar_EG'], undefined)).toBe('ar_EG')
    expect(pickLanguage(['en'], 'ar')).toBe('en')
    expect(pickLanguage([], 'ar')).toBeNull()
  })
  it('takes the code as WhatsApp does: en is not en_US', () => {
    expect(missingIn(rows, 'us', 'en')).toBe(true)
    expect(missingIn(rows, 'us', 'en_US')).toBe(false)
    expect(missingIn(rows, '', 'en')).toBe(false)
    expect(missingIn(rows, 'order_en', undefined)).toBe(true) // the API's default is Arabic
  })
})

describe('confirmation rules', () => {
  it('names the reminder and address templates that do not exist in the language', () => {
    expect(templateProblems(form({ template_language: 'en', reminder_template_name: 'reminder', address_template_name: 'reminder' }), rows)).toEqual(['reminder_template_name', 'address_template_name'])
    expect(templateProblems(form({ reminder_template_name: 'reminder', address_template_name: 'both' }), rows)).toEqual([])
  })
  it('leaves a reminder alone when no reminder is sent: its field is off', () => {
    expect(templateProblems(form({ template_language: 'en', reminder_template_name: 'reminder', max_reminders: 0 }), rows)).toEqual([])
  })
  it('finds a saved language that does not fit, and the one that does', () => {
    expect(wrongLanguage(form({ template_name: 'order_en' }), rows)).toBe('en')
    expect(wrongLanguage(form(), rows)).toBeNull()
    expect(wrongLanguage(form({ template_name: null }), rows)).toBeNull()
    expect(wrongLanguage(form({ template_name: 'deleted' }), rows)).toBeNull() // nothing to switch to
  })
  it('a template that was wrong before stops nothing else; one made wrong by this edit does', () => {
    const saved = form({ template_language: 'en', reminder_template_name: 'reminder' })
    expect(blockingTemplates({ ...saved, max_reminders: 3 }, saved, rows)).toEqual([])
    expect(blockingTemplates({ ...saved, address_template_name: 'reminder' }, saved, rows)).toEqual(['address_template_name'])
    const arabic = form({ reminder_template_name: 'reminder' })
    expect(blockingTemplates({ ...arabic, template_language: 'en' }, arabic, rows)).toEqual(['reminder_template_name'])
  })
  it('knows when the confirmation template is approved in no language any more', () => {
    expect(templateGone(form({ template_name: 'deleted' }), rows)).toBe(true)
    expect(templateGone(form({ template_name: 'order_en' }), rows)).toBe(false)
    expect(templateGone(form({ template_name: null }), rows)).toBe(false)
  })
})

describe('delivery messages', () => {
  const off = { enabled: false, template: 'reminder' }
  const f = { language: 'en', updates: { delivered: { enabled: true, template: 'reminder' }, returned: off, in_transit: { enabled: true, template: 'both' }, picked_up: { enabled: true, template: '' } }, rescue: { enabled: true, template: 'reminder' }, review: { enabled: true, template: 'reminder' } }
  it('names only the ones that are on, chosen and not approved in the language', () => {
    expect(updatesOutOfLanguage(f, rows)).toEqual(['delivered', 'rescue', 'review'])
    expect(updatesOutOfLanguage(f, rows, false)).toEqual(['delivered', 'review'])
    expect(updatesOutOfLanguage({ ...f, language: 'ar' }, rows)).toEqual([])
  })
  it('only what this edit left wrong stops the save', () => {
    expect(changedOutOfLanguage({ ...f, review: { enabled: true, template: 'both' } }, f, rows)).toEqual([])
    expect(changedOutOfLanguage(f, { ...f, rescue: { enabled: false, template: 'reminder' } }, rows)).toEqual(['rescue'])
    expect(changedOutOfLanguage(f, { ...f, language: 'ar' }, rows)).toEqual(['delivered', 'rescue', 'review'])
  })
})

describe('a template the API refused', () => {
  const problem = (extra: object, code = 'template-language-not-approved') => new ApiError({ status: 422, code, extra: extra as Record<string, unknown> })
  it('is read by its field, and a broken answer names nothing', () => {
    expect(refusedTemplates(problem({ templates: [{ field: 'rescue.template_name', name: 'reminder', language: 'en', approved_languages: ['ar'] }] }))).toEqual([{ field: 'rescue.template_name', name: 'reminder', language: 'en', approved: ['ar'] }])
    expect(refusedTemplates(problem({ templates: 'x' }))).toEqual([])
    expect(refusedTemplates(problem({ templates: [{ field: 'a' }] }, 'validation-failed'))).toEqual([])
    expect(refusedTemplates(new Error('offline'))).toEqual([])
  })
})
