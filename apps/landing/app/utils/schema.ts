import { formatPiastres, type PlanTerms } from './plans'

/**
 * Structured data (schema.org, JSON-LD) for search engines. Only what the page itself says and what is true: the name, the
 * prices of utils/plans.ts, the page's own questions. No ratings, no reviews, no customer numbers, no address: there is
 * nothing true to put there yet (without a rating Google shows no stars for the app: that is fine).
 */
export type SchemaNode = Record<string, unknown>

/** Marks that only steer the direction of mixed Arabic and Latin text: nothing for a machine. */
const plain = (s: string) => s.replace(/[⁦-⁩‎‏]/g, '')

export function organization(site: string): SchemaNode {
  return {
    '@type': 'Organization',
    '@id': `${site}/#organization`,
    name: 'Trik',
    alternateName: 'تريك',
    url: `${site}/`,
    logo: { '@type': 'ImageObject', url: `${site}/icon-512.png`, width: 512, height: 512 },
  }
}

export function website(site: string): SchemaNode {
  return { '@type': 'WebSite', '@id': `${site}/#website`, name: 'Trik', alternateName: 'تريك', url: `${site}/`, inLanguage: ['ar', 'en'], publisher: { '@id': `${site}/#organization` } }
}

export interface PlanCopy { name: string; description: string }

/** The product. `description` and `features` are texts the page shows, not its meta description. With `plans` (the pricing page, where they can be read) also what it costs a month, without VAT, as the page says. */
export function softwareApplication(site: string, o: { description: string; features: string[]; plans?: { terms: readonly PlanTerms[]; copy: PlanCopy[]; url: string } }): SchemaNode {
  return {
    '@type': 'SoftwareApplication',
    '@id': `${site}/#app`,
    name: 'Trik',
    alternateName: 'تريك',
    url: `${site}/`,
    description: plain(o.description),
    applicationCategory: 'BusinessApplication',
    operatingSystem: 'Web',
    inLanguage: ['ar', 'en'],
    featureList: o.features.map(plain),
    publisher: { '@id': `${site}/#organization` },
    ...(o.plans && {
      offers: o.plans.terms.map((plan, i) => {
        const price = { price: formatPiastres(plan.monthlyPrice).replaceAll(',', ''), priceCurrency: 'EGP' }
        return {
          '@type': 'Offer',
          name: plain(o.plans!.copy[i]!.name),
          description: plain(o.plans!.copy[i]!.description),
          url: o.plans!.url,
          ...price,
          priceSpecification: { '@type': 'UnitPriceSpecification', ...price, valueAddedTaxIncluded: false, referenceQuantity: { '@type': 'QuantitativeValue', value: 1, unitCode: 'MON' } },
        }
      }),
    }),
  }
}

export function faqPage(url: string, questions: { q: string; a: string }[]): SchemaNode {
  return {
    '@type': 'FAQPage',
    '@id': `${url}#faq`,
    mainEntity: questions.map(({ q, a }) => ({ '@type': 'Question', name: plain(q), acceptedAnswer: { '@type': 'Answer', text: plain(a) } })),
  }
}

/** The text of the page's one JSON-LD script. `<` is written as an escape, so no copy can end the script early. */
export function schemaText(nodes: SchemaNode[]): string {
  return JSON.stringify({ '@context': 'https://schema.org', '@graph': nodes }).replaceAll('<', '\\u003c')
}
