// What each share picture says: the page's own words from the locale files, and the prices of utils/plans.ts.
// tests/unit/seo.spec.ts compares this with what was drawn (og-cards.json): after a change of a headline or a price, run `pnpm og`.
import { readFileSync } from 'node:fs'
import { formatPiastres, PLANS } from '../app/utils/plans.ts'
import { OG_IMAGES } from '../app/utils/og.ts'

const copy = (locale) => JSON.parse(readFileSync(new URL(`../i18n/locales/${locale}.json`, import.meta.url), 'utf8'))

export function ogCards() {
  return ['ar', 'en'].flatMap((locale) => {
    const c = copy(locale)
    const money = (piastres) => (locale === 'ar' ? `${formatPiastres(piastres)} ${c.calc.currency}` : `${c.calc.currency} ${formatPiastres(piastres)}`)
    const plans = PLANS.map((p, i) => ({ name: c.pricing.plans[i].name, price: money(p.monthlyPrice), per: c.pricing.perMonth }))
    const says = {
      home: { eyebrow: c.hero.eyebrow, title: `${c.hero.line1}\n${c.hero.line2}`, sub: c.hero.sub },
      features: c.features,
      how: c.how,
      pricing: { eyebrow: c.pricing.eyebrow, title: c.pricing.title, plans },
      help: c.help,
    }
    return OG_IMAGES.map((image) => {
      const from = says[image] ?? { eyebrow: c.features.items[image].eyebrow, title: c.features.items[image].headline, sub: c.features.items[image].short }
      return { file: `${image}-${locale}.png`, locale, brand: c.brand.name, eyebrow: from.eyebrow, title: from.title, ...(from.plans ? { plans: from.plans } : { sub: from.sub }) }
    })
  })
}
