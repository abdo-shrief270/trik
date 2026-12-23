/** An amount in the page's language: "EGP 1,250" in English, "1,250 جنيه" in Arabic. Western digits in both (brand rule). */
export function useMoney() {
  const { t, locale } = useI18n()
  return (n: number) => (locale.value === 'ar' ? `${formatNumber(n)} ${t('calc.currency')}` : `${t('calc.currency')} ${formatNumber(n)}`)
}
