type SeoKey = 'home' | 'features' | 'how' | 'pricing' | 'privacy' | 'terms' | 'help'

interface Override {
  title?: string
  description?: string
  /** The picture a shared link shows (public/og, drawn by scripts/og.mjs). By default the page's own, else the home page's. */
  image?: OgImage
  /** The day a guide or a legal page changed (YYYY-MM-DD): the page's date for search engines, also in the sitemap. */
  updated?: string
}

/**
 * Title, description and what a shared link shows, in the current language. The canonical address, og:url and the links between
 * the languages come from useLocaleHead (app.vue); sitemap.xml is made from those at build time (modules/seo).
 */
export function usePageSeo(key: SeoKey, override?: Override) {
  const { t, locale } = useI18n()
  const { siteUrl } = useRuntimeConfig().public
  const title = computed(() => override?.title ?? t(`meta.${key}.title`))
  const description = computed(() => override?.description ?? t(`meta.${key}.description`))
  const image = override?.image ?? (isOgImage(key) ? key : 'home')
  useSeoMeta({
    title,
    description,
    ogTitle: title,
    ogDescription: description,
    ogType: override?.updated ? 'article' : 'website',
    ogSiteName: 'Trik',
    ogLocale: computed(() => (locale.value === 'ar' ? 'ar_EG' : 'en_US')),
    ogImage: computed(() => `${siteUrl}${ogImagePath(image, locale.value)}`),
    ogImageType: 'image/png',
    ogImageWidth: OG_WIDTH,
    ogImageHeight: OG_HEIGHT,
    ogImageAlt: title,
    twitterCard: 'summary_large_image',
    articleModifiedTime: override?.updated,
  })
}
