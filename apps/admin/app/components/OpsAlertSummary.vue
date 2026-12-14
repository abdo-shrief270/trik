<script setup lang="ts">
/**
 * The overview's alert summary: what `platform:watch` has open right now (GET /admin/health `alerts[]`), loudest
 * first, and a link to Health where the facts and runbooks are. Read once when the page opens (the overview does not
 * poll), so nothing here is a live region. Only for staff who may open Health.
 */
const { t, locale } = useI18n()
const view = ref<ReturnType<typeof opsAlertLines> | null>(null)
const failed = ref(false)
const loading = ref(false)

async function load() {
  loading.value = true
  failed.value = false
  try {
    const health = (await adminCall(() => useAdminApi().GET('/admin/health'))).data
    view.value = opsAlertLines(health.alerts, locale.value)
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)

const MAX = 3
const count = (state: 'alert' | 'warn' | 'unknown') => view.value?.lines.filter((l) => l.state === state).length ?? 0
const tone = computed(() => (!view.value ? 'neutral' : view.value.stale || count('alert') ? 'danger' : count('warn') ? 'warning' : 'neutral'))
const quiet = computed(() => !!view.value && view.value.total > 0 && !view.value.lines.length && !view.value.stale)
const ago = (iso: string | null) => (iso ? relativeTime(iso, locale.value) : '–')
</script>

<template>
  <UiCard :title="t('overview.alerts.title')" data-test="ops-summary">
    <template #actions>
      <UiButton to="/health" variant="secondary" size="sm">{{ t('overview.alerts.open') }}<UiIcon name="arrowStart" :size="16" class="rotate-180" /></UiButton>
    </template>
    <div v-if="!view && !failed" class="space-y-2" aria-busy="true"><span class="sr-only">{{ t('ui.loading') }}</span><UiSkeleton class="h-5 w-64 max-w-full" /><UiSkeleton class="h-4 w-40" /></div>
    <div v-else-if="failed" class="flex flex-wrap items-center gap-3">
      <p class="text-muted">{{ t('overview.alerts.failed') }}</p>
      <UiButton size="sm" variant="ghost" :loading="loading" @click="load"><UiIcon name="refresh" :size="16" />{{ t('ui.error.retry') }}</UiButton>
    </div>
    <template v-else-if="view">
      <p class="flex items-start gap-2.5 font-semibold" :class="{ danger: 'text-danger', warning: 'text-warning', neutral: quiet ? 'text-success' : 'text-ink' }[tone]">
        <UiIcon :name="quiet ? 'checkCircle' : tone === 'neutral' ? 'info' : 'alert'" :size="20" class="mt-0.5 shrink-0" />
        <span v-if="view.stale">{{ t('overview.alerts.stale') }}</span>
        <span v-else-if="!view.total">{{ t('overview.alerts.never') }}</span>
        <span v-else-if="quiet">{{ t('overview.alerts.quiet') }}</span>
        <span v-else>{{ t('overview.alerts.summary', { alerts: formatNumber(count('alert'), locale), warnings: formatNumber(count('warn'), locale), unknown: formatNumber(count('unknown'), locale) }) }}</span>
      </p>
      <ul v-if="view.lines.length" class="mt-3 flex flex-col gap-2">
        <li v-for="line in view.lines.slice(0, MAX)" :key="line.key" class="flex flex-wrap items-center gap-x-2 gap-y-1">
          <UiBadge :tone="line.tone">{{ t(`health.alerts.state.${line.held ? 'held' : line.state}`) }}</UiBadge>
          <span class="min-w-0">{{ t(`health.alerts.title.${line.title}`, { name: line.subject }) }}</span>
        </li>
        <li v-if="view.lines.length > MAX" class="text-sm text-muted">{{ t('overview.alerts.more', { n: formatNumber(view.lines.length - MAX, locale) }) }}</li>
      </ul>
      <p v-if="view.checkedAt" class="mt-3 text-caption text-muted">{{ t('overview.alerts.checked', { when: ago(view.checkedAt) }) }}</p>
    </template>
  </UiCard>
</template>
