<script setup lang="ts">
import { unsubscribeQuery } from '../utils/reports'

/**
 * Where the daily summary's "unsubscribe" link lands (#226, A12). No sign-in: the link carries a signature, and the page
 * posts the same three values back (POST /analytics/digest/unsubscribe). It asks before it acts, so a mail scanner
 * that opens links changes nothing; mail apps' one-click button goes to the API directly.
 */
definePageMeta({ layout: 'plain', auth: 'public' })
const { t } = useI18n()
const route = useRoute()
const session = useSessionStore()
useHead({ title: () => `${t('unsubscribe.title')} · ${t('brand.name')}` })

const query = computed(() => unsubscribeQuery(route.query))
const state = ref<'ready' | 'working' | 'done' | 'kept' | 'invalid' | 'error'>(query.value ? 'ready' : 'invalid')
const heading = ref<HTMLElement | null>(null)
// the buttons go away with the answer: the keyboard and the screen reader continue from its title
watch(state, async (now) => {
  if (now !== 'done' && now !== 'kept' && now !== 'invalid') return
  await nextTick()
  heading.value?.focus()
})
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
  <div>
    <div class="rounded-card border border-line bg-surface p-5 sm:p-6">
      <template v-if="state === 'done' || state === 'kept' || state === 'invalid'">
        <h1 ref="heading" class="font-display text-h1 font-bold outline-none" tabindex="-1">{{ t(`unsubscribe.${state}Title`) }}</h1>
        <p class="mt-2 text-muted">{{ t(`unsubscribe.${state}Body`) }}</p>
        <UiButton v-if="state !== 'kept'" :to="session.user ? '/settings/report-emails' : '/sign-in'" :variant="state === 'done' ? 'secondary' : 'primary'" size="lg" class="mt-5 max-sm:w-full">{{ session.user ? t('unsubscribe.settings') : t('auth.signIn') }}</UiButton>
        <UiButton v-else variant="secondary" size="lg" class="mt-5 max-sm:w-full" @click="state = 'ready'">{{ t('ui.back') }}</UiButton>
      </template>
      <template v-else>
        <h1 class="font-display text-h1 font-bold">{{ t('unsubscribe.title') }}</h1>
        <p class="mt-2 text-muted">{{ t('unsubscribe.body') }}</p>
        <UiAlert v-if="state === 'error'" tone="danger" live="assertive" class="mt-4">{{ t('unsubscribe.error') }}</UiAlert>
        <div class="mt-5 flex gap-2 max-sm:flex-col">
          <UiButton size="lg" class="flex-1 max-sm:flex-none" :loading="state === 'working'" @click="stop">{{ t('unsubscribe.action') }}</UiButton>
          <UiButton size="lg" variant="secondary" :disabled="state === 'working'" @click="state = 'kept'">{{ t('unsubscribe.keep') }}</UiButton>
        </div>
      </template>
    </div>
    <p v-if="state !== 'done' && state !== 'invalid'" class="mt-3 px-1 text-caption text-muted">{{ t('unsubscribe.note') }}</p>
  </div>
</template>
