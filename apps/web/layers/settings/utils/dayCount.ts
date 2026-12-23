import { formatNumber, pluralForm } from '../../ui/utils/format'

/** "3 days", «3 أيام», «90 يوم»: Arabic counts days in five ways, so the words have five forms (`rates.dayForms`). */
export function dayCount(t: (key: string, params: Record<string, unknown>) => string, n: number, locale: string): string {
  return t(`rates.dayForms.${pluralForm(Math.round(n), locale)}`, { n: formatNumber(n, locale, { maximumFractionDigits: 1 }) })
}
