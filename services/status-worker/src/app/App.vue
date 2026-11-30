<script setup lang="ts">
import { computed, watchEffect } from 'vue'
import HistoryPage from './pages/HistoryPage.vue'
import HomePage from './pages/HomePage.vue'
import IncidentPage from './pages/IncidentPage.vue'
import { dir, go, href, store, t } from './state'

const page = computed(() => (store.route === '/' ? 'home' : store.route === '/history' ? 'history' : /^\/incidents\//.test(store.route) ? 'incident' : 'missing'))
const other = computed(() => href(store.route, store.lang === 'ar' ? 'en' : 'ar'))

watchEffect(() => {
  document.documentElement.lang = store.lang
  document.documentElement.dir = dir.value
  if (store.summary) document.title = `${t(`overall.${store.summary.overall}`)} · ${t('title')}`
})

/** Links inside the page move without a reload. */
function nav(e: MouseEvent) {
  const a = (e.target as HTMLElement).closest('a')
  if (!a || a.target || e.metaKey || e.ctrlKey || e.shiftKey || a.origin !== location.origin) return
  e.preventDefault()
  go(a.pathname)
}
</script>

<template>
  <div class="page" @click="nav">
    <header class="top">
      <a :href="href('/')" class="brand"><span class="dot" aria-hidden="true" />{{ t('title') }}</a>
      <a :href="other" class="lang" :lang="store.lang === 'ar' ? 'en' : 'ar'">{{ t('switch') }}</a>
    </header>
    <HomePage v-if="page === 'home'" />
    <IncidentPage v-else-if="page === 'incident'" />
    <HistoryPage v-else-if="page === 'history'" />
    <main v-else class="card"><p>{{ t('notFound') }}</p><a :href="href('/')">{{ t('back') }}</a></main>
    <footer class="foot">{{ t('footer') }}</footer>
  </div>
</template>
