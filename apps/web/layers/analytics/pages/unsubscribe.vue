<script setup lang="ts">
import { unsubscribeQuery } from '../utils/reports'

/**
 * Where the daily summary's "unsubscribe" link lands (#226). No sign-in: the link carries a signature, and the page
 * posts the same three values back (POST /analytics/digest/unsubscribe). It asks before it acts, so a mail scanner
 * that opens links changes nothing; mail apps' one-click button goes to the API directly.
 */
definePageMeta({ layout: 'auth', auth: 'public' })
const { t } = useI18n()
const route = useRoute()
const session = useSessionStore()
useHead({ title: () => `${t('unsubscribe.title')} · ${t('brand.name')}` })

const query = computed(() => unsubscribeQuery(route.query))
const state = ref<'ready' | 'working' | 'done' | 'invalid' | 'error'>(query.value ? 'ready' : 'invalid')
async function stop() {
  if (!query.value || state.value === 'working') return
  state.value = 'working'
  try {
    await call(useApi().POST('/analytics/digest/unsubscribe', { params: { query: query.value } }), { quiet401: true })
    state.value = 'done'
  } catch (e) {
    state.value = e instanceof ApiError && (e.status === 403 || e.status === 401 || e.status === 404) ? 'invalid' : 'error'
  }
}
</script>

<template>
  <div class="text-center">
    <div class="mx-auto grid size-20 place-items-center rounded-3xl bg-night"><BrandMark tone="ink" :size="48" /></div>
    <template v-if="state === 'done'">
      <h1 class="mt-8 font-display text-h1 font-bold tracking-[-0.03em]" tabindex="-1">{{ t('unsubscribe.doneTitle') }}</h1>
      <p class="mt-3 text-muted" role="status">{{ t('unsubscribe.doneBody') }}</p>
      <UiButton :to="session.user ? '/settings/report-emails' : '/sign-in'" variant="secondary" size="lg" class="mt-8">{{ session.user ? t('unsubscribe.settings') : t('auth.signIn') }}</UiButton>
    </template>
    <template v-else-if="state === 'invalid'">
      <h1 class="mt-8 font-display text-h1 font-bold tracking-[-0.03em]">{{ t('unsubscribe.invalidTitle') }}</h1>
      <p class="mt-3 text-muted">{{ t('unsubscribe.invalidBody') }}</p>
      <UiButton :to="session.user ? '/settings/report-emails' : '/sign-in'" size="lg" class="mt-8">{{ session.user ? t('unsubscribe.settings') : t('auth.signIn') }}</UiButton>
    </template>
    <template v-else>
      <h1 class="mt-8 font-display text-h1 font-bold tracking-[-0.03em]">{{ t('unsubscribe.title') }}</h1>
      <p class="mt-3 text-muted">{{ t('unsubscribe.body') }}</p>
      <UiAlert v-if="state === 'error'" tone="danger" live="assertive" class="mt-6 text-start">{{ t('unsubscribe.error') }}</UiAlert>
      <UiButton size="lg" class="mt-8" :loading="state === 'working'" @click="stop">{{ t('unsubscribe.action') }}</UiButton>
    </template>
  </div>
</template>
