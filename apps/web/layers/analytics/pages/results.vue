<script setup lang="ts">
import type { components } from '~/types/api'
import { change, duration, pct, type Metric } from '../utils/results'
import type { TableColumn } from '../../ui/components/UiTable.vue'

type Results = components['schemas']['PilotResults']

// Before vs after Trik for this seller: what the pilot promises, from the orders' own statuses.
const { t, locale } = useI18n()
const toast = useToast()
const session = useSessionStore()
const { can } = usePermissions()
useHead({ title: () => `${t('results.title')} · ${t('brand.name')}` })

const { data, status, error, refresh } = useAsyncData(
  () => `results:${session.workspaceId}`,
  async () => (await call(useApi().GET('/analytics/pilot', { params: inWorkspace() }))).data ?? null,
  { watch: [() => session.workspaceId] },
)

const loadError = computed(() => {
  const e: unknown = error.value?.cause ?? error.value
  return e instanceof ApiError ? e : null
})

const canManage = computed(() => can('analytics.reports.manage'))
const { enabled } = useFeatures()
const inboxOn = computed(() => enabled('inbox'))
// Where the reports area is on (#140), this page is one of its reports: a way back to the dashboard.
const { loaded: featuresLoaded } = useFeatures()
const reportsOn = computed(() => featuresLoaded.value && enabled('reports'))
const dateFmt = (iso?: string | null, withTime = false) => (withTime ? formatDateTime(iso, locale.value) : formatDate(iso, locale.value))
const dayFmt = (iso?: string) => (iso ? formatDate(`${iso}T12:00:00`, locale.value, 'short') : '')
const num = (n?: number | null) => formatNumber(n, locale.value)

const METRICS: { id: Metric; of: (c: Record<string, number>) => [number, number] }[] = [
  { id: 'refusal', of: (c) => [c.refused ?? 0, (c.delivered ?? 0) + (c.refused ?? 0)] },
  { id: 'confirmation', of: (c) => [c.confirmed ?? 0, (c.confirmed ?? 0) + (c.cancelled ?? 0)] },
  { id: 'cancellation', of: (c) => [c.cancelled ?? 0, (c.confirmed ?? 0) + (c.cancelled ?? 0)] },
]
const counts = (p: Results['baseline'] | undefined) => (p?.counts ?? {}) as Record<string, number>
const rate = (p: Results['baseline'] | undefined, m: Metric) => (p?.rates as Record<Metric, number | null> | undefined)?.[m] ?? null
const ROWS = ['placed', 'confirmed', 'cancelled', 'shipped', 'delivered', 'refused', 'open'] as const
const units = computed(() => ({ h: t('results.units.h'), min: t('results.units.min') }))
const recent = computed(() => [...(data.value?.daily ?? [])].reverse().slice(0, 14))
const today = new Date().toISOString().slice(0, 10)

const tiles = computed(() => METRICS.map((m) => {
  const c = change(data.value?.change?.[m.id], m.id, locale.value)
  const [n, total] = m.of(counts(data.value?.after))
  const [wasN, wasTotal] = m.of(counts(data.value?.baseline))
  return {
    id: m.id,
    after: pct(rate(data.value?.after, m.id), locale.value),
    before: pct(rate(data.value?.baseline, m.id), locale.value),
    change: c,
    direction: c.sign > 0 ? ('up' as const) : c.sign < 0 ? ('down' as const) : ('flat' as const),
    of: t(`results.of.${m.id}`, { n: num(n), total: num(total) }),
    was: t('results.wasBefore', { n: num(wasN), total: num(wasTotal) }),
  }
}))

const countColumns = computed<TableColumn[]>(() => [
  { id: 'label', label: t('results.status'), hideLabel: true },
  { id: 'before', label: t('results.before'), numeric: true },
  { id: 'after', label: t('results.after'), numeric: true },
])
const countRows = computed(() => [
  ...ROWS.map((r) => ({ id: r as string, label: t(`results.row.${r}`), before: num(counts(data.value?.baseline)[r]), after: num(counts(data.value?.after)[r]) })),
  {
    id: 'timeToConfirm',
    label: t('results.row.timeToConfirm'),
    before: duration(counts(data.value?.baseline).median_confirm_minutes, units.value, locale.value),
    after: duration(counts(data.value?.after).median_confirm_minutes, units.value, locale.value),
  },
])
const dayColumns = computed<TableColumn[]>(() => [
  { id: 'date', label: t('results.day'), class: 'whitespace-nowrap' },
  { id: 'placed', label: t('results.row.placed'), numeric: true },
  { id: 'confirmed', label: t('results.row.confirmed'), numeric: true },
  { id: 'refusal', label: t('results.metric.refusal'), numeric: true },
])

// go-live
const editing = ref(false)
const liveDate = ref('')
const baselineDays = ref('90')
const saving = ref(false)
function startEdit() {
  liveDate.value = data.value?.live_at ? new Date(data.value.live_at).toISOString().slice(0, 10) : new Date().toISOString().slice(0, 10)
  baselineDays.value = String(data.value?.baseline_days ?? 90)
  editing.value = true
}
async function saveLive(useFirst = false) {
  saving.value = true
  try {
    const res = await call(useApi().PUT('/analytics/pilot', {
      params: inWorkspace(),
      body: { live_at: useFirst ? null : new Date(`${liveDate.value}T00:00:00`).toISOString(), baseline_days: Number(baselineDays.value) },
    }))
    if (res.data) data.value = res.data
    editing.value = false
    toast.success(t('results.saved'))
  } catch (e) {
    toast.error(e instanceof ApiError ? t(problemMessageKey(e.problem)) : t('errors.generic'))
  } finally {
    saving.value = false
  }
}

// weekly spreadsheet
const downloading = ref(false)
async function downloadWeekly() {
  downloading.value = true
  try {
    // call() hands back the body itself: with parseAs 'blob', the file
    const file = await call(useApi().GET('/analytics/pilot/weekly.csv', { params: inWorkspace(), parseAs: 'blob' }))
    const url = URL.createObjectURL(file)
    const a = Object.assign(document.createElement('a'), { href: url, download: `trik-results-${new Date().toISOString().slice(0, 10)}.csv` })
    document.body.appendChild(a)
    a.click()
    a.remove()
    URL.revokeObjectURL(url)
  } catch (e) {
    toast.error(e instanceof ApiError ? t(problemMessageKey(e.problem)) : t('errors.generic'))
  } finally {
    downloading.value = false
  }
}
</script>

<template>
  <UiPage>
    <UiPageHeader :title="t('results.title')" :subtitle="t('results.sub')" :back-to="reportsOn ? '/reports' : undefined" :back-label="reportsOn ? t('reports.title') : undefined" :help-href="helpUrl('results', locale)">
      <template #actions>
        <UiButton variant="ghost" to="/reports/confirmation">{{ t('confirmationReport.title') }}<UiIcon name="chevronRight" :size="16" /></UiButton>
        <UiButton variant="secondary" :loading="downloading" @click="downloadWeekly"><UiIcon name="arrowDown" :size="16" />{{ t('results.download') }}</UiButton>
      </template>
    </UiPageHeader>

    <!-- Loading: the go-live line, the three tiles, the two tables -->
    <div v-if="status === 'pending' && !data" aria-busy="true">
      <UiSkeleton class="h-16 w-full !rounded-card" />
      <div class="mt-6 grid gap-4 md:grid-cols-3"><UiStat v-for="m in METRICS" :key="m.id" :label="t(`results.metric.${m.id}`)" loading /></div>
      <div class="mt-6 grid gap-6 lg:grid-cols-[1.3fr_1fr]"><UiSkeleton class="h-80 w-full !rounded-card" /><UiSkeleton class="h-80 w-full !rounded-card" /></div>
    </div>
    <UiErrorState
      v-else-if="status === 'error'"
      :message="loadError ? t(problemMessageKey(loadError.problem)) : t('errors.generic')"
      :request-id="loadError?.problem.requestId"
      support-to="/support"
      @retry="refresh()"
    />

    <template v-else-if="data">
      <!-- go-live -->
      <UiCard :aria-label="t('results.liveTitle')">
        <div>
          <div v-if="!editing" class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-body">
              <template v-if="data.live_at">
                {{ t('results.liveOn', { date: dateFmt(data.live_at, true) }) }}
                <span class="text-muted">· {{ data.live_at_source === 'set' ? t('results.liveSet') : t('results.liveFirst') }} · {{ t('results.baselineDays', { n: data.baseline_days }) }}</span>
              </template>
              <template v-else>{{ t('results.notLive') }}</template>
            </p>
            <UiButton v-if="canManage" size="sm" variant="secondary" @click="startEdit">{{ data.live_at ? t('results.changeLive') : t('results.setLive') }}</UiButton>
          </div>
          <form v-else class="flex flex-wrap items-end gap-3" @submit.prevent="saveLive()">
            <UiDateField v-model="liveDate" class="max-sm:w-full" :label="t('results.liveDate')" required :max="today" />
            <UiSelect v-model="baselineDays" class="max-sm:w-full" :label="t('results.baselineLabel')" :options="[30, 60, 90, 120, 180].map((d) => ({ value: String(d), label: t('results.days', { n: d }) }))" />
            <div class="flex flex-wrap gap-2">
              <UiButton type="submit" :loading="saving">{{ t('results.save') }}</UiButton>
              <UiButton variant="ghost" :disabled="saving" @click="saveLive(true)">{{ t('results.useFirst') }}</UiButton>
              <UiButton variant="ghost" @click="editing = false">{{ t('orders.discard') }}</UiButton>
            </div>
          </form>
        </div>
      </UiCard>

      <UiCard v-if="!data.baseline || !data.after" class="mt-6">
        <UiEmptyState
          variant="first-run"
          icon="results"
          :title="t('results.empty.title')"
          :body="t('results.empty.body')"
          :steps="[t('results.empty.step1'), t('results.empty.step2'), t('results.empty.step3')]"
          :learn-more-href="helpUrl('results', locale)"
          :learn-more-label="t('results.empty.guide')"
        >
          <UiButton to="/confirmations/settings" size="sm">{{ t('results.empty.action') }}</UiButton>
        </UiEmptyState>
      </UiCard>

      <template v-else>
        <!-- the promise -->
        <section class="mt-6 grid gap-4 md:grid-cols-3" :aria-label="t('results.promise')">
          <UiStat
            v-for="tile in tiles"
            :key="tile.id"
            :class="{ 'ring-2 ring-indigo/20': tile.id === 'refusal' }"
            :label="t(`results.metric.${tile.id}`)"
            :value="tile.after"
            :delta="t('results.points', { n: tile.change.text })"
            :delta-tone="tile.change.tone"
            :delta-direction="tile.direction"
            :hint="t('results.wasRate', { v: tile.before })"
          >
            <p class="mt-3 text-sm text-muted">{{ tile.of }}<span class="block">{{ tile.was }}</span></p>
          </UiStat>
        </section>

        <div class="mt-6 grid gap-6 lg:grid-cols-[1.3fr_1fr]">
          <!-- counts -->
          <UiCard :title="t('results.counts')" flush class="min-w-0 overflow-hidden">
            <template #help><UiHelp :title="t('help.results.title')" :text="t('help.results.body')" :href="helpUrl('results-measured', locale)" /></template>
            <UiTable class="!rounded-none !border-0" :caption="t('results.counts')" :columns="countColumns" :rows="countRows" density="compact">
              <template #head-before>{{ t('results.before') }}<span class="block font-normal whitespace-normal">{{ dateFmt(data.baseline.from) }} – {{ dateFmt(data.baseline.to) }}</span></template>
              <template #head-after>{{ t('results.after') }}<span class="block font-normal whitespace-normal">{{ t('results.since', { date: dateFmt(data.after.from) }) }}</span></template>
              <template #cell-before="{ row }"><span class="text-muted">{{ row.before }}</span></template>
              <template #cell-after="{ row }"><span class="font-semibold">{{ row.after }}</span></template>
            </UiTable>
          </UiCard>

          <!-- recent days -->
          <UiCard :title="t('results.recent')" flush class="min-w-0 overflow-hidden">
            <UiTable class="!rounded-none !border-0" :caption="t('results.recent')" :columns="dayColumns" :rows="recent" row-key="date" density="compact">
              <template #head-refusal><span class="inline-block whitespace-normal">{{ t('results.metric.refusal') }}</span></template>
              <template #cell-date="{ row }">{{ dayFmt(row.date) }}</template>
              <template #cell-placed="{ row }">{{ num(row.placed) }}</template>
              <template #cell-confirmed="{ row }">{{ num(row.confirmed) }}</template>
              <template #cell-refusal="{ row }">{{ pct(row.rates?.refusal ?? null, locale) }}</template>
              <template #empty><p class="px-5 py-6 text-muted sm:px-6">{{ t('results.noRecent') }}</p></template>
            </UiTable>
          </UiCard>
        </div>

        <p class="mt-6 text-sm text-muted">{{ t('results.note') }}</p>
      </template>

      <!-- how fast customers hear from a person (#231), where the inbox is on -->
      <ResponseTimesCard v-if="inboxOn" class="mt-6" />
    </template>
  </UiPage>
</template>
