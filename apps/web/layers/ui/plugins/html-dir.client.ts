/**
 * Sets <html lang dir> before the first paint. These apps are client-only (ssr: false): the page shell has no
 * language, and the head manager fills it in a tick after the app has rendered. Until then an Arabic page was laid
 * out left-to-right in the Latin fonts, so every Arabic visit flashed LTR and downloaded two fonts it never used.
 * Shared by the seller app and Trik HQ (both extend this layer).
 */
export default defineNuxtPlugin({
  name: 'trik:html-dir',
  setup(nuxtApp) {
    const i18n = nuxtApp.$i18n as { localeProperties: { value: { code: string; language?: string; dir?: string } } }
    const { code, language, dir } = i18n.localeProperties.value
    document.documentElement.lang = language ?? code
    document.documentElement.dir = dir ?? 'ltr'
  },
})
