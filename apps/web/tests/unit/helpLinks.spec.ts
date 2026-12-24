import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import { HELP_GUIDES, HELP_TOPICS, helpTopicForPath } from '../../app/utils/help'
import { SETTINGS_NAV, SHELL_NAV } from '../../app/utils/shell'

/**
 * Every link to a guide leads somewhere: from the seller app (`helpUrl`), from Trik's emails (`MailLinks::help`) and
 * from one guide to another. The guides and their anchors themselves are checked in shell.spec.ts.
 */
const web = resolve(import.meta.dirname, '../..')
const repo = resolve(web, '../..')
const guides = join(repo, 'docs/guides')

function files(dir: string, ends: RegExp): string[] {
  return readdirSync(dir).flatMap((name) => {
    if (['node_modules', 'vendor', '.nuxt', '.output'].includes(name)) return []
    const path = join(dir, name)
    return statSync(path).isDirectory() ? files(path, ends) : ends.test(name) ? [path] : []
  })
}

const slugs = (locale: string) => readdirSync(join(guides, locale)).filter((f) => f.endsWith('.md')).map((f) => f.slice(0, -3)).sort()

describe('links to the guides', () => {
  it('the app only asks for topics that exist', () => {
    const used = [...files(join(web, 'app'), /\.(vue|ts)$/), ...files(join(web, 'layers'), /\.(vue|ts)$/)]
      .flatMap((f) => [...readFileSync(f, 'utf8').matchAll(/helpUrl\(\s*'([^']+)'/g)].map((m) => ({ file: f.slice(web.length + 1), topic: m[1]! })))
    expect(used.length).toBeGreaterThan(50)
    expect(used.filter((u) => !(u.topic in HELP_TOPICS))).toEqual([])
  })

  it('the emails only link to guides that exist', () => {
    const used = [...files(join(repo, 'apps/api/app'), /\.php$/), ...files(join(repo, 'apps/api/modules'), /\.php$/)]
      .flatMap((f) => [...readFileSync(f, 'utf8').matchAll(/MailLinks::help\('([^']+)'\)/g)].map((m) => m[1]!))
    expect(used.length).toBeGreaterThan(0)
    for (const slug of used) expect(HELP_GUIDES as readonly string[]).toContain(slug)
  })

  it('every guide in the folder is listed, in both languages', () => {
    const listed = [...HELP_GUIDES, 'index'].sort()
    expect(slugs('ar')).toEqual(listed)
    expect(slugs('en')).toEqual(listed)
    for (const locale of ['ar', 'en']) {
      const index = readFileSync(join(guides, locale, 'index.md'), 'utf8')
      for (const slug of HELP_GUIDES) expect(index, `${locale}/index.md lists ${slug}`).toContain(`(./${slug}.md)`)
    }
  })

  it('both languages of a guide have the same place in the list', () => {
    const order = (locale: string, slug: string) => readFileSync(join(guides, locale, `${slug}.md`), 'utf8').match(/^order: (\S+)$/m)?.[1]
    for (const slug of HELP_GUIDES) expect(order('ar', slug), slug).toBe(order('en', slug))
  })

  it('a guide only links to guides and sections that exist', () => {
    const broken: string[] = []
    for (const locale of ['ar', 'en']) {
      for (const slug of slugs(locale)) {
        const text = readFileSync(join(guides, locale, `${slug}.md`), 'utf8')
        // the Help Center's build wants the file in the link, also for a section of the same guide: ./orders.md#export
        for (const [link] of text.matchAll(/\]\(#[^)]*\)/g)) broken.push(`${locale}/${slug}: ${link}`)
        for (const [, to, anchor] of text.matchAll(/\]\(\.\/([a-z0-9-]+)\.md(?:#([^)]+))?\)/g)) {
          if (!slugs(locale).includes(to!)) broken.push(`${locale}/${slug}: ${to}`)
          // explicit anchors only: a heading's own words may change
          else if (anchor && !readFileSync(join(guides, locale, `${to}.md`), 'utf8').includes(`<a id="${anchor}"></a>`)) broken.push(`${locale}/${slug}: ${to}#${anchor}`)
        }
      }
    }
    expect(broken).toEqual([])
  })

  it('Help › Guide to this page finds a guide on every page of the menus', () => {
    const pages = [...SHELL_NAV.map((i) => i.to), ...SETTINGS_NAV.flatMap((g) => g.items.map((i) => i.to))]
    expect(pages.filter((p) => helpTopicForPath(p) === null)).toEqual([])
  })
})
