/**
 * Settings → WhatsApp logic, kept out of the page so it can be tested. Templates follow Meta's format (the API passes
 * them to the provider): a BODY with {{1}}…{{n}} and an example for each, an optional FOOTER, up to 3 quick replies.
 */
export type Provider = '360dialog' | 'meta_cloud'

export interface TemplateDraft {
  name: string
  language: 'ar' | 'en'
  category: 'utility' | 'marketing'
  body: string
  footer: string
  buttons: string[]
  examples: string[]
}

export const TEMPLATE_NAME = /^[a-z0-9_]{1,512}$/

/**
 * The order confirmation template the confirmation engine expects (Confirmation README): {{1}} name, {{2}} order number,
 * {{3}} amount, then the quick replies Confirm, Change, Cancel in this order.
 */
export const CONFIRMATION_PRESET: Record<'ar' | 'en', Omit<TemplateDraft, 'language' | 'category'>> = {
  ar: {
    name: 'order_confirmation_ar',
    body: 'أهلاً {{1}} 👋 طلبك رقم {{2}} وصلنا، والمطلوب عند الاستلام {{3}}. تأكد الطلب؟',
    footer: '',
    buttons: ['تأكيد', 'تعديل', 'إلغاء'],
    examples: ['منى', '1048', '950 ج.م'],
  },
  en: {
    name: 'order_confirmation_en',
    body: 'Hi {{1}} 👋 We got your order {{2}}. You pay {{3}} on delivery. Shall we confirm it?',
    footer: '',
    buttons: ['Confirm', 'Change', 'Cancel'],
    examples: ['Mona', '1048', 'EGP 950'],
  },
}

/** How many variables a body uses, or an error key when they aren't {{1}}…{{n}} in order. */
export function bodyVariables(body: string): { count: number; error: 'gap' | 'edge' | null } {
  const found = [...body.matchAll(/\{\{(\d+)\}\}/g)].map((m) => Number(m[1]))
  const distinct = [...new Set(found)].sort((a, b) => a - b)
  if (distinct.some((n, i) => n !== i + 1)) return { count: distinct.length, error: 'gap' }
  // Meta refuses a body that starts or ends with a variable
  if (/^\s*\{\{\d+\}\}/.test(body) || /\{\{\d+\}\}\s*$/.test(body)) return { count: distinct.length, error: 'edge' }
  return { count: distinct.length, error: null }
}

/** The template as the API takes it (POST /whatsapp/numbers/{number}/templates). */
export function templatePayload(d: TemplateDraft) {
  const { count } = bodyVariables(d.body)
  const body: Record<string, unknown> = { type: 'BODY', text: d.body.trim() }
  if (count > 0) body.example = { body_text: [d.examples.slice(0, count).map((e) => e.trim())] }
  const components: Record<string, unknown>[] = [body]
  if (d.footer.trim()) components.push({ type: 'FOOTER', text: d.footer.trim() })
  const buttons = d.buttons.map((b) => b.trim()).filter(Boolean)
  if (buttons.length) components.push({ type: 'BUTTONS', buttons: buttons.map((text) => ({ type: 'QUICK_REPLY', text })) })
  return { name: d.name, language: d.language, category: d.category, components }
}

/** The body text of a template from the API, for the list. */
export function templateBody(components: Record<string, unknown>[] | undefined): string {
  const body = (components ?? []).find((c) => String(c.type).toUpperCase() === 'BODY')
  return typeof body?.text === 'string' ? body.text : ''
}

export function templateTone(status: string): 'success' | 'warning' | 'danger' | 'neutral' {
  const s = status.toLowerCase()
  if (s === 'approved') return 'success'
  if (s === 'pending' || s === 'in_appeal' || s === 'submitted') return 'warning'
  if (s === 'rejected' || s === 'disabled' || s === 'paused') return 'danger'
  return 'neutral'
}

export function providerName(p: string): string {
  return p === '360dialog' ? '360dialog' : p === 'meta_cloud' ? 'Meta Cloud API' : p
}
