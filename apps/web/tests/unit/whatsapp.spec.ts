import { describe, expect, it } from 'vitest'
import { CONFIRMATION_PRESET, TEMPLATE_NAME, bodyVariables, templateBody, templatePayload, templateTone } from '../../layers/settings/utils/whatsapp'

describe('bodyVariables', () => {
  it('counts {{1}}…{{n}} and catches gaps and variables at the edges', () => {
    expect(bodyVariables('Hi {{1}}, order {{2}} is ready.')).toEqual({ count: 2, error: null })
    expect(bodyVariables('Hi {{1}} and {{1}} again.')).toEqual({ count: 1, error: null })
    expect(bodyVariables('No variables.')).toEqual({ count: 0, error: null })
    expect(bodyVariables('Hi {{1}}, order {{3}}.').error).toBe('gap')
    expect(bodyVariables('Hi {{2}}.').error).toBe('gap')
    expect(bodyVariables('{{1}} is ready.').error).toBe('edge')
    expect(bodyVariables('Ready for {{1}}').error).toBe('edge')
  })
})

describe('templatePayload', () => {
  it('builds Meta components: body with examples, footer, quick replies', () => {
    const p = templatePayload({ ...CONFIRMATION_PRESET.ar, language: 'ar', category: 'utility', footer: 'تريك' })
    expect(p.name).toBe('order_confirmation_ar')
    expect(p.components[0]).toEqual({
      type: 'BODY',
      text: CONFIRMATION_PRESET.ar.body,
      example: { body_text: [['منى', '1048', '950 ج.م']] },
    })
    expect(p.components[1]).toEqual({ type: 'FOOTER', text: 'تريك' })
    expect(p.components[2]).toEqual({
      type: 'BUTTONS',
      buttons: [
        { type: 'QUICK_REPLY', text: 'تأكيد' },
        { type: 'QUICK_REPLY', text: 'تعديل' },
        { type: 'QUICK_REPLY', text: 'إلغاء' },
      ],
    })
  })

  it('leaves out what is empty', () => {
    const p = templatePayload({ name: 'hello', language: 'en', category: 'utility', body: 'Hello there.', footer: ' ', buttons: ['', ' '], examples: [] })
    expect(p.components).toEqual([{ type: 'BODY', text: 'Hello there.' }])
  })
})

describe('the confirmation preset', () => {
  it('matches what the confirmation engine sends: 3 variables, Confirm · Change · Cancel', () => {
    for (const lang of ['ar', 'en'] as const) {
      const preset = CONFIRMATION_PRESET[lang]
      expect(bodyVariables(preset.body)).toEqual({ count: 3, error: null })
      expect(preset.buttons).toHaveLength(3)
      expect(preset.examples).toHaveLength(3)
      expect(TEMPLATE_NAME.test(preset.name)).toBe(true)
    }
  })
})

describe('template list helpers', () => {
  it('reads the body and picks a tone', () => {
    expect(templateBody([{ type: 'HEADER' }, { type: 'body', text: 'Hi {{1}}' }])).toBe('Hi {{1}}')
    expect(templateBody(undefined)).toBe('')
    expect(templateTone('APPROVED')).toBe('success')
    expect(templateTone('pending')).toBe('warning')
    expect(templateTone('REJECTED')).toBe('danger')
    expect(templateTone('whatever')).toBe('neutral')
  })
})
