import { describe, expect, it } from 'vitest'
import { buttonBody, buttonErrors, buttonForm, buttonPreview, chatLinkBody, chatLinkForm, linkQrSvg, messageWithRef, qrFileName, validateChatLinkForm } from '../../layers/settings/utils/chatLinks'

describe('the chat link form', () => {
  it('starts empty with the first number, and reads a saved link', () => {
    expect(chatLinkForm(null, 'n1')).toMatchObject({ name: '', numberId: 'n1', source: '', active: true })
    const f = chatLinkForm({ name: 'Bio', number_id: 'n2', message: { ar: 'أهلا', en: null }, source: 'instagram', utm: { source: 'ig', medium: null, campaign: null }, active: false }, 'n1')
    expect(f).toMatchObject({ name: 'Bio', numberId: 'n2', messageAr: 'أهلا', messageEn: '', source: 'instagram', utmSource: 'ig', active: false })
    expect(chatLinkForm({ source: 'myspace' }).source).toBe('')
  })

  it('needs a name and a message in one language, within the limits (emoji count once)', () => {
    expect(validateChatLinkForm(chatLinkForm(null))).toEqual({ name: 'required', message: 'required' })
    const ok = { ...chatLinkForm(null), name: 'Bio', messageEn: 'Hi' }
    expect(validateChatLinkForm(ok)).toEqual({})
    expect(validateChatLinkForm({ ...ok, name: '😀'.repeat(80) })).toEqual({})
    expect(validateChatLinkForm({ ...ok, name: 'x'.repeat(81), messageAr: 'ب'.repeat(501) })).toEqual({ name: 'tooLong', messageAr: 'tooLong' })
  })

  it('sends trimmed values, nulls for empty ones, and no number when none is chosen', () => {
    const body = chatLinkBody({ ...chatLinkForm(null), name: ' Bio ', messageAr: ' أهلا ', utmMedium: ' bio ' })
    expect(body).toEqual({ name: 'Bio', message: { ar: 'أهلا', en: null }, source: null, utm: { source: null, medium: 'bio', campaign: null }, active: true })
    expect(chatLinkBody({ ...chatLinkForm(null, 'n1'), name: 'x', messageAr: 'y' })).toMatchObject({ number_id: 'n1' })
  })

  it('shows the message with its reference, as the API builds it', () => {
    expect(messageWithRef(' Hi ', 'abc')).toBe('Hi\n\nref: abc')
    expect(messageWithRef('', 'abc')).toBe('ref: abc')
  })
})

describe('the QR code', () => {
  it('is an SVG hidden from screen readers, black on white', () => {
    const svg = linkQrSvg('https://api.trik.chat/c/abcdefghjk?v=q')
    expect(svg.startsWith('<svg aria-hidden="true" focusable="false" ')).toBe(true)
    expect(svg).toContain('#000000')
    expect(svg).not.toContain('<script')
  })
  it('names the file from the link name, else its code', () => {
    expect(qrFileName('Instagram Bio!', 'abc', 'png')).toBe('trik-qr-instagram-bio.png')
    expect(qrFileName('بايو', 'abc', 'svg')).toBe('trik-qr-abc.svg')
  })
})

describe('the website button', () => {
  it('starts on, green, right, automatic; and reads a saved one', () => {
    expect(buttonForm({ configured: false, enabled: false })).toMatchObject({ enabled: true, position: 'right', colour: 'green', language: 'auto', chatLinkId: '' })
    expect(buttonForm({ configured: true, enabled: false, chat_link_id: 'l1', position: 'left', colour: 'lime', language: 'en' })).toMatchObject({ enabled: false, chatLinkId: 'l1', position: 'left', colour: 'green', language: 'en' })
  })
  it('needs a link and short greetings', () => {
    expect(buttonErrors(buttonForm(null))).toEqual({ link: 'required' })
    expect(buttonErrors({ ...buttonForm(null), chatLinkId: 'l1', greetingEn: 'x'.repeat(121) })).toEqual({ greetingEn: 'tooLong' })
  })
  it('sends nulls for empty greetings', () => {
    expect(buttonBody({ ...buttonForm(null), chatLinkId: 'l1', greetingAr: ' أهلا ' })).toEqual({ enabled: true, chat_link_id: 'l1', position: 'right', colour: 'green', greeting: { ar: 'أهلا', en: null }, language: 'auto' })
  })
  it('previews like the script: the page language when automatic, the other greeting when one is missing', () => {
    const f = { ...buttonForm(null), chatLinkId: 'l1', greetingAr: 'أهلا', colour: 'dark' as const, position: 'left' as const }
    expect(buttonPreview(f, 'en')).toEqual({ lang: 'en', greeting: 'أهلا', background: '#111827', icon: '#FFFFFF', side: 'left' })
    expect(buttonPreview({ ...f, language: 'ar', greetingEn: 'Hi' }, 'en')).toMatchObject({ lang: 'ar', greeting: 'أهلا' })
  })
})
