import tailwindcss from '@tailwindcss/vite'

// The platform admin app (trikhq.cloud, ADR 0013): for Trik staff only, on its own domain, entirely behind one
// Cloudflare Access application. The admin API is served from the same origin (trikhq.cloud/v1/admin, proxied by the
// edge), with a short-lived bearer token (POST /v1/admin/session) kept in sessionStorage: it shares no domain, cookie
// or session with the seller app. The UI comes from the seller app's design system layer.
export default defineNuxtConfig({
  compatibilityDate: '2025-07-15',
  ssr: false,
  devtools: { enabled: false },
  extends: ['../web/layers/ui'],
  modules: ['@nuxtjs/i18n', '@nuxt/fonts', '@nuxt/eslint'],
  css: ['~/assets/css/main.css'],
  vite: { plugins: [tailwindcss()] },
  app: {
    head: {
      title: 'Trik admin',
      meta: [
        { name: 'viewport', content: 'width=device-width, initial-scale=1' },
        { name: 'robots', content: 'noindex, nofollow' },
        { name: 'referrer', content: 'no-referrer' },
        { name: 'theme-color', content: '#2A2740' },
      ],
      link: [{ rel: 'icon', type: 'image/svg+xml', href: '/favicon.svg' }],
      // The theme (light, dark or the device's) is set on <html> before the first paint, by a file and not an
      // inline script, so the Content-Security-Policy stays as it is (layers/ui/public/theme.js).
      script: [{ src: '/theme.js', tagPosition: 'head' }],
    },
  },
  // Self-hosted at build time: no request to Google. Only what the UI draws: upright styles, the
  // Latin and Arabic subsets (Geist and Cairo), and the weights the classes use (font-normal / medium / semibold / bold). A weight or subset added here costs every seller a download: check the usage first.
  fonts: {
    defaults: { styles: ['normal'] },
    families: [
      { name: 'Geist', weights: [400, 500, 600, 700], subsets: ['latin', 'latin-ext'] },
      { name: 'Cairo', weights: [400, 500, 600, 700], subsets: ['arabic', 'latin'] },
    ],
  },
  i18n: {
    defaultLocale: 'en',
    strategy: 'no_prefix',
    langDir: 'locales',
    detectBrowserLanguage: { useCookie: true, cookieKey: 'trik_admin_locale', fallbackLocale: 'en', redirectOn: 'root' },
    locales: [
      { code: 'en', language: 'en-US', dir: 'ltr', name: 'English', file: 'en.json' },
      { code: 'ar', language: 'ar-EG', dir: 'rtl', name: 'العربية', file: 'ar.json' },
    ],
  },
  runtimeConfig: {
    public: {
      // NUXT_PUBLIC_API_BASE: https://trikhq.cloud/v1 in production (same origin)
      apiBase: 'http://localhost:8080/v1',
      // NUXT_PUBLIC_CENTRIFUGO_URL: wss://trikhq.cloud/connection/websocket in production (same origin, behind Cloudflare Access)
      centrifugoUrl: 'ws://localhost:8000/connection/websocket',
      // NUXT_PUBLIC_SITE_URL: the marketing site, for the links made on Reels and posts
      siteUrl: 'https://trik.chat',
    },
  },
  typescript: { strict: true },
})
