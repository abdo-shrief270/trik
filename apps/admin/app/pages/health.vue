<script setup lang="ts">
import type { components } from '~/types/api'

/** System health (#425): what used to take an ssh session. Refreshes every 30 seconds while open. */
type Health = components['schemas']['AdminHealth']
type FailedJob = components['schemas']['AdminFailedJob']
type JobsMeta = components['schemas']['AdminFailedJobsMeta']

const { t, locale } = useI18n()
const api = useAdminApi()
useHead({ title: () => `${t('nav.health')} · Trik admin` })

const health = ref<Health | null>(null)
const failed = ref(false)
const jobs = ref<FailedJob[]>([])
const next = ref<string | null>(null)
const jobFilter = ref('')
const searchedFor = ref('') // the job name of the rows on screen: "more" goes on with it, not with an edited box
const jobsMeta = ref<JobsMeta | null>(null)
const jobsProblem = ref<string | null>(null)
const selected = ref<string[]>([])
const notice = ref<string | null>(null)
type Dialog = { title: string; description: string; danger?: boolean; run: (input: { reason: string }) => Promise<void> }
const dialog = ref<Dialog | null>(null)

async function loadHealth() {
  try {
    health.value = (await adminCall(() => api.GET('/admin/health'))).data
    failed.value = false
  } catch {
    failed.value = true
  }
}
function fetchJobs(job: string, cursor?: string) {
  return adminCall(() => api.GET('/admin/failed-jobs', { params: { query: { per_page: 50, ...(job ? { job } : {}), ...(cursor ? { cursor } : {}) } } }))
}
// a search page can take about 2 seconds (#504): one load at a time for "keep searching" (a double click would add the
// same page twice), and a new search wins over a page still loading for the previous one
const jobsLoading = ref(false)
let jobsSeq = 0
async function loadJobs(cursor?: string) {
  if (cursor && jobsLoading.value) return
  const seq = ++jobsSeq
  const job = cursor ? searchedFor.value : jobFilter.value.trim()
  let res: Awaited<ReturnType<typeof fetchJobs>>
  jobsLoading.value = true
  try {
    res = await fetchJobs(job, cursor)
  } catch (e) {
    if (seq !== jobsSeq) return
    const key = failedJobsProblemKey(e)
    if (!key) throw e
    jobsProblem.value = key
    if (!cursor) { jobs.value = []; next.value = null; jobsMeta.value = null; selected.value = [] }
    return
  } finally {
    if (seq === jobsSeq) jobsLoading.value = false
  }
  if (seq !== jobsSeq) return
  jobsProblem.value = null
  searchedFor.value = job
  jobs.value = cursor ? [...jobs.value, ...res.data] : res.data
  jobsMeta.value = res.meta
  next.value = res.meta?.next_cursor ?? null
  selected.value = selected.value.filter((id) => jobs.value.some((j) => j.id === id))
}
let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => {
  loadHealth()
  loadJobs().catch(() => (failed.value = true))
  timer = setInterval(loadHealth, 30_000)
})
onBeforeUnmount(() => clearInterval(timer))

const ago = (iso?: string | null) => (iso ? relativeTime(iso, locale.value) : '–')
// a filtered search can stop early (#504): say how far back it got, and let staff keep searching from there
const search = computed(() => failedJobsSearchState(jobsMeta.value, jobs.value.length, searchedFor.value !== ''))
const searchLine = computed(() => {
  const s = search.value
  if (s.kind === 'searched') return t('health.jobs.searchedBack', { when: searchedBackTo(s.at, locale.value) })
  if (s.kind === 'noMatch') return t('health.jobs.noMatchBack', { when: searchedBackTo(s.at, locale.value) })
  return ''
})
// isolated left to right (U+2066…U+2069), so "9.4 GB" keeps its order inside an Arabic sentence
const bytes = (n?: number | null) => (n == null ? '–' : `\u2066${n >= 1e9 ? `${(n / 1e9).toFixed(1)} GB` : n >= 1e6 ? `${(n / 1e6).toFixed(0)} MB` : `${Math.round(n / 1e3)} KB`}\u2069`)
const allSelected = computed(() => jobs.value.length > 0 && selected.value.length === jobs.value.length)
function toggleAll() {
  selected.value = allSelected.value ? [] : jobs.value.map((j) => j.id)
}
const num = (n: number) => formatCount(n, locale.value)
const short = shortJob
const sampleMax = computed(() => num(WATCH_SAMPLE))
const failedCap = computed(() => num(FAILED_24H_CAP))

// the failed-jobs watch (platform:watch): HQ reads its last stored reading, never measures
const watch = computed(() => (health.value ? watchLines(health.value.failed_jobs_watch) : []))
// the live region: a stable sentence per state, so a poll that only moves a count or a time announces nothing
const announceKeys = computed(() => watchAnnouncement(watch.value))
const announced = ref(false) // 'all clear' is spoken only after a warning was, never on a plain page load
watchEffect(() => {
  if (announceKeys.value.some((k) => k !== 'ok')) announced.value = true
})
const announcement = computed(() => {
  const keys = announceKeys.value
  if (!announced.value && keys.every((k) => k === 'ok')) return ''
  return keys.map((k) => t(`health.watch.say.${k}`)).join(' ')
})
const tones = { warning: 'border-warning/20 bg-warning-bg text-warning', danger: 'border-danger/20 bg-danger-bg text-danger' } as const

// the watch's other signals (#100): queue lag, webhook backlog, late tasks, backups, Redis memory
const ops = computed(() => opsAlertLines(health.value?.alerts, locale.value))
const opsTones = { ...tones, neutral: 'border-line bg-white text-ink' } as const
const opsTitle = (l: { title: string; subject: string }) => t(`health.alerts.title.${l.title}`, { name: l.subject })
const opsSaid = ref(false) // like the failed-jobs region: 'all clear' only after something else was spoken
const opsKeys = computed(() => (health.value ? opsAnnouncement(ops.value) : []))
watchEffect(() => {
  if (opsKeys.value.some((k) => k.key !== 'ok')) opsSaid.value = true
})
const opsAnnounced = computed(() => {
  const lines = ops.value.lines
  if (!opsSaid.value) return ''
  const list = new Intl.ListFormat(intlLocale(locale.value), { type: 'conjunction', style: 'narrow' })
  return opsKeys.value.map((k) => t(`health.alerts.say.${k.key}`, { list: list.format(k.titles.map((key) => opsTitle(lines.find((l) => l.key === key)!))) })).join(' ')
})
const failedCapped = computed(() => (health.value ? failed24hCapped(health.value.queues) : false))

function act(action: 'retry' | 'forget') {
  const ids = [...selected.value]
  dialog.value = {
    title: t(`health.jobs.${action}`, { n: ids.length }),
    description: t(`health.jobs.${action}Hint`, { n: ids.length }),
    danger: action === 'forget',
    run: async ({ reason }) => {
      const res = await adminCall(() => (action === 'retry'
        ? api.POST('/admin/failed-jobs/retry', { body: { ids, reason } })
        : api.POST('/admin/failed-jobs/forget', { body: { ids, reason } })))
      notice.value = t(`health.jobs.${action}Done`, { n: res.data.count })
      selected.value = []
      await Promise.all([loadJobs(), loadHealth()])
    },
  }
}
</script>

<template>
  <div class="mx-auto max-w-6xl px-8 py-10">
    <div class="flex flex-wrap items-baseline gap-3">
      <h1 class="font-display text-3xl font-bold">{{ t('nav.health') }}</h1>
      <span v-if="health" class="text-sm text-muted">{{ t('health.updated', { when: ago(health.at) }) }}</span>
      <UiButton class="ms-auto" size="sm" variant="secondary" @click="loadHealth">{{ t('health.refresh') }}</UiButton>
    </div>
    <p v-if="failed" role="alert" class="mt-6 text-danger">{{ t('errors.generic') }}</p>
    <!-- present before the first reading, so the first state is announced too; the banners below are not live regions -->
    <p role="status" class="sr-only" data-test="failed-jobs-announce">{{ announcement }}</p>
    <p role="status" class="sr-only" data-test="ops-alerts-announce">{{ opsAnnounced }}</p>
    <UiSpinner v-if="!health && !failed" class="mt-8" />

    <template v-if="health">
      <!-- failed-jobs watch: loudest first; quiet when all is well -->
      <div class="mt-6 space-y-3" data-test="failed-jobs-watch">
        <template v-for="(line, i) in watch" :key="i">
          <p v-if="line.kind === 'never'" class="text-sm text-muted">{{ t('health.watch.never') }}</p>
          <p v-else-if="line.kind === 'ok'" class="text-sm text-muted">{{ t('health.watch.ok', { when: ago(line.checkedAt) }) }}</p>
          <div v-else class="flex items-start gap-3 rounded-xl border px-4 py-3 text-[15px]" :class="tones[line.tone]">
            <UiIcon name="alert" :size="18" class="mt-0.5 shrink-0" />
            <div class="min-w-0 flex-1">
              <p v-if="line.kind === 'stale'" class="font-semibold">{{ t('health.watch.stale', { when: ago(line.checkedAt) }) }}</p>
              <template v-else-if="line.kind === 'rate'">
                <p v-if="line.held" class="font-semibold">{{ line.closesAfter ? t('health.watch.held', { n: num(line.count), time: clockTime(line.closesAfter, locale), since: ago(line.since) }) : t('health.watch.heldNoTime', { n: num(line.count), since: ago(line.since) }) }}</p>
                <p v-else class="font-semibold">{{ t(`health.watch.${line.state}`, { n: num(line.count), since: ago(line.since) }) }}</p>
                <div v-if="line.jobs.length" class="mt-2 text-sm">
                  <p>{{ line.sampled ? t('health.watch.topSampled', { max: sampleMax }) : t('health.watch.top') }}</p>
                  <ul class="mt-1 space-y-0.5">
                    <li v-for="j in line.jobs" :key="j.job" class="flex flex-wrap items-baseline gap-x-2">
                      <span class="font-mono break-all" dir="ltr" :title="j.job">{{ j.short }}</span>
                      <bdi class="tabular-nums">×{{ num(j.count) }}</bdi>
                      <span v-if="j.lab" class="opacity-80">{{ t('health.watch.lab', { n: num(j.lab) }) }}</span>
                    </li>
                  </ul>
                </div>
                <p v-if="line.queues.length" class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                  <span>{{ t('health.watch.byQueue') }}</span>
                  <span v-for="q in line.queues" :key="q.queue" class="inline-flex items-center gap-1.5">
                    <span class="font-mono" dir="ltr">{{ q.queue }}</span>
                    <bdi class="tabular-nums">{{ num(q.count) }}</bdi>
                    <UiBadge v-if="q.lab" tone="neutral">{{ t('nav.lab') }}</UiBadge>
                  </span>
                </p>
                <p v-if="line.state === 'alert'" class="mt-2 text-sm">{{ line.notifiedAt ? t('health.watch.notified', { when: ago(line.notifiedAt) }) : t('health.watch.notNotified') }}</p>
              </template>
              <template v-else-if="line.kind === 'total'">
                <template v-if="line.held">
                  <p class="font-semibold">{{ line.estimate === null ? t('health.watch.totalHeldUnknown', { size: bytes(line.bytes) }) : t('health.watch.totalHeld', { n: num(line.estimate), size: bytes(line.bytes) }) }}</p>
                  <p class="mt-1 text-sm">{{ line.closesAfter ? t('health.watch.totalHeldUntil', { time: clockTime(line.closesAfter, locale) }) : t('health.watch.totalHeldNoTime') }}</p>
                </template>
                <template v-else>
                  <p class="font-semibold">{{ line.estimate === null ? t('health.watch.totalUnknown', { size: bytes(line.bytes) }) : t('health.watch.total', { n: num(line.estimate), size: bytes(line.bytes) }) }}</p>
                  <p class="mt-1 text-sm">{{ t('health.watch.totalHint') }}</p>
                </template>
              </template>
            </div>
          </div>
        </template>
      </div>

      <!-- the watch's other signals: alert, unknown, warn; the quiet ones are one line. Not live regions (see above) -->
      <section class="mt-3 space-y-3" :aria-label="t('health.alerts.heading')" data-test="ops-alerts">
        <div v-if="ops.stale" class="flex items-start gap-3 rounded-xl border px-4 py-3 text-[15px]" :class="opsTones.danger" data-test="ops-alerts-stale">
          <UiIcon name="alert" :size="18" class="mt-0.5 shrink-0" />
          <p class="min-w-0 flex-1 font-semibold">{{ t('health.alerts.stale', { when: ago(ops.checkedAt) }) }}</p>
        </div>
        <ul v-if="ops.lines.length" class="space-y-3">
          <li v-for="line in ops.lines" :key="line.key" class="flex items-start gap-3 rounded-xl border px-4 py-3 text-[15px]" :class="opsTones[line.tone]" :data-test="`ops-alert-${line.key}`" :data-state="line.state">
            <UiIcon :name="line.state === 'unknown' ? 'info' : 'alert'" :size="18" class="mt-0.5 shrink-0" />
            <div class="min-w-0 flex-1">
              <p class="flex flex-wrap items-center gap-x-2 gap-y-1">
                <UiBadge :tone="line.tone">{{ t(`health.alerts.state.${line.held ? 'held' : line.state}`) }}</UiBadge>
                <span class="font-semibold">{{ opsTitle(line) }}</span>
              </p>
              <ul v-if="line.facts.length" class="mt-2 space-y-0.5 text-sm">
                <li v-for="(f, i) in line.facts" :key="i" class="flex flex-wrap items-baseline gap-x-2">
                  <span>{{ t(`health.alerts.fact.${f.key}`, f.params) }}</span>
                  <span v-if="f.code" class="font-mono break-all" dir="ltr">{{ f.code }}</span>
                  <span v-for="item in f.items ?? []" :key="item" class="font-mono break-all" dir="ltr">{{ item }}</span>
                </li>
              </ul>
              <p v-if="line.held" class="mt-2 text-sm">{{ line.closesAfter ? t('health.alerts.held', { time: clockTime(line.closesAfter, locale) }) : t('health.alerts.heldNoTime') }}</p>
              <p v-if="line.state === 'unknown'" class="mt-2 text-sm text-muted">{{ t('health.alerts.unknownHint') }}</p>
              <p class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                <span>{{ t('health.alerts.since', { when: ago(line.since) }) }}</span>
                <span v-if="line.state === 'alert'">{{ line.notifiedAt ? t('health.watch.notified', { when: ago(line.notifiedAt) }) : t('health.watch.notNotified') }}</span>
                <a :href="line.runbook" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 font-semibold underline underline-offset-2">
                  <UiIcon name="link" :size="14" />{{ t('health.alerts.runbook') }}
                </a>
              </p>
            </div>
          </li>
        </ul>
        <p v-if="!ops.total" class="text-sm text-muted" data-test="ops-alerts-never">{{ t('health.alerts.never') }}</p>
        <p v-else-if="!ops.lines.length" class="text-sm text-muted" data-test="ops-alerts-ok">{{ t('health.alerts.allOk', { when: ago(ops.checkedAt) }) }}</p>
        <p v-else-if="ops.ok" class="text-sm text-muted" data-test="ops-alerts-others">{{ t('health.alerts.othersOk', { n: num(ops.ok), when: ago(ops.checkedAt) }) }}</p>
      </section>

      <!-- infrastructure -->
      <dl class="mt-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-2xl border border-line bg-white p-4">
          <dt class="text-xs text-muted">Postgres</dt>
          <dd v-if="health.postgres" class="mt-1 font-medium">{{ t('health.pg', { n: health.postgres.connections, max: health.postgres.max_connections, size: bytes(health.postgres.size_bytes) }) }}</dd>
          <dd v-else class="mt-1 text-danger">{{ t('health.unreadable') }}</dd>
          <dd v-if="health.postgres?.longest_active_seconds.length" class="text-xs text-muted">{{ t('health.longest', { s: health.postgres.longest_active_seconds[0] }) }}</dd>
        </div>
        <div class="rounded-2xl border border-line bg-white p-4">
          <dt class="text-xs text-muted">Redis</dt>
          <!-- two roles (#361): the queue instance must never lose a key; the cache instance may evict -->
          <template v-for="r in health.redis_instances" :key="r.role">
            <dd class="mt-1 flex flex-wrap items-center gap-x-2 font-medium">
              {{ t(`health.redis.${r.role}`) }}
              <UiBadge v-if="r.state !== 'ok'" :tone="r.state === 'down' ? 'danger' : 'warning'">{{ t(`health.redis.${r.state}`) }}</UiBadge>
            </dd>
            <dd v-if="r.reachable" class="text-xs text-muted">
              {{ bytes(r.used_bytes) }}<template v-if="r.max_bytes"> / {{ bytes(r.max_bytes) }}</template>
              · <span dir="ltr">{{ r.policy ?? '–' }}</span>
              · AOF <span dir="ltr">{{ r.aof_enabled ? (r.aof_last_write_status ?? '–') : t('health.redis.off') }}</span>
              <template v-if="r.evicted_keys"> · {{ t('health.redis.evicted', { n: r.evicted_keys }) }}</template>
              <template v-if="r.role === 'queue' && r.pending !== null"> · {{ t('health.redis.pending', { n: r.pending }) }}<template v-if="r.oldest_pending_at"> ({{ ago(r.oldest_pending_at) }})</template></template>
              <template v-if="r.role === 'cache' && r.shared"> · {{ t('health.redis.shared') }}</template>
            </dd>
            <dd v-else class="text-xs" :class="r.state === 'down' ? 'text-danger' : 'text-warning'">{{ t('health.unreadable') }}</dd>
          </template>
        </div>
        <div class="rounded-2xl border border-line bg-white p-4">
          <dt class="text-xs text-muted">{{ t('health.disk') }}</dt>
          <dd v-if="health.disk" class="mt-1 font-medium" :class="health.disk.free_bytes / health.disk.total_bytes < 0.15 ? 'text-danger' : ''">{{ t('health.free', { free: bytes(health.disk.free_bytes), total: bytes(health.disk.total_bytes) }) }}</dd>
          <dd v-else class="mt-1 text-danger">{{ t('health.unreadable') }}</dd>
        </div>
        <div class="rounded-2xl border border-line bg-white p-4">
          <dt class="text-xs text-muted">Centrifugo</dt>
          <dd class="mt-1 font-medium">{{ health.centrifugo ? t('health.clients', { n: health.centrifugo.clients }) : t('health.offOrDown') }}</dd>
        </div>
      </dl>

      <div class="mt-4 grid gap-4 lg:grid-cols-2">
        <section class="rounded-2xl border border-line bg-white p-5">
          <h2 class="font-display text-lg font-bold">{{ t('health.queues') }}</h2>
          <table class="mt-3 w-full text-sm">
            <thead class="text-muted"><tr><th class="text-start font-semibold">{{ t('health.queue') }}</th><th class="text-start font-semibold">{{ t('health.pending') }}</th><th class="text-start font-semibold">{{ t('health.oldest') }}</th><th class="text-start font-semibold" :title="t('health.failedHint', { max: failedCap })">{{ t('health.failedN') }}</th></tr></thead>
            <tbody class="divide-y divide-line">
              <tr v-for="q in health.queues" :key="q.name">
                <td class="py-2 font-mono"><span dir="ltr">{{ q.name }}</span></td>
                <td class="tabular-nums">{{ q.pending === null ? '–' : num(q.pending) }}<span v-if="q.delayed" class="text-muted"> +{{ num(q.delayed) }}</span></td>
                <td :class="q.oldest_pending_at && Date.now() - Date.parse(q.oldest_pending_at) > 300_000 ? 'text-danger' : 'text-muted'">{{ ago(q.oldest_pending_at) }}</td>
                <td class="tabular-nums" :class="q.failed ? 'text-danger' : ''">{{ num(q.failed) }}<template v-if="failedCapped && q.failed">+</template></td>
              </tr>
            </tbody>
          </table>
        </section>

        <section class="rounded-2xl border border-line bg-white p-5">
          <h2 class="font-display text-lg font-bold">{{ t('health.scheduler') }}</h2>
          <ul class="mt-3 divide-y divide-line text-sm">
            <li v-for="s in health.scheduler" :key="s.task" class="flex items-center gap-2 py-2">
              <span class="font-mono" dir="ltr">{{ s.task }}</span>
              <UiBadge v-if="s.failed" tone="danger">{{ t('health.taskFailed') }}</UiBadge>
              <UiBadge v-else-if="s.overdue" tone="warning">{{ t('health.overdue') }}</UiBadge>
              <span class="ms-auto text-muted">{{ ago(s.finished_at ?? s.started_at) }}<template v-if="s.runtime_ms !== null"> · <span dir="ltr">{{ s.runtime_ms }} ms</span></template></span>
            </li>
            <li v-if="!health.scheduler.length" class="py-2 text-muted">{{ t('health.noRuns') }}</li>
          </ul>
        </section>
      </div>

      <section class="mt-4 rounded-2xl border border-line bg-white p-5">
        <h2 class="font-display text-lg font-bold">{{ t('health.webhooks') }}</h2>
        <p class="mt-1 text-sm text-muted">{{ t('health.webhooksHint') }}</p>
        <div class="mt-3 flex flex-wrap gap-2">
          <UiBadge v-for="w in health.webhooks.totals" :key="`${w.source}/${w.provider}`" :tone="w.parked ? 'danger' : w.pending ? 'warning' : 'neutral'">
            {{ w.source }} · {{ w.provider }}: {{ t('health.backlog', { p: w.pending, k: w.parked }) }}
          </UiBadge>
          <span v-if="!health.webhooks.totals.length" class="text-sm text-muted">{{ t('health.noBacklog') }}</span>
        </div>
        <ul v-if="health.webhooks.workspaces.length" class="mt-3 divide-y divide-line text-sm">
          <li v-for="w in health.webhooks.workspaces" :key="`${w.workspace_id}/${w.source}/${w.provider}`" class="flex items-center gap-2 py-2">
            <NuxtLink :to="`/workspaces/${w.workspace_id}`" class="font-medium text-indigo-strong hover:underline">{{ w.workspace_name ?? w.workspace_id }}</NuxtLink>
            <span class="text-muted">{{ w.source }} · {{ w.provider }}</span>
            <span class="ms-auto" :class="w.parked ? 'text-danger' : ''">{{ t('health.backlog', { p: w.pending, k: w.parked }) }} · {{ ago(w.oldest_at) }}</span>
          </li>
        </ul>
      </section>

      <section v-if="health.postgres?.slow_queries?.length" class="mt-4 rounded-2xl border border-line bg-white p-5">
        <h2 class="font-display text-lg font-bold">{{ t('health.slow') }}</h2>
        <ul class="mt-3 divide-y divide-line text-sm">
          <li v-for="(q, i) in health.postgres.slow_queries" :key="i" class="py-2"><code class="block truncate text-xs" dir="ltr">{{ q.query }}</code><span class="text-muted">{{ t('health.slowRow', { ms: q.mean_ms, n: q.calls }) }}</span></li>
        </ul>
      </section>
      <p v-else-if="health.postgres && health.postgres.slow_queries === null" class="mt-2 text-xs text-muted">{{ t('health.noStatements') }}</p>
    </template>

    <!-- failed jobs -->
    <section class="mt-8">
      <h2 class="font-display text-2xl font-bold">{{ t('health.jobs.title') }}</h2>
      <form class="mt-3 flex flex-wrap items-end gap-3" role="search" @submit.prevent="loadJobs()">
        <div class="w-80"><UiInput v-model="jobFilter" :label="t('health.jobs.filter')" :hint="t('health.jobs.filterHint')" /></div>
        <UiButton type="submit" variant="secondary">{{ t('workspaces.find') }}</UiButton>
        <span class="ms-auto flex gap-2">
          <UiButton size="sm" variant="secondary" :disabled="!selected.length" @click="act('retry')">{{ t('health.jobs.retry', { n: selected.length }) }}</UiButton>
          <UiButton size="sm" variant="danger" :disabled="!selected.length" @click="act('forget')">{{ t('health.jobs.forget', { n: selected.length }) }}</UiButton>
        </span>
      </form>
      <p v-if="notice" role="status" class="mt-2 text-sm text-success">{{ notice }}</p>
      <div class="mt-3 overflow-x-auto rounded-2xl border border-line bg-white">
        <table class="w-full text-start text-sm">
          <thead class="border-b border-line text-muted">
            <tr>
              <th class="px-4 py-3"><input type="checkbox" :checked="allSelected" :aria-label="t('health.jobs.all')" @change="toggleAll"></th>
              <th class="px-4 py-3 text-start font-semibold">{{ t('health.jobs.job') }}</th>
              <th class="px-4 py-3 text-start font-semibold">{{ t('health.jobs.error') }}</th>
              <th class="px-4 py-3 text-start font-semibold">{{ t('health.jobs.when') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-line">
            <tr v-for="j in jobs" :key="j.id">
              <td class="px-4 py-3"><input v-model="selected" type="checkbox" :value="j.id" :aria-label="short(j.job)"></td>
              <td class="px-4 py-3">
                <span class="font-mono" dir="ltr" :title="j.job">{{ short(j.job) }}</span>
                <div class="text-xs text-muted" dir="ltr">{{ j.queue }}<template v-if="j.attempts"> · ×{{ j.attempts }}</template></div>
                <NuxtLink v-if="j.workspace_id" :to="`/workspaces/${j.workspace_id}`" class="text-xs text-indigo-strong hover:underline">{{ t('health.jobs.workspace') }}</NuxtLink>
              </td>
              <td class="px-4 py-3 font-mono text-xs"><span dir="ltr">{{ j.error }}</span></td>
              <td class="px-4 py-3 text-muted">{{ ago(j.failed_at) }}</td>
            </tr>
            <tr v-if="jobsProblem"><td colspan="4" role="alert" class="px-4 py-8 text-center text-danger" data-test="failed-jobs-problem">{{ t(jobsProblem) }}</td></tr>
            <tr v-else-if="!jobs.length"><td colspan="4" class="px-4 py-8 text-center text-muted" data-test="failed-jobs-none">{{ search.kind === 'noMatch' ? searchLine : t(search.kind === 'none' ? 'health.jobs.noneWindow' : 'health.jobs.none') }}</td></tr>
          </tbody>
        </table>
      </div>
      <!-- one sentence per search step, read out once; for "no match" the table's row shows it -->
      <p role="status" class="mt-4 text-center text-sm text-muted" :class="{ 'sr-only': search.kind === 'noMatch' }" data-test="failed-jobs-search">{{ searchLine }}</p>
      <div v-if="next" class="mt-2 flex justify-center"><UiButton variant="secondary" :loading="jobsLoading" @click="loadJobs(next)">{{ t(searchLine ? 'health.jobs.keepSearching' : 'audit.more') }}</UiButton></div>
    </section>
    <ActionDialog v-if="dialog" v-bind="dialog" @close="dialog = null" @done="dialog = null" />
  </div>
</template>
