// What search engines and share previews get from the built site: every page's canonical address, languages, picture and structured data,
// the sitemap and robots.txt. Reads .output/public, no browser: pnpm generate && pnpm test:site
import assert from 'node:assert/strict'
import { existsSync, readdirSync, readFileSync } from 'node:fs'
import path from 'node:path'
import { test } from 'node:test'

const DIR = path.resolve(import.meta.dirname, '../../.output/public')
const SITE = 'https://trik.chat'
const read = (file) => readFileSync(path.join(DIR, file), 'utf8')
const files = readdirSync(DIR, { recursive: true }).filter((f) => path.basename(f) === 'index.html')
const address = (file) => new URL(`${SITE}/${path.dirname(file) === '.' ? '' : path.dirname(file)}`).href
const decode = (s) => s.replaceAll('&quot;', '"').replaceAll('&#39;', '\'').replaceAll('&lt;', '<').replaceAll('&gt;', '>').replaceAll('&amp;', '&')

const pages = new Map(files.map((file) => {
  const html = read(file)
  const head = html.slice(0, html.indexOf('</head>'))
  const tags = [...head.matchAll(/<(link|meta)\s([^>]*)>/g)].map(([, , attributes]) => Object.fromEntries([...attributes.matchAll(/([\w:-]+)="([^"]*)"/g)].map(([, k, v]) => [k, decode(v)])))
  const all = (key, value) => tags.filter((t) => t[key] === value)
  const meta = (name) => [...all('property', name), ...all('name', name)].map((t) => t.content)
  return [address(file), { file, html, tags, all, meta, title: decode(head.match(/<title>([^<]*)/)[1]), schema: [...html.matchAll(/<script[^>]*application\/ld\+json[^>]*>(.*?)<\/script>/gs)].map((m) => JSON.parse(m[1])) }]
}))
const languages = (p) => Object.fromEntries(p.all('rel', 'alternate').filter((t) => t.hreflang).map((t) => [t.hreflang, new URL(t.href).href]))

test('every page has one canonical address, its own, and names its other language, which names it back', () => {
  assert.ok(pages.size > 100)
  for (const [url, p] of pages) {
    assert.deepEqual(p.all('rel', 'canonical').map((t) => new URL(t.href).href), [url])
    assert.deepEqual(p.meta('og:url').map((u) => new URL(u).href), [url])
    const l = languages(p)
    assert.equal(l[p.file.startsWith('en/') ? 'en' : 'ar'], url)
    assert.equal(l['x-default'], l.ar)
    for (const other of [l.ar, l.en]) assert.deepEqual(languages(pages.get(other) ?? assert.fail(`${url} names ${other}, which is no page`)), l)
  }
})

test('every page has its own title and description, and a picture that exists', () => {
  const seen = new Map()
  for (const [url, p] of pages) {
    for (const name of ['description', 'og:title', 'og:description', 'og:type', 'og:image', 'og:image:alt', 'og:locale', 'twitter:card']) {
      assert.equal(p.meta(name).length, 1, `${url}: ${name}`)
      assert.ok(p.meta(name)[0].trim(), `${url}: ${name}`)
    }
    const text = `${p.title}\n${p.meta('description')[0]}`
    assert.equal(seen.get(text), undefined, `${url} and ${seen.get(text)} have the same title and description`)
    seen.set(text, url)
    const image = p.meta('og:image')[0]
    assert.ok(image.startsWith(`${SITE}/og/`) && image.endsWith(p.file.startsWith('en/') ? '-en.png' : '-ar.png'), image)
    assert.ok(existsSync(path.join(DIR, new URL(image).pathname)), image)
  }
})

test('sitemap.xml lists exactly the pages, with their languages; robots.txt names it; the 404 page and the app shell are not in it', () => {
  const xml = read('sitemap.xml')
  const listed = [...xml.matchAll(/<url>(.*?)<\/url>/gs)].map(([, u]) => ({ loc: decode(u.match(/<loc>(.*?)<\/loc>/)[1]), lastmod: u.match(/<lastmod>(.*?)<\/lastmod>/)?.[1], languages: Object.fromEntries([...u.matchAll(/hreflang="(.*?)" href="(.*?)"/g)].map(([, l, h]) => [l, h])) }))
  assert.deepEqual(listed.map((u) => u.loc).sort(), [...pages.keys()].sort())
  for (const u of listed) assert.deepEqual(u.languages, languages(pages.get(u.loc)))
  // dates only where a page has one of its own
  const dated = listed.filter((u) => u.lastmod)
  assert.ok(dated.every((u) => /\/(help\/.+|privacy|terms)$/.test(u.loc) && /^\d{4}-\d\d-\d\d$/.test(u.lastmod)))
  assert.ok(dated.length > 90)
  assert.match(read('robots.txt'), /^Sitemap: https:\/\/trik\.chat\/sitemap\.xml$/m)
  assert.doesNotMatch(read('robots.txt'), /^Disallow: \S/m)
})

test('structured data: on the home and pricing pages, and it says what the page says', () => {
  const text = (p) => decode(p.html.slice(p.html.indexOf('<body')).replace(/<script.*?<\/script>/gs, '').replace(/<!--.*?-->/gs, '').replace(/<[^>]+>/g, '')).replace(/[⁦-⁩]/g, '')
  for (const [url, p] of pages) {
    const kind = /\/pricing$/.test(url) ? 'pricing' : url === `${SITE}/` || url === `${SITE}/en` ? 'home' : null
    if (!kind) { assert.equal(p.schema.length, 0, url); continue }
    assert.equal(p.schema.length, 1, url)
    const graph = p.schema[0]['@graph']
    const ids = graph.map((n) => n['@id'])
    assert.deepEqual(graph.map((n) => n['@type']), kind === 'home' ? ['Organization', 'WebSite', 'SoftwareApplication'] : ['Organization', 'SoftwareApplication', 'FAQPage'])
    for (const [, id] of JSON.stringify(graph).matchAll(/"publisher":\{"@id":"([^"]+)"/g)) assert.ok(ids.includes(id), id)
    assert.ok(existsSync(path.join(DIR, new URL(graph[0].logo.url).pathname)))
    const body = text(p)
    const app = graph.find((n) => n['@type'] === 'SoftwareApplication')
    for (const said of [app.description, ...app.featureList, ...(app.offers ?? []).flatMap((o) => o.description.split(' · '))]) assert.ok(body.includes(said), `${url} doesn't say: ${said}`)
    if (kind === 'home') { assert.equal(app.offers, undefined); continue }
    for (const o of graph[1].offers) {
      assert.equal(o.priceCurrency, 'EGP')
      assert.ok(body.includes(Number(o.price).toLocaleString('en-US')), `${url}: ${o.price} is not on the page`)
      assert.ok(body.includes(o.name))
    }
    for (const q of graph[2].mainEntity) {
      assert.ok(body.includes(q.name), q.name)
      assert.ok(body.includes(q.acceptedAnswer.text), q.acceptedAnswer.text)
    }
  }
})
