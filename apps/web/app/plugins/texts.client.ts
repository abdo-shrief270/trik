/**
 * The app's texts are a file of their own, and a lost one doesn't stop the app: it would open with the names of its texts
 * ("auth.signInTitle") on every button. Then it doesn't start: the first page says that Trik can't be reached
 * (app/spa-loading-template.html), and "Try again" gets the file.
 */
export default defineNuxtPlugin({
  name: 'trik:texts',
  setup(nuxtApp): Promise<never> | undefined {
    const i18n = nuxtApp.$i18n as { locale: { value: string }; getLocaleMessage: (locale: string) => object }
    if (Object.keys(i18n.getLocaleMessage(i18n.locale.value)).length) return
    window.dispatchEvent(new Event('trik:cannot-start'))
    return new Promise(() => {})
  },
})
