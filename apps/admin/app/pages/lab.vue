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
useHead({ title: () => `${t('nav.lab')} · Trik admin` })
const api = useAdminApi()

const environments = ref<Environment[]>([])
const scenarios = ref<Scenario[]>([])
const runs = ref<Run[]>([])
const selected = ref<string | null>(null)
const open = ref<string | null>(null)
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
  const check = (await adminCall(() => api.POST('/admin/lab/checks', { body: { environment_id: selected.value! } }))).data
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
  const started = (await adminCall(() => api.POST('/admin/lab/loads', { body: {
    environment_id: selected.value!, rate: Number(loadForm.rate), seconds: Number(loadForm.seconds), mix: mixes[loadForm.mix]!,
  } }))).data
  await openLoad(started.id)
})

const stopLoad = () => guarded('stop', async () => {
  await adminCall(() => api.POST('/admin/lab/loads/{load}/stop', { params: { path: { load: load.value!.id } } }))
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
  const created = (await adminCall(() => api.POST('/admin/lab/environments', { body: { name: name.value.trim() } }))).data
  name.value = ''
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
  const run = (await adminCall(() => api.POST('/admin/lab/runs', { body: { environment_id: selected.value!, scenario } }))).data
  runs.value = [run, ...runs.value]
  open.value = run.id
  trace.value = null
  await loadEnvironments() // "needs" may be met now
})

async function toggle(id: string) {
  open.value = open.value === id ? null : id
  trace.value = null
  if (open.value) await guarded('trace', () => loadTrace(id))
}

// poll while something is still moving (every 1.5 s; the trace times out after 60 s)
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
const fmt = (iso?: string | null) => (iso ? new Intl.DateTimeFormat(intlLocale(locale.value), { timeStyle: 'medium' }).format(new Date(iso)) : '')
const stepIcon = (state: string) => (state === 'done' ? '✓' : state === 'failed' ? '✕' : state === 'skipped' ? '–' : '…')
const num = (n: number) => formatCount(n, locale.value)
const stepTone = (state: string) => (state === 'done' ? 'text-success' : state === 'failed' ? 'text-danger' : 'text-muted')
</script>

<template>
  <UiPage width="wide">
    <UiPageHeader :title="t('nav.lab')" :subtitle="t('lab.sub')" />

    <HqDetailSkeleton v-if="!ready" />
    <div v-else class="flex flex-col gap-4">
      <UiCard v-if="failed"><UiErrorState compact :message="t('states.error.lab')" :retrying="starting" @retry="start" /></UiCard>

      <UiCard>
        <UiEmptyState v-if="!environments.length && !failed" compact icon="devices" :title="t('states.empty.labTitle')" :body="t('states.empty.labBody')" />
        <div class="flex flex-wrap items-start gap-x-4 gap-y-4">
          <div v-if="environments.length" class="w-full sm:w-72"><UiSelect v-model="picked" :label="t('lab.environment')" :options="environments.map((e) => ({ value: e.id, label: e.name }))" /></div>
          <form class="flex w-full flex-wrap items-start gap-3 sm:w-auto" @submit.prevent="create">
            <div class="min-w-0 flex-1 sm:w-56 sm:flex-none"><UiInput v-model="name" :label="t('lab.newName')" :hint="t('lab.newHint')" /></div>
            <UiButton class="mt-6.5" type="submit" variant="secondary" :loading="busy === 'create'" :disabled="name.trim().length < 2">{{ t('lab.create') }}</UiButton>
          </form>
          <UiButton v-if="env" variant="danger" class="sm:ms-auto sm:mt-6.5" :loading="busy === 'delete'" @click="remove">{{ t('lab.delete') }}</UiButton>
        </div>
        <dl v-if="env" class="mt-5 grid gap-x-8 gap-y-2 text-sm sm:grid-cols-2">
          <div class="min-w-0"><dt class="inline text-muted">{{ t('lab.customer') }}:</dt> <dd class="inline"><bdi class="font-mono break-all" dir="ltr">{{ env.customer_phone }}</bdi></dd></div>
          <div class="min-w-0"><dt class="inline text-muted">Shopify:</dt> <dd class="inline"><bdi class="font-mono break-all" dir="ltr">{{ env.shopify_domain ?? '—' }}</bdi></dd></div>
          <div class="min-w-0"><dt class="inline text-muted">{{ t('lab.workspace') }}:</dt> <dd class="inline"><bdi class="font-mono break-all" dir="ltr">{{ env.workspace_id }}</bdi></dd></div>
          <div class="min-w-0"><dt class="inline text-muted">EasyOrders:</dt> <dd class="inline"><bdi class="font-mono break-all" dir="ltr">{{ env.easyorders_store_id ?? '—' }}</bdi></dd></div>
        </dl>
        <UiAlert v-if="env && !env.secrets_readable" tone="danger" class="mt-3">{{ t('lab.unreadable') }}</UiAlert>
        <p v-if="env" class="mt-3 text-sm text-muted">{{ t('lab.openHint') }}</p>
      </UiCard>

      <UiCard v-if="env" :title="t('lab.check.title')" :description="t('lab.check.sub')">
        <template #actions>
          <UiButton :loading="busy === 'check'" :disabled="busy !== null || (report !== null && labRunning(report.status))" @click="runCheck">{{ t('lab.check.run') }}</UiButton>
        </template>
        <p v-if="!checks.length" class="text-sm text-muted">{{ t('states.labPage.noChecks') }}</p>
        <ul v-else class="flex flex-wrap gap-2" :aria-label="t('states.labPage.checks')">
          <li v-for="c in checks" :key="c.id">
            <button type="button" class="inline-flex min-h-9 items-center gap-1.5 rounded-chip border px-3 py-1 text-caption max-md:min-h-11" :class="report?.id === c.id ? 'border-ink bg-paper' : 'border-line hover:bg-paper'" :aria-pressed="report?.id === c.id" @click="openReport(c.id)">
              <UiBadge :tone="labTone(c.status === 'running' ? 'sent' : c.status)">{{ t(`lab.check.status.${c.status}`) }}</UiBadge>
              <span class="text-muted">{{ fmt(c.created_at) }} · <bdi dir="ltr">{{ num(c.passed) }}/{{ num(c.journey_count) }}</bdi></span>
            </button>
          </li>
        </ul>
        <div v-if="report" class="mt-5 grid gap-4 md:grid-cols-2">
          <div v-for="j in report.journeys" :key="j.journey" class="min-w-0 rounded-xl border border-line p-4">
            <div class="flex flex-wrap items-center gap-2">
              <UiBadge :tone="labTone(j.status === 'running' ? 'sent' : j.status === 'pending' ? 'queued' : j.status)">{{ t(`lab.check.status.${j.status}`) }}</UiBadge>
              <span class="min-w-0 font-semibold break-words" dir="ltr">{{ j.label }}</span>
            </div>
            <ol class="mt-3 flex flex-col gap-1.5">
              <li v-for="(s, i) in j.steps" :key="i" class="flex flex-wrap items-baseline gap-x-2 text-sm">
                <span class="w-4 shrink-0 font-bold" :class="stepTone(s.state)" aria-hidden="true">{{ stepIcon(s.state) }}</span>
                <span class="sr-only">{{ t(`lab.check.step.${s.state}`) }}</span>
                <span class="min-w-0 flex-1 break-words" :class="s.state === 'skipped' || s.state === 'pending' ? 'text-muted' : ''" dir="ltr">{{ s.label }}</span>
                <span v-if="s.detail" class="max-w-full truncate font-mono text-xs text-muted sm:max-w-[45%]" dir="ltr" :title="s.detail">{{ s.detail }}</span>
              </li>
            </ol>
          </div>
        </div>
      </UiCard>

      <UiCard v-if="env" :title="t('lab.load.title')" :description="t('lab.load.sub')">
        <form class="grid grid-cols-2 items-end gap-3 sm:flex sm:flex-wrap" @submit.prevent="startLoad">
          <div class="sm:w-32"><UiInput v-model="loadForm.rate" inputmode="numeric" :label="t('lab.load.rate')" dir="ltr" /></div>
          <div class="sm:w-32"><UiInput v-model="loadForm.seconds" inputmode="numeric" :label="t('lab.load.seconds')" dir="ltr" /></div>
          <div class="col-span-2 sm:w-64"><UiSelect v-model="loadForm.mix" :label="t('lab.load.mix')" :options="Object.keys(mixes).map((k) => ({ value: k, label: t(`lab.load.mixes.${k}`) }))" /></div>
          <div class="col-span-2 flex flex-wrap gap-3">
            <UiButton type="submit" :loading="busy === 'load'" :disabled="busy !== null || loadActive">{{ t('lab.load.start') }}</UiButton>
            <UiButton v-if="loadActive" variant="danger" :loading="busy === 'stop'" @click="stopLoad">{{ t('lab.load.stop') }}</UiButton>
          </div>
        </form>
        <p class="mt-2 text-caption text-muted">{{ t('lab.load.rails') }}</p>

        <div v-if="load" class="mt-5">
          <div class="flex flex-wrap items-center gap-2 text-sm">
            <UiBadge :tone="load.status === 'done' ? 'success' : load.status === 'failed' || load.status === 'stopped' ? 'danger' : 'warning'">{{ t(`lab.load.status.${load.status}`) }}</UiBadge>
            <span class="text-muted" dir="ltr">{{ load.params.rate }}/s × {{ load.params.seconds }} s · {{ load.seconds_sent }} s sent</span>
            <span v-if="load.stop_reason" class="min-w-0 break-words text-danger">{{ load.stop_reason }}</span>
          </div>
          <div v-if="load.summary" class="mt-3 grid grid-cols-2 gap-3 lg:grid-cols-4">
            <UiStat :label="t('lab.load.achieved')" :value="`${load.summary.achieved_rate}/s`" />
            <UiStat :label="t('lab.load.intake')" :value="`${load.summary.intake_ms?.p99 ?? '–'} ms`" />
            <UiStat :label="t('lab.load.drain')" :value="load.summary.drain_per_second != null ? `${load.summary.drain_per_second}/s` : load.summary.queue_kept_up ? t('lab.load.keptUp') : '–'" />
            <UiStat :label="t('lab.load.rejected')" :value="`${load.summary.rejected} / ${load.summary.sent}`" :tone="load.summary.rejected ? 'danger' : 'default'" />
          </div>
          <div class="mt-4" :aria-label="t('lab.load.chart')" role="img">
            <div class="flex h-28 items-end gap-px border-b border-line-strong" dir="ltr">
              <div v-for="p in load.series" :key="`${p.phase}-${p.t}`" class="min-w-0 flex-1 rounded-t-sm" :class="p.phase === 'send' ? 'bg-indigo' : 'bg-mist'" :style="{ height: `${Math.max(2, ((p.backlog ?? 0) / maxBacklog) * 100)}%` }" :title="`${p.phase} ${p.t}: backlog ${p.backlog ?? 0}${p.p99 != null ? `, p99 ${p.p99} ms` : ''}`" />
            </div>
          </div>
          <p class="mt-1 text-caption text-muted">{{ t('lab.load.chartHint', { points: num(sendPoints.length) }) }}</p>
        </div>
      </UiCard>

      <div v-if="env" class="grid gap-4 lg:grid-cols-3">
        <UiCard v-for="g in groups" :key="g.source" :title="t(`lab.source.${g.source}`)" :description="t(`lab.format.${g.source}`)">
          <ul class="flex flex-col gap-2">
            <li v-for="s in g.items" :key="s.key">
              <button
                type="button"
                class="min-h-11 w-full rounded-control border border-line px-3 py-2 text-start text-sm transition-colors duration-fast hover:border-ink disabled:cursor-not-allowed disabled:opacity-50"
                :disabled="busy !== null || blocked(s)"
                @click="send(s.key)"
              >
                <span class="block font-semibold break-words" dir="ltr">{{ s.label }}</span>
                <span v-if="s.needs" class="block text-caption text-muted">{{ t('lab.needs', { what: s.needs }) }}</span>
              </button>
            </li>
          </ul>
        </UiCard>
      </div>

      <UiCard v-if="env" :title="t('lab.runs')" flush>
        <UiEmptyState v-if="!runs.length" compact icon="inbox" :title="t('lab.noRuns')" :body="t('states.empty.labRunsBody')" />
        <ul v-else class="divide-y divide-line">
          <li v-for="r in runs" :key="r.id">
            <button type="button" class="flex min-h-11 w-full flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 text-start text-sm hover:bg-paper sm:px-6" :aria-expanded="open === r.id" @click="toggle(r.id)">
              <UiBadge :tone="labTone(r.status)">{{ t(`lab.status.${r.status}`) }}</UiBadge>
              <span class="min-w-0 font-semibold break-words" dir="ltr">{{ r.scenario.label }}</span>
              <span class="ms-auto font-mono text-xs text-muted" dir="ltr">{{ r.http_status ? `HTTP ${r.http_status} · ${r.latency_ms} ms` : '' }}</span>
              <span class="text-end text-caption text-muted sm:w-20">{{ fmt(r.created_at) }}</span>
            </button>
            <div v-if="open === r.id" class="bg-paper px-5 py-4 sm:px-6">
              <p v-if="r.error" class="mb-3 text-sm break-words text-danger" dir="ltr">{{ r.error }}</p>
              <div v-if="!trace" aria-busy="true"><span class="sr-only">{{ t('ui.loading') }}</span><UiSkeleton class="h-4 w-64 max-w-full" /><UiSkeleton class="mt-2 h-4 w-48 max-w-full" /></div>
              <template v-else>
                <ol class="flex flex-col gap-2" :aria-label="t('lab.trace')">
                  <li v-for="s in trace.steps" :key="s.key" class="flex flex-wrap items-baseline gap-x-3 text-sm">
                    <span class="w-4 shrink-0 font-bold" :class="stepTone(s.state)" aria-hidden="true">{{ stepIcon(s.state) }}</span>
                    <span class="min-w-0 break-words" dir="ltr">{{ s.label }}</span>
                    <span class="sr-only">{{ t(`lab.step.${s.state}`) }}</span>
                    <span v-if="s.detail" class="min-w-0 font-mono text-xs break-all text-muted" dir="ltr">{{ s.detail }}</span>
                    <span class="ms-auto text-caption text-muted">{{ fmt(s.at) }}</span>
                  </li>
                </ol>
                <details class="mt-4">
                  <summary class="cursor-pointer py-2.5 text-sm font-semibold">{{ t('lab.payload') }}</summary>
                  <p class="mt-2 text-caption text-muted">{{ t('lab.payloadHint') }}</p>
                  <pre class="on-dark mt-2 max-h-96 overflow-auto rounded-xl bg-ink-3 p-4 text-xs text-white" dir="ltr" tabindex="0">{{ JSON.stringify({ request: trace.request, response: trace.response }, null, 2) }}</pre>
                </details>
              </template>
            </div>
          </li>
        </ul>
      </UiCard>
    </div>
  </UiPage>
</template>
