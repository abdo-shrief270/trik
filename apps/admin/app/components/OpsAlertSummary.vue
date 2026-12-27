<script setup lang="ts">
/**
 * The overview's alert summary: what `platform:watch` has open right now (GET /admin/health `alerts[]`), loudest
 * first, and a link to Health where the facts and runbooks are. Read when the page opens, when an alert changes, and every five minutes: a watch
 * that has stopped tells nobody. Nothing here is a live region. Only for staff who may open Health.
 */
const { t, locale } = useI18n()
const view = ref<ReturnType<typeof opsAlertLines> | null>(null)
const failed = ref(false)
const loading = ref(false)

async function load(how?: unknown) {
  const quiet = how === 'quiet'
  if (!quiet) loading.value = true
  if (!quiet) failed.value = false
  try {
    const health = (await adminCall(() => useAdminApi().GET('/admin/health'))).data
    view.value = opsAlertLines(health.alerts, locale.value)
    useHqCounts().set('alerts', openAlerts(health))
  } catch {
    if (!quiet) failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)
useLive('health', () => load('quiet'), { gap: 10_000, every: HEALTH_AGAIN_MS })

const MAX = 2
const count = (state: 'alert' | 'warn' | 'unknown') => view.value?.lines.filter((l) => l.state === state).length ?? 0
/** only the kinds that are open: "open alerts: 1 · warnings: 2" */
const counts = computed(() => { const line = (['alert', 'warn', 'unknown'] as const).filter((k) => count(k)).map((k) => t(`states.alerts.count.${k}`, { n: formatNumber(count(k), locale.value) })).join(' · '); return line.charAt(0).toUpperCase() + line.slice(1) })
const tone = computed(() => (!view.value ? 'neutral' : view.value.stale || count('alert') ? 'danger' : count('warn') ? 'warning' : 'neutral'))
const first = computed(() => (view.value?.lines ?? []).slice(0, MAX).map((l) => t(`health.alerts.title.${l.title}`, { name: l.subject })).join(' · '))
const quiet = computed(() => !!view.value && view.value.total > 0 && !view.value.lines.length && !view.value.stale)
const ago = (iso: string | null) => (iso ? relativeTime(iso, locale.value) : '–')
</script>

<template>
  <HqStrip v-if="failed" tone="neutral" data-test="ops-summary">
    {{ t('states.alerts.failed') }}
    <template #action><UiButton size="sm" variant="secondary" :loading="loading" @click="load">{{ t('ui.error.retry') }}</UiButton></template>
  </HqStrip>
  <HqStrip v-else-if="view" :tone="tone" :icon="quiet ? 'checkCircle' : tone === 'neutral' ? 'info' : 'alert'" data-test="ops-summary">
    <strong class="font-semibold">
      <template v-if="view.stale">{{ t('states.alerts.stale') }}</template>
      <template v-else-if="!view.total">{{ t('states.alerts.never') }}</template>
      <template v-else-if="quiet">{{ t('states.alerts.quiet') }}</template>
      <template v-else>{{ counts }}</template>
    </strong><template v-if="first"> · {{ first }}</template><template v-if="view.lines.length > MAX"> · {{ t('states.alerts.more', { n: formatNumber(view.lines.length - MAX, locale) }) }}</template>
    <span v-if="view.checkedAt" class="block text-caption opacity-80">{{ t('states.alerts.checked', { when: ago(view.checkedAt) }) }}</span>
    <template #action><UiButton to="/health" variant="secondary" size="sm">{{ t('states.alerts.open') }}</UiButton></template>
  </HqStrip>
</template>
