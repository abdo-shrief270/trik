import { createApp, watchEffect } from 'vue'
import App from './App.vue'
import './app.css'
import { direction, language, languageOf } from './i18n'
import { followLinks } from './router'

// `shopify` is App Bridge's (loaded before this from Shopify's CDN); the server already wrote the language it was asked for
language.value = languageOf(globalThis.shopify?.config.locale ?? document.documentElement.lang)
watchEffect(() => {
  document.documentElement.lang = language.value
  document.documentElement.dir = direction.value
})
followLinks()
createApp(App).mount('#app')
