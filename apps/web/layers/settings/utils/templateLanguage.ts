/**
 * The language a template is sent in. WhatsApp refuses a template asked for in a language it isn't approved in, and most
 * settings send every template with one language: these rules keep the two together. Tested in
 * tests/unit/templateLanguage.spec.ts.
 */
export interface NamedTemplate { name?: string; language?: string }

/** The languages a name is approved in (`templates` holds approved ones only), once each. */
export const approvedLanguages = (templates: readonly NamedTemplate[], name: string | null | undefined): string[] =>
  name ? [...new Set(templates.filter((tpl) => tpl.name === name).map((tpl) => tpl.language ?? '').filter(Boolean))] : []

/** The saved language when the template has it, else Arabic, else its first one. Null when it is approved in none. */
export function pickLanguage(languages: readonly string[], saved: string | null | undefined): string | null {
  if (saved && languages.includes(saved)) return saved
  return languages.find((l) => l === 'ar') ?? languages.find((l) => l.startsWith('ar_')) ?? languages[0] ?? null
}

/** Is a chosen template not approved in the language it is sent in? Nothing chosen is never wrong. */
export const missingIn = (templates: readonly NamedTemplate[], name: string | null | undefined, language: string | null | undefined): boolean =>
  !!name && !approvedLanguages(templates, name).includes(language || 'ar')

/** The delivery messages that are on and whose template isn't approved in the language they are all sent in, by their field. */
export interface SentUpdates {
  language: string
  updates: Record<string, { enabled: boolean; template: string }>
  rescue: { enabled: boolean; template: string }
  review: { enabled: boolean; template: string }
}
export function updatesOutOfLanguage(f: SentUpdates, templates: readonly NamedTemplate[], rescues = true): string[] {
  const rows: [string, { enabled: boolean; template: string }][] = [...Object.entries(f.updates), ...(rescues ? [['rescue', f.rescue] as [string, SentUpdates['rescue']]] : []), ['review', f.review]]
  return rows.filter(([, r]) => r.enabled && missingIn(templates, r.template, f.language)).map(([id]) => id)
}
