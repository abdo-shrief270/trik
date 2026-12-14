/** Client-side checks that mirror the API's rules (Identity RegisterRequest / reset), for instant feedback. */
const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/

export type FieldError = 'required' | 'email' | 'passwordShort' | 'passwordWeak' | 'passwordMismatch' | 'tooLong'

export function checkEmail(v: string): FieldError | null {
  if (!v.trim()) return 'required'
  return EMAIL.test(v.trim()) ? null : 'email'
}

export const PASSWORD_RULES = ['length', 'letter', 'number'] as const
export type PasswordRule = (typeof PASSWORD_RULES)[number]

/** The API's rule, one part at a time (for the live checklist): at least 10 characters, a letter, a number. */
export function passwordRules(v: string): Record<PasswordRule, boolean> {
  return { length: v.length >= 10, letter: /\p{L}/u.test(v), number: /\d/.test(v) }
}

/** The API's rule: at least 10 characters, with letters and numbers. */
export function checkNewPassword(v: string): FieldError | null {
  if (!v) return 'required'
  const met = passwordRules(v)
  if (!met.length) return 'passwordShort'
  return met.letter && met.number ? null : 'passwordWeak'
}

/** How many fields have an error: the number the form's summary names. */
export function errorCount(errors: Record<string, string | undefined>): number {
  return Object.values(errors).filter(Boolean).length
}

/**
 * Put the keyboard on the first field marked invalid (call it after `await nextTick()`). The screen reader then
 * reads that field with its error, so the error is announced once, where it can be fixed.
 */
export function focusFirstInvalid(root: ParentNode = document): boolean {
  const field = root.querySelector<HTMLElement>('[aria-invalid="true"]')
  field?.focus()
  return !!field
}

export function checkName(v: string, max = 120): FieldError | null {
  if (!v.trim()) return 'required'
  return v.trim().length > max ? 'tooLong' : null
}

/**
 * The message for a field after a 422: our own copy for the server messages we recognise (they are English),
 * so Arabic users read Arabic. Unknown ones fall back to a generic "check this field".
 */
export function serverFieldKey(message: string | undefined): string | null {
  if (!message) return null
  if (/already been taken/i.test(message)) return 'forms.emailTaken'
  if (/confirmation does not match/i.test(message)) return 'forms.passwordMismatch'
  if (/at least \d+ characters/i.test(message)) return 'forms.passwordShort'
  if (/must contain at least one (letter|number)/i.test(message)) return 'forms.passwordWeak'
  if (/valid email/i.test(message)) return 'forms.email'
  if (/is required/i.test(message)) return 'forms.required'
  return 'forms.invalid'
}
