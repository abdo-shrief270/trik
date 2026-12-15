<script setup lang="ts">
import type { components } from '~/types/api'
import type { TableColumn } from '../../../ui/components/UiTable.vue'
import { barWidth, funnelSteps, shareOf } from '../../utils/reports'

/**
 * The order funnel (#141): of the cash-on-delivery orders placed in the period, how many Trik contacted, how many
 * were confirmed, shipped and delivered, and where the rest went. Split by store, governorate or courier; picking
 * one row shows the funnel of that store alone.
 */
type Funnel = components['schemas']['OrderFunnel']
type By = 'source' | 'governorate' | 'courier'

const { t, locale } = useI18n()
const session = useSessionStore()
const { range, key } = useReportRange()

const by = ref<string>('source')
const picked = ref('')
const { data, status, error, refresh } = useAsyncData(
  () => `report-funnel:${session.workspaceId}`,
  async (): Promise<Funnel> => (await call(useApi().GET('/analytics/funnel', { params: { ...inWorkspace(), query: { ...range.value, by: by.value as By } } }))).data,
  { watch: [() => session.workspaceId, key, by] },
)
watch(by, () => (picked.value = ''))

const loadError = computed(() => {
  const e: unknown = error.value?.cause ?? error.value
  return e instanceof ApiError ? e : null
})
const num = (n?: number | null) => formatNumber(n, locale.value)
const pct = (v?: number | null) => (v == null ? '–' : formatPercent(v, locale.value))
const NONE = '__none__'
const groupName = (k: string | null) => (k === null ? t('reports.funnel.notSet') : by.value === 'source' ? t(`reports.sources.${k}`, k) : k)
const groups = computed(() => (data.value?.groups ?? []).map((g) => ({ ...g, id: g.key ?? NONE, name: groupName(g.key) })).sort((a, b) => b.stages.placed - a.stages.placed))
const pickOptions = computed(() => [{ value: '', label: t(`reports.funnel.all.${by.value}`) }, ...groups.value.map((g) => ({ value: g.id, label: g.name }))])
const stages = computed(() => groups.value.find((g) => g.id === picked.value)?.stages ?? data.value?.stages ?? null)
const steps = computed(() => (stages.value ? funnelSteps(stages.value) : []))
const lostAtDoor = computed(() => shareOf(stages.value?.refused ?? 0, (stages.value?.delivered ?? 0) + (stages.value?.refused ?? 0)))
const lostBefore = computed(() => shareOf(stages.value?.cancelled ?? 0, (stages.value?.confirmed ?? 0) + (stages.value?.cancelled ?? 0)))
const bys = computed(() => (['source', 'governorate', 'courier'] as const).map((b) => ({ value: b as string, label: t(`reports.funnel.by.${b}`) })))

const columns = computed<TableColumn[]>(() => [
  { id: 'name', label: t(`reports.funnel.by.${by.value}`), primary: true },
  { id: 'placed', label: t('reports.funnel.stage.placed'), numeric: true },
  { id: 'confirmed', label: t('reports.funnel.stage.confirmed'), numeric: true },
  { id: 'delivered', label: t('reports.funnel.stage.delivered'), numeric: true },
  { id: 'refused', label: t('reports.funnel.refused'), numeric: true },
  { id: 'rate', label: t('reports.funnel.refusalRate'), numeric: true },
])
const rows = computed(() => groups.value.map((g) => ({
  id: g.id, name: g.name, placed: num(g.stages.placed), confirmed: num(g.stages.confirmed), delivered: num(g.stages.delivered), refused: num(g.stages.refused),
  rate: pct(shareOf(g.stages.refused, g.stages.delivered + g.stages.refused)),
})))
</script>

<template>
  <ReportsFrame report="funnel" help="reports-funnel" :export-extra="{ by: by as By }">
    <template #filters>
      <UiSelect v-model="by" class="max-sm:w-full sm:w-44" :label="t('reports.funnel.splitBy')" hide-label :options="bys" />
      <UiSelect v-if="groups.length > 1" v-model="picked" class="max-sm:w-full sm:w-52" :label="t('reports.funnel.show')" hide-label :options="pickOptions" />
    </template>

    <div v-if="status === 'pending' && !data" aria-busy="true" class="grid gap-6 lg:grid-cols-[1.4fr_1fr]"><UiSkeleton class="h-80 w-full !rounded-card" /><UiSkeleton class="h-80 w-full !rounded-card" /></div>
    <UiErrorState
      v-else-if="status === 'error'"
      :message="loadError ? t(problemMessageKey(loadError.problem)) : t('errors.generic')"
      :request-id="loadError?.problem.requestId"
      support-to="/support"
      @retry="refresh()"
    />

    <template v-else-if="data && stages">
      <UiCard v-if="!data.stages.placed">
        <UiEmptyState variant="filtered" icon="orders" :title="t('reports.empty.title')" :body="t('reports.empty.orders')" />
      </UiCard>
      <template v-else>
        <div class="grid gap-6 lg:grid-cols-[1.4fr_1fr]" :class="{ 'opacity-60': status === 'pending' }">
          <UiCard :title="t('reports.funnel.title')" :description="picked ? groups.find((g) => g.id === picked)?.name : undefined">
            <ol class="flex flex-col gap-4 text-sm">
              <li v-for="(s, i) in steps" :key="s.id">
                <div class="flex items-baseline justify-between gap-3">
                  <span class="font-semibold">{{ t(`reports.funnel.stage.${s.id}`) }}</span>
                  <span class="tabular-nums"><bdi class="text-title font-bold">{{ num(s.count) }}</bdi><span v-if="i > 0" class="ms-2 text-muted"><bdi>{{ pct(s.ofPlaced) }}</bdi></span></span>
                </div>
                <div class="mt-1.5 h-3 rounded-chip bg-surface-sunken" aria-hidden="true"><div class="h-3 rounded-chip" :class="s.id === 'delivered' ? 'bg-success' : 'bg-indigo'" :style="{ width: `${barWidth(s.count, stages.placed)}%` }" /></div>
                <p v-if="i > 0 && s.lost > 0" class="mt-1 text-caption text-muted">{{ t(`reports.funnel.lost.${s.id}`, { n: num(s.lost) }) }}</p>
              </li>
            </ol>
          </UiCard>

          <div class="grid content-start gap-4 sm:grid-cols-2 lg:grid-cols-1">
            <UiStat :label="t('reports.funnel.refused')" :value="num(stages.refused)" :tone="stages.refused > 0 ? 'danger' : 'default'" :hint="t('reports.funnel.refusedHint', { p: pct(lostAtDoor) })">
              <template #help><UiHelp :title="t('reports.funnel.refused')" :text="t('reports.funnel.refusedHelp')" :href="helpUrl('reports-funnel', locale)" /></template>
            </UiStat>
            <UiStat :label="t('reports.funnel.cancelled')" :value="num(stages.cancelled)" :hint="t('reports.funnel.cancelledHint', { p: pct(lostBefore) })" />
            <p class="text-caption text-muted sm:col-span-2 lg:col-span-1">{{ t('reports.funnel.note') }}</p>
          </div>
        </div>

        <UiCard v-if="groups.length" class="mt-6 min-w-0 overflow-hidden" :title="t(`reports.funnel.tableTitle.${by}`)" flush>
          <UiTable class="!rounded-none !border-0" :caption="t(`reports.funnel.tableTitle.${by}`)" :columns="columns" :rows="rows" density="compact" stack>
            <template #cell-name="{ row }"><span class="font-semibold" :class="{ 'text-indigo-strong': row.id === picked }"><bdi>{{ row.name }}</bdi></span></template>
          </UiTable>
        </UiCard>
      </template>
    </template>
  </ReportsFrame>
</template>
