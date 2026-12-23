/** Helpers for two-step sign-in (#36): the QR code, and the recovery codes as a file to keep. */
import { renderSVG } from 'uqr'
import { toWesternDigits } from '../../layers/ui/utils/format'

/**
 * The otpauth:// link as an SVG QR code, drawn in the browser (the secret never goes to a QR service). Hidden from
 * screen readers: the element around it carries the label.
 */
export function qrSvg(otpauthUrl: string): string {
  return renderSVG(otpauthUrl, { border: 1, ecc: 'M' }).replace('<svg ', '<svg aria-hidden="true" focusable="false" ')
}

/** Groups a base32 secret in fours, for typing into an app by hand. */
export function groupSecret(secret: string): string {
  return secret.replace(/(.{4})(?=.)/g, '$1 ')
}

/** The recovery codes as a text file to save or print. */
export function recoveryCodesFile(codes: string[], email: string, date: Date): string {
  return [
    'Trik · recovery codes / رموز الاسترداد',
    `${email} · ${date.toISOString().slice(0, 10)}`,
    '',
    'Each code works once, when you can\'t use your authenticator app.',
    'كل رمز بيشتغل مرة واحدة، لما ما تقدرش تستخدم تطبيق المصادقة.',
    '',
    ...codes,
    '',
  ].join('\n')
}

/** What someone typed as a code: 6 digits (spaces dropped), or a recovery code as typed. */
export function cleanCode(input: string): string {
  const digits = input.replace(/\s+/g, '')
  return /^\d{6}$/.test(digits) ? digits : input.trim()
}

export const CODE_LENGTH = 6

/** The digits of a code as typed or pasted ("391 204", "٣٩١٢٠٤"), six at most. */
export function codeDigits(input: string): string {
  return toWesternDigits(input).replace(/\D/g, '').slice(0, CODE_LENGTH)
}
