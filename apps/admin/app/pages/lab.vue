<script setup lang="ts">
import type { components } from '~/types/api'

type Environment = components['schemas']['LabEnvironment']
type Scenario = components['schemas']['LabScenario']
type Run = components['schemas']['LabRun']
type RunDetail = components['schemas']['LabRunStep'][]
type Check = components['schemas']['LabCheck']
type CheckDetail = components['schemas']['LabCheckDetail']
type LoadDetail = components['schemas']['LabLoadDetail']

const { t, locale } = useI18n()
useHead({ title: () => `${t('nav.lab')} · Trik HQ` })
const api = useAdminApi()

const environments = ref<Environment[]>([])
const scenarios = ref<Scenario[]>([])
const runs = ref<Run[]>([])
const selected = ref<string | null>(null)
const open = ref<string | null>(null)
const panel = ref(false)
const naming = ref(false)
const trace = ref<{ steps: RunDetail; request: unknown; response: unknown } | null>(null)
const name = ref('')
const busy = ref<string | null>(null)
const failed = ref(false)
const ready = ref(false) // the first load is over (or failed): the skeleton gives way
const confirm = useConfirm()
const toast = useToast()
const checks = ref<Check[]>([])
const report = ref<CheckDetail | null>(null)
const load = ref<LoadDetail | null>(null)
const loadForm = reactive({ rate: '50', seconds: '30', mix: 'messages' })
const mixes: Record<string, { text: number; statuses: number; orders: number }> = {
  messages: { text: 25, statuses: 75, orders: 0 },
  orders: { text: 0, statuses: 0, orders: 100 },
  mixed: { text: 20, statuses: 60, orders: 20 },
}
const loadActive = computed(() => !!load.value && ['queued', 'sending', 'draining'].includes(load.value.status))
const sendPoints = computed(() => (load.value?.series ?? []).filter((p) => p.phase === 'send'))
const maxBacklog = computed(() => Math.max(1, ...(load.value?.series ?? []).map((p) => p.backlog ?? 0)))

const env = computed(() => environments.value.find((e) => e.id === selected.value) ?? null)
// the picker works on a string; null means "none" (no environment yet)
const picked = computed({ get: () => selected.value ?? '', set: (v: string) => (selected.value = v || null) })
const groups = computed(() => groupScenarios(scenarios.value))

async function loadEnvironments() {
  environments.value = (await adminCall(() => api.GET('/admin/lab/environments'))).data
  if (!selected.value || !env.value) selected.value = environments.value[0]?.id ?? null
}

async function loadRuns() {
  if (!selected.value) return (runs.value = [])
  const res = await adminCall(() => api.GET('/admin/lab/runs', { params: { query: { environment_id: selected.value!, per_page: 30 } } }))
  runs.value = res.data
}

async function loadChecks() {
  if (!selected.value) return (checks.value = [])
  const res = await adminCall(() => api.GET('/admin/lab/checks', { params: { query: { environment_id: selected.value!, per_page: 10 } } }))
  checks.value = res.data
}

async function openReport(id: string) {
  report.value = (await adminCall(() => api.GET('/admin/lab/checks/{check}', { params: { path: { check: id } } }))).data
}

const runCheck = () => guarded('check', async () => {
  const body = { environment_id: selected.value! }
  const check = (await adminCall(() => api.POST('/admin/lab/checks', { body }))).data
  checks.value = [check, ...checks.value]
  await openReport(check.id)
})

async function openLoad(id: string) {
  load.value = (await adminCall(() => api.GET('/admin/lab/loads/{load}', { params: { path: { load: id } } }))).data
}

async function loadLatest() {
  const res = await adminCall(() => api.GET('/admin/lab/loads', { params: { query: { per_page: 1 } } }))
  if (res.data[0]) await openLoad(res.data[0].id)
}

const startLoad = () => guarded('load', async () => {
  const body = { environment_id: selected.value!, rate: Number(loadForm.rate), seconds: Number(loadForm.seconds), mix: mixes[loadForm.mix]! }
  const started = (await adminCall(() => api.POST('/admin/lab/loads', { body }))).data
  await openLoad(started.id)
})

const stopLoad = () => guarded('stop', async () => {
  const params = { path: { load: load.value!.id } }
  await adminCall(() => api.POST('/admin/lab/loads/{load}/stop', { params }))
  toast.success(t('states.done.labLoadStopping'))
})

async function loadTrace(id: string) {
  const r = (await adminCall(() => api.GET('/admin/lab/runs/{run}', { params: { path: { run: id } } }))).data
  trace.value = { steps: r.steps, request: r.request, response: r.response }
  const i = runs.value.findIndex((x) => x.id === id)
  if (i >= 0) runs.value[i] = { ...runs.value[i]!, status: r.status, error: r.error, http_status: r.http_status, latency_ms: r.latency_ms }
}

/** One action at a time; what went wrong is a toast (announced once), never a banner left on the page. */
async function guarded(key: string, fn: () => Promise<void>) {
  busy.value = key
  try {
    await fn()
  } catch (e) {
    toast.error(e instanceof ApiError && e.problem.detail ? e.problem.detail : t('errors.generic'))
  } finally {
    busy.value = null
  }
}

const create = () => guarded('create', async () => {
  const body = { name: name.value.trim() }
  const created = (await adminCall(() => api.POST('/admin/lab/environments', { body }))).data
  name.value = ''
  naming.value = false
  await loadEnvironments()
  selected.value = created.id
  toast.success(t('states.done.labCreated', { name: created.name }))
})

async function remove() {
  const target = env.value
  if (!target) return
  if (!(await confirm({ title: t('lab.delete'), body: t('lab.deleteConfirm', { name: target.name }), confirmLabel: t('lab.delete'), tone: 'danger' }))) return
  await guarded('delete', async () => {
    await adminCall(() => api.DELETE('/admin/lab/environments/{environment}', { params: { path: { environment: target.id } } }))
    selected.value = null
    await loadEnvironments()
    toast.success(t('states.done.labDeleted', { name: target.name }))
  })
}

const send = (scenario: string) => guarded(scenario, async () => {
  const body = { environment_id: selected.value!, scenario }
  const run = (await adminCall(() => api.POST('/admin/lab/runs', { body }))).data
  runs.value = [run, ...runs.value]
  open.value = run.id
  panel.value = true
  trace.value = null
  loadTrace(run.id).catch(() => {})
  await loadEnvironments() // "needs" may be met now
})

async function show(id: string) {
  open.value = id
  panel.value = true
  trace.value = null
  if (open.value) await guarded('trace', () => loadTrace(id))
}

// ask while something is still moving (every 1.5 s: the lab measures seconds; the trace times out after 60 s)
const starting = ref(false)
async function start() {
  starting.value = true
  try {
    scenarios.value = (await adminCall(() => api.GET('/admin/lab/scenarios'))).data
    await loadEnvironments()
    await loadRuns()
    await loadChecks()
    if (checks.value[0]) await openReport(checks.value[0].id)
    await loadLatest().catch(() => {}) // needs platform.lab.run only; starting one needs maintenance rights too
    failed.value = false
  } catch {
    failed.value = true
  } finally {
    starting.value = false
    ready.value = true
  }
}
let timer: ReturnType<typeof setInterval> | undefined
onMounted(async () => {
  await start()
  timer = setInterval(async () => {
    if (loadActive.value) await openLoad(load.value!.id).catch(() => {})
    if (report.value && labRunning(report.value.status)) {
      await openReport(report.value.id).catch(() => {})
      if (!labRunning(report.value.status)) await loadChecks().catch(() => {})
      return
    }
    if (open.value && runs.value.some((r) => r.id === open.value && labRunning(r.status))) await loadTrace(open.value).catch(() => {})
    else if (runs.value.some((r) => labRunning(r.status))) await loadRuns().catch(() => {})
  }, 1500)
})
onBeforeUnmount(() => clearInterval(timer))
// a colleague's run, another environment
useLive('lab', async () => { await loadEnvironments(); await loadRuns(); await loadChecks() }, { gap: 5_000, when: () => ready.value && !failed.value })
watch(selected, () => {
  open.value = null
  report.value = null
  loadRuns().catch(() => (failed.value = true))
  loadChecks().catch(() => (failed.value = true))
})

const blocked = (s: Scenario) =>
  !!s.needs && !(
    (s.source === 'shopify' && env.value?.has.shopify_order) ||
    (s.source === 'easyorders' && env.value?.has.easyorders_order) ||
    s.source === 'whatsapp' // "a message sent from the lab number": the API says if not yet (409)
  )
const { when } = useWhen()
const desk = useDesk()
const fmt = (iso?: string | null) => (iso ? new Intl.DateTimeFormat(intlLocale(locale.value), { timeStyle: 'medium', timeZone: HQ_ZONE }).format(new Date(iso)) : '')
const stepDot = (state: string) => (state === 'done' ? 'bg-success' : state === 'failed' ? 'bg-danger' : state === 'skipped' ? 'bg-line-strong' : 'bg-risk-medium')
const stepIcon = (state: string): IconName => (state === 'done' ? 'check' : state === 'failed' ? 'x' : state === 'skipped' ? 'minus' : 'clock')
const num = (n: number) => formatCount(n, locale.value)
const stepTone = (state: string) => (state === 'done' ? 'text-success' : state === 'failed' ? 'text-danger' : 'text-muted')
const run = computed(() => runs.value.find((r) => r.id === open.value) ?? null)
const lastCheck = computed(() => checks.value[0] ?? null)
const shownJourney = ref<string | null>(null)
const mayLoad = computed(() => useAdminSession().can('platform.maintenance.manage'))
const runColumns = computed<HqColumn[]>(() => [
  { id: 'created_at', label: t('diagnostics.when'), class: 'text-muted' },
  { id: 'source', label: t('health.source') },
  { id: 'scenario', label: t('lab.scenario'), primary: true },
  { id: 'status', label: t('lab.result') },
  { id: 'answer', label: t('lab.answer'), class: 'text-muted' },
])
const checkTone = (s: string) => chipOf(labTone(s === 'running' ? 'sent' : s === 'pending' ? 'queued' : s))
</script>

<template>
  <UiFrame v-model:aside-open="panel" :title="t('nav.lab')" :aside-label="t('lab.trace')">
    <template #topbar>
      <HqSub>{{ t('lab.sub') }}</HqSub>
      <div v-if="ready" class="ms-auto flex items-center gap-2 max-md:w-full">
        <div v-if="environments.length" class="min-w-0 max-md:flex-1 md:w-52"><UiSelect v-model="picked" :label="t('lab.environment')" hide-label :options="environments.map((e) => ({ value: e.id, label: e.name }))" /></div>
        <UiButton variant="secondary" @click="naming = true"><UiIcon name="plus" :size="16" />{{ t('lab.newShort') }}</UiButton>
      </div>
    </template>

    <div v-if="!ready" class="px-gutter py-5"><HqDetailSkeleton /></div>
    <div v-else class="flex flex-col gap-4 px-gutter py-5">
      <UiErrorState v-if="failed" compact :message="t('states.error.lab')" :retrying="starting" @retry="start" />
      <UiEmptyState v-if="!environments.length && !failed" icon="flask" :title="t('states.empty.labTitle')" :body="t('states.empty.labBody')"><UiButton @click="naming = true">{{ t('lab.create') }}</UiButton></UiEmptyState>
      <UiAlert v-if="env && !env.secrets_readable" tone="danger">{{ t('lab.unreadable') }}</UiAlert>

      <template v-if="env">
        <HqCard :title="t('lab.check.title')" flush>
          <template #sub>{{ t('lab.check.sub') }}<template v-if="lastCheck"> · {{ when(lastCheck.created_at) }}</template></template>
          <template #end>
            <UiChip v-if="report" :tone="checkTone(report.status)">{{ t(`lab.check.status.${report.status}`) }}<template v-if="report.duration_ms"> · <bdi dir="ltr">{{ num(Math.round(report.duration_ms / 100) / 10) }} s</bdi></template></UiChip>
            <UiButton :loading="busy === 'check'" :disabled="busy !== null || (report !== null && labRunning(report.status))" @click="runCheck">{{ t('lab.check.run') }}</UiButton>
          </template>
          <p v-if="!checks.length" class="px-4 py-3 text-muted">{{ t('states.labPage.noChecks') }}</p>
          <ul v-if="checks.length > 1" class="flex gap-2 overflow-x-auto border-b border-line px-4 py-2.5" :aria-label="t('states.labPage.checks')">
            <li v-for="c in checks" :key="c.id"><button type="button" class="inline-flex min-h-7 items-center gap-1.5 rounded-control border px-2 text-caption whitespace-nowrap max-md:min-h-11" :class="report?.id === c.id ? 'border-indigo bg-surface-selected' : 'border-line hover:bg-surface-hover'" :aria-pressed="report?.id === c.id" @click="openReport(c.id)"><UiChip :tone="checkTone(c.status)">{{ t(`lab.check.status.${c.status}`) }}</UiChip><span class="text-muted">{{ when(c.created_at) }} · <bdi dir="ltr">{{ num(c.passed) }}/{{ num(c.journey_count) }}</bdi></span></button></li>
          </ul>
          <ul v-if="report" class="grid gap-px bg-line-soft md:grid-cols-2 xl:grid-cols-3">
            <li v-for="j in report.journeys" :key="j.journey" class="bg-surface">
              <button type="button" class="flex min-h-11 w-full items-start gap-2 px-4 py-2.5 text-start hover:bg-surface-hover" :aria-expanded="shownJourney === j.journey" @click="shownJourney = shownJourney === j.journey ? null : j.journey">
                <UiIcon :name="j.status === 'passed' ? 'check' : j.status === 'failed' ? 'x' : 'clock'" :size="14" class="mt-1 shrink-0" :class="j.status === 'passed' ? 'text-success' : j.status === 'failed' ? 'text-danger' : 'text-muted'" /><span class="min-w-0 flex-1 break-words" dir="ltr">{{ j.label }}</span><span class="sr-only">{{ t(`lab.check.status.${j.status}`) }}</span>
              </button>
              <ol v-if="shownJourney === j.journey || j.status === 'failed'" class="flex flex-col gap-1.5 px-4 pb-3">
                <li v-for="(s, i) in j.steps" :key="i" class="flex items-start gap-2 text-caption"><UiIcon :name="stepIcon(s.state)" :size="12" class="mt-1 shrink-0" :class="stepTone(s.state)" /><span class="sr-only">{{ t(`lab.check.step.${s.state}`) }}</span><span class="min-w-0 break-words" :class="s.state === 'skipped' || s.state === 'pending' ? 'text-muted' : ''" dir="ltr">{{ s.label }}<span v-if="s.detail" class="block font-mono text-xs break-all text-muted">{{ s.detail }}</span></span></li>
              </ol>
            </li>
          </ul>
        </HqCard>

        <HqCard :title="t('lab.send')" flush>
          <div v-for="g in groups" :key="g.source" class="flex flex-col gap-x-4 gap-y-2.5 border-b border-line-soft px-4 py-3 last:border-0 md:flex-row">
            <div class="shrink-0 md:w-36"><h3 class="font-semibold">{{ t(`lab.source.${g.source}`) }}</h3><p class="text-caption text-muted">{{ t(`lab.format.${g.source}`) }}</p></div>
            <ul class="flex flex-wrap gap-2">
              <li v-for="s in g.items" :key="s.key"><UiButton size="sm" variant="secondary" :loading="busy === s.key" :disabled="busy !== null || blocked(s)" :title="s.needs ? t('lab.needs', { what: s.needs }) : undefined" @click="send(s.key)"><UiIcon name="send" :size="12" /><bdi dir="ltr">{{ s.label }}</bdi><span v-if="blocked(s)" class="text-muted"> · {{ t('lab.needs', { what: s.needs }) }}</span></UiButton></li>
            </ul>
          </div>
        </HqCard>

        <HqCard :title="t('lab.runs')" :sub="env.name" flush>
          <div class="min-w-0">
            <HqTable :caption="t('lab.runs')" :columns="runColumns" :rows="runs" clickable :current="open" class="md:rounded-none md:border-0" @row-click="(r) => show(r.id)">
              <template #phone="{ row }"><HqRow press :title="row.scenario.label" :lines="[[fmt(row.created_at), t(`lab.source.${row.scenario.source}`), row.http_status && `HTTP ${row.http_status}`, row.http_status && `${row.latency_ms} ms`]]" @press="show(row.id)"><template #end><UiChip :tone="chipOf(labTone(row.status))">{{ t(`lab.status.${row.status}`) }}</UiChip></template></HqRow></template>
              <template #cell-created_at="{ row }">{{ fmt(row.created_at) }}</template>
              <template #cell-source="{ row }">{{ t(`lab.source.${row.scenario.source}`) }}</template>
              <template #cell-scenario="{ row }"><button type="button" class="text-start font-medium hover:underline" @click="show(row.id)"><bdi dir="ltr">{{ row.scenario.label }}</bdi></button></template>
              <template #cell-status="{ row }"><UiChip :tone="chipOf(labTone(row.status))">{{ t(`lab.status.${row.status}`) }}</UiChip></template>
              <template #cell-answer="{ row }"><bdi class="font-mono text-caption" dir="ltr">{{ row.http_status ? `HTTP ${row.http_status} · ${row.latency_ms} ms` : '–' }}</bdi></template>
              <template #empty><UiEmptyState compact icon="inbox" :title="t('lab.noRuns')" :body="t('states.empty.labRunsBody')" /></template>
            </HqTable>
          </div>
        </HqCard>

        <HqCard :title="t('lab.load.title')">
          <p class="text-caption text-muted">{{ t('lab.load.rails') }}</p>
          <form v-if="mayLoad" class="mt-3 grid grid-cols-2 items-end gap-3 md:flex" @submit.prevent="startLoad">
            <div class="md:w-28"><UiInput v-model="loadForm.rate" inputmode="numeric" :label="t('lab.load.rate')" dir="ltr" /></div>
            <div class="md:w-28"><UiInput v-model="loadForm.seconds" inputmode="numeric" :label="t('lab.load.seconds')" dir="ltr" /></div>
            <div class="col-span-2 md:flex-1"><UiSelect v-model="loadForm.mix" :label="t('lab.load.mix')" :options="Object.keys(mixes).map((k) => ({ value: k, label: t(`lab.load.mixes.${k}`) }))" /></div>
            <UiButton class="col-span-2" type="submit" variant="secondary" :loading="busy === 'load'" :disabled="busy !== null || loadActive">{{ t('lab.load.start') }}</UiButton>
            <UiButton v-if="loadActive" class="col-span-2" variant="danger" :loading="busy === 'stop'" @click="stopLoad">{{ t('lab.load.stop') }}</UiButton>
          </form>
          <div v-if="load" class="mt-4 border-t border-line pt-4">
            <div class="flex flex-wrap items-center gap-2">
              <UiChip :tone="load.status === 'done' ? 'ok' : load.status === 'failed' || load.status === 'stopped' ? 'bad' : 'warn'">{{ t(`lab.load.status.${load.status}`) }}</UiChip>
              <span class="text-muted" dir="ltr">{{ load.params.rate }}/s × {{ load.params.seconds }} s · {{ load.seconds_sent }} s sent</span>
              <span v-if="load.stop_reason" class="min-w-0 break-words text-danger">{{ load.stop_reason }}</span>
            </div>
            <div v-if="load.summary" class="mt-3 grid grid-cols-2 gap-3 lg:grid-cols-4">
              <UiKpi :label="t('lab.load.achieved')" :value="`${load.summary.achieved_rate}/s`" />
              <UiKpi :label="t('lab.load.intake')" :value="`${load.summary.intake_ms?.p99 ?? '–'} ms`" />
              <UiKpi :label="t('lab.load.drain')" :value="load.summary.drain_per_second != null ? `${load.summary.drain_per_second}/s` : load.summary.queue_kept_up ? t('lab.load.keptUp') : '–'" />
              <UiKpi :label="t('lab.load.rejected')" :value="`${load.summary.rejected} / ${load.summary.sent}`" :tone="load.summary.rejected ? 'danger' : 'default'" />
            </div>
            <div class="mt-4" :aria-label="t('lab.load.chart')" role="img">
              <div class="flex h-28 items-end gap-px border-b border-line-strong" dir="ltr">
                <div v-for="p in load.series" :key="`${p.phase}-${p.t}`" class="min-w-0 flex-1 rounded-t-sm" :class="p.phase === 'send' ? 'bg-indigo' : 'bg-dusk'" :style="{ height: `${Math.max(2, ((p.backlog ?? 0) / maxBacklog) * 100)}%` }" :title="`${p.phase} ${p.t}: backlog ${p.backlog ?? 0}${p.p99 != null ? `, p99 ${p.p99} ms` : ''}`" />
              </div>
            </div>
            <p class="mt-1 text-caption text-muted">{{ t('lab.load.chartHint', { points: num(sendPoints.length) }) }}</p>
          </div>
        </HqCard>
        <LabEnvironmentCard v-if="!desk || run" :env="env" :busy="busy === 'delete'" @remove="remove" />
      </template>
    </div>

    <template v-if="run" #aside>
      <UiEndPanel :title="t('lab.traceOf', { what: run.scenario.label })" :subtitle="t('lab.sentAt', { when: fmt(run.created_at) })" @close="open = null">
        <UiEndPanelSection :title="t('lab.trace')">
          <template #end><UiChip :tone="chipOf(labTone(run.status))">{{ t(`lab.status.${run.status}`) }}</UiChip></template>
          <p v-if="run.error" class="mb-3 break-words text-danger" dir="ltr">{{ run.error }}</p>
          <div v-if="!trace" aria-busy="true"><span class="sr-only">{{ t('ui.loading') }}</span><UiSkeletonRows shape="lines" :rows="4" /></div>
          <ol v-else class="flex flex-col gap-2.5">
            <li v-for="s in trace.steps" :key="s.key" class="flex gap-2.5"><span class="mt-1.5 size-2 shrink-0 rounded-pill" :class="stepDot(s.state)" aria-hidden="true" /><span class="min-w-0 flex-1"><span class="block break-words" :class="s.state === 'waiting' ? 'text-muted' : ''" dir="ltr">{{ s.label }}</span><span class="sr-only">{{ t(`lab.step.${s.state}`) }}</span><span v-if="s.detail" class="block font-mono text-xs break-all text-muted" dir="ltr">{{ s.detail }}</span></span><span class="shrink-0 text-caption text-muted">{{ fmt(s.at) }}</span></li>
          </ol>
        </UiEndPanelSection>
        <UiEndPanelSection v-if="trace" :title="t('lab.payload')">
          <p class="text-caption text-muted">{{ t('lab.payloadHint') }}</p>
          <pre class="on-dark mt-2 max-h-96 overflow-auto rounded-control bg-night p-3 font-mono text-xs text-white" dir="ltr" tabindex="0">{{ JSON.stringify({ request: trace.request, response: trace.response }, null, 2) }}</pre>
        </UiEndPanelSection>
      </UiEndPanel>
    </template>
    <template v-else-if="desk && env" #aside><div class="p-3.5"><LabEnvironmentCard :env="env" :busy="busy === 'delete'" @remove="remove" /></div></template>

    <UiSheet v-model="naming" :title="t('lab.newName')" desktop="modal">
      <form id="lab-new" @submit.prevent="name.trim().length >= 2 && create()"><UiInput v-model="name" :label="t('lab.newName')" :hint="t('lab.newHint')" dir="auto" /></form>
      <template #footer><UiButton variant="secondary" @click="naming = false">{{ t('workspace.cancel') }}</UiButton><UiButton type="submit" form="lab-new" :loading="busy === 'create'" :disabled="name.trim().length < 2">{{ t('lab.create') }}</UiButton></template>
    </UiSheet>
  </UiFrame>
</template>
