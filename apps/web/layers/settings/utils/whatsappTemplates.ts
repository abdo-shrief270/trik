/**
 * The template manager (#52) and library (#53): the editor's draft, the checks WhatsApp makes (the same rules as the
 * API's `TemplateReview`, so a mistake shows while typing and not after a request), and the preview bubble's text.
 */
import type { components } from '~/types/api'

export type ManagedTemplate = components['schemas']['ManagedTemplate']
export type LibraryTemplate = components['schemas']['LibraryTemplate']
export type TemplateStatus = ManagedTemplate['status']
export type ButtonType = 'quick_reply' | 'url' | 'phone_number'
export type HeaderFormat = 'none' | 'text' | 'image' | 'video' | 'document'

export interface EditorButton { type: ButtonType; text: string; url: string; phone_number: string; example: string }

export interface EditorDraft {
  number_id: string
  name: string
  language: string
  category: 'utility' | 'marketing' | 'authentication'
  headerFormat: HeaderFormat
  headerText: string
  /** The example for the header's {{1}} (text), or a sample link (media). */
  headerExample: string
  body: string
  examples: string[]
  footer: string
  buttons: EditorButton[]
}

/** WhatsApp's limits, as the API checks them. */
export const LIMITS = { name: 512, body: 1024, header: 60, footer: 60, buttonText: 25, buttons: 10, urlButtons: 2, phoneButtons: 1 } as const

export const TEMPLATE_NAME_RULE = /^[a-z0-9_]{1,512}$/
export const TEMPLATE_LANGUAGES = ['ar', 'en', 'en_US', 'en_GB'] as const
export const BUTTON_TYPES: readonly ButtonType[] = ['quick_reply', 'url', 'phone_number']
export const HEADER_FORMATS: readonly HeaderFormat[] = ['none', 'text', 'image', 'video', 'document']

export const emptyButton = (type: ButtonType = 'quick_reply'): EditorButton => ({ type, text: '', url: '', phone_number: '', example: '' })

export function emptyDraft(numberId: string, language: string): EditorDraft {
  return { number_id: numberId, name: '', language, category: 'utility', headerFormat: 'none', headerText: '', headerExample: '', body: '', examples: [], footer: '', buttons: [] }
}

/** A stored template back in the editor. */
export function draftFromTemplate(t: ManagedTemplate): EditorDraft {
  return {
    number_id: t.number_id,
    name: t.name,
    language: t.language,
    category: t.category,
    headerFormat: t.header?.format ?? 'none',
    headerText: t.header?.text ?? '',
    headerExample: t.header?.example ?? '',
    body: t.body ?? '',
    examples: [...(t.examples ?? [])],
    footer: t.footer ?? '',
    buttons: (t.buttons ?? []).map((b) => ({ type: b.type, text: b.text, url: b.url ?? '', phone_number: b.phone_number ?? '', example: b.example ?? '' })),
  }
}

/** A library entry as a draft (what the preview and "Use this" show before the API makes the real draft). */
export function draftFromLibrary(t: LibraryTemplate, numberId = ''): EditorDraft {
  return {
    ...emptyDraft(numberId, t.language),
    name: t.name,
    category: t.category,
    body: t.body,
    examples: [...(t.examples ?? [])],
    footer: t.footer ?? '',
    buttons: (t.buttons ?? []).map((text) => ({ ...emptyButton('quick_reply'), text })),
  }
}

// ---------- variables ----------

/** Every {{n}} in the text, in the order written. */
export function templateVariables(text: string): number[] {
  return [...text.matchAll(/\{\{(\d+)\}\}/g)].map((m) => Number(m[1]))
}

/** How many different variables the body has (how many examples it needs). */
export function variableCount(body: string): number {
  return new Set(templateVariables(body)).size
}

/** `examples` at exactly the length the body needs (kept values stay in place). */
export function fitExamples(examples: readonly string[], count: number): string[] {
  return Array.from({ length: count }, (_, i) => examples[i] ?? '')
}

/** The next free variable for the "Add a value" button: {{n+1}}. */
export const nextVariable = (body: string): string => `{{${Math.max(0, ...templateVariables(body)) + 1}}}`

// ---------- the checks ----------

export interface TemplateIssue { code: string; field: string }
export interface TemplateCheck { errors: TemplateIssue[]; warnings: TemplateIssue[] }

const chars = (s: string) => [...s].length
const OPT_OUT = /stop|إيقاف|ايقاف|وقف/iu
const HTTPS_URL = /^https:\/\/[^\s/$.?#].[^\s]*$/i
const PHONE = /^\+?\d{8,15}$/

/**
 * What WhatsApp would refuse (errors) and what it often refuses (warnings), field by field. The codes are the
 * API's (`template-invalid` answers the same ones in `problems`), plus `name-invalid` and `number-missing`, which
 * the API checks as plain validation. A draft may be saved with errors; sending for approval may not.
 */
export function checkTemplate(d: EditorDraft): TemplateCheck {
  const errors: TemplateIssue[] = []
  const warnings: TemplateIssue[] = []

  if (!d.number_id) errors.push({ code: 'number-missing', field: 'number_id' })
  if (!TEMPLATE_NAME_RULE.test(d.name)) errors.push({ code: 'name-invalid', field: 'name' })

  const body = d.body
  const vars = templateVariables(body)
  if (!body.trim()) errors.push({ code: 'body-missing', field: 'body' })
  if (chars(body) > LIMITS.body) errors.push({ code: 'body-too-long', field: 'body' })
  const distinct = [...new Set(vars)].sort((a, b) => a - b)
  if (distinct.some((n, i) => n !== i + 1)) errors.push({ code: 'variables-not-sequential', field: 'body' })
  if (/^\s*\{\{\d+\}\}/u.test(body) || /\{\{\d+\}\}[\s.!?؟]*$/u.test(body)) errors.push({ code: 'variable-at-edge', field: 'body' })
  if (d.examples.length < distinct.length || d.examples.slice(0, distinct.length).some((e) => !e.trim())) errors.push({ code: 'examples-missing', field: 'body.examples' })
  const words = body.replace(/\{\{\d+\}\}/g, ' ').trim().split(/\s+/u).filter(Boolean).length
  if (distinct.length && words < 3 * distinct.length) warnings.push({ code: 'too-many-variables', field: 'body' })

  if (d.headerFormat === 'text') {
    if (!d.headerText.trim() || chars(d.headerText) > LIMITS.header) errors.push({ code: 'header-text-invalid', field: 'header.text' })
    const hv = templateVariables(d.headerText)
    if (hv.length > 1 || (hv.length === 1 && hv[0] !== 1)) errors.push({ code: 'header-variables', field: 'header.text' })
    else if (hv.length && !d.headerExample.trim()) errors.push({ code: 'examples-missing', field: 'header.example' })
  } else if (d.headerFormat !== 'none' && !d.headerExample.trim()) {
    warnings.push({ code: 'header-sample-missing', field: 'header.example' })
  }

  if (d.footer && (chars(d.footer) > LIMITS.footer || templateVariables(d.footer).length)) errors.push({ code: 'footer-invalid', field: 'footer' })

  const count = (type: ButtonType) => d.buttons.filter((b) => b.type === type).length
  if (d.buttons.length > LIMITS.buttons || count('url') > LIMITS.urlButtons || count('phone_number') > LIMITS.phoneButtons) errors.push({ code: 'too-many-buttons', field: 'buttons' })
  d.buttons.forEach((b, i) => {
    if (!BUTTON_TYPES.includes(b.type) || !b.text.trim() || chars(b.text) > LIMITS.buttonText) errors.push({ code: 'button-invalid', field: `buttons.${i}` })
    else if (b.type === 'url' && !HTTPS_URL.test(b.url)) errors.push({ code: 'button-url-invalid', field: `buttons.${i}.url` })
    else if (b.type === 'url' && templateVariables(b.url).length && !b.example.trim()) errors.push({ code: 'examples-missing', field: `buttons.${i}.example` })
    else if (b.type === 'phone_number' && !PHONE.test(b.phone_number)) errors.push({ code: 'button-phone-invalid', field: `buttons.${i}.phone_number` })
  })

  if (d.category === 'marketing' && !OPT_OUT.test(d.footer) && !d.buttons.some((b) => OPT_OUT.test(b.text))) warnings.push({ code: 'marketing-opt-out-missing', field: 'footer' })

  return { errors, warnings }
}

/** The first issue of a field (or of any field under it: `buttons.1` covers `buttons.1.url`). */
export function issueFor(issues: readonly TemplateIssue[], field: string): TemplateIssue | undefined {
  return issues.find((i) => i.field === field || i.field.startsWith(`${field}.`))
}

/** The `problems` of a 422 `template-invalid`, read defensively. */
export function problemsFrom(extra: Record<string, unknown> | undefined): TemplateCheck {
  const read = (v: unknown): TemplateIssue[] =>
    Array.isArray(v) ? v.filter((x): x is TemplateIssue => !!x && typeof x === 'object' && typeof (x as TemplateIssue).code === 'string').map((x) => ({ code: x.code, field: typeof x.field === 'string' ? x.field : '' })) : []
  const p = (extra?.problems ?? {}) as { errors?: unknown; warnings?: unknown }
  return { errors: read(p.errors), warnings: read(p.warnings) }
}

// ---------- the request ----------

type TemplateBody = NonNullable<components['schemas']['ManagedTemplate']['buttons']>

export interface TemplateRequest {
  number_id: string
  name: string
  language: string
  category: EditorDraft['category']
  header: { format: Exclude<HeaderFormat, 'none'>; text?: string | null; example?: string | null } | null
  body: string
  examples: string[]
  footer: string | null
  buttons: TemplateBody
  submit: boolean
}

/** The draft as POST/PATCH /whatsapp/templates take it. */
export function templateRequest(d: EditorDraft, submit: boolean): TemplateRequest {
  return {
    number_id: d.number_id,
    name: d.name.trim(),
    language: d.language,
    category: d.category,
    header: d.headerFormat === 'none' ? null : d.headerFormat === 'text' ? { format: 'text', text: d.headerText, example: d.headerExample.trim() || null } : { format: d.headerFormat, example: d.headerExample.trim() || null },
    body: d.body,
    examples: fitExamples(d.examples, variableCount(d.body)).map((e) => e.trim()),
    footer: d.footer.trim() || null,
    buttons: d.buttons.map((b) => ({
      type: b.type,
      text: b.text.trim(),
      ...(b.type === 'url' ? { url: b.url.trim(), example: b.example.trim() || null } : {}),
      ...(b.type === 'phone_number' ? { phone_number: b.phone_number.trim() } : {}),
    })),
    submit,
  }
}

// ---------- the preview ----------

/** A piece of preview text: a variable is shown as its example (or as {{n}} while it has none). */
export interface PreviewPart { text: string; variable: boolean; filled: boolean }

export function previewParts(text: string, examples: readonly string[]): PreviewPart[] {
  const parts: PreviewPart[] = []
  let at = 0
  for (const m of text.matchAll(/\{\{(\d+)\}\}/g)) {
    if (m.index > at) parts.push({ text: text.slice(at, m.index), variable: false, filled: false })
    const example = examples[Number(m[1]) - 1]?.trim()
    parts.push({ text: example || m[0], variable: true, filled: !!example })
    at = m.index + m[0].length
  }
  if (at < text.length) parts.push({ text: text.slice(at), variable: false, filled: false })
  return parts
}

export interface TemplatePreview {
  /** `rtl` for Arabic (and other right-to-left languages), whatever the app's own language. */
  dir: 'rtl' | 'ltr'
  header: { format: Exclude<HeaderFormat, 'none'>; parts: PreviewPart[] } | null
  body: PreviewPart[]
  footer: string
  buttons: { type: ButtonType; text: string }[]
}

export const templateDir = (language: string): 'rtl' | 'ltr' => (/^(ar|he|fa|ur)\b/i.test(language) ? 'rtl' : 'ltr')

/** The message as the customer would see it. */
export function previewTemplate(d: Pick<EditorDraft, 'language' | 'headerFormat' | 'headerText' | 'headerExample' | 'body' | 'examples' | 'footer' | 'buttons'>): TemplatePreview {
  return {
    dir: templateDir(d.language),
    header: d.headerFormat === 'none' ? null : { format: d.headerFormat, parts: d.headerFormat === 'text' ? previewParts(d.headerText, [d.headerExample]) : [] },
    body: previewParts(d.body, d.examples),
    footer: d.footer.trim(),
    buttons: d.buttons.filter((b) => b.text.trim()).map((b) => ({ type: b.type, text: b.text.trim() })),
  }
}

// ---------- the list ----------

export const TEMPLATE_STATUSES: readonly TemplateStatus[] = ['draft', 'pending', 'approved', 'rejected', 'paused', 'disabled', 'flagged', 'in_appeal']

/** The chip per status: approved is success (never lime), a review is a warning, a refusal is danger. */
export function templateStatusTone(status: string): 'neutral' | 'success' | 'warning' | 'danger' | 'info' {
  switch (status) {
    case 'approved': return 'success'
    case 'pending': case 'in_appeal': return 'info'
    case 'paused': case 'flagged': return 'warning'
    case 'rejected': case 'disabled': return 'danger'
    default: return 'neutral'
  }
}

/** The copy key of a status (`whatsapp.manager.status.*`): an unknown one reads "Unknown". */
export const statusKey = (status: string): string => ((TEMPLATE_STATUSES as readonly string[]).includes(status) ? status : 'unknown')

/** WhatsApp takes no change of it: it is under review, or customers reported it (`flagged`). The API's list is TemplateManager::EDITABLE. */
export const isLocked = (t: Pick<ManagedTemplate, 'status'>): boolean => ['pending', 'in_appeal', 'flagged'].includes(t.status)
/** A draft is sent for the first time; anything WhatsApp has seen is edited and sent again. */
export const isDraft = (t: Pick<ManagedTemplate, 'status'>): boolean => t.status === 'draft'

/** The suggested fix in the reader's language (the API sends both). */
export function suggestionText(t: Pick<ManagedTemplate, 'rejection'>, locale: string): string {
  const s = t.rejection?.suggestion
  return (locale === 'en' ? s?.en : s?.ar) ?? s?.en ?? ''
}

export const LIBRARY_USES = ['confirmation', 'address_request', 'shipping_update', 'review_request', 'reorder', 'abandoned_cart'] as const
export const LIBRARY_DIALECTS = ['ar_eg', 'ar_gulf', 'en'] as const
export const LIBRARY_VARIABLES = ['customer_name', 'order_number', 'amount', 'tracking_link', 'store_link', 'cart_link'] as const

/** The dialect a seller most likely wants first: English in the English app, Egyptian Arabic otherwise. */
export const defaultDialect = (locale: string): (typeof LIBRARY_DIALECTS)[number] => (locale === 'en' ? 'en' : 'ar_eg')

export function filterLibrary(all: readonly LibraryTemplate[], use: string | null, dialect: string | null): LibraryTemplate[] {
  return all.filter((t) => (!use || t.use_case === use) && (!dialect || t.dialect === dialect))
}

/** What the editor shows beside it (S9): the message as the customer sees it, and what still stops it. */
export interface EditorSide { preview: TemplatePreview; errors: string[]; warnings: string[] }

/**
 * The preview of a template as WhatsApp lists it (GET /whatsapp/numbers/{number}/templates): Meta's components, whose
 * types come in capitals from Meta and in small letters from other providers. Anything it doesn't know is left out.
 */
export function previewFromComponents(components: readonly unknown[] | null | undefined, language: string): TemplatePreview {
  const list = (components ?? []).filter((c): c is Record<string, unknown> => !!c && typeof c === 'object')
  const part = (type: string) => list.find((c) => String(c.type ?? '').toLowerCase() === type)
  const text = (v: unknown) => (typeof v === 'string' ? v : '')
  const strings = (v: unknown): string[] => (Array.isArray(v) ? (Array.isArray(v[0]) ? strings(v[0]) : v.map(text)) : [])
  const example = (c: Record<string, unknown> | undefined, key: string) => strings((c?.example as Record<string, unknown> | undefined)?.[key])
  const [header, body, footer, buttons] = [part('header'), part('body'), part('footer'), part('buttons')]
  const format = HEADER_FORMATS.find((f) => f === text(header?.format).toLowerCase()) ?? (header?.text ? 'text' : 'none')
  return previewTemplate({
    language, headerFormat: format, headerText: text(header?.text), headerExample: example(header, 'header_text')[0] ?? '', body: text(body?.text), examples: example(body, 'body_text'), footer: text(footer?.text),
    buttons: (Array.isArray(buttons?.buttons) ? buttons.buttons : []).flatMap((b: Record<string, unknown> | null) => {
      const type = BUTTON_TYPES.find((x) => x === text(b?.type).toLowerCase())
      return type ? [{ ...emptyButton(type), text: text(b?.text) }] : []
    }),
  })
}
