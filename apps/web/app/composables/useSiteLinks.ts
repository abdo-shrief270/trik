/**
 * The links out of the app that every signed-out page has in its footer: Help, the status page, privacy and terms.
 * The marketing site is Arabic at the root and English under /en. `status` is null when no status page is set.
 */
export function useSiteLinks() {
  const { locale } = useI18n()
  const config = useRuntimeConfig().public
  const page = (doc: 'terms' | 'privacy') => `${config.siteUrl}${locale.value === 'en' ? '/en' : ''}/${doc}`
  return {
    help: computed(() => helpUrl('index', locale.value)),
    status: computed(() => (config.statusUrl ? `${config.statusUrl}${locale.value === 'en' ? '/en' : ''}` : null)),
    privacy: computed(() => page('privacy')),
    terms: computed(() => page('terms')),
  }
}
