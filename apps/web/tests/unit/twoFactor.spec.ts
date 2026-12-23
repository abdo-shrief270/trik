import { describe, expect, it } from 'vitest'
import { cleanCode, codeDigits, groupSecret, qrSvg, recoveryCodesFile } from '../../app/utils/twoFactor'

describe('two-step sign-in helpers', () => {
  it('draws the QR code as an SVG locally', () => {
    const svg = qrSvg('otpauth://totp/Trik:nour%40example.com?secret=JBSWY3DPEHPK3PXP&issuer=Trik')
    expect(svg.startsWith('<svg')).toBe(true)
    expect(svg).not.toMatch(/href|<image|url\(/) // only shapes: nothing is fetched from anywhere
  })

  it('groups the key for typing by hand', () => {
    expect(groupSecret('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP')).toBe('JBSW Y3DP EHPK 3PXP JBSW Y3DP EHPK 3PXP')
  })

  it('cleans what people type: spaced digits become a code, recovery codes stay as typed', () => {
    expect(cleanCode(' 123 456 ')).toBe('123456')
    expect(cleanCode('abcde-fghjk')).toBe('abcde-fghjk')
    expect(cleanCode(' abcde-fghjk ')).toBe('abcde-fghjk')
  })

  it('writes the recovery codes file in both languages', () => {
    const file = recoveryCodesFile(['abcde-fghjk', 'mnpqr-stuvw'], 'nour@example.com', new Date('2026-11-29T10:00:00Z'))
    expect(file).toContain('nour@example.com · 2026-11-29')
    expect(file).toContain('abcde-fghjk\nmnpqr-stuvw')
    expect(file).toContain('رموز الاسترداد')
  })

  it('keeps the digits of what is typed or pasted in the code boxes, six at most', () => {
    expect(codeDigits('391 204')).toBe('391204')
    expect(codeDigits('٣٩١٢٠٤')).toBe('391204')
    expect(codeDigits('code: 39-12-04-77')).toBe('391204')
    expect(codeDigits('abc')).toBe('')
  })
})
