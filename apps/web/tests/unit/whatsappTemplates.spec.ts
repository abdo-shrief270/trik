import { describe, expect, it } from 'vitest'
import {
  LIMITS,
  checkTemplate,
  defaultDialect,
  draftFromLibrary,
  draftFromTemplate,
  emptyButton,
  emptyDraft,
  filterLibrary,
  fitExamples,
  isLocked,
  issueFor,
  nextVariable,
  previewParts,
  previewTemplate,
  problemsFrom,
  statusKey,
  suggestionText,
  templateRequest,
  templateStatusTone,
  variableCount,
  type EditorDraft,
  type LibraryTemplate,
  type ManagedTemplate,
} from '../../layers/settings/utils/whatsappTemplates'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

const good = (over: Partial<EditorDraft> = {}): EditorDraft => ({
  ...emptyDraft('num-1', 'ar'),
  name: 'order_confirmation_ar',
  body: 'أهلاً {{1}} 👋 طلبك رقم {{2}} وصلنا، والمطلوب عند الاستلام {{3}}. تأكد الطلب؟',
  examples: ['منى', '1048', '950 ج.م'],
  buttons: ['تأكيد', 'تعديل', 'إلغاء'].map((text) => ({ ...emptyButton(), text })),
  ...over,
})
const codes = (d: EditorDraft) => checkTemplate(d).errors.map((e) => e.code)
const warnings = (d: EditorDraft) => checkTemplate(d).warnings.map((e) => e.code)

describe('checkTemplate (the API\'s TemplateReview rules, in the browser)', () => {
  it('passes the order confirmation', () => {
    expect(checkTemplate(good())).toEqual({ errors: [], warnings: [] })
  })

  it('needs a number, a valid name and a message', () => {
    expect(codes(good({ number_id: '' }))).toEqual(['number-missing'])
    expect(codes(good({ name: 'Order Confirmation' }))).toEqual(['name-invalid'])
    expect(codes(good({ name: 'تأكيد' }))).toEqual(['name-invalid'])
    expect(codes(good({ body: '  ', examples: [] }))).toEqual(['body-missing'])
    expect(codes(good({ body: 'x'.repeat(LIMITS.body + 1), examples: [] }))).toEqual(['body-too-long'])
    // an emoji is one character, as the API counts it
    expect(codes(good({ body: '👋'.repeat(LIMITS.body), examples: [] }))).toEqual([])
  })

  it('wants the values numbered in order, away from the edges, each with an example', () => {
    expect(codes(good({ body: 'Hi {{1}}, order {{3}} is here.', examples: ['a', 'b'] }))).toContain('variables-not-sequential')
    expect(codes(good({ body: 'Hi {{2}}, welcome to the store.', examples: ['a'] }))).toContain('variables-not-sequential')
    expect(codes(good({ body: '{{1}} your order is ready to ship.', examples: ['a'] }))).toEqual(['variable-at-edge'])
    expect(codes(good({ body: 'Your order is ready, {{1}}.', examples: ['a'] }))).toEqual(['variable-at-edge'])
    expect(codes(good({ body: 'طلبك جاهز يا {{1}}؟', examples: ['a'] }))).toEqual(['variable-at-edge'])
    expect(codes(good({ examples: ['منى', '', '950'] }))).toEqual(['examples-missing'])
    expect(codes(good({ examples: ['منى'] }))).toEqual(['examples-missing'])
    // the same value twice needs one example
    expect(codes(good({ body: 'Hi {{1}}, yes {{1}}, your order is on the way.', examples: ['Mona'] }))).toEqual([])
  })

  it('warns when the message is mostly values', () => {
    expect(warnings(good({ body: 'Hi {{1}} {{2}} ok.', examples: ['a', 'b'] }))).toEqual(['too-many-variables'])
  })

  it('checks the header', () => {
    expect(codes(good({ headerFormat: 'text', headerText: '' }))).toEqual(['header-text-invalid'])
    expect(codes(good({ headerFormat: 'text', headerText: 'x'.repeat(61) }))).toEqual(['header-text-invalid'])
    expect(codes(good({ headerFormat: 'text', headerText: 'Order {{1}} and {{2}}' }))).toEqual(['header-variables'])
    expect(codes(good({ headerFormat: 'text', headerText: 'Order {{2}}' }))).toEqual(['header-variables'])
    expect(codes(good({ headerFormat: 'text', headerText: 'Order {{1}}' }))).toEqual(['examples-missing'])
    expect(codes(good({ headerFormat: 'text', headerText: 'Order {{1}}', headerExample: '1048' }))).toEqual([])
    expect(warnings(good({ headerFormat: 'image' }))).toEqual(['header-sample-missing'])
    expect(checkTemplate(good({ headerFormat: 'image', headerExample: 'https://example.test/a.jpg' }))).toEqual({ errors: [], warnings: [] })
  })

  it('checks the footer', () => {
    expect(codes(good({ footer: 'x'.repeat(61) }))).toEqual(['footer-invalid'])
    expect(codes(good({ footer: 'Order {{1}}' }))).toEqual(['footer-invalid'])
    expect(codes(good({ footer: 'Trik' }))).toEqual([])
  })

  it('checks the buttons: text, https links only, phone numbers, how many', () => {
    const url = (u: string, example = '') => good({ buttons: [{ ...emptyButton('url'), text: 'Track', url: u, example }] })
    expect(codes(url('https://shop.example.test/track'))).toEqual([])
    expect(codes(url('http://shop.example.test/track'))).toEqual(['button-url-invalid'])
    expect(codes(url('javascript:alert(1)'))).toEqual(['button-url-invalid'])
    expect(codes(url('shop.example.test'))).toEqual(['button-url-invalid'])
    expect(codes(url('https://shop.example.test/t/{{1}}'))).toEqual(['examples-missing'])
    expect(codes(url('https://shop.example.test/t/{{1}}', 'abc'))).toEqual([])
    const phone = (p: string) => good({ buttons: [{ ...emptyButton('phone_number'), text: 'Call', phone_number: p }] })
    expect(codes(phone('+201012345678'))).toEqual([])
    expect(codes(phone('0101 234'))).toEqual(['button-phone-invalid'])
    expect(codes(good({ buttons: [{ ...emptyButton(), text: '' }] }))).toEqual(['button-invalid'])
    expect(codes(good({ buttons: [{ ...emptyButton(), text: 'x'.repeat(26) }] }))).toEqual(['button-invalid'])
    expect(codes(good({ buttons: Array.from({ length: 11 }, () => ({ ...emptyButton(), text: 'ok' })) }))).toEqual(['too-many-buttons'])
    expect(codes(good({ buttons: Array.from({ length: 3 }, () => ({ ...emptyButton('url'), text: 'Go', url: 'https://a.example.test/x' })) }))).toEqual(['too-many-buttons'])
    expect(codes(good({ buttons: Array.from({ length: 2 }, () => ({ ...emptyButton('phone_number'), text: 'Call', phone_number: '+201012345678' })) }))).toEqual(['too-many-buttons'])
  })

  it('warns when a marketing template has no way to stop', () => {
    expect(warnings(good({ category: 'marketing' }))).toEqual(['marketing-opt-out-missing'])
    expect(warnings(good({ category: 'marketing', footer: 'ابعت إيقاف عشان نوقف الرسايل' }))).toEqual([])
    expect(warnings(good({ category: 'marketing', buttons: [{ ...emptyButton(), text: 'Stop' }] }))).toEqual([])
  })

  it('finds a field\'s issue, and reads the API\'s problems', () => {
    const { errors } = checkTemplate(good({ buttons: [{ ...emptyButton(), text: 'ok' }, { ...emptyButton('url'), text: 'Go', url: 'ftp://x' }] }))
    expect(issueFor(errors, 'buttons.1')?.code).toBe('button-url-invalid')
    expect(issueFor(errors, 'buttons.0')).toBeUndefined()
    expect(problemsFrom({ problems: { errors: [{ code: 'variable-at-edge', field: 'body' }, 'junk'], warnings: [{ code: 'too-many-variables' }] } })).toEqual({
      errors: [{ code: 'variable-at-edge', field: 'body' }], warnings: [{ code: 'too-many-variables', field: '' }],
    })
    expect(problemsFrom(undefined)).toEqual({ errors: [], warnings: [] })
  })

  it('has Arabic and English copy for every issue it can raise', () => {
    const all = ['number-missing', 'name-invalid', 'body-missing', 'body-too-long', 'variables-not-sequential', 'variable-at-edge', 'examples-missing', 'too-many-variables', 'header-format-invalid', 'header-text-invalid', 'header-variables', 'header-sample-missing', 'footer-invalid', 'too-many-buttons', 'button-invalid', 'button-url-invalid', 'button-phone-invalid', 'marketing-opt-out-missing', 'other']
    for (const locale of [ar, en]) for (const code of all) expect((locale.whatsapp.manager.issues as Record<string, string>)[code], code).toBeTruthy()
  })
})

describe('the editor draft', () => {
  it('keeps one example per value as the message changes', () => {
    expect(variableCount('Hi {{1}}, order {{2}} and {{1}} again.')).toBe(2)
    expect(fitExamples(['a', 'b', 'c'], 2)).toEqual(['a', 'b'])
    expect(fitExamples(['a'], 3)).toEqual(['a', '', ''])
    expect(nextVariable('Hi {{1}} and {{2}}.')).toBe('{{3}}')
    expect(nextVariable('')).toBe('{{1}}')
  })

  it('builds the request the API takes', () => {
    const req = templateRequest(good({ footer: ' Trik ', headerFormat: 'text', headerText: 'Order {{1}}', headerExample: '1048', buttons: [{ ...emptyButton('url'), text: ' Track ', url: 'https://a.example.test/{{1}}', example: 'x1' }, { ...emptyButton('phone_number'), text: 'Call', phone_number: '+201012345678' }] }), true)
    expect(req).toMatchObject({
      number_id: 'num-1', name: 'order_confirmation_ar', language: 'ar', category: 'utility', submit: true, footer: 'Trik',
      header: { format: 'text', text: 'Order {{1}}', example: '1048' },
      examples: ['منى', '1048', '950 ج.م'],
      buttons: [{ type: 'url', text: 'Track', url: 'https://a.example.test/{{1}}', example: 'x1' }, { type: 'phone_number', text: 'Call', phone_number: '+201012345678' }],
    })
    expect(templateRequest(good(), false)).toMatchObject({ header: null, footer: null, submit: false, buttons: [{ type: 'quick_reply', text: 'تأكيد' }, { type: 'quick_reply', text: 'تعديل' }, { type: 'quick_reply', text: 'إلغاء' }] })
    expect(templateRequest(good({ headerFormat: 'image', headerExample: '' }), false).header).toEqual({ format: 'image', example: null })
  })

  it('opens a stored template and a library entry', () => {
    const stored = { id: 't1', number_id: 'num-1', name: 'x_ar', language: 'ar', category: 'marketing', status: 'rejected', header: { format: 'text', text: 'Hi', example: null }, body: 'Body {{1}} here.', examples: ['a'], footer: null, buttons: [{ type: 'url', text: 'Go', url: 'https://a.example.test' }] } as ManagedTemplate
    expect(draftFromTemplate(stored)).toMatchObject({ headerFormat: 'text', headerText: 'Hi', headerExample: '', footer: '', category: 'marketing', buttons: [{ type: 'url', text: 'Go', url: 'https://a.example.test', phone_number: '', example: '' }] })
    const entry: LibraryTemplate = { key: 'order_confirmation.en', use_case: 'confirmation', dialect: 'en', name: 'order_confirmation_en', language: 'en', category: 'utility', variables: ['customer_name'], body: 'Hi {{1}}, shall we confirm it?', examples: ['Mona'], buttons: ['Confirm', 'Cancel'] }
    const draft = draftFromLibrary(entry, 'num-1')
    expect(draft).toMatchObject({ number_id: 'num-1', name: 'order_confirmation_en', language: 'en', examples: ['Mona'] })
    expect(draft.buttons.map((b) => [b.type, b.text])).toEqual([['quick_reply', 'Confirm'], ['quick_reply', 'Cancel']])
    expect(checkTemplate(draft).errors).toEqual([])
  })
})

describe('the preview bubble', () => {
  it('shows each value as its example, and marks the ones without', () => {
    expect(previewParts('Hi {{1}}, order {{2}}.', ['Mona'])).toEqual([
      { text: 'Hi ', variable: false, filled: false },
      { text: 'Mona', variable: true, filled: true },
      { text: ', order ', variable: false, filled: false },
      { text: '{{2}}', variable: true, filled: false },
      { text: '.', variable: false, filled: false },
    ])
    expect(previewParts('', [])).toEqual([])
  })

  it('reads right to left for Arabic whatever the app language, left to right for English', () => {
    expect(previewTemplate(good()).dir).toBe('rtl')
    expect(previewTemplate(good({ language: 'en_US' })).dir).toBe('ltr')
    expect(previewTemplate(good({ language: 'en' })).dir).toBe('ltr')
  })

  it('carries the header, footer and named buttons', () => {
    const p = previewTemplate(good({ headerFormat: 'text', headerText: 'Order {{1}}', headerExample: '1048', footer: ' Trik ', buttons: [{ ...emptyButton(), text: 'ok' }, { ...emptyButton('url'), text: '', url: '' }] }))
    expect(p.header).toEqual({ format: 'text', parts: [{ text: 'Order ', variable: false, filled: false }, { text: '1048', variable: true, filled: true }] })
    expect(p.footer).toBe('Trik')
    expect(p.buttons).toEqual([{ type: 'quick_reply', text: 'ok' }])
    expect(previewTemplate(good({ headerFormat: 'video' })).header).toEqual({ format: 'video', parts: [] })
    expect(previewTemplate(good()).header).toBeNull()
  })
})

describe('the list and the library', () => {
  it('gives each status a chip (approved is success, never lime)', () => {
    expect(['draft', 'pending', 'approved', 'rejected', 'paused', 'disabled', 'flagged', 'in_appeal', 'new'].map(templateStatusTone)).toEqual(['neutral', 'info', 'success', 'danger', 'warning', 'danger', 'warning', 'info', 'neutral'])
    expect(statusKey('approved')).toBe('approved')
    expect(statusKey('something_new')).toBe('unknown')
    expect(isLocked({ status: 'pending' })).toBe(true)
    expect(isLocked({ status: 'flagged' })).toBe(true) // the API answers 409 to any change of it
    expect(isLocked({ status: 'rejected' })).toBe(false)
    for (const locale of [ar, en]) for (const s of ['draft', 'pending', 'approved', 'rejected', 'paused', 'disabled', 'flagged', 'in_appeal', 'unknown']) expect((locale.whatsapp.manager.status as Record<string, string>)[s]).toBeTruthy()
  })

  it('shows the suggested fix in the reader\'s language', () => {
    const t = { rejection: { reason: 'INCORRECT_CATEGORY', suggestion: { code: 'change-category', en: 'Change the category.', ar: 'غيّر التصنيف.' } } }
    expect(suggestionText(t, 'ar')).toBe('غيّر التصنيف.')
    expect(suggestionText(t, 'en')).toBe('Change the category.')
    expect(suggestionText({ rejection: null }, 'en')).toBe('')
  })

  it('filters the library by use and dialect', () => {
    const lib = [
      { key: 'a.ar_eg', use_case: 'confirmation', dialect: 'ar_eg' }, { key: 'a.en', use_case: 'confirmation', dialect: 'en' },
      { key: 'b.ar_eg', use_case: 'shipping_update', dialect: 'ar_eg' }, { key: 'b.ar_gulf', use_case: 'shipping_update', dialect: 'ar_gulf' },
    ] as LibraryTemplate[]
    expect(filterLibrary(lib, null, 'ar_eg').map((t) => t.key)).toEqual(['a.ar_eg', 'b.ar_eg'])
    expect(filterLibrary(lib, 'shipping_update', 'ar_gulf').map((t) => t.key)).toEqual(['b.ar_gulf'])
    expect(filterLibrary(lib, 'reorder', 'en')).toEqual([])
    expect(defaultDialect('ar')).toBe('ar_eg')
    expect(defaultDialect('en')).toBe('en')
  })
})
