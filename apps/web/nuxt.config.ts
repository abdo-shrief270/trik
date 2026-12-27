import { execFileSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'
import tailwindcss from '@tailwindcss/vite'

// The seller web app (app.trik.chat). A single-page app: it talks to the API with the Sanctum session cookie
// (credentials + XSRF), so no server ever holds the session. Layers in ./layers register automatically.
export default defineNuxtConfig({
  compatibilityDate: '2025-07-15',
  ssr: false,
  devtools: { enabled: false },
  modules: ['@nuxtjs/i18n', '@pinia/nuxt', '@nuxt/fonts', '@nuxt/eslint'],
  css: ['~/assets/css/main.css'],
  vite: { plugins: [tailwindcss()] },
  app: {
    head: {
      title: 'Trik',
      meta: [
        { name: 'viewport', content: 'width=device-width, initial-scale=1, viewport-fit=cover' },
        { name: 'robots', content: 'noindex' },
        { name: 'theme-color', content: '#14121F' },
      ],
      link: [
        { rel: 'icon', type: 'image/svg+xml', href: '/favicon.svg' },
      ],
      // The theme (light, dark or the device's) is set on <html> before the first paint, by a file and not an
      // inline script, so the Content-Security-Policy stays as it is (layers/ui/public/theme.js).
      script: [{ src: '/theme.js', tagPosition: 'head' }],
    },
  },
  // Self-hosted at build time: sellers' browsers never call Google. Only what the UI draws: upright styles, the
  // Latin and Arabic subsets (Geist and Cairo), and the weights the classes use (font-normal / medium / semibold / bold). A weight or subset added here costs every seller a download: check the usage first.
  fonts: {
    defaults: { styles: ['normal'] },
    families: [
      { name: 'Geist', weights: [400, 500, 600, 700], subsets: ['latin', 'latin-ext'] },
      { name: 'Cairo', weights: [400, 500, 600, 700], subsets: ['arabic', 'latin'] },
    ],
  },
  i18n: {
    defaultLocale: 'ar',
    // Stable URLs (emails link to /reset-password and /verified); the language lives in a cookie.
    strategy: 'no_prefix',
    langDir: 'locales',
    detectBrowserLanguage: { useCookie: true, cookieKey: 'trik_locale', fallbackLocale: 'ar', redirectOn: 'root' },
    locales: [
      { code: 'ar', language: 'ar-EG', dir: 'rtl', name: 'العربية', file: 'ar.json' },
      { code: 'en', language: 'en-US', dir: 'ltr', name: 'English', file: 'en.json' },
    ],
  },
  runtimeConfig: {
    public: {
      // NUXT_PUBLIC_API_BASE. The CSRF cookie route is on the same origin, without /v1.
      apiBase: 'http://localhost:8080/v1',
      centrifugoUrl: 'ws://localhost:8000/connection/websocket',
      // NUXT_PUBLIC_SITE_URL: the marketing site (terms and privacy policy live there).
      siteUrl: 'https://trik.chat',
      // NUXT_PUBLIC_HELP_URL: the Help Center on the marketing site (Arabic; English is the same path under /en).
      // Every in-app guide link is built from it (app/utils/help.ts).
      helpUrl: 'https://trik.chat/help',
      // NUXT_PUBLIC_SUPPORT_WHATSAPP: Trik support's WhatsApp number (digits), for the suspension banner's button.
      supportWhatsapp: '',
      // NUXT_PUBLIC_STATUS_URL: the public status page (services/status-worker). Empty hides every link to it.
      statusUrl: 'https://status.trikhq.cloud',
      // NUXT_PUBLIC_TURNSTILE_SITE_KEY: the bot check's public key, for `pnpm dev` only. A server's own key comes from its edge
      // (/bot-check.json), so one build serves every server (layers/auth/utils/botCheck.ts).
      turnstileSiteKey: '',
      // NUXT_PUBLIC_APP_VERSION: the release, sent with support requests
      appVersion: '',
    },
  },
  typescript: { strict: true },
  hooks: {
    // Sellers download the WordPress plugin from this app (Settings › Stores): its zip is built from the same commit,
    // always the same bytes (integrations/woocommerce/build.mjs). Without the plugin's folder the build fails.
    'build:before': () => {
      const at = (path: string) => fileURLToPath(new URL(path, import.meta.url))
      execFileSync(process.execPath, [at('../../integrations/woocommerce/build.mjs'), at('./public/downloads/trik-woocommerce.zip')], { stdio: 'inherit' })
    },
  },
  // The kit preview (/dev/kit, every Ui* component) is a development page: production builds leave it out.
  // TRIK_KIT_PREVIEW=1 pnpm generate builds it in, for screenshots.
  $production: { ignore: process.env.TRIK_KIT_PREVIEW ? [] : ['**/pages/dev/**'] },
})
