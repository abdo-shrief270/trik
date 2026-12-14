import type { GuideMeta, HelpLocale } from '~~/modules/help/types'

/** The guides of the current language (built from docs/guides by modules/help) and the links between them. */
export function useHelp() {
  const { locale } = useI18n()
  const localePath = useLocalePath()
  const config = useRuntimeConfig()

  const lang = computed<HelpLocale>(() => (locale.value === 'en' ? 'en' : 'ar'))
  /** Every guide in list order, without the list page itself. */
  const guides = computed(() => helpMeta[lang.value].filter((g) => g.slug !== 'index'))
  const index = computed(() => helpMeta[lang.value].find((g) => g.slug === 'index'))
  const bySlug = computed(() => new Map(guides.value.map((g) => [g.slug, g])))
  const pick = (slugs: readonly string[]) => slugs.map((s) => bySlug.value.get(s)).filter((g): g is GuideMeta => !!g)

  const guideLink = (slug: string, hash = '') => `${localePath(`/help/${slug}`)}${hash ? `#${hash}` : ''}`
  /** Where a signed-in seller writes to Trik support (docs/guides: get-support). */
  const supportUrl = computed(() => `${String(config.public.appUrl).replace(/\/+$/, '')}/support`)

  return { lang, guides, index, bySlug, pick, guideLink, supportUrl }
}

/** A guide's date in the reader's language, with Western digits (brand rule). */
export function formatHelpDate(day: string, locale: string): string {
  return new Intl.DateTimeFormat(locale === 'ar' ? 'ar-EG-u-nu-latn' : 'en-GB', { dateStyle: 'long', timeZone: 'UTC' }).format(new Date(`${day}T00:00:00Z`))
}
