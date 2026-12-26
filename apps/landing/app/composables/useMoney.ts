/** An amount in the page's language: "EGP 1,250" in English, "1,250 جنيه" in Arabic. Western digits in both (brand rule). */
function useCurrency() {
  const { t, locale } = useI18n()
  return (n: string) => (locale.value === 'ar' ? `${n} ${t('calc.currency')}` : `${t('calc.currency')} ${n}`)
}

/** Whole pounds (the calculator's amounts, rounded). */
export function useMoney() {
  const currency = useCurrency()
  return (n: number) => currency(formatNumber(n))
}

/** A price in piastres (utils/plans.ts), with its piastres only when it has some: "EGP 499", "EGP 1.50". */
export function usePrice() {
  const currency = useCurrency()
  return (piastres: number) => currency(formatPiastres(piastres))
}
