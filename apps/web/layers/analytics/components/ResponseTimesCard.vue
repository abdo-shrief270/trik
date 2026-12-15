<script setup lang="ts">
import type { components } from '~/types/api'
import { responsePeriod, secondsLabel } from '../utils/results'

type ResponseTimes = components['schemas']['ResponseTimes']

/**
 * Response times (#231, GET /team/response-times): customers waiting past the target right now, waits that missed
 * it in the period, and how long a first reply took on average. Shown where the inbox is on; it explains itself
 * when no target is set yet.
 */
const { t, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()

const days = ref('7')
const data = ref<ResponseTimes | null>(null)
const loading = ref(true)
const hidden = ref(false)
const failed = ref(false)
let run = 0
async function load() {
  const mine = ++run
  loading.value = true
  failed.value = false
  try {
    const res = await call(useApi().GET('/team/response-times', { params: { ...inWorkspace(), query: responsePeriod(Number(days.value)) } }))
    if (mine === run) data.value = res.data ?? null
  } catch (e) {
    if (mine !== run) return
    // the inbox is not on in this workspace, or this person may not read reports: no card
    if (e instanceof ApiError && (e.status === 404 || e.status === 403)) hidden.value = true
    else failed.value = true
  } finally {
    if (mine === run) loading.value = false
  }
}
watch([days, () => session.workspaceId], () => {
  hidden.value = false
  void load()
}, { immediate: true })

const num = (n?: number | null) => formatNumber(n ?? 0, locale.value)
const units = computed(() => ({ h: t('results.units.h'), min: t('results.units.min'), s: t('responseTimes.seconds') }))
const average = computed(() => secondsLabel(data.value?.first_response?.average_seconds, units.value, locale.value))
const periods = computed(() => [7, 30, 90].map((d) => ({ value: String(d), label: t('responseTimes.days', { n: formatNumber(d, locale.value) }) })))
</script>

<template>
  <UiCard v-if="!hidden" :title="t('responseTimes.title')" :description="t('responseTimes.sub')" data-response-times>
    <template #help><UiHelp :title="t('help.responseTargets.title')" :text="t('help.responseTargets.body')" :href="helpUrl('response-targets', locale)" /></template>
    <template #actions><UiSegmented v-model="days" size="sm" :label="t('responseTimes.period')" :options="periods" /></template>
    <UiAlert v-if="failed" tone="danger">
      {{ t('responseTimes.failed') }}
      <template #action><UiButton variant="secondary" size="sm" :loading="loading" @click="load">{{ t('inbox.retry') }}</UiButton></template>
    </UiAlert>
    <template v-else>
      <div class="grid gap-4 sm:grid-cols-3">
        <UiStat :label="t('responseTimes.overdueNow')" :value="data ? num(data.overdue_now) : null" :loading="loading && !data" :tone="data?.overdue_now ? 'danger' : 'default'" :hint="t('responseTimes.overdueNowHint')" :to="data?.overdue_now ? { path: '/inbox', query: { od: '1' } } : undefined" />
        <UiStat :label="t('responseTimes.breached')" :value="data ? num(data.breached) : null" :loading="loading && !data" :tone="data?.breached ? 'warning' : 'default'" :hint="t('responseTimes.breachedHint')" />
        <UiStat :label="t('responseTimes.firstResponse')" :value="data ? average : null" :loading="loading && !data" :hint="t('responseTimes.firstResponseHint', { n: num(data?.first_response?.count) }, data?.first_response?.count ?? 0)" />
      </div>
      <p class="mt-4 text-caption text-muted">
        {{ t('responseTimes.note') }}
        <NuxtLink v-if="can('workspace.teams.view')" :to="{ path: '/settings/team-hours', query: { tab: 'assignment' } }" class="font-semibold text-indigo hover:underline">{{ t('responseTimes.setTargets') }}</NuxtLink>
      </p>
    </template>
  </UiCard>
</template>
