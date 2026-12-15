/**
 * Pure logic of Settings › Chat links (#139, #243): the link form and what it sends, the QR code, and the website
 * button's preview and snippet. Tested in tests/unit/chatLinks.spec.ts.
 */
import { renderSVG } from 'uqr'

export const CHAT_LINK_SOURCES = ['instagram', 'facebook', 'tiktok', 'website', 'google', 'print', 'other'] as const
export type ChatLinkSource = (typeof CHAT_LINK_SOURCES)[number]

export const MESSAGE_MAX = 500
export const NAME_MAX = 80
export const GREETING_MAX = 120

export interface ChatLinkForm {
  name: string
  numberId: string
  messageAr: string
  messageEn: string
  source: ChatLinkSource | ''
  utmSource: string
  utmMedium: string
  utmCampaign: string
  active: boolean
}
export type ChatLinkErrors = Partial<Record<'name' | 'message' | 'messageAr' | 'messageEn', 'required' | 'tooLong'>>

interface LinkLike {
  name?: string
  number_id?: string
  message?: { ar?: string | null; en?: string | null }
  source?: string | null
  utm?: { source?: string | null; medium?: string | null; campaign?: string | null }
  active?: boolean
}

export function chatLinkForm(link: LinkLike | null, defaultNumber = ''): ChatLinkForm {
  return {
    name: link?.name ?? '',
    numberId: link?.number_id ?? defaultNumber,
    messageAr: link?.message?.ar ?? '',
    messageEn: link?.message?.en ?? '',
    source: (CHAT_LINK_SOURCES as readonly string[]).includes(link?.source ?? '') ? (link!.source as ChatLinkSource) : '',
    utmSource: link?.utm?.source ?? '',
    utmMedium: link?.utm?.medium ?? '',
    utmCampaign: link?.utm?.campaign ?? '',
    active: link?.active ?? true,
  }
}

/** Code points, as the API counts them (an emoji is one). */
const length = (s: string) => [...s].length

export function validateChatLinkForm(f: ChatLinkForm): ChatLinkErrors {
  const e: ChatLinkErrors = {}
  if (!f.name.trim()) e.name = 'required'
  else if (length(f.name.trim()) > NAME_MAX) e.name = 'tooLong'
  if (!f.messageAr.trim() && !f.messageEn.trim()) e.message = 'required'
  if (length(f.messageAr.trim()) > MESSAGE_MAX) e.messageAr = 'tooLong'
  if (length(f.messageEn.trim()) > MESSAGE_MAX) e.messageEn = 'tooLong'
  return e
}

const orNull = (s: string) => (s.trim() ? s.trim() : null)

export function chatLinkBody(f: ChatLinkForm) {
  return {
    name: f.name.trim(),
    // none chosen (the member can't list numbers, or there is one): the API takes the workspace's first number
    ...(f.numberId ? { number_id: f.numberId } : {}),
    message: { ar: orNull(f.messageAr), en: orNull(f.messageEn) },
    source: f.source || null,
    utm: { source: orNull(f.utmSource), medium: orNull(f.utmMedium), campaign: orNull(f.utmCampaign) },
    active: f.active,
  }
}

/** The message the customer will send: theirs, then the link's reference (how Trik knows where they came from). */
export function messageWithRef(message: string, code: string): string {
  const m = message.trim()
  return `${m ? `${m}\n\n` : ''}ref: ${code}`
}

/** The link's QR code as SVG, drawn in the browser. Dark on white whatever the theme: scanners need the contrast. */
export function linkQrSvg(url: string): string {
  return renderSVG(url, { border: 2, ecc: 'M', pixelSize: 10, whiteColor: '#FFFFFF', blackColor: '#000000' })
    .replace('<svg ', '<svg aria-hidden="true" focusable="false" ')
}

/** A file name for a link's QR code: its name in Latin letters and digits, else its code. */
export function qrFileName(name: string, code: string, ext: 'svg' | 'png'): string {
  const slug = name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 40)
  return `trik-qr-${slug || code}.${ext}`
}

// ---------------------------------------------------------------- the website button

export const BUTTON_COLOURS = { green: ['#25D366', '#FFFFFF'], dark: ['#111827', '#FFFFFF'], light: ['#FFFFFF', '#128C7E'] } as const
export type ButtonColour = keyof typeof BUTTON_COLOURS
export type ButtonPosition = 'right' | 'left'
export type ButtonLanguage = 'auto' | 'ar' | 'en'

export interface ButtonForm {
  enabled: boolean
  chatLinkId: string
  position: ButtonPosition
  colour: ButtonColour
  greetingAr: string
  greetingEn: string
  language: ButtonLanguage
}

interface ButtonLike {
  enabled?: boolean
  chat_link_id?: string | null
  position?: string
  colour?: string
  greeting?: { ar?: string | null; en?: string | null }
  language?: string
  configured?: boolean
}

export function buttonForm(b: ButtonLike | null): ButtonForm {
  return {
    enabled: b?.configured ? !!b.enabled : true,
    chatLinkId: b?.chat_link_id ?? '',
    position: b?.position === 'left' ? 'left' : 'right',
    colour: b?.colour === 'dark' || b?.colour === 'light' ? b.colour : 'green',
    greetingAr: b?.greeting?.ar ?? '',
    greetingEn: b?.greeting?.en ?? '',
    language: b?.language === 'ar' || b?.language === 'en' ? b.language : 'auto',
  }
}

export function buttonBody(f: ButtonForm) {
  return {
    enabled: f.enabled,
    chat_link_id: f.chatLinkId,
    position: f.position,
    colour: f.colour,
    greeting: { ar: orNull(f.greetingAr), en: orNull(f.greetingEn) },
    language: f.language,
  }
}

export function buttonErrors(f: ButtonForm): Partial<Record<'link' | 'greetingAr' | 'greetingEn', 'required' | 'tooLong'>> {
  const e: Partial<Record<'link' | 'greetingAr' | 'greetingEn', 'required' | 'tooLong'>> = {}
  if (!f.chatLinkId) e.link = 'required'
  if (length(f.greetingAr.trim()) > GREETING_MAX) e.greetingAr = 'tooLong'
  if (length(f.greetingEn.trim()) > GREETING_MAX) e.greetingEn = 'tooLong'
  return e
}

/** What the preview shows for a page in `pageLang`, as the script decides it. */
export function buttonPreview(f: ButtonForm, pageLang: 'ar' | 'en') {
  const lang = f.language === 'auto' ? pageLang : f.language
  const other = lang === 'ar' ? f.greetingEn : f.greetingAr
  const [background, icon] = BUTTON_COLOURS[f.colour]
  return { lang, greeting: (lang === 'ar' ? f.greetingAr : f.greetingEn).trim() || other.trim(), background, icon, side: f.position }
}
