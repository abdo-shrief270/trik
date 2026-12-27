<script setup lang="ts">
import type { Feature } from '~/utils/features'

/**
 * Features (H21): every feature of the app, who has it now and why, and the emergency off. The numbers are the API's:
 * the resolver itself over every workspace, System Lab left out.
 */
const { t } = useI18n()
const session = useAdminSession()
const api = useAdminApi()
const w = useFeatureWords()
useHead({ title: () => `${t('ff.title')} · Trik HQ` })

const rows = ref<Feature[]>([])
const total = ref(0)
const pausedAt = ref<string | null>(null)
const loading = ref(true)
const failed = ref(false)
async function load(how?: unknown) {
  const quiet = how === 'quiet' // a live change: what is on the screen stays there meanwhile
  if (!quiet) loading.value = true
  try {
    const res = (await adminCall(() => api.GET('/admin/features'))).data
    rows.value = res.features
    total.value = res.workspaces
    pausedAt.value = res.releases_paused_at ?? null
    useHqCounts().set('features', res.features.length)
    failed.value = false
  } catch {
    if (!quiet) failed.value = true
  } finally {
    loading.value = false
  }
}
useLive('features', () => load('quiet'))
onMounted(() => { load(); w.loadPlans() })

const filters = reactive(noFilters())
const shown = computed(() => filterFeatures(rows.value, filters, w.name))
const filtered = computed(() => shown.value.length !== rows.value.length)
const count = (state: string) => rows.value.filter((r) => r.state === state).length
const states = computed(() => [
  { id: '', label: t('ff.all'), count: rows.value.length },
  ...FEATURE_STATES.map((s) => ({ id: s, label: t(`ff.short.${s}`), count: count(s) })),
  ...(count('default') ? [{ id: 'default', label: t('ff.short.default'), count: count('default') }] : []),
])
const areas = computed(() => groupByArea(rows.value).map((g) => ({ value: g.id, label: t(`ff.areas.${g.id}`) })))
const stages = computed(() => [...STAGES, 'none'].map((s) => ({ value: s, label: t(`ff.stages.${s}`) })))
const planOptions = computed(() => w.plans.value.map((p) => ({ value: p.key, label: w.plan(p.key) })))
const views = computed(() => SELLER_VIEWS.map((v) => ({ value: v, label: w.view(v) })))
const stopped = computed(() => rows.value.filter((r) => r.emergency_at))
const mayChange = computed(() => session.can('platform.flags.manage'))

// the end panel: one feature with the result and why
const current = ref<string | null>(null)
const panel = ref(false)
function pick(feature: string) {
  current.value = feature
  panel.value = true
}
function replace(f: Feature) {
  // the detail answer carries what the list row has, and more
  rows.value = rows.value.map((r) => (r.feature === f.feature ? { ...r, ...f } : r))
  load()
}
const { dialog, explain, emergency } = useFeatureActions(replace)
const version = ref(0) // the panel reads the feature again after a change
watch(rows, () => version.value++)
</script>

<template>
  <UiFrame v-model:aside-open="panel" :title="t('ff.title')" :aside-label="t('ff.panel')">
    <template #topbar>
      <HqSub v-if="rows.length">{{ `${w.count('features', rows.length)} · ${w.workspaces(total)}` }}</HqSub>
      <div class="ms-auto flex gap-2">
        <UiButton to="/plans/features" size="sm" variant="secondary"><UiIcon name="card" :size="14" /><span class="max-md:sr-only">{{ t('pf.title') }}</span></UiButton>
        <UiButton to="/releases" size="sm" variant="secondary"><UiIcon name="calendar" :size="14" /><span class="max-md:sr-only">{{ t('rel.title') }}</span></UiButton>
      </div>
    </template>

    <HqStrip v-if="stopped.length" tone="danger">
      <strong class="font-semibold">{{ t('ff.stoppedMany', { n: w.num(stopped.length) }, stopped.length) }}</strong>
      <template v-for="(f, i) in stopped" :key="f.feature">{{ i ? t('states.listSep') : ' · ' }}{{ t('ff.stoppedSince', { feature: w.name(f.feature), when: w.when(f.emergency_at) }) }}</template>
      <template #action><UiButton size="sm" variant="secondary" :to="`/features/${stopped[0]!.feature}`">{{ t('ff.review') }}</UiButton></template>
    </HqStrip>
    <HqStrip v-if="pausedAt" tone="warning" icon="clock">
      {{ t('rel.pausedSince', { when: w.when(pausedAt) }) }}
      <template #action><UiButton size="sm" variant="secondary" to="/releases">{{ t('rel.title') }}</UiButton></template>
    </HqStrip>

    <HqFilterBar :label="t('ff.filters')">
      <UiSearchField v-model="filters.q" class="w-full md:w-72" :label="t('ff.search')" :placeholder="t('ff.search')" />
      <UiFilterChips v-model="filters.state" :label="t('ff.cols.where')" :chips="states" class="max-w-full" />
      <HqFilter v-model="filters.area" :label="t('ff.area')" :options="areas" />
      <HqFilter v-model="filters.stage" :label="t('ff.stage')" :options="stages" />
      <HqFilter v-if="planOptions.length" v-model="filters.plan" :label="t('ff.plan')" :options="planOptions" />
      <HqFilter v-model="filters.view" :label="t('ff.sellersSee')" :options="views" />
      <UiFilterChip :label="t('ff.hasScheduled')" add :active="filters.scheduled" :aria-pressed="filters.scheduled" @click="filters.scheduled = !filters.scheduled" @clear="filters.scheduled = false" />
    </HqFilterBar>

    <UiErrorState v-if="failed && !rows.length" :message="t('states.error.list')" :retrying="loading" @retry="load" />
    <div v-else-if="loading && !rows.length" aria-busy="true"><span class="sr-only">{{ t('ui.loading') }}</span><UiSkeletonRows shape="table" :rows="10" /></div>
    <UiEmptyState v-else-if="!shown.length && filtered" variant="filtered" :title="t('ff.none')" :body="t('ff.noneBody')">
      <UiButton variant="secondary" @click="Object.assign(filters, noFilters())">{{ t('states.empty.clearFilter') }}</UiButton>
    </UiEmptyState>
    <UiEmptyState v-else-if="!rows.length" icon="flag" :title="t('ff.empty')" />
    <template v-else>
      <FeatureTable :rows="shown" :current="current" :may-change="mayChange" :open="filtered" @pick="pick" @running="emergency" />
      <p class="px-gutter py-4 text-caption text-muted">{{ t('ff.order') }}</p>
    </template>

    <template v-if="current" #aside>
      <FeaturePanel :key="current" :feature="current" :version="version" @close="current = null" @emergency="emergency" />
    </template>
    <ActionDialog v-if="dialog" v-bind="dialog" :explain="explain" @close="dialog = null" @done="dialog = null" @stale="load()" />
  </UiFrame>
</template>
