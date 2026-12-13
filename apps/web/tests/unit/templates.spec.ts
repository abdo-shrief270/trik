import { describe, expect, it } from 'vitest'
import { windowLeft } from '../../layers/inbox/utils/inbox'
import {
  allFilled, cleanValue, customerLanguage, fillBody, idempotencyKeeper, languageRank, pickableTemplates,
  templatePayload, templateSupport, variableCount, windowOpen,
} from '../../layers/inbox/utils/templates'

const body = (text: string) => ({ type: 'BODY', text })
const tpl = (name: string, language: string, components: Record<string, unknown>[], status = 'approved') => ({ name, language, status, category: 'utility', components })

describe('templateSupport', () => {
  it('takes text bodies with {{1}}…{{n}}, a text header, a footer and plain buttons', () => {
    const s = templateSupport(tpl('order_followup', 'ar', [
      { type: 'HEADER', format: 'TEXT', text: 'طلبك' },
      body('أهلاً {{1}}، طلبك {{2}} لسه مستني تأكيدك'),
      { type: 'FOOTER', text: 'Trik' },
      { type: 'BUTTONS', buttons: [{ type: 'QUICK_REPLY', text: 'تأكيد' }, { type: 'URL', text: 'Track', url: 'https://x.test/t' }] },
    ]))
    expect(s).toEqual({ ok: true, body: 'أهلاً {{1}}، طلبك {{2}} لسه مستني تأكيدك', count: 2, header: 'طلبك', footer: 'Trik', buttons: ['تأكيد', 'Track'] })
    // lower-case types (as some providers report them) and a body without values
    expect(templateSupport(tpl('hi', 'en', [{ type: 'body', text: 'Hello again' }]))).toMatchObject({ ok: true, count: 0 })
  })

  it('says why the rest is not supported yet', () => {
    expect(templateSupport(tpl('a', 'ar', []))).toEqual({ ok: false, reason: 'no-body' })
    expect(templateSupport(tpl('b', 'ar', [{ type: 'HEADER', format: 'IMAGE' }, body('x')]))).toEqual({ ok: false, reason: 'media-header' })
    expect(templateSupport(tpl('c', 'ar', [{ type: 'HEADER', format: 'TEXT', text: 'Hi {{1}}' }, body('x')]))).toEqual({ ok: false, reason: 'header-variables' })
    expect(templateSupport(tpl('d', 'ar', [body('Hi {{first_name}}')]))).toEqual({ ok: false, reason: 'named-variables' })
    expect(templateSupport(tpl('e', 'ar', [body('x'), { type: 'BUTTONS', buttons: [{ type: 'URL', url: 'https://x.test/{{1}}' }] }]))).toEqual({ ok: false, reason: 'button-variables' })
    expect(templateSupport(tpl('f', 'ar', [body('x'), { type: 'BUTTONS', buttons: [{ type: 'COPY_CODE' }] }]))).toEqual({ ok: false, reason: 'button-variables' })
    expect(templateSupport({ ...tpl('g', 'en', [body('Your code is {{1}}')]), category: 'authentication' })).toEqual({ ok: false, reason: 'unknown' })
    expect(templateSupport(tpl('h', 'ar', [body('x'), { type: 'CAROUSEL' }]))).toEqual({ ok: false, reason: 'unknown' })
  })

  it('counts the highest positional variable', () => {
    expect(variableCount('{{1}} and {{3}} and {{1}}')).toBe(3)
    expect(variableCount('no values')).toBe(0)
    expect(variableCount('{{ 2 }}')).toBe(2)
    expect(variableCount('{{name}}')).toBe('named')
  })
})

describe('language preference', () => {
  it('reads the customer\'s last message, then their country, then the UI', () => {
    expect(customerLanguage('فين الأوردر؟', '447700900123', 'en')).toBe('ar')
    expect(customerLanguage('where is my order?', '201012345678', 'ar')).toBe('en')
    expect(customerLanguage(null, '201012345678', 'en')).toBe('ar')
    expect(customerLanguage('👍', '966500000000', 'en')).toBe('ar')
    expect(customerLanguage(null, '447700900123', 'en')).toBe('en')
    expect(customerLanguage(null, null, 'ar')).toBe('ar')
  })

  it('ranks the exact language, then its variants, then English', () => {
    expect(languageRank('ar', 'ar')).toBe(0)
    expect(languageRank('ar_EG', 'ar')).toBe(1)
    expect(languageRank('en_US', 'ar')).toBe(2)
    expect(languageRank('fr', 'ar')).toBe(3)
  })

  it('lists approved templates only: sendable first, the customer\'s language first, then by name', () => {
    const list = [
      tpl('z_followup', 'en', [body('Hi {{1}}')]),
      tpl('b_followup', 'ar_EG', [body('أهلاً {{1}}')]),
      tpl('a_followup', 'ar', [body('أهلاً {{1}}')]),
      tpl('promo', 'ar', [{ type: 'HEADER', format: 'IMAGE' }, body('x')]),
      tpl('draft', 'ar', [body('x')], 'PENDING'),
      tpl('rejected', 'ar', [body('x')], 'rejected'),
      tpl('fr_only', 'fr', [body('Salut {{1}}')]),
      tpl('lab', 'ar', [], 'APPROVED'),
    ]
    expect(pickableTemplates(list, 'ar').map((i) => i.template.name)).toEqual(['a_followup', 'b_followup', 'z_followup', 'fr_only', 'lab', 'promo'])
    expect(pickableTemplates(list, 'en').map((i) => i.template.name).slice(0, 3)).toEqual(['z_followup', 'a_followup', 'b_followup'])
  })
})

describe('values and the send', () => {
  const t = tpl('order_followup', 'ar', [body('أهلاً {{1}}، طلبك {{2}} جاهز')])

  it('needs every value, ignoring blanks', () => {
    expect(allFilled(['منى', '1048'], 2)).toBe(true)
    expect(allFilled(['منى', '  '], 2)).toBe(false)
    expect(allFilled(['منى'], 2)).toBe(false)
    expect(allFilled([], 0)).toBe(true)
  })

  it('previews the body, keeping placeholders for what is missing', () => {
    expect(fillBody('أهلاً {{1}}، طلبك {{2}} جاهز', ['منى', ''])).toBe('أهلاً منى، طلبك {{2}} جاهز')
    expect(fillBody('Hi {{1}}, {{1}}!', ['Mona'])).toBe('Hi Mona, Mona!')
  })

  it('cleans values the way WhatsApp accepts them', () => {
    expect(cleanValue('  شارع\n9   ')).toBe('شارع 9')
    expect(cleanValue('a\t\tb')).toBe('a b')
    expect(cleanValue('a         b')).toBe('a    b')
  })

  it('builds the Cloud API components the API takes', () => {
    expect(templatePayload(t, 2, [' منى ', '1048'])).toEqual({
      name: 'order_followup',
      language: 'ar',
      components: [{ type: 'body', parameters: [{ type: 'text', text: 'منى' }, { type: 'text', text: '1048' }] }],
    })
    expect(templatePayload(tpl('hi', 'en', [body('Hello')]), 0, [])).toEqual({ name: 'hi', language: 'en', components: [] })
  })

  it('keeps one Idempotency-Key per message across retries, and a new one when the message changes', () => {
    let n = 0
    const keys = idempotencyKeeper(() => `k${++n}`)
    const a = templatePayload(t, 2, ['منى', '1048'])
    expect(keys.keyFor(a)).toBe('k1')
    expect(keys.keyFor(templatePayload(t, 2, ['منى', '1048']))).toBe('k1') // "Try again"
    expect(keys.keyFor(templatePayload(t, 2, ['منى', '1049']))).toBe('k2')
    keys.reset() // sent: the next one is a new message even with the same values
    expect(keys.keyFor(a)).toBe('k3')
  })
})

describe('the window', () => {
  const now = Date.parse('2026-12-13T10:00:00Z')

  it('flips to closed once its instant passes, even if the server still says open', () => {
    expect(windowOpen({ open: true, closes_at: '2026-12-13T10:00:30Z' }, now)).toBe(true)
    expect(windowOpen({ open: true, closes_at: '2026-12-13T10:00:30Z' }, now + 30_000)).toBe(false)
    expect(windowOpen({ open: false, closes_at: '2026-12-13T12:00:00Z' }, now)).toBe(false)
    expect(windowOpen({ open: true, closes_at: null }, now)).toBe(false)
    expect(windowOpen(null, now)).toBe(false)
  })

  it('counts down the same in Cairo and in UTC: the API sends an instant', () => {
    expect(windowLeft('2026-12-13T14:30:00+02:00', now)).toEqual(windowLeft('2026-12-13T12:30:00Z', now))
    expect(windowLeft('2026-12-13T14:30:00+02:00', now)).toEqual({ hours: 2, minutes: 30 })
  })
})
