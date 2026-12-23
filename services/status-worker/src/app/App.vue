<script setup lang="ts">
import { computed, nextTick, watch, watchEffect } from 'vue'
import { shown } from '../shared/i18n'
import BackLink from './components/BackLink.vue'
import SvgIcon from './components/SvgIcon.vue'
import TrikMark from './components/TrikMark.vue'
import HistoryPage from './pages/HistoryPage.vue'
import HomePage from './pages/HomePage.vue'
import IncidentPage from './pages/IncidentPage.vue'
import { dir, go, href, incidentId, store, t } from './state'

const page = computed(() => (store.route === '/' ? 'home' : store.route === '/history' ? 'history' : incidentId(store.route) ? 'incident' : 'missing'))
const otherLang = computed(() => (store.lang === 'ar' ? 'en' : 'ar'))
const other = computed(() => href(store.route, otherLang.value))

watchEffect(() => {
  document.documentElement.lang = store.lang
  document.documentElement.dir = dir.value
  const first = page.value === 'history' ? t('history')
    : page.value === 'missing' || (page.value === 'incident' && store.loaded.incident === 'missing') ? t('notFoundTitle')
      : page.value === 'incident' ? (store.incident ? shown(store.incident.title[store.lang], store.lang) : '')
        : store.summary ? t(`overall.${store.summary.overall}`) : ''
  document.title = first ? `${first} · ${t('title')}` : t('title')
})

// a new page starts at its top for the keyboard and the screen reader too, not only for the eye
watch(() => store.route, () => void nextTick(() => document.querySelector<HTMLElement>('main')?.focus({ preventScroll: true })))

/** Links inside the page move without a reload. */
function nav(e: MouseEvent) {
  const a = (e.target as HTMLElement).closest('a')
  if (!a || e.defaultPrevented || e.button !== 0 || a.target || a.hasAttribute('download') || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || a.origin !== location.origin) return
  e.preventDefault()
  go(a.pathname)
}
</script>

<template>
  <div class="app" @click="nav">
    <header class="top">
      <div class="sp top-in">
        <a :href="href('/')" class="brand"><TrikMark /><span>{{ t('title') }}</span></a>
        <a :href="other" class="lang" :lang="otherLang" :hreflang="otherLang"><SvgIcon name="globe" :size="16" />{{ t('switch') }}</a>
      </div>
    </header>
    <HomePage v-if="page === 'home'" />
    <IncidentPage v-else-if="page === 'incident'" />
    <HistoryPage v-else-if="page === 'history'" />
    <main v-else class="sp main" tabindex="-1">
      <BackLink />
      <h1 class="h1">{{ t('notFoundTitle') }}</h1>
      <p class="card empty muted">{{ t('notFound') }}</p>
    </main>
    <footer class="sp foot small muted">{{ t('footer') }}</footer>
  </div>
</template>
