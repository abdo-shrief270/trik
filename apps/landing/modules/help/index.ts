import { addTemplate, defineNuxtModule, updateTemplates } from 'nuxt/kit'
import { resolve } from 'node:path'
import { brokenLinks, guidePath, HELP_LOCALES, loadGuides } from './guides'
import type { Guide, GuideMeta, HelpLocale } from './types'

/**
 * The Help Center's content: reads docs/guides at build time and hands the pages three things as build templates
 * (`#build/help/*`), so docs/guides stays the single source and nothing is fetched at run time:
 *   - meta.mjs: title, description, order, date, headings and related guides of every guide, per language;
 *   - <locale>/<slug>.mjs: one guide's HTML, loaded only by its own page (loaders.mjs);
 *   - search-<locale>.mjs: the search index, loaded when the visitor first uses the search box.
 * It also lists every guide page for prerendering.
 */
export default defineNuxtModule({
  meta: { name: 'trik-help' },
  setup(_options, nuxt) {
    const dir = resolve(nuxt.options.rootDir, '../../docs/guides')
    let cache: Record<HelpLocale, Guide[]> | null = null
    const guides = () => {
      if (!cache) {
        cache = { ar: loadGuides(dir, 'ar'), en: loadGuides(dir, 'en') }
        const broken = HELP_LOCALES.flatMap((locale) => brokenLinks(dir, locale, cache![locale]))
        if (broken.length) throw new Error(`docs/guides: links that lead nowhere:\n${broken.join('\n')}`)
      }
      return cache
    }
    const js = (value: unknown) => `export default ${JSON.stringify(value)}\n`
    const meta = ({ html: _html, search: _search, ...rest }: Guide): GuideMeta => rest

    addTemplate({ filename: 'help/meta.mjs', getContents: () => js({ ar: guides().ar.map(meta), en: guides().en.map(meta) }) })
    for (const locale of HELP_LOCALES) {
      addTemplate({ filename: `help/search-${locale}.mjs`, getContents: () => js(guides()[locale].filter((g) => g.slug !== 'index').map((g) => g.search)) })
      for (const guide of guides()[locale]) {
        addTemplate({ filename: `help/${locale}/${guide.slug}.mjs`, getContents: () => js(guides()[locale].find((g) => g.slug === guide.slug)?.html ?? '') })
      }
    }
    addTemplate({
      filename: 'help/loaders.mjs',
      getContents: () =>
        `export default {\n${HELP_LOCALES.map((locale) => `  ${locale}: {\n${guides()[locale].map((g) => `    ${JSON.stringify(g.slug)}: () => import('./${locale}/${g.slug}.mjs'),`).join('\n')}\n  },`).join('\n')}\n}\n`,
    })

    nuxt.options.nitro.prerender ??= {}
    nuxt.options.nitro.prerender.routes = [
      ...(nuxt.options.nitro.prerender.routes ?? []),
      ...HELP_LOCALES.flatMap((locale) => guides()[locale].map((g) => guidePath(locale, g.slug))),
    ]

    // `pnpm dev`: an edited guide shows up without a restart.
    nuxt.options.watch.push(`${dir}/**/*.md`)
    nuxt.hook('builder:watch', async (_event, path) => {
      if (!resolve(nuxt.options.rootDir, path).startsWith(dir)) return
      cache = null
      await updateTemplates({ filter: (t) => t.filename.startsWith('help/') })
    })
  },
})
