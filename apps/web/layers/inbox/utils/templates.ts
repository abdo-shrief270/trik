/**
 * Sending an approved template once the 24-hour window has closed (tested in tests/unit/templates.spec.ts).
 * Templates come from GET /whatsapp/numbers/{number}/templates in Meta's shape (BODY, HEADER, FOOTER, BUTTONS);
 * the send is POST /inbox/conversations/{id}/messages with `type: 'template'` and Cloud API `components`.
 */

export interface TemplateLike {
  id?: string | null
  name?: string
  language?: string
  status?: string
  category?: string
  components?: Record<string, unknown>[]
}

/** What the composer can do with a template. Only text bodies with {{1}}…{{n}} are supported for now. */
export type TemplateSupport =
  | { ok: true; body: string; count: number; header: string | null; footer: string | null; buttons: string[] }
  | { ok: false; reason: 'no-body' | 'category' | 'media-header' | 'header-variables' | 'named-variables' | 'button-variables' | 'unknown' }

/** The send's body (OutgoingMessage with type template). */
export interface TemplatePayload {
  name: string
  language: string
  components: { type: 'body'; parameters: { type: 'text'; text: string }[] }[]
}

const upper = (v: unknown) => (typeof v === 'string' ? v.toUpperCase() : '')
const text = (v: unknown) => (typeof v === 'string' ? v : '')

export const isApproved = (t: TemplateLike) => upper(t.status) === 'APPROVED'

/** The positional variables a text uses: the highest {{n}}, or 'named' when it uses {{name}} variables. */
export function variableCount(body: string): number | 'named' {
  const all = [...body.matchAll(/\{\{\s*([^}]*?)\s*\}\}/g)].map((m) => m[1] ?? '')
  if (all.some((v) => !/^\d+$/.test(v))) return 'named'
  return all.reduce((max, v) => Math.max(max, Number(v)), 0)
}

/** Can the composer send this template, and with how many body values? */
export function templateSupport(t: TemplateLike): TemplateSupport {
  const parts = Array.isArray(t.components) ? t.components : []
  const find = (type: string) => parts.find((c) => upper(c.type) === type)
  const bodyText = text(find('BODY')?.text)
  if (!bodyText.trim()) return { ok: false, reason: 'no-body' }
  // one-time codes belong in a sign-in flow: the API refuses them from the inbox (422 template-category-not-allowed)
  if (upper(t.category) === 'AUTHENTICATION') return { ok: false, reason: 'category' }

  const count = variableCount(bodyText)
  if (count === 'named') return { ok: false, reason: 'named-variables' }

  let header: string | null = null
  const head = find('HEADER')
  if (head) {
    if (upper(head.format) !== 'TEXT') return { ok: false, reason: 'media-header' }
    if (variableCount(text(head.text)) !== 0) return { ok: false, reason: 'header-variables' }
    header = text(head.text) || null
  }

  const buttons: string[] = []
  const list = find('BUTTONS')?.buttons
  for (const b of Array.isArray(list) ? (list as Record<string, unknown>[]) : []) {
    const type = upper(b.type)
    if (type === 'URL' && /\{\{/.test(text(b.url))) return { ok: false, reason: 'button-variables' }
    if (!['QUICK_REPLY', 'URL', 'PHONE_NUMBER'].includes(type)) return { ok: false, reason: 'button-variables' }
    buttons.push(text(b.text))
  }

  if (parts.some((c) => !['BODY', 'HEADER', 'FOOTER', 'BUTTONS'].includes(upper(c.type)))) return { ok: false, reason: 'unknown' }

  return { ok: true, body: bodyText, count, header, footer: text(find('FOOTER')?.text) || null, buttons }
}

/** Countries where customers write Arabic by default (calling codes, wa_id digits). */
const ARABIC_CODES = ['20', '212', '213', '216', '218', '249', '961', '962', '963', '964', '965', '966', '967', '968', '970', '971', '973', '974']

/**
 * The language to write to this customer in: the script of their last message, else their country, else the UI's.
 * Returns a base language ('ar', 'en'…).
 */
export function customerLanguage(lastInboundText: string | null | undefined, phone: string | null | undefined, uiLocale: string): string {
  const t = lastInboundText ?? ''
  if (/[؀-ۿ]/.test(t)) return 'ar'
  if (/[A-Za-z]/.test(t)) return 'en'
  const digits = (phone ?? '').replace(/\D/g, '')
  if (digits && ARABIC_CODES.some((c) => digits.startsWith(c))) return 'ar'
  return uiLocale.split(/[-_]/)[0] || 'ar'
}

/** 0 the customer's language exactly, 1 a variant of it (ar_EG), 2 English, 3 anything else. */
export function languageRank(language: string | undefined, preferred: string): number {
  const lang = (language ?? '').toLowerCase()
  const base = lang.split(/[-_]/)[0]
  if (lang === preferred) return 0
  if (base === preferred) return 1
  if (base === 'en') return 2
  return 3
}

/** Approved templates, the customer's language first, sendable before unsupported ones, then by name. */
export function pickableTemplates<T extends TemplateLike>(list: T[], preferred: string): { template: T; support: TemplateSupport }[] {
  return list
    .filter(isApproved)
    .map((template) => ({ template, support: templateSupport(template) }))
    .sort((a, b) =>
      Number(!a.support.ok) - Number(!b.support.ok)
      || languageRank(a.template.language, preferred) - languageRank(b.template.language, preferred)
      || (a.template.name ?? '').localeCompare(b.template.name ?? ''),
    )
}

/**
 * A value as WhatsApp accepts it in a template parameter, cleaned the way the server checks it
 * (`OutgoingMessages::cleanTemplateText`): every control character (new lines, tabs, and invisible ones a paste can
 * bring: NUL, vertical tab, form feed, DEL…) becomes a space, never more than 4 spaces in a row (Meta rejects those),
 * trimmed. A character the seller can't see must never reach the server as a 422 that "Try again" would replay.
 */
export function cleanValue(v: string): string {
  // eslint-disable-next-line no-control-regex -- matching control characters is the point
  return v.replace(/[\u0000-\u001F\u007F]+/g, ' ').replace(/ {5,}/g, '    ').trim()
}

/** Every one of the `count` values is filled. */
export function allFilled(values: string[], count: number): boolean {
  for (let i = 0; i < count; i++) if (!cleanValue(values[i] ?? '')) return false
  return true
}

/** The body with its {{n}} filled in; an empty value keeps its placeholder, so the preview shows what is missing. */
export function fillBody(body: string, values: string[]): string {
  return body.replace(/\{\{\s*(\d+)\s*\}\}/g, (whole, n: string) => cleanValue(values[Number(n) - 1] ?? '') || whole)
}

/** The send's body for a supported template. */
export function templatePayload(t: TemplateLike, count: number, values: string[]): TemplatePayload {
  const parameters = Array.from({ length: count }, (_, i) => ({ type: 'text' as const, text: cleanValue(values[i] ?? '') }))
  return {
    name: t.name ?? '',
    language: t.language ?? '',
    components: count > 0 ? [{ type: 'body', parameters }] : [],
  }
}

/** What the picker says when a template send fails, and whether its list is stale (fetch it again). */
export interface TemplateSendFailure {
  key: string
  params?: Record<string, number>
  refresh: boolean
}

/**
 * The API's refusals of a template send, in the seller's words (i18n keys). Null: not specific to templates (the
 * caller falls back to its usual messages).
 *  - template-not-approved: the template was removed, paused or never approved on the number; our list is stale.
 *  - template-category-not-allowed: authentication templates never go out from the inbox.
 *  - idempotency-in-progress: the same send is still running on the server; it may well go out.
 *  - 429: the workspace's template-sends limit (Retry-After seconds, when the server said).
 *  - another 422: Trik's own check of the values (validation-failed), not WhatsApp's.
 */
export function templateSendFailure(p: { status: number; code: string; retryAfter?: number }): TemplateSendFailure | null {
  switch (p.code) {
    case 'template-not-approved':
      return { key: 'inbox.templates.errors.not-approved', refresh: true }
    case 'template-category-not-allowed':
      return { key: 'inbox.templates.errors.category-not-allowed', refresh: false }
    case 'templates-unavailable':
      return { key: 'inbox.templates.errors.unavailable', refresh: false }
    // the first attempt under this key was still running when our retries ran out (not the template-sends limit)
    case 'idempotency-in-progress':
      return { key: 'inbox.templates.errors.in-progress', refresh: false }
    case 'missing-permission':
      return { key: 'inbox.templates.noPermission', refresh: false }
  }
  if (p.status === 429) {
    return p.retryAfter
      ? { key: 'inbox.templates.errors.rate-limited-wait', params: { s: p.retryAfter }, refresh: false }
      : { key: 'inbox.templates.errors.rate-limited', refresh: false }
  }
  if (p.status === 422) return { key: 'inbox.templates.rejected', refresh: false }
  return null
}

/** Is the window open at `now`? Closed once its instant has passed, even before the server says so. */
export function windowOpen(window: { open?: boolean; closes_at?: string | null } | null | undefined, now: number): boolean {
  if (!window?.open || !window.closes_at) return false
  const at = Date.parse(window.closes_at)
  return Number.isFinite(at) && at > now
}

type ReplyWindow = { open?: boolean; closes_at?: string | null; human_agent_until?: string | null } | null | undefined

/** Messenger and Instagram: after the 24 hours a person may still answer until this moment (the human agent tag). */
export function humanAgentOpen(window: ReplyWindow, now: number): boolean {
  const until = Date.parse(window?.human_agent_until ?? '')
  return Number.isFinite(until) && until > now
}

/**
 * Can a free text go out on this channel now? WhatsApp: inside the 24 hours. Messenger and Instagram: also while a
 * person may still answer. The website chat has no clock of its own (`closes_at` is null): the API's `open` decides.
 */
export function replyOpen(channel: string | null | undefined, window: ReplyWindow, now: number): boolean {
  if (windowOpen(window, now)) return true
  if (!channel || channel === 'whatsapp') return false
  return (!!window?.open && !window.closes_at) || humanAgentOpen(window, now)
}

/** How many characters a text may have on each channel (WhatsApp 4,096; the others as the API checks them). */
export const textLimit = (channel: string | null | undefined): number => (!channel || channel === 'whatsapp' ? 4096 : channel === 'instagram' ? 1000 : 2000)

/**
 * Keeps one Idempotency-Key per payload: a retry of the same message reuses it (the API sends it once), a changed
 * message gets a new one (the API would refuse a reused key with another body).
 */
export function idempotencyKeeper(newKey: () => string = () => crypto.randomUUID()) {
  let sig: string | null = null
  let key = ''
  return {
    keyFor(payload: unknown): string {
      const s = JSON.stringify(payload)
      if (s !== sig) {
        sig = s
        key = newKey()
      }
      return key
    },
    reset() {
      sig = null
    },
  }
}
