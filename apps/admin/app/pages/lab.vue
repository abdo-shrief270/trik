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
const notice = ref<string | null>(null)
const failed = ref(false)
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
})

async function loadTrace(id: string) {
  const r = (await adminCall(() => api.GET('/admin/lab/runs/{run}', { params: { path: { run: id } } }))).data
  trace.value = { steps: r.steps, request: r.request, response: r.response }
  const i = runs.value.findIndex((x) => x.id === id)
  if (i >= 0) runs.value[i] = { ...runs.value[i]!, status: r.status, error: r.error, http_status: r.http_status, latency_ms: r.latency_ms }
}

async function guarded(key: string, fn: () => Promise<void>) {
  busy.value = key
  notice.value = null
  try {
    await fn()
  } catch (e) {
    notice.value = e instanceof ApiError && e.problem.detail ? e.problem.detail : t('errors.generic')
  } finally {
    busy.value = null
  }
}

const create = () => guarded('create', async () => {
  const created = (await adminCall(() => api.POST('/admin/lab/environments', { body: { name: name.value.trim() } }))).data
  name.value = ''
  await loadEnvironments()
  selected.value = created.id
})

const remove = () => guarded('delete', async () => {
  if (!env.value || !confirm(t('lab.deleteConfirm', { name: env.value.name }))) return
  await adminCall(() => api.DELETE('/admin/lab/environments/{environment}', { params: { path: { environment: env.value!.id } } }))
  selected.value = null
  await loadEnvironments()
})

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
let timer: ReturnType<typeof setInterval> | undefined
onMounted(async () => {
  try {
    scenarios.value = (await adminCall(() => api.GET('/admin/lab/scenarios'))).data
    await loadEnvironments()
    await loadRuns()
    await loadChecks()
    if (checks.value[0]) await openReport(checks.value[0].id)
    await loadLatest().catch(() => {}) // needs platform.lab.run only; starting one needs maintenance rights too
  } catch {
    failed.value = true
  }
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
</script>

<template>
  <div class="mx-auto max-w-6xl px-8 py-10">
    <h1 class="font-display text-3xl font-bold">{{ t('nav.lab') }}</h1>
    <p class="mt-2 max-w-3xl text-muted">{{ t('lab.sub') }}</p>
    <p v-if="failed" role="alert" class="mt-6 text-danger">{{ t('errors.generic') }}</p>
    <p v-if="notice" role="status" class="mt-6 rounded-xl border border-line bg-white px-4 py-3 text-sm">{{ notice }}</p>

    <section class="mt-8 rounded-2xl border border-line bg-white p-6">
      <div class="flex flex-wrap items-end gap-3">
        <div class="w-72">
          <UiSelect v-if="environments.length" v-model="picked" :label="t('lab.environment')" :options="environments.map((e) => ({ value: e.id, label: e.name }))" />
          <p v-else class="text-muted">{{ t('lab.noEnvironment') }}</p>
        </div>
        <form class="flex items-end gap-2" @submit.prevent="create">
          <div class="w-56"><UiInput v-model="name" :label="t('lab.newName')" :hint="t('lab.newHint')" /></div>
          <UiButton type="submit" variant="secondary" :loading="busy === 'create'" :disabled="name.trim().length < 2">{{ t('lab.create') }}</UiButton>
        </form>
        <UiButton v-if="env" variant="danger" class="ms-auto" :loading="busy === 'delete'" @click="remove">{{ t('lab.delete') }}</UiButton>
      </div>
      <dl v-if="env" class="mt-5 grid gap-x-8 gap-y-2 text-sm sm:grid-cols-2" dir="ltr">
        <div><dt class="inline text-muted">{{ t('lab.customer') }}:</dt> <dd class="inline font-mono">{{ env.customer_phone }}</dd></div>
        <div><dt class="inline text-muted">Shopify:</dt> <dd class="inline font-mono">{{ env.shopify_domain ?? '—' }}</dd></div>
        <div><dt class="inline text-muted">{{ t('lab.workspace') }}:</dt> <dd class="inline font-mono">{{ env.workspace_id }}</dd></div>
        <div><dt class="inline text-muted">EasyOrders:</dt> <dd class="inline font-mono">{{ env.easyorders_store_id ?? '—' }}</dd></div>
      </dl>
      <p v-if="env && !env.secrets_readable" role="alert" class="mt-3 text-sm text-danger">{{ t('lab.unreadable') }}</p>
      <p v-if="env" class="mt-3 text-sm text-muted">{{ t('lab.openHint') }}</p>
    </section>

    <section v-if="env" class="mt-8 rounded-2xl border border-line bg-white p-6">
      <div class="flex flex-wrap items-center gap-3">
        <div>
          <h2 class="font-display text-lg font-bold">{{ t('lab.check.title') }}</h2>
          <p class="text-sm text-muted">{{ t('lab.check.sub') }}</p>
        </div>
        <UiButton class="ms-auto" :loading="busy === 'check'" :disabled="busy !== null || (report !== null && labRunning(report.status))" @click="runCheck">{{ t('lab.check.run') }}</UiButton>
      </div>
      <div v-if="checks.length" class="mt-4 flex flex-wrap gap-2">
        <button v-for="c in checks" :key="c.id" type="button" class="rounded-full border px-3 py-1 text-xs" :class="report?.id === c.id ? 'border-ink' : 'border-line'" @click="openReport(c.id)">
          <UiBadge :tone="labTone(c.status === 'running' ? 'sent' : c.status)">{{ t(`lab.check.status.${c.status}`) }}</UiBadge>
          <span class="ms-1 text-muted">{{ fmt(c.created_at) }} · {{ c.passed }}/{{ c.journey_count }}</span>
        </button>
      </div>
      <div v-if="report" class="mt-5 grid gap-4 md:grid-cols-2">
        <div v-for="j in report.journeys" :key="j.journey" class="rounded-xl border border-line p-4">
          <div class="flex items-center gap-2">
            <UiBadge :tone="labTone(j.status === 'running' ? 'sent' : j.status === 'pending' ? 'queued' : j.status)">{{ t(`lab.check.status.${j.status}`) }}</UiBadge>
            <span class="font-medium" dir="ltr">{{ j.label }}</span>
          </div>
          <ol class="mt-3 flex flex-col gap-1.5">
            <li v-for="(s, i) in j.steps" :key="i" class="flex items-baseline gap-2 text-sm">
              <span class="w-4 font-bold" :class="s.state === 'done' ? 'text-success' : s.state === 'failed' ? 'text-danger' : 'text-muted'" aria-hidden="true">{{ stepIcon(s.state) }}</span>
              <span class="sr-only">{{ t(`lab.check.step.${s.state}`) }}</span>
              <span :class="s.state === 'skipped' || s.state === 'pending' ? 'text-muted' : ''" dir="ltr">{{ s.label }}</span>
              <span v-if="s.detail" class="ms-auto max-w-[45%] truncate font-mono text-xs text-muted" dir="ltr" :title="s.detail">{{ s.detail }}</span>
            </li>
          </ol>
        </div>
      </div>
    </section>

    <section v-if="env" class="mt-8 rounded-2xl border border-line bg-white p-6">
      <h2 class="font-display text-lg font-bold">{{ t('lab.load.title') }}</h2>
      <p class="text-sm text-muted">{{ t('lab.load.sub') }}</p>
      <form class="mt-4 flex flex-wrap items-end gap-3" @submit.prevent="startLoad">
        <div class="w-32"><UiInput v-model="loadForm.rate" inputmode="numeric" :label="t('lab.load.rate')" dir="ltr" /></div>
        <div class="w-32"><UiInput v-model="loadForm.seconds" inputmode="numeric" :label="t('lab.load.seconds')" dir="ltr" /></div>
        <div class="w-56"><UiSelect v-model="loadForm.mix" :label="t('lab.load.mix')" :options="Object.keys(mixes).map((k) => ({ value: k, label: t(`lab.load.mixes.${k}`) }))" /></div>
        <UiButton type="submit" :loading="busy === 'load'" :disabled="busy !== null || loadActive">{{ t('lab.load.start') }}</UiButton>
        <UiButton v-if="loadActive" variant="danger" :loading="busy === 'stop'" @click="stopLoad">{{ t('lab.load.stop') }}</UiButton>
      </form>
      <p class="mt-2 text-xs text-muted">{{ t('lab.load.rails') }}</p>

      <div v-if="load" class="mt-5">
        <div class="flex flex-wrap items-center gap-2 text-sm">
          <UiBadge :tone="load.status === 'done' ? 'success' : load.status === 'failed' || load.status === 'stopped' ? 'danger' : 'warning'">{{ t(`lab.load.status.${load.status}`) }}</UiBadge>
          <span class="text-muted" dir="ltr">{{ load.params.rate }}/s × {{ load.params.seconds }} s · {{ load.seconds_sent }} s sent</span>
          <span v-if="load.stop_reason" class="text-danger">{{ load.stop_reason }}</span>
        </div>
        <dl v-if="load.summary" class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4">
          <div class="rounded-xl border border-line p-3"><dt class="text-xs text-muted">{{ t('lab.load.achieved') }}</dt><dd class="font-display text-xl font-bold" dir="ltr">{{ load.summary.achieved_rate }}/s</dd></div>
          <div class="rounded-xl border border-line p-3"><dt class="text-xs text-muted">{{ t('lab.load.intake') }}</dt><dd class="font-display text-xl font-bold" dir="ltr">{{ load.summary.intake_ms?.p99 ?? '–' }} ms</dd></div>
          <div class="rounded-xl border border-line p-3"><dt class="text-xs text-muted">{{ t('lab.load.drain') }}</dt><dd class="font-display text-xl font-bold" dir="ltr">{{ load.summary.drain_per_second != null ? `${load.summary.drain_per_second}/s` : load.summary.queue_kept_up ? t('lab.load.keptUp') : '–' }}</dd></div>
          <div class="rounded-xl border border-line p-3"><dt class="text-xs text-muted">{{ t('lab.load.rejected') }}</dt><dd class="font-display text-xl font-bold" dir="ltr">{{ load.summary.rejected }} / {{ load.summary.sent }}</dd></div>
        </dl>
        <div class="mt-4" :aria-label="t('lab.load.chart')" role="img">
          <div class="flex h-28 items-end gap-px border-b border-line">
            <div v-for="p in load.series" :key="`${p.phase}-${p.t}`" class="flex-1 rounded-t-sm" :class="p.phase === 'send' ? 'bg-indigo' : 'bg-mist'" :style="{ height: `${Math.max(2, ((p.backlog ?? 0) / maxBacklog) * 100)}%` }" :title="`${p.phase} ${p.t}: backlog ${p.backlog ?? 0}${p.p99 != null ? `, p99 ${p.p99} ms` : ''}`" />
          </div>
          <p class="mt-1 text-xs text-muted">{{ t('lab.load.chartHint', { points: sendPoints.length }) }}</p>
        </div>
      </div>
    </section>

    <section v-if="env" class="mt-8 grid gap-6 lg:grid-cols-3">
      <div v-for="g in groups" :key="g.source" class="rounded-2xl border border-line bg-white p-5">
        <h2 class="font-display text-lg font-bold">{{ t(`lab.source.${g.source}`) }}</h2>
        <p class="mt-1 text-xs text-muted">{{ t(`lab.format.${g.source}`) }}</p>
        <ul class="mt-4 flex flex-col gap-2">
          <li v-for="s in g.items" :key="s.key">
            <button
              type="button"
              class="w-full rounded-xl border border-line px-3 py-2 text-start text-sm transition hover:border-ink disabled:cursor-not-allowed disabled:opacity-50"
              :disabled="busy !== null || blocked(s)"
              :title="s.needs ? t('lab.needs', { what: s.needs }) : undefined"
              @click="send(s.key)"
            >
              <span class="block font-medium" dir="ltr">{{ s.label }}</span>
              <span v-if="s.needs" class="block text-xs text-muted" dir="ltr">{{ t('lab.needs', { what: s.needs }) }}</span>
            </button>
          </li>
        </ul>
      </div>
    </section>

    <section v-if="env" class="mt-8 rounded-2xl border border-line bg-white">
      <h2 class="border-b border-line px-5 py-4 font-display text-lg font-bold">{{ t('lab.runs') }}</h2>
      <p v-if="!runs.length" class="px-5 py-8 text-center text-muted">{{ t('lab.noRuns') }}</p>
      <ul class="divide-y divide-line">
        <li v-for="r in runs" :key="r.id">
          <button type="button" class="flex w-full items-center gap-4 px-5 py-3 text-start text-sm hover:bg-paper" :aria-expanded="open === r.id" @click="toggle(r.id)">
            <UiBadge :tone="labTone(r.status)">{{ t(`lab.status.${r.status}`) }}</UiBadge>
            <span class="font-medium" dir="ltr">{{ r.scenario.label }}</span>
            <span class="ms-auto font-mono text-xs text-muted" dir="ltr">{{ r.http_status ? `HTTP ${r.http_status} · ${r.latency_ms} ms` : '' }}</span>
            <span class="w-20 text-end text-xs text-muted">{{ fmt(r.created_at) }}</span>
          </button>
          <div v-if="open === r.id" class="bg-paper px-5 py-4">
            <p v-if="r.error" class="mb-3 text-sm text-danger" dir="ltr">{{ r.error }}</p>
            <UiSpinner v-if="!trace" />
            <template v-else>
              <ol class="flex flex-col gap-2" :aria-label="t('lab.trace')">
                <li v-for="s in trace.steps" :key="s.key" class="flex items-baseline gap-3 text-sm">
                  <span class="w-4 font-bold" :class="s.state === 'done' ? 'text-success' : s.state === 'failed' ? 'text-danger' : 'text-muted'" aria-hidden="true">{{ stepIcon(s.state) }}</span>
                  <span dir="ltr">{{ s.label }}</span>
                  <span class="sr-only">{{ t(`lab.step.${s.state}`) }}</span>
                  <span v-if="s.detail" class="font-mono text-xs text-muted" dir="ltr">{{ s.detail }}</span>
                  <span class="ms-auto text-xs text-muted">{{ fmt(s.at) }}</span>
                </li>
              </ol>
              <details class="mt-4">
                <summary class="cursor-pointer text-sm font-medium">{{ t('lab.payload') }}</summary>
                <p class="mt-2 text-xs text-muted">{{ t('lab.payloadHint') }}</p>
                <pre class="mt-2 max-h-96 overflow-auto rounded-xl bg-ink-3 p-4 text-xs text-white" dir="ltr">{{ JSON.stringify({ request: trace.request, response: trace.response }, null, 2) }}</pre>
              </details>
            </template>
          </div>
        </li>
      </ul>
    </section>
  </div>
</template>
