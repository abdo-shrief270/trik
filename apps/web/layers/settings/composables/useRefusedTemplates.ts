import { refusedTemplates } from '../utils/templateLanguage'

/**
 * What a settings form says when the API refuses a template in its language (422 `template-language-not-approved`): one
 * text per field of the request, in the reader's language. Null: it failed for another reason.
 */
export function useRefusedTemplates() {
  const { t } = useI18n()
  const NAMES: Record<string, string> = { ar: 'shipping.lang.ar', en: 'shipping.lang.en' }
  const languageName = (code: string) => (NAMES[code] ? t(NAMES[code]!) : `\u2066${code}\u2069`)
  return (e: unknown): Record<string, string> | null => {
    const refused = refusedTemplates(e)
    return refused.length
      ? Object.fromEntries(refused.map((r) => [r.field, t('templateLanguage.refused', { name: `\u2066${r.name}\u2069`, language: languageName(r.language), approved: r.approved.map(languageName).join(t('customers.listJoin')) })]))
      : null
  }
}
