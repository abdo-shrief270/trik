import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { ogImagePath, OG_HEIGHT, OG_IMAGES, OG_WIDTH } from '../../app/utils/og'
import { PLANS } from '../../app/utils/plans'
import { faqPage, organization, schemaText, softwareApplication } from '../../app/utils/schema'
import { readPage, sitemap } from '../../modules/seo/sitemap'
// @ts-expect-error plain JavaScript, shared with the script that draws the pictures
import { ogCards } from '../../scripts/ogCards.mjs'
import drawn from '../../scripts/og-cards.json'

const SITE = 'https://trik.chat'

describe('structured data', () => {
  const app = softwareApplication(SITE, {
    description: 'd', features: ['f'],
    plans: { terms: PLANS, url: `${SITE}/pricing`, copy: PLANS.map((p) => ({ name: p.key, description: `⁦${p.includedOrders}⁩ orders` })) },
  }) as { offers: Record<string, unknown>[] }

  it('has the prices of the plans, in EGP a month and without VAT', () => {
    expect(app.offers.map((o) => [o.name, o.price, o.priceCurrency])).toEqual([['starter', '499', 'EGP'], ['growth', '1499', 'EGP'], ['pro', '3999', 'EGP']])
    expect(app.offers[1]!.priceSpecification).toMatchObject({ price: '1499', valueAddedTaxIncluded: false, referenceQuantity: { value: 1, unitCode: 'MON' } })
    expect(app.offers[0]!.description).toBe('300 orders') // no direction marks
  })

  it('claims no rating, review, award or number of customers', () => {
    const all = schemaText([organization(SITE), app, faqPage(`${SITE}/pricing`, [{ q: 'q', a: 'a' }])])
    expect(all).not.toMatch(/"(aggregateRating|ratingValue|review|award|interactionStatistic|numberOfEmployees)"/i)
  })

  it('can\'t be ended early by a text', () => {
    const text = schemaText([faqPage(SITE, [{ q: '</script><script>x', a: '<b>' }])])
    expect(text).not.toContain('<')
    expect(JSON.parse(text)['@graph'][0].mainEntity[0].name).toBe('</script><script>x')
  })
})

describe('the sitemap', () => {
  const page = (path: string, extra = '') => `<html><head><link id="c" rel="canonical" href="${SITE}${path}"><link rel="alternate" href="${SITE}/en" hreflang="en">${extra}</head><body><link rel="canonical" href="https://elsewhere.test"></body></html>`

  it('takes a page\'s address, languages and date from the page', () => {
    expect(readPage(page('', '<meta property="article:modified_time" content="2026-12-14">'))).toEqual({ loc: `${SITE}/`, alternates: [{ lang: 'en', href: `${SITE}/en` }], updated: '2026-12-14' })
  })
  it('leaves out a page without an address, and one that asks not to be listed', () => {
    expect(readPage('<html><head><title>404</title></head></html>')).toBeNull()
    expect(readPage(page('/x', '<meta name="robots" content="noindex">'))).toBeNull()
  })
  it('lists a page once, in order, as valid XML', () => {
    const xml = sitemap([{ loc: `${SITE}/b?a=1&b=2`, alternates: [] }, { loc: `${SITE}/a`, alternates: [] }, { loc: `${SITE}/a`, alternates: [] }])
    expect(xml.match(/<loc>[^<]*/g)).toEqual([`<loc>${SITE}/a`, `<loc>${SITE}/b?a=1&amp;b=2`])
  })
})

describe('the share pictures', () => {
  it('say what the pages say today (after a change of a headline or a price: pnpm generate && pnpm og)', () => {
    expect(ogCards()).toEqual(drawn)
  })
  it('are there for every page and language, at the size the pages promise', () => {
    for (const image of OG_IMAGES) for (const locale of ['ar', 'en']) {
      const png = readFileSync(new URL(`../../public${ogImagePath(image, locale)}`, import.meta.url))
      expect([png.toString('latin1', 1, 4), png.readUInt32BE(16), png.readUInt32BE(20)], `${image}-${locale}`).toEqual(['PNG', OG_WIDTH, OG_HEIGHT])
      expect(png.length).toBeLessThan(300_000) // WhatsApp leaves out a big one
    }
  })
})
