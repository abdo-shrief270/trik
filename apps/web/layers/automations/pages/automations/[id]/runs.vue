<script setup lang="ts">
import type { components } from '~/types/api'
import { formatUsd } from '../../../../analytics/utils/reports'
import type { TableColumn } from '../../../../ui/components/UiTable.vue'
import { automationError, automationNow, codeKey, exitKey, runTone, RUN_STATUSES, type AutomationDetail, type AutomationRun, type RunStatus } from '../../../utils/automations'
import { findStep, readFlow, type Flow, type TriggerType } from '../../../utils/flow'

/** One automation's runs, a test against a customer, and its versions (W42). The state is in the address (?status=). */
type Version = components['schemas']['AutomationVersion']
type Stats = components['schemas']['AutomationStats']
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSessionStore()
const toast = useToast()
const confirm = useConfirm()
const { can } = usePermissions()
const when = useWhen()
const tablet = useMediaQuery(FRAME_QUERY.tablet)
const { put } = useAutomations()
const { stepTitle } = useAutomationText()
const id = computed(() => String(route.params.id))
const path = () => ({ params: { ...inWorkspace(), path: { automation: id.value } } })

const automation = ref<AutomationDetail | null>(null)
const versions = ref<Version[] | null>(null)
const versionsFailed = ref(false)
const stats = ref<Stats | null>(null)
const error = ref<ApiError | null>(null)
const { busy: acting, pause, resume } = useAutomationActions((a) => { automation.value = a; put(a) })
useHead({ title: () => `${automation.value?.name ?? t('automations.title')} · ${t('brand.name')}` })
const editable = computed(() => can('automations.automations.manage') && !session.suspended && automation.value?.status !== 'archived')

async function loadVersions() {
  const asked = id.value
  versionsFailed.value = false
  try {
    const data = (await call(useApi().GET('/automations/{automation}/versions', path()))).data ?? []
    if (asked === id.value) versions.value = data
  } catch {
    if (asked === id.value) versionsFailed.value = true
  }
}
async function loadStats() {
  const asked = id.value
  try {
    const data = (await call(useApi().GET('/automations/{automation}/stats', path()))).data
    if (asked === id.value) stats.value = data
  } catch { /* the chips then show no counts */ }
}
async function load() {
  const asked = id.value
  automation.value = null
  versions.value = null
  stats.value = null
  error.value = null
  picked.value = null
  try {
    const data = (await call(useApi().GET('/automations/{automation}', path()))).data
    if (asked !== id.value) return
    automation.value = data
    void loadVersions()
    void loadStats()
    if (route.hash === '#test') { await nextTick(); document.getElementById('test')?.scrollIntoView({ block: 'start' }); document.getElementById('automation-test')?.focus({ preventScroll: true }) }
  } catch (e) {
    if (asked === id.value) error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  }
}

// a run began, waits or ended; a teammate paused or published it
useLive('automations', async () => {
  const [mine, of] = [asked, id.value]
  if (!automation.value || loading.value) return
  void loadStats()
  void loadVersions()
  const [now, r] = await Promise.all([
    call(useApi().GET('/automations/{automation}', path())),
    call(useApi().GET('/automations/{automation}/runs', { params: { ...path().params, query: { per_page: 25, ...(status.value === 'all' ? {} : { status: status.value }) } } })),
  ])
  if (of !== id.value) return
  automation.value = now.data
  if (mine !== asked) return
  if (runs.value.length <= (r.data ?? []).length) next.value = r.meta?.next_cursor ?? null
  runs.value = firstPageOver(runs.value, r.data ?? [], !!r.meta?.next_cursor)
}, { gap: 3_000 })

// ---- the runs --------------------------------------------------------------------------------------------------------
const status = computed<RunStatus | 'all'>(() => (RUN_STATUSES.includes(route.query.status as RunStatus) ? (route.query.status as RunStatus) : 'all'))
const chip = computed<string | string[] | undefined>({ get: () => status.value, set: (v) => void router.replace({ query: { ...route.query, status: typeof v === 'string' && v !== 'all' ? v : undefined }, hash: '' }) })
const total = computed(() => (stats.value ? Object.values(stats.value.runs).reduce((n, x) => n + x, 0) : undefined))
const chips = computed(() => [{ id: 'all', label: t('campaigns.filter.all'), count: total.value }, ...RUN_STATUSES.map((s) => ({ id: s as string, label: t(`automations.runStatus.${s}`), count: stats.value ? stats.value.runs[s] ?? 0 : undefined }))])
const runs = shallowRef<AutomationRun[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const runsError = ref<ApiError | null>(null)
let asked = 0
async function page(more = false) {
  const mine = more ? asked : ++asked
  if (!more) { runs.value = []; next.value = null; runsError.value = null }
  loading.value = true
  try {
    const r = await call(useApi().GET('/automations/{automation}/runs', { params: { ...path().params, query: { per_page: 25, ...(status.value === 'all' ? {} : { status: status.value }), ...(more && next.value ? { cursor: next.value } : {}) } } }))
    if (mine !== asked) return
    runs.value = [...runs.value, ...(r.data ?? []).filter((x) => !runs.value.some((y) => y.id === x.id))]
    next.value = r.meta?.next_cursor ?? null
  } catch (e) {
    if (mine !== asked) return
    if (more) toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
    else runsError.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    if (mine === asked) loading.value = false
  }
}
const picked = ref<AutomationRun | null>(null)
const asideOpen = ref(false)
function open(r: AutomationRun) { picked.value = r; asideOpen.value = true }
watch([id, () => session.workspaceId], ([, ws], before) => (before && before[1] && ws !== before[1] ? void navigateTo('/automations') : void load()), { immediate: true })
watch([id, status], () => { picked.value = null; void page() }, { immediate: true })

// a run is read with the version it runs on: steps renamed or removed since keep the words they had
const flows = computed(() => new Map((versions.value ?? []).map((v) => [v.id, { n: v.version, flow: readFlow(v.definition) }])))
const flowOf = (r: AutomationRun) => flows.value.get(r.version_id) ?? null
const draft = computed(() => readFlow(automation.value?.definition))
const live = computed<Flow | null>(() => { const v = versions.value?.find((x) => x.version === automation.value?.published_version); return v ? readFlow(v.definition) : null })
function where(r: AutomationRun): { step: string; note: string } {
  const s = findStep(flowOf(r)?.flow ?? { steps: [] }, r.current_step)
  const note = r.status === 'failed' ? t(codeKey(r.error?.code)) : r.status === 'exited' ? t(exitKey(r.exit_reason)) : r.status === 'waiting' && r.next_at ? t('automations.run.until', { at: when(r.next_at, true) }) : ''
  return { step: s ? stepTitle(s) : r.status === 'completed' ? t('automations.run.done') : '', note }
}
const who = (r: AutomationRun) => r.contact?.name || shownPhone(r.contact?.phone, formatPhone)
const columns = computed<TableColumn[]>(() => [
  { id: 'who', label: t('automations.run.customer'), primary: true },
  { id: 'status', label: t('automations.col.status') },
  { id: 'where', label: t('automations.run.where') },
  { id: 'steps_taken', label: t('automations.run.stepsCol'), numeric: true },
  { id: 'started', label: t('automations.run.started'), class: 'whitespace-nowrap' },
])

// ---- publishing an older version again ---------------------------------------------------------------------------------
const restoring = ref<number | null>(null)
async function restore(v: Version) {
  if (restoring.value !== null) return
  restoring.value = v.version
  try {
    if (!(await confirm({ title: t('automations.versions.askTitle', { v: `v${v.version}` }), body: t(automation.value?.draft_changed ? 'automations.versions.askBodyDraft' : 'automations.versions.askBody'), confirmLabel: t('automations.versions.restore') }))) return
    const asked = id.value
    let a: AutomationDetail | null = null
    while (!a) {
      try {
        a = (await call(useApi().POST('/automations/{automation}/versions/{version}/restore', { params: { ...inWorkspace(), path: { automation: asked, version: v.version } }, body: { expected_revision: automation.value?.revision } }))).data
      } catch (e) {
        // someone saved since this page was read: restoring would replace that, so the person is asked with what is there now
        const current = automationNow(e)
        if (!current || asked !== id.value) throw e
        automation.value = current
        put(current)
        void loadVersions()
        if (!(await confirm({ title: t('automations.conflict.title'), body: t('automations.conflict.restore', { when: when(current.updated_at, true), v: `v${v.version}` }), confirmLabel: t('automations.versions.restore'), tone: 'danger' })) || asked !== id.value) return
      }
    }
    if (asked !== id.value) return
    automation.value = a
    put(a)
    toast.success(t('automations.toast.published'))
    void loadVersions()
  } catch (e) {
    toast.error(t(e instanceof ApiError ? automationError(e.problem) : 'errors.generic'))
  } finally {
    restoring.value = null
  }
}
const trigger = computed(() => (automation.value?.trigger ?? draft.value.trigger?.type ?? null) as TriggerType | null)
</script>

<template>
  <UiFrame v-model:aside-open="asideOpen" :aside-label="t('automations.run.title')">
    <template #side><AutomationSide :current="id" @changed="(a) => a.id === id && automation && Object.assign(automation, { status: a.status, live_runs: a.live_runs })" /></template>
    <template #topbar>
      <AutomationTop :automation="automation" :loading="!error" />
      <div v-if="automation && editable" class="ms-auto flex items-center gap-2">
        <UiButton v-if="automation.status === 'active'" variant="secondary" size="sm" :loading="!!acting" @click="pause(automation)">{{ t('automations.pause') }}</UiButton>
        <UiButton v-else-if="automation.status === 'paused'" variant="secondary" size="sm" :loading="!!acting" @click="resume(automation)">{{ t('automations.resume') }}</UiButton>
      </div>
    </template>

    <div v-if="error" class="px-gutter py-4">
      <UiProblemState v-if="error.status === 404" kind="not-found" :title="t('automations.goneTitle')" :body="t('automations.errors.gone')"><UiButton to="/automations" variant="secondary" size="sm">{{ t('automations.back') }}</UiButton></UiProblemState>
      <UiErrorState v-else :message="t(problemMessageKey(error.problem))" :request-id="error.problem.requestId" :no-retry="error.status === 403" support-to="/support" @retry="load" />
    </div>
    <template v-else>
      <AutomationTabs :id="id" class="shrink-0 px-gutter" current="runs" />
      <div class="flex flex-col gap-4 px-gutter py-4">
        <p v-if="stats && total" class="text-caption text-muted">{{ t('automations.run.summary', { n: formatNumber(total, locale), cost: formatUsd(stats.cost_micros, locale) }, total) }}</p>
        <UiFilterChips v-model="chip" :label="t('automations.col.status')" :chips="chips" />

        <ul v-if="!tablet && runs.length" class="border-y border-line">
          <li v-for="r in runs" :key="r.id" class="border-b border-line-soft last:border-b-0">
            <button type="button" class="flex w-full items-start gap-3 py-3 text-start" @click="open(r)">
              <UiAvatar :id="r.contact?.id" :name="r.contact?.name || '?'" size="sm" />
              <span class="min-w-0 flex-1">
                <span class="flex items-start justify-between gap-2"><bdi class="min-w-0 truncate font-medium">{{ who(r) }}</bdi><UiChip :tone="runTone(r.status)">{{ t(`automations.runStatus.${r.status}`) }}</UiChip></span>
                <span v-if="where(r).step" class="block break-words">{{ where(r).step }}</span>
                <span v-if="where(r).note" class="block text-caption" :class="r.status === 'failed' ? 'text-danger' : 'text-muted'">{{ where(r).note }}</span>
                <span class="block text-caption text-muted">{{ t('automations.run.nSteps', { n: formatNumber(r.steps_taken, locale) }, r.steps_taken) }} · {{ when(r.started_at) }}</span>
              </span>
            </button>
          </li>
        </ul>
        <UiPagination v-if="!tablet && runs.length" :loaded="runs.length" :total="status === 'all' ? total : stats?.runs[status]" :has-more="!!next" :loading="loading" @load-more="page(true)" />
        <UiTable
          v-if="tablet || !runs.length" :caption="t('automations.tabs.runs')" :columns="columns" :rows="runs" clickable :row-label="who" :loading="loading && !runs.length" :error="!!runsError" :current="picked?.id"
          :loaded="runs.length" :total="status === 'all' ? total : stats?.runs[status]" :has-more="!!next" :loading-more="loading && runs.length > 0" @load-more="page(true)" @row-click="open"
        >
          <template #cell-who="{ row: r }">
            <span class="flex items-center gap-2.5"><UiAvatar :id="r.contact?.id" :name="r.contact?.name || '?'" size="xs" />
              <span class="min-w-0"><button type="button" class="relative block max-w-48 truncate text-start font-semibold hit-44 hover:underline" @click="open(r)"><bdi>{{ who(r) }}</bdi></button><span v-if="r.contact?.name" class="block text-caption text-muted" dir="ltr">{{ shownPhone(r.contact?.phone, formatPhone) }}</span></span></span>
          </template>
          <template #cell-status="{ row: r }"><UiChip :tone="runTone(r.status)">{{ t(`automations.runStatus.${r.status}`) }}</UiChip></template>
          <template #cell-where="{ row: r }"><span class="block max-w-80"><span class="block truncate">{{ where(r).step || (where(r).note ? '' : '—') }}</span><span v-if="where(r).note" class="block text-caption" :class="r.status === 'failed' ? 'text-danger' : 'text-muted'">{{ where(r).note }}</span></span></template>
          <template #cell-started="{ row: r }">{{ when.cell(r.started_at) }}</template>
          <template #error><UiErrorState :message="t(problemMessageKey(runsError!.problem))" :request-id="runsError?.problem.requestId" @retry="page()" /></template>
          <template #empty>
            <UiEmptyState v-if="status !== 'all'" variant="filtered" :title="t('automations.run.emptyFiltered')"><UiButton variant="secondary" size="sm" @click="chip = 'all'">{{ t('ui.filters.clear') }}</UiButton></UiEmptyState>
            <UiEmptyState v-else :title="t('automations.run.empty')" :body="t(automation?.published_version ? 'automations.run.emptyBody' : 'automations.run.emptyDraft')" />
          </template>
        </UiTable>
        <p class="text-caption text-muted">{{ t('automations.run.kept') }}</p>

        <div v-if="automation" class="grid items-start gap-4 desk:grid-cols-2">
          <AutomationTest v-if="can('automations.automations.manage')" :id="id" :draft="draft" :published="live" :version="automation.published_version" :trigger="trigger" />
          <AutomationVersions :automation="automation" :versions="versions" :failed="versionsFailed" :restoring="restoring" :editable="editable" @restore="restore" @retry="loadVersions" />
        </div>
      </div>
    </template>

    <template v-if="picked" #aside><AutomationRunPanel :run="picked" :flow="flowOf(picked)?.flow ?? null" :version="flowOf(picked)?.n ?? null" @close="picked = null" /></template>
  </UiFrame>
</template>
