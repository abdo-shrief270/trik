import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { HELP_CATEGORIES, HELP_POPULAR, HELP_SUPPORT_GUIDE, expandSearchWord, normalizeSearch, prepareHelpSearch, searchHelp } from '../../app/utils/help'
import { isSafeHref, brokenLinks, guidePath, HELP_LOCALES, loadGuides, parseGuide, slugify } from '../../modules/help/guides'
import ar from '../../i18n/locales/ar.json'
import en from '../../i18n/locales/en.json'

/**
 * The Help Center is built from docs/guides (modules/help). These tests read the real guides, so a guide that is
 * renamed, loses a section the seller app links to, or links to a page that is not there fails here.
 */
const repo = join(import.meta.dirname, '../../../..')

/**
 * The seller app's list of guides and topics (apps/web/app/utils/help.ts), read as text: importing a file of another
 * Nuxt app needs that app's generated tsconfig (.nuxt), which this app's CI job does not have. Both are plain literals.
 */
const webHelp = readFileSync(join(repo, 'apps/web/app/utils/help.ts'), 'utf8')
const literal = <T>(pattern: RegExp): T => {
  const source = webHelp.match(pattern)?.[1]
  if (!source) throw new Error(`apps/web/app/utils/help.ts: ${pattern} not found`)
  return new Function(`return ${source}`)() as T
}
const HELP_GUIDES = literal<string[]>(/export const HELP_GUIDES = (\[[\s\S]*?\]) as const/)
const HELP_TOPICS = literal<Record<string, { guide: string | null; anchor?: string }>>(/export const HELP_TOPICS = (\{[\s\S]*?\n\}) as const/)
const dir = join(repo, 'docs/guides')
const guides = { ar: loadGuides(dir, 'ar'), en: loadGuides(dir, 'en') }

describe('guides → pages', () => {
  it('reads a guide: front matter, headings with ids, related guides, links to pages', () => {
    const guide = parseGuide(
      [
        '---', 'title: Orders', 'description: Find orders.', 'order: 10', 'updated: 2026-12-14', '---', '',
        '# Orders', '', '## What it\'s for', '', 'See **Orders** and [the inbox](./inbox.md#reply).', '',
        '<a id="find"></a>', '', '## Find an order', '', '1. Open [all guides](./index.md).', '', '### Find an order', '',
        '| Status | Meaning |', '|---|---|', '| **New** | Just in |', '', '## Related guides', '', '- [The inbox](./inbox.md)', '- [Orders](./orders.md)', '',
      ].join('\n'),
      'orders',
      'en',
    )
    expect(guide).toMatchObject({ slug: 'orders', title: 'Orders', description: 'Find orders.', order: 10, updated: '2026-12-14', related: ['inbox'] })
    expect(guide.headings).toEqual([
      { id: 'what-its-for', text: 'What it\'s for', level: 2 },
      { id: 'find', text: 'Find an order', level: 2 },
      { id: 'find-an-order', text: 'Find an order', level: 3 },
    ])
    expect(guide.html).not.toContain('<h1')
    expect(guide.html).not.toContain('Related guides')
    expect(guide.html).toContain('<h2 id="find"><a href="#find">Find an order</a></h2>')
    expect(guide.html).toContain('<a href="/en/help/inbox#reply">the inbox</a>')
    expect(guide.html).toContain('<a href="/en/help">all guides</a>')
    expect(guide.html).toContain('<div class="help-table" role="group" tabindex="0" aria-label="Table"><table>')
    expect(guide.search.sections.map((s) => s.id)).toEqual(['what-its-for', 'find', 'find-an-order'])
    expect(guide.search.sections[0]!.text).toBe('See Orders and the inbox.')
    expect(guide.search.sections[2]!.text).toContain('New · Just in')
  })

  it('makes ids from headings in any script, and paths per language', () => {
    expect(slugify('What each status means')).toBe('what-each-status-means')
    expect(slugify('مشاكل شائعة وحلولها')).toBe('مشاكل-شائعة-وحلولها')
    expect(slugify('"Sent. We\'ll answer here."')).toBe('sent-well-answer-here')
    expect(guidePath('ar', 'inbox')).toBe('/help/inbox')
    expect(guidePath('en', 'inbox', 'reply')).toBe('/en/help/inbox#reply')
    expect(guidePath('en', 'index')).toBe('/en/help')
  })

  it('refuses raw HTML and images in a guide', () => {
    expect(() => parseGuide('# T\n\n<div>x</div>\n', 't', 'en')).toThrow(/raw HTML/)
    expect(() => parseGuide('# T\n\n![shot](./a.png)\n', 't', 'en').html).toThrow(/no images/)
  })

  it.each(HELP_LOCALES)('%s: every guide has a title, a description, a date, sections and unique heading ids', (locale) => {
    expect(guides[locale][0]!.slug).toBe('index')
    for (const guide of guides[locale]) {
      expect(guide.title, guide.slug).not.toBe('')
      expect(guide.description, guide.slug).not.toBe('')
      expect(guide.updated, guide.slug).toMatch(/^\d{4}-\d{2}-\d{2}$/)
      expect(guide.headings.length, guide.slug).toBeGreaterThan(0)
      const ids = guide.headings.map((h) => h.id)
      expect(new Set(ids).size, guide.slug).toBe(ids.length)
      for (const id of ids) expect(id, guide.slug).not.toMatch(/[\s#"<>]/)
      expect(guide.html, guide.slug).not.toMatch(/<h1|\.md["#]|<a id=/)
      expect(guide.related.length, `${guide.slug}: related guides`).toBeGreaterThan(0)
      for (const slug of guide.related) expect(guides[locale].map((g) => g.slug), `${guide.slug} → ${slug}`).toContain(slug)
    }
  })

  it.each(HELP_LOCALES)('%s: no link between guides leads nowhere', (locale) => {
    expect(brokenLinks(dir, locale, guides[locale])).toEqual([])
  })

  it('both languages have the same guides in the same order', () => {
    expect(guides.ar.map((g) => g.slug)).toEqual(guides.en.map((g) => g.slug))
  })
})

// apps/web/app/utils/help.ts: the seller app opens <help>/<guide>#<anchor>. Every one must be a page and a heading.
describe('the seller app\'s help links', () => {
  it('reads the app\'s guides and topics', () => {
    expect(HELP_GUIDES.length).toBeGreaterThanOrEqual(15)
    expect(Object.keys(HELP_TOPICS).length).toBeGreaterThan(HELP_GUIDES.length)
    expect(Object.values(HELP_TOPICS).filter((t) => t.anchor).length).toBeGreaterThanOrEqual(8)
    expect(HELP_TOPICS['message-window']).toEqual({ guide: 'message-templates', anchor: '24-hour-window' })
  })

  it.each(HELP_LOCALES)('%s: every guide in HELP_GUIDES is a page', (locale) => {
    const pages = guides[locale].map((g) => g.slug)
    for (const slug of HELP_GUIDES) expect(pages, slug).toContain(slug)
    expect([...pages].sort()).toEqual([...HELP_GUIDES, 'index'].sort())
  })

  it.each(HELP_LOCALES)('%s: every topic resolves to a page, and its anchor to a heading on that page', (locale) => {
    for (const [topic, entry] of Object.entries(HELP_TOPICS)) {
      const guide = guides[locale].find((g) => g.slug === (entry.guide ?? 'index'))
      expect(guide, `${topic}: ${entry.guide}`).toBeDefined()
      if (!entry.anchor) continue
      expect(guide!.headings.map((h) => h.id), `${topic}: ${entry.guide}#${entry.anchor}`).toContain(entry.anchor)
      expect(guide!.html, `${topic}: ${entry.guide}#${entry.anchor}`).toMatch(new RegExp(`<h[23] id="${entry.anchor}">`))
    }
  })
})

describe('the help index', () => {
  it('puts every guide in exactly one category, each with a title in both languages', () => {
    const listed = HELP_CATEGORIES.flatMap((c) => [...c.guides])
    expect([...listed].sort()).toEqual(guides.en.filter((g) => g.slug !== 'index').map((g) => g.slug).sort())
    expect(new Set(listed).size).toBe(listed.length)
    for (const c of HELP_CATEGORIES) {
      for (const copy of [ar, en]) {
        expect(copy.help.categories[c.id].title, c.id).toBeTruthy()
        expect(copy.help.categories[c.id].body, c.id).toBeTruthy()
      }
    }
    for (const slug of [...HELP_POPULAR, HELP_SUPPORT_GUIDE]) expect(listed).toContain(slug)
  })
})

describe('search', () => {
  it('normalises Arabic letters, diacritics, digits and case', () => {
    expect(normalizeSearch('أَحْمَد إبراهيم آدم')).toBe('احمد ابراهيم ادم')
    expect(normalizeSearch('مستشفى')).toBe(normalizeSearch('مستشفي'))
    expect(normalizeSearch('الرسالة')).toBe(normalizeSearch('الرساله'))
    expect(normalizeSearch('مسؤول')).toBe('مسوول')
    expect(normalizeSearch('الـ ٢٤ ساعة')).toBe(normalizeSearch('ال 24 ساعه'))
    expect(normalizeSearch('۲۴')).toBe('24')
    expect(normalizeSearch('  WhatsApp, 24-Hour!  ')).toBe('whatsapp 24 hour')
  })

  const index = { ar: prepareHelpSearch(guides.ar.map((g) => g.search)), en: prepareHelpSearch(guides.en.map((g) => g.search)) }

  it('finds a guide by its title, a section by its heading, and text in the body', () => {
    expect(searchHelp(index.en, 'inbox')[0]).toMatchObject({ slug: 'inbox', sectionId: '' })
    expect(searchHelp(index.en, '24-hour window').slice(0, 2).map((r) => `${r.slug}#${r.sectionId}`)).toEqual(['message-templates#', 'message-templates#24-hour-window'])
    expect(searchHelp(index.en, 'keyboard shortcuts').map((r) => `${r.slug}#${r.sectionId}`)).toContain('confirmation-board#keyboard-shortcuts')
    expect(searchHelp(index.en, 'myshopify').length).toBeGreaterThan(0)
    expect(searchHelp(index.en, 'myshopify')[0]!.snippet.toLowerCase()).toContain('myshopify')
  })

  it('finds Arabic however the letters and digits are typed', () => {
    const typed = searchHelp(index.ar, 'نافذه ال ٢٤ ساعه').map((r) => `${r.slug}#${r.sectionId}`)
    expect(typed).toContain('message-templates#24-hour-window')
    expect(searchHelp(index.ar, 'الرسايل')[0]).toMatchObject({ slug: 'inbox' })
    expect(searchHelp(index.ar, 'إعدادات').length).toBe(searchHelp(index.ar, 'اعدادات').length)
    expect(searchHelp(index.ar, 'اعدادات').length).toBeGreaterThan(0)
  })

  it('needs every word, caps the list, and returns nothing for an empty or unknown query', () => {
    expect(searchHelp(index.en, '   ')).toEqual([])
    expect(searchHelp(index.en, 'zzzqqq')).toEqual([])
    expect(searchHelp(index.en, 'inbox zzzqqq')).toEqual([])
    const many = searchHelp(index.en, 'order', 5)
    expect(many).toHaveLength(5)
    for (const slug of new Set(many.map((r) => r.slug))) expect(many.filter((r) => r.slug === slug).length).toBeLessThanOrEqual(2)
  })
})

describe('where the site is built', () => {
  it('the edge image and CI get docs/guides, which the landing reads at build time', () => {
    expect(readFileSync(join(repo, 'infra/edge/Dockerfile'), 'utf8')).toContain('COPY docs/guides docs/guides')
    const ignore = readFileSync(join(repo, '.dockerignore'), 'utf8')
    expect(ignore).toContain('!docs/guides')
    expect(readFileSync(join(repo, '.github/workflows/landing.yml'), 'utf8')).toContain('docs/guides/**')
  })
})

describe('search synonyms (Egyptian colloquial)', () => {
  it('maps what people type to the guides\' words, after normalising', () => {
    expect(expandSearchWord(normalizeSearch('اقفال'))).toContain(normalizeSearch('إغلاق'))
    expect(expandSearchWord(normalizeSearch('الأوردر'))).toContain(normalizeSearch('الطلب'))
    expect(expandSearchWord(normalizeSearch('اوردر'))).toContain(normalizeSearch('الطلب'))
    expect(expandSearchWord(normalizeSearch('شحنه'))).toContain(normalizeSearch('الشحن'))
    expect(expandSearchWord(normalizeSearch('مندوب'))).toContain(normalizeSearch('شركة الشحن'))
    expect(expandSearchWord('inbox')).toEqual(['inbox'])
  })

  it('finds a section by the colloquial word', () => {
    const index = prepareHelpSearch([{ slug: 'orders', title: 'الطلبات', description: 'x', sections: [{ id: 'close', heading: 'إغلاق الطلب', text: 'إغلاق الطلب بعد التسليم' }] }] as never)
    expect(searchHelp(index, 'اقفال الاوردر').map((r) => r.slug)).toEqual(['orders'])
    expect(searchHelp(index, 'مندوب')).toEqual([])
  })
})

describe('guide link schemes', () => {
  it('allows http, https, mailto, relative and anchors only', () => {
    for (const ok of ['https://trik.chat', 'http://a.b/c', 'mailto:a@b.c', './orders.md#x', '../a', '/help/x', '#top', 'page.html']) expect(isSafeHref(ok), ok).toBe(true)
    for (const bad of ['javascript:alert(1)', 'JaVaScript:x', 'data:text/html,x', 'vbscript:x', '//evil.test', 'ftp://x', '', 'file:///etc/passwd']) expect(isSafeHref(bad), bad).toBe(false)
  })

  it('fails the build for a guide with an unsafe link', () => {
    expect(() => parseGuide('---\ntitle: T\ndescription: D\norder: 1\nupdated: 2026-01-01\n---\n# T\n\n## A\n\n[x](javascript:alert(1))\n', 'x', 'en')).toThrow(/Unsafe link/)
  })
})
