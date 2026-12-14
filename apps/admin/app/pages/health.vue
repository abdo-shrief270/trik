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
const refreshing = ref(false)
const jobs = ref<FailedJob[]>([])
const next = ref<string | null>(null)
const jobFilter = ref('')
const searchedFor = ref('') // the job name of the rows on screen: "more" goes on with it, not with an edited box
const jobsMeta = ref<JobsMeta | null>(null)
const jobsProblem = ref<string | null>(null)
const jobsFailed = ref(false)
const selected = ref<string[]>([])
type Dialog = { title: string; description: string; danger?: boolean; run: (input: { reason: string }) => Promise<void> }
const dialog = ref<Dialog | null>(null)

/** `manual`: the Refresh button and the error state's retry show a spinner; the 30-second poll stays quiet. */
async function loadHealth(manual = false) {
  if (manual) refreshing.value = true
  try {
    health.value = (await adminCall(() => api.GET('/admin/health'))).data
    failed.value = false
  } catch {
    failed.value = true
  } finally {
    if (manual) refreshing.value = false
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
    // a search that took too long has its own words; anything else is "couldn't load". A failed "more" keeps the rows
    const key = failedJobsProblemKey(e)
    if (cursor) useToast().error(t(key ?? 'states.error.more'))
    else {
      jobsProblem.value = key
      jobsFailed.value = !key
      jobs.value = []
      next.value = null
      jobsMeta.value = null
      selected.value = []
    }
    return
  } finally {
    if (seq === jobsSeq) jobsLoading.value = false
  }
  if (seq !== jobsSeq) return
  jobsProblem.value = null
  jobsFailed.value = false
  searchedFor.value = job
  jobs.value = cursor ? [...jobs.value, ...res.data] : res.data
  jobsMeta.value = res.meta
  next.value = res.meta?.next_cursor ?? null
  selected.value = selected.value.filter((id) => jobs.value.some((j) => j.id === id))
}
let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => {
  loadHealth()
  loadJobs()
  timer = setInterval(() => loadHealth(), 30_000)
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
// isolated left to right, so "9.4 GB" keeps its order inside an Arabic sentence
const bytes = (n?: number | null) => (n == null ? '–' : humanBytes(n))
function clearFilter() {
  jobFilter.value = ''
  loadJobs()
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
const banner = 'flex items-start gap-3 rounded-xl border px-4 py-3 text-body'
const tones = { warning: 'border-warning/20 bg-warning-bg text-warning', danger: 'border-danger/20 bg-danger-bg text-danger' } as const

// the watch's other signals (#100): queue lag, webhook backlog, late tasks, backups, Redis memory
const ops = computed(() => opsAlertLines(health.value?.alerts, locale.value))
const opsTones = { ...tones, neutral: 'border-line bg-surface text-ink' } as const
const opsTitle = (l: { title: string; subject: string }) => t(`health.alerts.title.${l.title}`, { name: l.subject })
const opsSaid = ref(false) // like the failed-jobs region: 'all clear' only after something else was spoken
// it is one watch: when it stops, the failed-jobs region says so, once; this region does not say it again
const opsKeys = computed(() => (health.value ? opsAnnouncement(ops.value, announceKeys.value.includes('stale')) : []))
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
    title: t(`health.jobs.${action}`, { n: num(ids.length) }),
    description: t(`health.jobs.${action}Hint`, { n: num(ids.length) }),
    danger: action === 'forget',
    run: async ({ reason }) => {
      const res = await adminCall(() => (action === 'retry'
        ? api.POST('/admin/failed-jobs/retry', { body: { ids, reason } })
        : api.POST('/admin/failed-jobs/forget', { body: { ids, reason } })))
      useToast().success(t(`health.jobs.${action}Done`, { n: num(res.data.count) }))
      selected.value = []
      await Promise.all([loadJobs(), loadHealth()])
    },
  }
}

const pgLate = computed(() => health.value?.postgres?.longest_active_seconds[0])
const diskLow = computed(() => !!health.value?.disk && health.value.disk.free_bytes / health.value.disk.total_bytes < 0.15)
const late = (iso?: string | null) => !!iso && Date.now() - Date.parse(iso) > 300_000
const queueColumns = computed<HqColumn[]>(() => [
  { id: 'name', label: t('health.queue'), primary: true },
  { id: 'pending', label: t('health.pending'), numeric: true },
  { id: 'oldest_pending_at', label: t('health.oldest') },
  { id: 'failed', label: t('health.failedN'), numeric: true },
])
const jobColumns = computed<HqColumn[]>(() => [
  { id: 'job', label: t('health.jobs.job'), primary: true },
  { id: 'error', label: t('health.jobs.error') },
  { id: 'failed_at', label: t('health.jobs.when'), class: 'text-muted whitespace-nowrap' },
])
</script>

<template>
  <UiPage width="wide">
    <UiPageHeader :title="t('nav.health')" :subtitle="t('states.health.sub')">
      <template #actions>
        <span v-if="health" class="text-sm text-muted">{{ t('health.updated', { when: ago(health.at) }) }}</span>
        <UiButton size="sm" variant="secondary" :loading="refreshing" @click="loadHealth(true)"><UiIcon name="refresh" :size="16" />{{ t('health.refresh') }}</UiButton>
      </template>
    </UiPageHeader>

    <!-- present before the first reading, so the first state is announced too; the banners below are not live regions -->
    <HqAnnounce :text="announcement" data-test="failed-jobs-announce" />
    <HqAnnounce :text="opsAnnounced" data-test="ops-alerts-announce" />

    <UiCard v-if="failed && !health"><UiErrorState compact :message="t('states.error.health')" :retrying="refreshing" @retry="loadHealth(true)" /></UiCard>
    <div v-else-if="!health" aria-busy="true" data-test="health-skeleton">
      <span class="sr-only">{{ t('ui.loading') }}</span>
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-4"><UiStat v-for="i in 4" :key="i" label="" loading /></div>
      <HqDetailSkeleton class="mt-4" />
    </div>

    <template v-if="health">
      <!-- the 30-second refresh failed: what is on screen stays, with a quiet note (never a live region: it is a poll) -->
      <UiAlert v-if="failed" tone="warning" class="mb-4">
        {{ t('states.stale') }}
        <template #action><UiButton size="sm" variant="secondary" :loading="refreshing" @click="loadHealth(true)">{{ t('ui.error.retry') }}</UiButton></template>
      </UiAlert>

      <!-- failed-jobs watch: loudest first; quiet when all is well -->
      <div class="space-y-3" data-test="failed-jobs-watch">
        <template v-for="(line, i) in watch" :key="i">
          <p v-if="line.kind === 'never'" class="text-sm text-muted">{{ t('health.watch.never') }}</p>
          <p v-else-if="line.kind === 'ok'" class="text-sm text-muted">{{ t('health.watch.ok', { when: ago(line.checkedAt) }) }}</p>
          <div v-else :class="[banner, tones[line.tone]]">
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
        <div v-if="ops.stale" :class="[banner, opsTones.danger]" data-test="ops-alerts-stale">
          <UiIcon name="alert" :size="18" class="mt-0.5 shrink-0" />
          <p class="min-w-0 flex-1 font-semibold">{{ t('health.alerts.stale', { when: ago(ops.checkedAt) }) }}</p>
        </div>
        <ul v-if="ops.lines.length" class="space-y-3">
          <li v-for="line in ops.lines" :key="line.key" :class="[banner, opsTones[line.tone]]" :data-test="`ops-alert-${line.key}`" :data-state="line.state">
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
                <a :href="line.runbook" target="_blank" rel="noopener noreferrer" class="relative inline-flex items-center gap-1 font-semibold underline underline-offset-2 hit-44">
                  <UiIcon name="link" :size="14" />{{ t('health.alerts.runbook') }}<span class="sr-only">{{ t('ui.newTab') }}</span>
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
      <div class="mt-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <UiStat
          label="Postgres" :value="health.postgres ? `${num(health.postgres.connections)} / ${num(health.postgres.max_connections)}` : null" :tone="health.postgres ? 'default' : 'danger'"
          :hint="health.postgres ? t('states.health.pgHint', { size: bytes(health.postgres.size_bytes) }) : t('health.unreadable')"
        >
          <p v-if="pgLate !== undefined" class="mt-1 text-caption text-muted">{{ t('health.longest', { s: num(pgLate) }) }}</p>
        </UiStat>
        <UiStat
          :label="t('health.disk')" :value="health.disk ? bytes(health.disk.free_bytes) : null" :tone="!health.disk || diskLow ? 'danger' : 'default'"
          :hint="health.disk ? t('states.health.diskHint', { total: bytes(health.disk.total_bytes) }) : t('health.unreadable')"
        />
        <UiStat label="Centrifugo" :value="health.centrifugo ? health.centrifugo.clients : null" :hint="health.centrifugo ? t('states.health.clientsHint') : t('health.offOrDown')" />
        <!-- two roles (#361): the queue instance must never lose a key; the cache instance may evict -->
        <div class="col-span-2 rounded-card border border-line bg-surface p-5 lg:col-span-1">
          <p class="text-sm text-muted">Redis</p>
          <dl class="mt-1 space-y-2">
            <div v-for="r in health.redis_instances" :key="r.role">
              <dt class="flex flex-wrap items-center gap-x-2 font-semibold">
                {{ t(`health.redis.${r.role}`) }}
                <UiBadge v-if="r.state !== 'ok'" :tone="r.state === 'down' ? 'danger' : 'warning'">{{ t(`health.redis.${r.state}`) }}</UiBadge>
              </dt>
              <dd v-if="r.reachable" class="text-caption text-muted">
                {{ bytes(r.used_bytes) }}<template v-if="r.max_bytes"> / {{ bytes(r.max_bytes) }}</template>
                · <span dir="ltr">{{ r.policy ?? '–' }}</span>
                · AOF <span dir="ltr">{{ r.aof_enabled ? (r.aof_last_write_status ?? '–') : t('health.redis.off') }}</span>
                <template v-if="r.evicted_keys"> · {{ t('health.redis.evicted', { n: num(r.evicted_keys) }) }}</template>
                <template v-if="r.role === 'queue' && r.pending !== null"> · {{ t('health.redis.pending', { n: num(r.pending) }) }}<template v-if="r.oldest_pending_at"> ({{ ago(r.oldest_pending_at) }})</template></template>
                <template v-if="r.role === 'cache' && r.shared"> · {{ t('health.redis.shared') }}</template>
              </dd>
              <dd v-else class="text-caption" :class="r.state === 'down' ? 'text-danger' : 'text-warning'">{{ t('health.unreadable') }}</dd>
            </div>
          </dl>
        </div>
      </div>

      <div class="mt-4 grid gap-4 lg:grid-cols-2">
        <UiCard class="overflow-hidden" :title="t('health.queues')" :description="t('health.failedHint', { max: failedCap })" flush>
          <div class="max-md:p-4">
            <UiTable :caption="t('health.queues')" :columns="queueColumns" :rows="health.queues" row-key="name" stack class="md:rounded-none md:border-0">
              <template #cell-name="{ row }"><span class="font-mono" dir="ltr">{{ row.name }}</span></template>
              <template #cell-pending="{ row }">{{ row.pending === null ? '–' : num(row.pending) }}<span v-if="row.delayed" class="text-muted"> +{{ num(row.delayed) }}</span></template>
              <template #cell-oldest_pending_at="{ row }"><span :class="late(row.oldest_pending_at) ? 'font-semibold text-danger' : 'text-muted'">{{ ago(row.oldest_pending_at) }}</span></template>
              <template #cell-failed="{ row }"><span :class="row.failed ? 'font-semibold text-danger' : ''">{{ num(row.failed) }}<template v-if="failedCapped && row.failed">+</template></span></template>
              <template #empty><UiEmptyState compact :title="t('states.health.noQueues')" /></template>
            </UiTable>
          </div>
        </UiCard>

        <UiCard :title="t('health.scheduler')">
          <ul class="divide-y divide-line text-sm">
            <li v-for="s in health.scheduler" :key="s.task" class="flex flex-wrap items-center gap-x-2 gap-y-1 py-2 first:pt-0 last:pb-0">
              <span class="min-w-0 font-mono break-all" dir="ltr">{{ s.task }}</span>
              <UiBadge v-if="s.failed" tone="danger">{{ t('health.taskFailed') }}</UiBadge>
              <UiBadge v-else-if="s.overdue" tone="warning">{{ t('health.overdue') }}</UiBadge>
              <span class="ms-auto text-muted">{{ ago(s.finished_at ?? s.started_at) }}<template v-if="s.runtime_ms !== null"> · <span dir="ltr">{{ num(s.runtime_ms) }} ms</span></template></span>
            </li>
            <li v-if="!health.scheduler.length" class="text-muted">{{ t('health.noRuns') }}</li>
          </ul>
        </UiCard>
      </div>

      <UiCard class="mt-4" :title="t('health.webhooks')" :description="t('health.webhooksHint')">
        <div class="flex flex-wrap gap-2">
          <UiBadge v-for="w in health.webhooks.totals" :key="`${w.source}/${w.provider}`" :tone="w.parked ? 'danger' : w.pending ? 'warning' : 'neutral'">
            {{ w.source }} · {{ w.provider }}: {{ t('health.backlog', { p: num(w.pending), k: num(w.parked) }) }}
          </UiBadge>
          <span v-if="!health.webhooks.totals.length" class="text-sm text-muted">{{ t('health.noBacklog') }}</span>
        </div>
        <ul v-if="health.webhooks.workspaces.length" class="mt-3 divide-y divide-line text-sm">
          <li v-for="w in health.webhooks.workspaces" :key="`${w.workspace_id}/${w.source}/${w.provider}`" class="flex flex-wrap items-center gap-x-2 gap-y-1 py-2">
            <NuxtLink :to="`/workspaces/${w.workspace_id}`" class="min-w-0 font-semibold break-words text-indigo hover:underline">{{ w.workspace_name ?? w.workspace_id }}</NuxtLink>
            <span class="text-muted">{{ w.source }} · {{ w.provider }}</span>
            <span class="ms-auto" :class="w.parked ? 'text-danger' : ''">{{ t('health.backlog', { p: num(w.pending), k: num(w.parked) }) }} · {{ ago(w.oldest_at) }}</span>
          </li>
        </ul>
      </UiCard>

      <UiCard v-if="health.postgres?.slow_queries?.length" class="mt-4" :title="t('health.slow')">
        <ul class="divide-y divide-line text-sm">
          <li v-for="(q, i) in health.postgres.slow_queries" :key="i" class="py-2 first:pt-0 last:pb-0"><code class="block truncate text-xs" dir="ltr" :title="q.query">{{ q.query }}</code><span class="text-muted">{{ t('health.slowRow', { ms: num(q.mean_ms), n: num(q.calls) }) }}</span></li>
        </ul>
      </UiCard>
      <p v-else-if="health.postgres && health.postgres.slow_queries === null" class="mt-2 text-caption text-muted">{{ t('health.noStatements') }}</p>
    </template>

    <!-- failed jobs -->
    <section class="mt-8" aria-labelledby="failed-jobs-title">
      <h2 id="failed-jobs-title" class="font-display text-h2 font-bold">{{ t('health.jobs.title') }}</h2>
      <div class="mt-3 flex flex-wrap items-end gap-x-3 gap-y-4">
        <form class="flex w-full flex-wrap items-start gap-3 sm:w-auto" role="search" @submit.prevent="loadJobs()">
          <div class="min-w-0 flex-1 sm:w-80 sm:flex-none"><UiInput v-model="jobFilter" :label="t('health.jobs.filter')" :hint="t('health.jobs.filterHint')" dir="ltr" /></div>
          <UiButton class="mt-6.5" type="submit" variant="secondary" :loading="jobsLoading && !jobs.length">{{ t('workspaces.find') }}</UiButton>
        </form>
        <span class="flex flex-wrap gap-2 sm:ms-auto">
          <UiButton size="sm" variant="secondary" :disabled="!selected.length" @click="act('retry')">{{ t('health.jobs.retry', { n: num(selected.length) }) }}</UiButton>
          <UiButton size="sm" variant="danger" :disabled="!selected.length" @click="act('forget')">{{ t('health.jobs.forget', { n: num(selected.length) }) }}</UiButton>
        </span>
      </div>
      <UiTable
        v-model:selected="selected" class="mt-4" :caption="t('health.jobs.title')" :columns="jobColumns" :rows="jobs" stack selectable
        :row-label="(j) => short(j.job)" :loading="jobsLoading" :error="!!jobsProblem || jobsFailed"
      >
        <template #cell-job="{ row }">
          <span class="font-mono break-all" dir="ltr" :title="row.job">{{ short(row.job) }}</span>
          <span class="block text-caption font-normal text-muted"><bdi dir="ltr">{{ row.queue }}<template v-if="row.attempts"> · ×{{ num(row.attempts) }}</template></bdi></span>
          <NuxtLink v-if="row.workspace_id" :to="`/workspaces/${row.workspace_id}`" class="relative text-caption font-semibold text-indigo hit-44 hover:underline">{{ t('health.jobs.workspace') }}</NuxtLink>
        </template>
        <template #cell-error="{ row }"><span class="line-clamp-3 font-mono text-xs break-all md:max-w-xl" :title="row.error ?? undefined"><bdi dir="ltr">{{ row.error }}</bdi></span></template>
        <template #cell-failed_at="{ row }">{{ ago(row.failed_at) }}</template>
        <template #empty>
          <div data-test="failed-jobs-none">
            <UiEmptyState v-if="search.kind === 'noMatch'" variant="filtered" :title="searchLine" :body="t('states.health.noMatchBody')" />
            <UiEmptyState v-else-if="search.kind === 'none'" variant="filtered" :title="t('health.jobs.noneWindow')" :body="t('states.health.noneWindowBody', { q: searchedFor })">
              <UiButton variant="secondary" @click="clearFilter">{{ t('states.empty.clearSearch') }}</UiButton>
            </UiEmptyState>
            <UiEmptyState v-else variant="done" :title="t('health.jobs.none')" :body="t('states.health.jobsNoneBody')" />
          </div>
        </template>
        <template #error>
          <div data-test="failed-jobs-problem"><UiErrorState :message="t(jobsProblem ?? 'states.error.list')" :retrying="jobsLoading" @retry="loadJobs()" /></div>
        </template>
      </UiTable>
      <!-- one sentence per search step, read out once; for "no match" the empty state above shows it -->
      <HqAnnounce class="mt-4 text-center text-sm text-muted" :text="searchLine" :visible="search.kind !== 'noMatch'" data-test="failed-jobs-search" />
      <div v-if="next" class="mt-2 flex justify-center"><UiButton variant="secondary" :loading="jobsLoading" @click="loadJobs(next)">{{ t(searchLine ? 'health.jobs.keepSearching' : 'audit.more') }}</UiButton></div>
    </section>
    <ActionDialog v-if="dialog" v-bind="dialog" @close="dialog = null" @done="dialog = null" />
  </UiPage>
</template>
