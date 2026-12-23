import { describe, expect, it } from 'vitest'
import { checkEmail, checkName, checkNewPassword, errorCount, focusFirstInvalid, PASSWORD_RULES, passwordRules, serverFieldKey } from '../../app/utils/forms'
import { safeNext } from '../../app/utils/nav'
import { initials, tint } from '../../layers/ui/utils/avatar'

describe('safeNext (no open redirects after sign-in)', () => {
  it.each([
    ['/inbox', '/inbox'],
    ['/orders?status=new#top', '/orders?status=new#top'],
    ['https://evil.example', '/'],
    ['//evil.example/x', '/'],
    ['/\\evil.example', '/'],
    ['javascript:alert(1)', '/'],
    ['/sign-in?next=/x', '/'],
    ['/reset-password', '/'],
    [undefined, '/'],
    [['/a', '/b'], '/'],
    ['/a\nb', '/'],
  ])('%j → %s', (input, out) => expect(safeNext(input)).toBe(out))
})

describe('form checks mirror the API rules', () => {
  it('passwords: 10+ characters with letters and numbers (Arabic letters count)', () => {
    expect(checkNewPassword('')).toBe('required')
    expect(checkNewPassword('abc12')).toBe('passwordShort')
    expect(checkNewPassword('abcdefghijk')).toBe('passwordWeak')
    expect(checkNewPassword('1234567890')).toBe('passwordWeak')
    expect(checkNewPassword('secret-pass-123')).toBeNull()
    expect(checkNewPassword('كلمةسر123456')).toBeNull()
  })

  it('emails and names', () => {
    expect(checkEmail(' mona@example.com ')).toBeNull()
    expect(checkEmail('mona@')).toBe('email')
    expect(checkName('   ')).toBe('required')
    expect(checkName('x'.repeat(121))).toBe('tooLong')
  })

  it('maps the API English messages to our copy', () => {
    expect(serverFieldKey('The email has already been taken.')).toBe('forms.emailTaken')
    expect(serverFieldKey('The password field must be at least 10 characters.')).toBe('forms.passwordShort')
    expect(serverFieldKey('Something new')).toBe('forms.invalid')
    expect(serverFieldKey(undefined)).toBeNull()
  })
})

describe('avatars', () => {
  it('initials work for English and Arabic names', () => {
    expect(initials('Mona Adel')).toBe('MA')
    expect(initials('منى عادل')).toBe('من'.slice(0, 1) + 'ع')
    expect(initials('  ')).toBe('?')
  })

  it('one letter for a person, the first letter or digit whatever comes before it', () => {
    expect(initials('Mona Adel', 1)).toBe('M')
    expect(initials('منى عادل', 1)).toBe('م')
    expect(initials('هنا مصطفى', 1)).toBe('هـ')
    expect(initials('(نادين)', 1)).toBe('ن')
    expect(initials('Nadine (you)')).toBe('NY')
    expect(initials('Nadine (!)')).toBe('N')
    expect(initials('+20 100 000 0000', 1)).toBe('2')
    expect(initials('🎁 gifts', 1)).toBe('G')
    expect(initials('...')).toBe('?')
  })

  it('the same id always gets the same tint', () => {
    expect(tint('abc')).toBe(tint('abc'))
  })
})

describe('the live password checklist', () => {
  it('ticks each rule on its own', () => {
    expect(passwordRules('')).toEqual({ length: false, letter: false, number: false })
    expect(passwordRules('abc')).toEqual({ length: false, letter: true, number: false })
    expect(passwordRules('1234567890')).toEqual({ length: true, letter: false, number: true })
    expect(passwordRules('كلمةسرطويلة1')).toEqual({ length: true, letter: true, number: true })
  })

  it('agrees with the submit check: all rules met means no error, and the other way round', () => {
    for (const v of ['', 'short1', 'onlyletterslong', '12345678901', 'longenough1', 'كلمةسرطويلة1']) {
      const all = PASSWORD_RULES.every((r) => passwordRules(v)[r])
      expect(checkNewPassword(v) === null).toBe(all)
    }
  })
})

describe('the error summary', () => {
  it('counts the fields with a message', () => {
    expect(errorCount({ name: 'x', email: undefined, password: '' })).toBe(1)
    expect(errorCount({})).toBe(0)
  })

  it('focuses the first invalid field, and says when there is none', () => {
    const focused: string[] = []
    const field = (name: string) => ({ focus: () => focused.push(name) })
    const form = (first: ReturnType<typeof field> | null) => ({ querySelector: (sel: string) => (sel === '[aria-invalid="true"]' ? first : null) }) as unknown as ParentNode
    expect(focusFirstInvalid(form(field('email')))).toBe(true)
    expect(focused).toEqual(['email'])
    expect(focusFirstInvalid(form(null))).toBe(false)
  })
})
