import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { Marked, type Token, type Tokens } from 'marked'
import type { Guide, GuideHeading, GuideSearchEntry, HelpLocale } from './types'

/**
 * docs/guides/<ar|en>/<slug>.md → the pages under /help. Runs at build time only (the Nuxt module next to this file
 * and the unit tests): the browser gets rendered HTML and a search index, never Markdown or a parser.
 *
 * The guides are our own files, written to docs/guides/README.md: front matter, one h1, sections at `##`, an
 * explicit `<a id>` before a section the seller app links to, and a last "Related guides" list.
 */
export const HELP_LOCALES: HelpLocale[] = ['ar', 'en']

/** The heading of the last section (docs/guides/README.md, "The shape of a guide"): shown as cards, not as text. */
const RELATED_TITLES = ['Related guides', 'أدلة ذات صلة']
const TABLE_LABEL: Record<HelpLocale, string> = { ar: 'جدول', en: 'Table' }

const escapeHtml = (s: string) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')

/** `/help/<slug>` in Arabic, `/en/help/<slug>` in English; `index` is the list itself. */
export function guidePath(locale: HelpLocale, slug: string, hash = ''): string {
  return `${locale === 'en' ? '/en' : ''}/help${slug === 'index' ? '' : `/${slug}`}${hash ? `#${hash}` : ''}`
}

/** A heading as an id: letters and digits of any script, words joined by `-`. */
export function slugify(text: string): string {
  return text.toLowerCase().replace(/[^\p{L}\p{N}\s-]/gu, '').trim().replace(/[\s-]+/g, '-')
}

export function parseFrontMatter(source: string): { data: Record<string, string>; body: string } {
  const match = source.match(/^---\n([\s\S]*?)\n---\n/)
  if (!match) return { data: {}, body: source }
  const data: Record<string, string> = {}
  for (const line of match[1]!.split('\n')) {
    const pair = line.match(/^([a-z]+):\s*(.*?)\s*(?:#.*)?$/)
    if (pair) data[pair[1]!] = pair[2]!
  }
  return { data, body: source.slice(match[0].length) }
}

/**
 * A link in a guide may be http, https, mailto, relative or a #anchor. Anything with another scheme (javascript:,
 * data:, vbscript:…) or starting with `//` is refused: the build fails instead of rendering it.
 */
export function isSafeHref(href: string): boolean {
  const h = href.trim()
  if (!h || h.startsWith('//')) return false
  const scheme = h.match(/^([a-z][a-z0-9+.-]*):/i)
  if (scheme) return ['http', 'https', 'mailto'].includes(scheme[1]!.toLowerCase())
  return ![...h].some((c) => c.charCodeAt(0) < 32) && !h.includes('\\')
}

/** `./orders.md#x` → the page of that guide in the same language. Anything else is left alone. */
function rewriteLink(href: string, locale: HelpLocale): { href: string; guide: string | null; hash: string } {
  const local = href.match(/^\.\/([a-z0-9-]+)\.md(?:#(.+))?$/)
  if (!local) return { href, guide: null, hash: '' }
  return { href: guidePath(locale, local[1]!, local[2] ?? ''), guide: local[1]!, hash: local[2] ?? '' }
}

/** The words of a block, without Markdown marks: what the search reads and shows. */
function plainText(tokens: Token[] | undefined): string {
  if (!tokens) return ''
  return tokens
    .map((t) => {
      if (t.type === 'table') {
        const table = t as Tokens.Table
        return [table.header, ...table.rows].map((row) => row.map((cell) => plainText(cell.tokens)).join(' · ')).join('\n')
      }
      if (t.type === 'list') return (t as Tokens.List).items.map((item) => plainText(item.tokens)).join('\n')
      if (t.type === 'html' || t.type === 'space') return ''
      if ('tokens' in t && t.tokens) return plainText(t.tokens)
      return 'text' in t ? String(t.text) : ''
    })
    .join(tokens.some((t) => t.type === 'paragraph' || t.type === 'list' || t.type === 'table') ? '\n' : '')
    .replace(/\n{2,}/g, '\n')
    .trim()
}

function linksIn(tokens: Token[] | undefined, out: string[] = []): string[] {
  for (const t of tokens ?? []) {
    if (t.type === 'link') out.push((t as Tokens.Link).href)
    if (t.type === 'list') for (const item of (t as Tokens.List).items) linksIn(item.tokens, out)
    else if ('tokens' in t) linksIn(t.tokens, out)
  }
  return out
}

type HeadingToken = Tokens.Heading & { id?: string }

export function parseGuide(source: string, slug: string, locale: HelpLocale): Guide {
  const { data, body } = parseFrontMatter(source)
  const md = new Marked({ gfm: true })
  const tokens = md.lexer(body)

  // Ids the app links to are taken first, so a slug made from another heading can never claim one.
  const explicit = [...body.matchAll(/^<a id="([a-z0-9-]+)"><\/a>\s*$/gm)].map((m) => m[1]!)
  const used = new Set(explicit)
  const unique = (base: string, n: number) => {
    let id = base || `section-${n}`
    for (let i = 2; used.has(id); i++) id = `${base || `section-${n}`}-${i}`
    used.add(id)
    return id
  }

  const kept: Token[] = []
  const headings: GuideHeading[] = []
  const sections: GuideSearchEntry['sections'] = []
  const related: string[] = []
  let pendingId: string | null = null
  let inRelated = false
  let section: GuideSearchEntry['sections'][number] | null = null

  for (const token of tokens) {
    // `<a id="x"></a>` on its own line (a paragraph to the parser): the id of the heading that follows.
    const anchor = token.raw.trim().match(/^<a id="([a-z0-9-]+)"><\/a>$/)
    if (anchor) {
      pendingId = anchor[1]!
      continue
    }
    if (token.type === 'html') throw new Error(`${locale}/${slug}.md: raw HTML is not allowed in a guide (${token.raw.trim().slice(0, 60)})`)
    if (token.type === 'heading') {
      const heading = token as HeadingToken
      const text = plainText(heading.tokens)
      if (heading.depth === 1) continue // the page draws the title itself
      if (heading.depth === 2) inRelated = RELATED_TITLES.includes(text)
      if (inRelated) continue
      if (heading.depth > 3) throw new Error(`${locale}/${slug}.md: headings go down to ### only ("${text}")`)
      heading.id = pendingId ?? unique(slugify(text), headings.length + 1)
      pendingId = null
      headings.push({ id: heading.id, text, level: heading.depth as 2 | 3 })
      section = { id: heading.id, heading: text, text: '' }
      sections.push(section)
      kept.push(heading)
      continue
    }
    if (inRelated) {
      for (const href of linksIn([token])) {
        const guide = rewriteLink(href, locale).guide
        if (guide && guide !== slug && !related.includes(guide)) related.push(guide)
      }
      continue
    }
    kept.push(token)
    const text = plainText([token])
    if (!text) continue
    if (!section) sections.push((section = { id: '', heading: '', text: '' }))
    section.text += (section.text ? '\n' : '') + text
  }

  md.use({
    renderer: {
      // The heading is its own link, so a reader can copy the address of a section.
      heading(token) {
        const { id, depth, tokens: inline } = token as HeadingToken
        return `<h${depth} id="${id}"><a href="#${id}">${this.parser.parseInline(inline)}</a></h${depth}>\n`
      },
      link({ href, tokens: inline }) {
        if (!isSafeHref(href)) throw new Error(`Unsafe link in a guide (allowed: http, https, mailto, relative, #): ${href}`)
        const link = rewriteLink(href, locale)
        const external = /^https?:\/\//.test(link.href)
        return `<a href="${escapeHtml(link.href)}"${external ? ' target="_blank" rel="noopener"' : ''}>${this.parser.parseInline(inline)}</a>`
      },
      // A wide table scrolls inside its own box instead of widening a phone page; the box takes keyboard focus.
      table(token) {
        const cell = (c: Tokens.TableCell, tag: 'th' | 'td') => `<${tag}${tag === 'th' ? ' scope="col"' : ''}>${this.parser.parseInline(c.tokens)}</${tag}>`
        const head = `<thead><tr>${token.header.map((c) => cell(c, 'th')).join('')}</tr></thead>`
        const rows = token.rows.map((row) => `<tr>${row.map((c) => cell(c, 'td')).join('')}</tr>`).join('')
        return `<div class="help-table" role="group" tabindex="0" aria-label="${TABLE_LABEL[locale]}"><table>${head}<tbody>${rows}</tbody></table></div>\n`
      },
      image() {
        throw new Error(`${locale}/${slug}.md: guides have no images (docs/guides/README.md)`)
      },
    },
  })

  const title = data.title ?? ''
  const description = data.description ?? ''
  return {
    slug,
    title,
    description,
    order: Number(data.order ?? 0),
    updated: data.updated ?? '',
    headings,
    related,
    html: md.parser(kept),
    search: { slug, title, description, sections },
  }
}

/** Every seller guide of a language, in list order. `index.md` is the list itself (order 0) and comes first. */
export function loadGuides(dir: string, locale: HelpLocale): Guide[] {
  const folder = join(dir, locale)
  return readdirSync(folder)
    .filter((name) => name.endsWith('.md'))
    .map((name) => parseGuide(readFileSync(join(folder, name), 'utf8'), name.slice(0, -3), locale))
    .sort((a, b) => a.order - b.order || a.slug.localeCompare(b.slug))
}

/** Links between guides that lead nowhere: a missing guide or a missing section. Empty when all is well. */
export function brokenLinks(dir: string, locale: HelpLocale, guides: Guide[]): string[] {
  const ids = new Map(guides.map((g) => [g.slug, new Set(g.headings.map((h) => h.id))]))
  const broken: string[] = []
  for (const guide of guides) {
    const { body } = parseFrontMatter(readFileSync(join(dir, locale, `${guide.slug}.md`), 'utf8'))
    for (const href of linksIn(new Marked({ gfm: true }).lexer(body))) {
      if (!isSafeHref(href)) {
        broken.push(`${locale}/${guide.slug}.md → ${href} (scheme not allowed)`)
        continue
      }
      if (/^(https?:|mailto:)/i.test(href)) continue
      const link = rewriteLink(href, locale)
      if (!link.guide || !ids.has(link.guide) || (link.hash && !ids.get(link.guide)!.has(link.hash))) broken.push(`${locale}/${guide.slug}.md → ${href}`)
    }
  }
  return broken
}
