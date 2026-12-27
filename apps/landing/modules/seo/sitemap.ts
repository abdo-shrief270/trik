/** What the sitemap says about one page, read from the page itself. */
export interface SitemapPage { loc: string; alternates: { lang: string; href: string }[]; updated?: string }

const attribute = (tag: string, name: string) => tag.match(new RegExp(`\\s${name}="([^"]*)"`))?.[1]
/** https://trik.chat and https://trik.chat/ are one address: always the second. The rest stays as the page has it. */
const address = (href: string) => new URL(href.replaceAll('&amp;', '&')).href

/**
 * The page's canonical address, its other languages and its date, from its HTML. Null for a page that has no canonical address (the 404
 * page, the app shell) or asks not to be listed: so the sitemap can't list what the page itself denies.
 */
export function readPage(html: string): SitemapPage | null {
  const head = html.slice(0, html.indexOf('</head>'))
  const tags = head.match(/<(?:link|meta)\s[^>]*>/g) ?? []
  if (tags.some((t) => attribute(t, 'name') === 'robots' && /noindex/.test(attribute(t, 'content') ?? ''))) return null
  const canonical = tags.find((t) => attribute(t, 'rel') === 'canonical')
  const href = canonical && attribute(canonical, 'href')
  if (!href) return null
  const alternates = tags.flatMap((t) => {
    const lang = attribute(t, 'hreflang')
    const to = attribute(t, 'href')
    return attribute(t, 'rel') === 'alternate' && lang && to ? [{ lang, href: address(to) }] : []
  })
  const modified = tags.find((t) => attribute(t, 'property') === 'article:modified_time')
  return { loc: address(href), alternates, updated: modified && attribute(modified, 'content') }
}

const xml = (s: string) => s.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;')

export function sitemap(pages: SitemapPage[]): string {
  const once = [...new Map(pages.map((p) => [p.loc, p])).values()].sort((a, b) => (a.loc < b.loc ? -1 : 1))
  const urls = once.map((p) => [
    '  <url>',
    `    <loc>${xml(p.loc)}</loc>`,
    ...(p.updated ? [`    <lastmod>${xml(p.updated)}</lastmod>`] : []),
    ...p.alternates.map((a) => `    <xhtml:link rel="alternate" hreflang="${xml(a.lang)}" href="${xml(a.href)}"/>`),
    '  </url>',
  ].join('\n'))
  return `<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">\n${urls.join('\n')}\n</urlset>\n`
}
