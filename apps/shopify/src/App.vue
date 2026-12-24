<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { api, type Session } from './api'
import { t } from './i18n'
import Confirmation from './pages/Confirmation.vue'
import Home from './pages/Home.vue'
import Link from './pages/Link.vue'
import Off from './pages/Off.vue'
import Trouble from './parts/Trouble.vue'
import Waiting from './parts/Waiting.vue'
import { page } from './router'

const session = ref<Session | null>(null)
const failed = ref(false)
// the shop's name as Trik knows it, its myshopify.com handle until then
const shop = computed(() => session.value?.shop ?? (shopify.config.shop ?? '').replace('.myshopify.com', ''))
const app = document.querySelector<HTMLMetaElement>('meta[name="trik-app"]')?.content ?? ''

async function open() {
  failed.value = false
  try {
    session.value = await api.session()
  } catch {
    failed.value = true
  }
}
onMounted(open)
</script>

<template>
  <!-- Shopify's menu beside the page: Home is the app's own name there -->
  <s-app-nav v-if="session?.state === 'linked'">
    <s-link href="/" rel="home">Trik</s-link>
    <s-link href="/confirmation">{{ t('confirmation') }}</s-link>
  </s-app-nav>
  <Trouble v-if="failed" @retry="open" />
  <Waiting v-else-if="!session" />
  <Link v-else-if="session.state === 'unlinked'" :shop="shop" @linked="open" />
  <Off v-else-if="session.state === 'off'" :app="app" />
  <Confirmation v-else-if="page === 'confirmation'" :shop="shop" />
  <Home v-else :shop="shop" />
</template>
