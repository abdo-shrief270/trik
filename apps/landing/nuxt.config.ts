import tailwindcss from '@tailwindcss/vite'

// trik.chat marketing site: static (nuxt generate), Arabic first, English under /en.
export default defineNuxtConfig({
  compatibilityDate: '2025-07-15',
  devtools: { enabled: false },
  modules: ['@nuxtjs/i18n', '@nuxt/fonts', '@vueuse/nuxt', '@nuxt/eslint'],
  css: ['~/assets/css/main.css'],
  vite: { plugins: [tailwindcss()] },

  app: {
    pageTransition: { name: 'page', mode: 'out-in' },
    head: {
      htmlAttrs: { lang: 'ar', dir: 'rtl' }, // the static 404.html has only these; every page sets its own
      meta: [
        { name: 'viewport', content: 'width=device-width, initial-scale=1, viewport-fit=cover' },
        // the header's surface, in each theme (the same values as --trik-surface-card)
        { name: 'theme-color', content: '#FFFFFF', media: '(prefers-color-scheme: light)' },
        { name: 'theme-color', content: '#181724', media: '(prefers-color-scheme: dark)' },
        { name: 'color-scheme', content: 'light dark' },
      ],
      link: [{ rel: 'icon', type: 'image/svg+xml', href: '/favicon.svg' }],
    },
  },

  // Self-hosted at build time: no request to Google from the visitor's browser. Only what the UI draws: upright styles, the
  // Latin and Arabic subsets (Geist and Cairo), and the weights the classes use (font-normal / medium / semibold / bold). A weight or subset added here costs every visitor a download: check the usage first.
  fonts: {
    defaults: { styles: ['normal'] },
    families: [
      { name: 'Geist', weights: [400, 500, 600, 700], subsets: ['latin', 'latin-ext'] },
      { name: 'Cairo', weights: [400, 500, 600, 700], subsets: ['arabic', 'latin'] },
    ],
  },

  i18n: {
    baseUrl: 'https://trik.chat',
    defaultLocale: 'ar',
    strategy: 'prefix_except_default',
    langDir: 'locales',
    detectBrowserLanguage: false,
    locales: [
      { code: 'ar', language: 'ar-EG', dir: 'rtl', name: 'العربية', file: 'ar.json' },
      { code: 'en', language: 'en-US', dir: 'ltr', name: 'English', file: 'en.json' },
    ],
  },

  runtimeConfig: {
    public: {
      siteUrl: 'https://trik.chat',
      // Trik's business WhatsApp number for "Start on WhatsApp", digits with country code, no "+"
      // (NUXT_PUBLIC_WHATSAPP_NUMBER at build time). Empty: the buttons go to How it works instead.
      whatsappNumber: '',
      // The seller app (NUXT_PUBLIC_APP_URL): the Help Center's "Contact support" opens its support page.
      appUrl: 'https://app.trik.chat',
      // Where "Was this guide helpful?" posts its answer (NUXT_PUBLIC_HELP_FEEDBACK_URL). Empty: the question is not shown.
      helpFeedbackUrl: '',
      // Where visits are counted (NUXT_PUBLIC_SITE_EVENTS_URL; the edge image sets it). Empty: nothing is counted.
      siteEventsUrl: '',
    },
  },

  hooks: {
    // The 3D mark and the road's scroll animation load only where they run (a wide or capable device, motion allowed):
    // no <link rel="prefetch"> for their chunks, or every phone would download them anyway.
    'build:manifest': (manifest) => {
      for (const [id, chunk] of Object.entries(manifest)) if (/mark3d|[\\/]gsap[\\/]/.test(id)) chunk.prefetch = false
    },
  },

  nitro: {
    prerender: { crawlLinks: true, routes: ['/', '/en', '/404.html'] }, // modules/help adds /help and every guide
  },

  typescript: { strict: true },
})
