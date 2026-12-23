/**
 * Counts in Arabic have four shapes: "طلب واحد | طلبين | {n} طلبات | {n} طلب" (1, 2, 3 to 10, 11 and up; 0 reads like the
 * last). A message with two keeps vue-i18n's own rule: "one | many", as in English.
 *
 *   t('campaigns.customers', { n: formatNumber(count, locale) }, count)
 */
export const arabicPlural = (choice: number, forms: number, rule?: (choice: number, forms: number) => number): number => {
  if (forms !== 4) return rule ? rule(choice, forms) : choice === 1 ? 0 : 1
  return { one: 0, two: 1, few: 2 }[new Intl.PluralRules('ar').select(Math.abs(choice)) as string] ?? 3
}
