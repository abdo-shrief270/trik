<script setup lang="ts">
import type { components } from '~/types/api'
import { MIN_SAMPLE, savedRefusals } from '../utils/charts'
import { shareOf } from '../utils/reports'
import { change, duration, pct, type Metric } from '../utils/results'

type Results = components['schemas']['PilotResults']

// Your results (W26): before vs after Trik for this seller, what the pilot promises, from the orders' own statuses.
const { t, locale, num } = useReportText()
const toast = useToast()
const { can } = usePermissions()
const { view, enabled } = useFeatures()
const phone = usePhone()

const report = useReport<Results>('results', () => useApi().GET('/analytics/pilot', { params: inWorkspace() }))
const data = report.data
const canManage = computed(() => can('analytics.reports.manage'))
const dateFmt = (iso?: string | null) => formatDate(iso, locale.value, 'short', data.value?.timezone)
const dayFmt = (iso?: string) => (iso ? formatDate(`${iso}T12:00:00`, locale.value, 'short') : '')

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
const today = computed(() => todayIn(data.value?.timezone ?? 'Africa/Cairo'))

const tiles = computed(() => METRICS.map((m) => {
  const [n, total] = m.of(counts(data.value?.after))
  const [wasN, wasTotal] = m.of(counts(data.value?.baseline))
  // one refusal of three orders is not "33 points worse"
  const c = change(total >= MIN_SAMPLE && wasTotal >= MIN_SAMPLE ? data.value?.change?.[m.id] : null, m.id, locale.value)
  return {
    id: m.id,
    after: pct(rate(data.value?.after, m.id), locale.value),
    before: pct(rate(data.value?.baseline, m.id), locale.value),
    change: c,
    of: t(`results.of.${m.id}`, { n: num(n), total: num(total) }, total),
    was: t('results.wasBefore', { n: num(wasN), total: num(wasTotal) }),
  }
}))

const saved = computed(() => {
  const door = (c: Record<string, number>) => ({ delivered: c.delivered ?? 0, refused: c.refused ?? 0 })
  return savedRefusals(door(counts(data.value?.baseline)), door(counts(data.value?.after)))
})
/** What each count is a share of: the orders placed, the ones shipped, or the ones that reached the door. */
const BASE: Partial<Record<(typeof ROWS)[number], { key: string; of: (c: Record<string, number>) => number }>> = {
  confirmed: { key: 'placed', of: (c) => c.placed ?? 0 }, cancelled: { key: 'placed', of: (c) => c.placed ?? 0 }, shipped: { key: 'placed', of: (c) => c.placed ?? 0 },
  delivered: { key: 'shipped', of: (c) => c.shipped ?? 0 }, refused: { key: 'door', of: (c) => (c.delivered ?? 0) + (c.refused ?? 0) },
}
const countColumns = computed(() => [
  { id: 'label', label: t('results.status') },
  { id: 'before', label: t('results.before'), numeric: true },
  { id: 'after', label: t('results.after'), numeric: true },
])
const countRows = computed(() => {
  const [was, now] = [counts(data.value?.baseline), counts(data.value?.after)]
  return [
    ...ROWS.map((r) => ({
      id: r as string, label: t(`results.row.${r}`), base: BASE[r] ? t(`results.share.${BASE[r].key}`) : '', before: num(was[r] ?? 0), after: num(now[r] ?? 0),
      beforeShare: BASE[r] ? pct(shareOf(was[r] ?? 0, BASE[r].of(was)), locale.value) : '', afterShare: BASE[r] ? pct(shareOf(now[r] ?? 0, BASE[r].of(now)), locale.value) : '',
    })),
    { id: 'timeToConfirm', label: t('results.row.timeToConfirm'), base: '', before: duration(was.median_confirm_minutes, units.value, locale.value), after: duration(now.median_confirm_minutes, units.value, locale.value), beforeShare: '', afterShare: '' },
  ]
})
const dayColumns = computed(() => [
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
  liveDate.value = data.value?.live_at ? todayIn(data.value.timezone, new Date(data.value.live_at)) : today.value
  baselineDays.value = String(data.value?.baseline_days ?? 90)
  editing.value = true
}
async function saveLive(useFirst = false) {
  saving.value = true
  try {
    await call(useApi().PUT('/analytics/pilot', {
      params: inWorkspace(),
      body: { live_at: useFirst ? null : dayBounds(liveDate.value, data.value?.timezone ?? 'Africa/Cairo')?.from ?? null, baseline_days: Number(baselineDays.value) },
    }))
    await report.refresh()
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
    const a = Object.assign(document.createElement('a'), { href: url, download: `trik-results-${today.value}.csv` })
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
  <ReportsFrame report="results" :ranged="false" :sub="t('results.sub')" help="results-measured" :help-label="t('results.empty.guide')">
    <template #actions>
      <UiButton size="sm" variant="secondary" class="max-md:ms-auto" :aria-label="t('results.download')" :loading="downloading" @click="downloadWeekly"><UiIcon name="download" :size="14" /><span class="max-md:sr-only">{{ t('results.download') }}</span></UiButton>
    </template>
    <ReportBody :report="report">
      <div v-if="data" class="space-y-4">
        <!-- go-live -->
        <section class="rounded-card border border-line bg-surface px-4 py-3 max-md:border-indigo-soft max-md:bg-surface-selected" :aria-label="t('results.liveTitle')">
          <div v-if="!editing" class="flex flex-wrap items-center justify-between gap-3">
            <p class="flex min-w-0 flex-1 basis-64 items-start gap-3">
              <template v-if="data.live_at">
                <UiIcon name="check" :size="16" class="mt-0.5 shrink-0 text-success" />
                <span><b class="font-semibold">{{ t('results.liveOn', { date: formatDate(data.live_at, locale, locale === 'ar' ? 'long' : 'medium', data.timezone) }) }}</b><span class="text-muted"> · {{ data.live_at_source === 'set' ? t('results.liveSet') : t('results.liveFirst') }} · {{ t('results.baselineDays', { n: data.baseline_days }, data.baseline_days) }}</span></span>
              </template>
              <template v-else>{{ t('results.notLive') }}</template>
            </p>
            <div class="flex items-center gap-3">
              <NuxtLink v-if="view('orders') === 'on'" to="/reports/confirmation" class="relative text-caption text-indigo hit-44 hover:underline">{{ t('confirmationReport.title') }}</NuxtLink>
              <UiButton v-if="canManage" size="sm" variant="secondary" @click="startEdit">{{ data.live_at ? t('results.changeLive') : t('results.setLive') }}</UiButton>
            </div>
          </div>
          <form v-else class="flex flex-wrap items-end gap-3" @submit.prevent="saveLive()">
            <UiDateField v-model="liveDate" class="max-sm:w-full" :label="t('results.liveDate')" required :max="today" />
            <UiSelect v-model="baselineDays" class="max-sm:w-full" :label="t('results.baselineLabel')" :options="[30, 60, 90, 120, 180].map((d) => ({ value: String(d), label: t('results.days', { n: d }, d) }))" />
            <div class="flex flex-wrap gap-2">
              <UiButton type="submit" :loading="saving">{{ t('results.save') }}</UiButton>
              <UiButton variant="ghost" :disabled="saving" @click="saveLive(true)">{{ t('results.useFirst') }}</UiButton>
              <UiButton variant="ghost" @click="editing = false">{{ t('orders.discard') }}</UiButton>
            </div>
          </form>
        </section>

        <UiCard v-if="!data.baseline || !data.after">
          <UiEmptyState
            variant="first-run"
            icon="results"
            :title="t('results.empty.title')"
            :body="t('results.empty.body')"
            :steps="[t('results.empty.step1'), t('results.empty.step2'), t('results.empty.step3')]"
            :learn-more-href="helpUrl('results', locale)"
            :learn-more-label="t('results.empty.guide')"
          >
            <UiButton v-if="can('confirmation.settings.view')" to="/confirmations/settings" size="sm">{{ t('results.empty.action') }}</UiButton>
          </UiEmptyState>
        </UiCard>

        <template v-else>
          <!-- the promise -->
          <section class="grid gap-3 md:grid-cols-3" :aria-label="t('results.promise')">
            <article v-for="tile in tiles" :key="tile.id" class="rounded-card border bg-surface px-4 py-3.5" :class="tile.id === 'refusal' ? 'border-indigo/40 ring-2 ring-indigo/10' : 'border-line'">
              <h2 class="text-caption text-muted">{{ t(`results.metric.${tile.id}`) }}</h2>
              <p class="mt-0.5 flex flex-wrap items-center gap-x-2.5 gap-y-1">
                <bdi class="font-display text-kpi font-bold tabular-nums">{{ tile.after }}</bdi>
                <span v-if="tile.change.text !== '—'" class="rounded-chip px-1.5 text-xs/5 font-medium" :class="{ success: 'bg-success-bg', danger: 'bg-danger-bg', neutral: 'bg-surface-sunken' }[tile.change.tone]"><ReportDelta :delta="{ text: t('results.points', { n: tile.change.text.replace(/^[+−]/, '') }), sign: tile.change.sign, tone: tile.change.tone === 'success' ? 'good' : tile.change.tone === 'danger' ? 'bad' : 'flat' }" /></span>
                <span class="text-caption text-muted">{{ t('results.wasRate', { v: tile.before }) }}</span>
              </p>
              <p class="mt-1.5 text-caption text-muted">{{ tile.of }}<span class="block">{{ tile.was }}</span></p>
            </article>
          </section>

          <UiAlert v-if="saved" tone="success">
            {{ t('results.saving.body', { reached: num(saved.reached), expected: num(saved.expected), refused: num(saved.expected - saved.saved) }) }} <b class="font-semibold">{{ t(`results.saving.saved.${pluralForm(saved.saved, locale)}`, { n: num(saved.saved) }) }}</b>
            <template v-if="enabled('reports')" #action><NuxtLink to="/reports/funnel" class="relative text-indigo hit-44 hover:underline">{{ t('results.saving.link') }}</NuxtLink></template>
          </UiAlert>

          <div class="grid items-start gap-4 xl:grid-cols-[minmax(0,1.9fr)_minmax(0,1fr)]">
            <div class="min-w-0">
              <UiCard :title="t('results.counts')" :description="t('results.countsSub')" flush class="overflow-hidden">
                <template #help><UiHelp :title="t('help.results.title')" :text="t('help.results.body')" :href="helpUrl('results-measured', locale)" /></template>
                <UiTable class="!rounded-none !border-0 max-md:[&_td]:px-2.5 max-md:[&_th]:px-2.5" :caption="t('results.counts')" :columns="countColumns" :rows="countRows">
                  <template #head-before><span class="whitespace-normal">{{ t('results.before') }}<span class="max-md:hidden"> · </span><span class="font-normal max-md:block">{{ dateFmt(data.baseline.from) }} – {{ dateFmt(data.baseline.to) }}</span></span></template>
                  <template #head-after><span class="whitespace-normal">{{ t('results.after') }}<span class="max-md:hidden"> · </span><span class="font-normal max-md:block">{{ t('results.since', { date: dateFmt(data.after.from) }) }}</span></span></template>
                  <template #cell-label="{ row }">{{ row.label }}<span v-if="row.base" class="text-caption text-muted max-md:block"><span class="max-md:hidden"> · </span>{{ row.base }}</span></template>
                  <template #cell-before="{ row }">{{ row.before }}<span class="text-caption text-muted md:inline-block md:w-14" :class="{ 'max-md:hidden': !row.beforeShare }"><span class="md:hidden"> · </span><bdi>{{ row.beforeShare }}</bdi></span></template>
                  <template #cell-after="{ row }"><span class="font-semibold">{{ row.after }}</span><span class="text-caption text-muted md:inline-block md:w-14" :class="{ 'max-md:hidden': !row.afterShare }"><span class="md:hidden"> · </span><bdi>{{ row.afterShare }}</bdi></span></template>
                </UiTable>
              </UiCard>
              <p class="mt-3 text-caption text-muted">{{ t('results.note') }}</p>
            </div>
            <UiCard :title="t('results.recent')" flush class="min-w-0 overflow-hidden">
              <UiTable class="!rounded-none !border-0" :caption="t('results.recent')" :columns="dayColumns" :rows="recent" row-key="date" :density="phone ? 'compact' : 'comfortable'">
                <template #cell-date="{ row }">{{ dayFmt(row.date) }}</template>
                <template #cell-placed="{ row }">{{ num(row.placed ?? 0) }}</template>
                <template #cell-confirmed="{ row }">{{ num(row.confirmed ?? 0) }}</template>
                <template #cell-refusal="{ row }"><bdi v-if="row.rates?.refusal != null">{{ pct(row.rates.refusal, locale) }}</bdi><span v-else class="text-muted">{{ (row.shipped ?? 0) > 0 ? t('results.onTheWay') : '—' }}</span></template>
                <template #empty><p class="px-4 py-4 text-muted">{{ t('results.noRecent') }}</p></template>
              </UiTable>
            </UiCard>
          </div>
        </template>
      </div>
    </ReportBody>
  </ReportsFrame>
</template>
