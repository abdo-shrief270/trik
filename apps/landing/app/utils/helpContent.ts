import meta from '#build/help/meta.mjs'
import loaders from '#build/help/loaders.mjs'
import type { GuideMeta, GuideSearchEntry, HelpLocale } from '~~/modules/help/types'

/**
 * The build templates written by modules/help from docs/guides, with their types (Nuxt declares every `#build/*.mjs`
 * template as untyped, so the shapes are given here, once).
 */
export const helpMeta = meta as Record<HelpLocale, GuideMeta[]>

/** One guide's HTML, in its own chunk: only the page that shows it downloads it. */
export const helpLoaders = loaders as Record<HelpLocale, Record<string, (() => Promise<{ default: string }>) | undefined>>

/** The search index of a language, downloaded when the visitor first uses the search box. */
export function loadHelpSearch(locale: HelpLocale): Promise<GuideSearchEntry[]> {
  const index = locale === 'en' ? import('#build/help/search-en.mjs') : import('#build/help/search-ar.mjs')
  return index.then((m) => m.default as GuideSearchEntry[])
}
