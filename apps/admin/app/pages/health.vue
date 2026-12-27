<script setup lang="ts">
import type { components } from '~/types/api'

/** System health (#425): what used to take an ssh session. Measured when it is asked for (queues, memory, backlogs), so it is read every 15 seconds while somebody looks, and at once when an alert changes. */
type Health = components['schemas']['AdminHealth']

const { t, locale } = useI18n()
const api = useAdminApi()
useHead({ title: () => `${t('nav.health')} · Trik HQ` })

const health = ref<Health | null>(null)
const failed = ref(false)
const refreshing = ref(false)
/** `manual`: the Refresh button and the error state's retry show a spinner; the 30-second poll stays quiet. */
async function loadHealth(manual = false) {
  if (manual) refreshing.value = true
  try {
    health.value = (await adminCall(() => api.GET('/admin/health'))).data
    failed.value = false
    useHqCounts().set('alerts', openAlerts(health.value))
  } catch {
    failed.value = true
  } finally {
    if (manual) refreshing.value = false
  }
}
onMounted(() => loadHealth())
const { changed } = useLive('health', () => loadHealth(), { gap: 5_000, poll: 15_000 })
let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => (timer = setInterval(() => document.visibilityState === 'visible' && changed(), 15_000)))
onBeforeUnmount(() => clearInterval(timer))

const { ago, when, clock } = useWhen()
// isolated left to right, so "9.4 GB" keeps its order inside an Arabic sentence
const bytes = (n?: number | null) => (n == null ? '–' : humanBytes(n))
const num = (n: number) => formatCount(n, locale.value)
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
const banner = 'flex items-start gap-3 rounded-card border px-4 py-3 text-body'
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

const pgLate = computed(() => health.value?.postgres?.longest_active_seconds[0])
const diskLow = computed(() => !!health.value?.disk && health.value.disk.free_bytes / health.value.disk.total_bytes < 0.15)
const late = (iso?: string | null) => !!iso && Date.now() - Date.parse(iso) > 300_000
const everyText = (line: string) => { const c = cronWords(line); return c ? t(`health.every.${c.key}`, { n: num(c.n) }, c.n) : line }
const queueColumns = computed<HqColumn[]>(() => [
  { id: 'name', label: t('health.queue'), primary: true },
  { id: 'pending', label: t('health.pending'), numeric: true },
  { id: 'oldest_pending_at', label: t('health.oldest') },
  { id: 'failed', label: t('health.failedN'), numeric: true },
])
const taskColumns = computed<HqColumn[]>(() => [
  { id: 'task', label: t('health.task'), primary: true },
  { id: 'expression', label: t('health.runs') },
  { id: 'last', label: t('health.lastRun'), class: 'text-muted' },
  { id: 'state', label: t('workspaces.state') },
])
const webhookColumns = computed<HqColumn[]>(() => [
  { id: 'source', label: t('health.source'), primary: true },
  { id: 'pending', label: t('health.pending'), numeric: true },
  { id: 'parked', label: t('health.parked'), numeric: true },
  { id: 'oldest_at', label: t('health.oldest'), class: 'text-muted' },
])
const queryColumns = computed<HqColumn[]>(() => [
  { id: 'query', label: t('health.query'), primary: true },
  { id: 'mean_ms', label: t('health.average'), numeric: true },
  { id: 'calls', label: t('health.calls'), numeric: true },
])
const numberColumns = computed<HqColumn[]>(() => [
  { id: 'number', label: t('workspace.number'), primary: true },
  { id: 'quality', label: t('workspace.quality') },
  { id: 'tier', label: t('workspace.tier') },
  { id: 'checked_at', label: t('workspace.checked'), class: 'text-muted' },
])
const overdue = computed(() => (health.value?.scheduler ?? []).filter((s) => s.overdue || s.failed).length)
const failedTotal = computed(() => (health.value?.queues ?? []).reduce((s, q) => s + q.failed, 0))
const queueRedis = computed(() => health.value?.redis_instances.find((r) => r.role === 'queue') ?? null)
const cacheRedis = computed(() => health.value?.redis_instances.find((r) => r.role === 'cache') ?? null)
type Redis = Health['redis_instances'][number]
const redisLine = (r: Redis) => [
  t('health.redis.usedOf', { used: bytes(r.used_bytes), max: r.max_bytes ? bytes(r.max_bytes) : t('health.redis.noLimit') }), r.policy ?? '–', `AOF ${r.aof_enabled ? (r.aof_last_write_status ?? '–') : t('health.redis.off')}`,
  ...(r.clients !== null ? [t('health.redis.clients', { n: num(r.clients) }, r.clients)] : []), ...(r.evicted_keys ? [t('health.redis.evicted', { n: num(r.evicted_keys) })] : []), ...(r.role === 'cache' && r.shared ? [t('health.redis.shared')] : []),
].join(' · ')
const redisTone = (r: Redis | null) => (!r || r.state === 'down' ? 'danger' : r.state === 'degraded' ? 'warning' : 'default')
const badNumbers = computed(() => (health.value?.numbers?.items ?? []).filter((n) => n.quality === 'red' || n.quality === 'yellow' || n.check_error))
const qualityTone = { green: 'ok', yellow: 'warn', red: 'bad', unknown: 'mute' } as const
</script>

<template>
  <UiFrame :title="t('nav.health')">
    <template #topbar>
      <HqSub>{{ t('states.health.sub') }}<template v-if="health"> · {{ t('health.updated', { when: clock(health.at) }) }}</template></HqSub>
      <UiButton class="ms-auto" size="sm" variant="secondary" :loading="refreshing" @click="loadHealth(true)"><UiIcon name="refresh" :size="14" />{{ t('health.refresh') }}</UiButton>
    </template>
    <!-- present before the first reading, so the first state is announced too; the banners below are not live regions -->
    <HqAnnounce :text="announcement" data-test="failed-jobs-announce" />
    <HqAnnounce :text="opsAnnounced" data-test="ops-alerts-announce" />

    <UiErrorState v-if="failed && !health" :message="t('states.error.health')" :retrying="refreshing" @retry="loadHealth(true)" />
    <div v-else-if="!health" class="px-gutter py-5" aria-busy="true" data-test="health-skeleton">
      <span class="sr-only">{{ t('ui.loading') }}</span>
      <UiSkeletonRows shape="cards" :rows="4" /><HqDetailSkeleton class="mt-4" />
    </div>

    <div v-else class="flex flex-col gap-4 px-gutter py-5">
      <!-- the 30-second refresh failed: what is on screen stays, with a quiet note (never a live region: it is a poll) -->
      <UiAlert v-if="failed" tone="warning">
        {{ t('states.stale') }}
        <template #action><UiButton size="sm" variant="secondary" :loading="refreshing" @click="loadHealth(true)">{{ t('ui.error.retry') }}</UiButton></template>
      </UiAlert>

      <!-- failed-jobs watch: loudest first; quiet when all is well -->
      <div class="space-y-3" data-test="failed-jobs-watch">
        <template v-for="(line, i) in watch" :key="i">
          <p v-if="line.kind === 'never'" class="text-muted">{{ t('health.watch.never') }}</p>
          <p v-else-if="line.kind === 'ok'" class="text-muted">{{ t('health.watch.ok', { when: ago(line.checkedAt) }) }}</p>
          <div v-else :class="[banner, tones[line.tone]]">
            <UiIcon name="alert" :size="18" class="mt-0.5 shrink-0" />
            <div class="min-w-0 flex-1">
              <p v-if="line.kind === 'stale'" class="font-semibold">{{ t('health.watch.stale', { when: ago(line.checkedAt) }) }}</p>
              <template v-else-if="line.kind === 'rate'">
                <p v-if="line.held" class="font-semibold">{{ line.closesAfter ? t('health.watch.held', { n: num(line.count), time: clockTime(line.closesAfter, locale), since: ago(line.since) }) : t('health.watch.heldNoTime', { n: num(line.count), since: ago(line.since) }) }}</p>
                <p v-else class="font-semibold">{{ t(`health.watch.${line.state}`, { n: num(line.count), since: ago(line.since) }) }}</p>
                <div v-if="line.jobs.length" class="mt-2">
                  <p>{{ line.sampled ? t('health.watch.topSampled', { max: sampleMax }) : t('health.watch.top') }}</p>
                  <ul class="mt-1 space-y-0.5">
                    <li v-for="j in line.jobs" :key="j.job" class="flex flex-wrap items-baseline gap-x-2">
                      <span class="font-mono break-all" dir="ltr" :title="j.job">{{ j.short }}</span>
                      <bdi class="tabular-nums">×{{ num(j.count) }}</bdi>
                      <span v-if="j.lab" class="opacity-80">{{ t('health.watch.lab', { n: num(j.lab) }) }}</span>
                    </li>
                  </ul>
                </div>
                <p v-if="line.queues.length" class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1">
                  <span>{{ t('health.watch.byQueue') }}</span>
                  <span v-for="q in line.queues" :key="q.queue" class="inline-flex items-center gap-1.5">
                    <span class="font-mono" dir="ltr">{{ q.queue }}</span>
                    <bdi class="tabular-nums">{{ num(q.count) }}</bdi>
                    <UiChip v-if="q.lab">{{ t('nav.lab') }}</UiChip>
                  </span>
                </p>
                <p v-if="line.state === 'alert'" class="mt-2">{{ line.notifiedAt ? t('health.watch.notified', { when: ago(line.notifiedAt) }) : t('health.watch.notNotified') }}</p>
              </template>
              <template v-else-if="line.kind === 'total'">
                <template v-if="line.held">
                  <p class="font-semibold">{{ line.estimate === null ? t('health.watch.totalHeldUnknown', { size: bytes(line.bytes) }) : t('health.watch.totalHeld', { n: num(line.estimate), size: bytes(line.bytes) }) }}</p>
                  <p class="mt-1">{{ line.closesAfter ? t('health.watch.totalHeldUntil', { time: clockTime(line.closesAfter, locale) }) : t('health.watch.totalHeldNoTime') }}</p>
                </template>
                <template v-else>
                  <p class="font-semibold">{{ line.estimate === null ? t('health.watch.totalUnknown', { size: bytes(line.bytes) }) : t('health.watch.total', { n: num(line.estimate), size: bytes(line.bytes) }, line.estimate) }}</p>
                  <p class="mt-1">{{ t('health.watch.totalHint') }}</p>
                </template>
              </template>
            </div>
          </div>
        </template>
      </div>

      <!-- the watch's other signals: alert, unknown, warn; the quiet ones are one line. Not live regions (see above) -->
      <section class="space-y-3" :aria-label="t('health.alerts.heading')" data-test="ops-alerts">
        <div v-if="ops.stale" :class="[banner, opsTones.danger]" data-test="ops-alerts-stale">
          <UiIcon name="alert" :size="18" class="mt-0.5 shrink-0" />
          <p class="min-w-0 flex-1 font-semibold">{{ t('health.alerts.stale', { when: ago(ops.checkedAt) }) }}</p>
        </div>
        <ul v-if="ops.lines.length" class="space-y-3">
          <li v-for="line in ops.lines" :key="line.key" :class="[banner, opsTones[line.tone]]" :data-test="`ops-alert-${line.key}`" :data-state="line.state">
            <UiIcon :name="line.state === 'unknown' ? 'info' : 'alert'" :size="18" class="mt-0.5 shrink-0" />
            <div class="min-w-0 flex-1">
              <p class="flex flex-wrap items-center gap-x-2 gap-y-1">
                <UiChip :tone="chipOf(line.tone)">{{ t(`health.alerts.state.${line.held ? 'held' : line.state}`) }}</UiChip>
                <span class="font-semibold">{{ opsTitle(line) }}</span>
              </p>
              <ul v-if="line.facts.length" class="mt-2 space-y-0.5">
                <li v-for="(f, i) in line.facts" :key="i" class="flex flex-wrap items-baseline gap-x-2">
                  <span>{{ t(`health.alerts.fact.${f.key}`, f.params, f.count ?? 1) }}</span>
                  <span v-if="f.code" class="font-mono break-all" dir="ltr">{{ f.code }}</span>
                  <span v-for="item in f.items ?? []" :key="item" class="font-mono break-all" dir="ltr">{{ item }}</span>
                </li>
              </ul>
              <p v-if="line.held" class="mt-2">{{ line.closesAfter ? t('health.alerts.held', { time: clockTime(line.closesAfter, locale) }) : t('health.alerts.heldNoTime') }}</p>
              <p v-if="line.state === 'unknown'" class="mt-2 text-muted">{{ t('health.alerts.unknownHint') }}</p>
              <p class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1">
                <span>{{ t('health.alerts.since', { when: ago(line.since) }) }}</span>
                <span v-if="line.state === 'alert'">{{ line.notifiedAt ? t('health.watch.notified', { when: ago(line.notifiedAt) }) : t('health.watch.notNotified') }}</span>
                <a :href="line.runbook" target="_blank" rel="noopener noreferrer" class="relative inline-flex items-center gap-1 font-semibold underline underline-offset-2 hit-44">
                  <UiIcon name="link" :size="14" />{{ t('health.alerts.runbook') }}<span class="sr-only">{{ t('ui.newTab') }}</span>
                </a>
              </p>
            </div>
          </li>
        </ul>
        <p v-if="!ops.total" class="text-muted" data-test="ops-alerts-never">{{ t('health.alerts.never') }}</p>
        <p v-else-if="!ops.lines.length" class="text-muted" data-test="ops-alerts-ok">{{ t('health.alerts.allOk', { when: ago(ops.checkedAt) }) }}</p>
        <p v-else-if="ops.ok" class="text-muted" data-test="ops-alerts-others">{{ t('health.alerts.othersOk', { n: num(ops.ok), when: ago(ops.checkedAt) }) }}</p>
      </section>

      <!-- infrastructure -->
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
        <UiKpi label="Postgres" :value="health.postgres ? t('health.connectionsOf', { n: num(health.postgres.connections), max: num(health.postgres.max_connections) }) : '–'" :tone="health.postgres ? 'default' : 'danger'" :hint="health.postgres ? [bytes(health.postgres.size_bytes), ...(pgLate !== undefined ? [t('health.longest', { s: num(pgLate) })] : [])].join(' · ') : t('health.unreadable')" />
        <!-- two roles (#361): the queue instance must never lose a key; the cache instance may evict -->
        <UiKpi :label="`Redis · ${t('health.redis.queue')}`" :value="queueRedis?.reachable ? (queueRedis.pending ?? 0) : '–'" :tone="redisTone(queueRedis)" :hint="queueRedis?.reachable ? `${t('health.redis.waiting')} · ${redisLine(queueRedis)}` : t('health.unreadable')" />
        <UiKpi :label="`Redis · ${t('health.redis.cache')}`" :value="cacheRedis?.reachable ? bytes(cacheRedis.used_bytes) : '–'" :tone="redisTone(cacheRedis)" :hint="cacheRedis?.reachable ? redisLine(cacheRedis) : t('health.unreadable')" />
        <UiKpi :label="t('health.disk')" :value="health.disk ? t('health.free', { n: bytes(health.disk.free_bytes) }) : '–'" :tone="!health.disk || diskLow ? 'danger' : 'default'" :hint="health.disk ? t('states.health.diskHint', { total: bytes(health.disk.total_bytes) }) : t('health.unreadable')" />
        <UiKpi label="Centrifugo" :value="health.centrifugo ? health.centrifugo.clients : '–'" :hint="health.centrifugo ? t('states.health.clientsHint') : t('health.offOrDown')" />
      </div>

      <div class="grid items-start gap-4 lg:grid-cols-2">
        <HqCard :title="t('health.queues')" :sub="t('health.failedLine', { n: `${num(failedTotal)}${failedCapped ? '+' : ''}` })" flush>
          <template #end><NuxtLink to="/operations#failed-jobs" class="text-caption font-medium text-indigo hover:underline">{{ t('health.jobs.title') }}</NuxtLink></template>
          <div class="min-w-0">
            <HqTable :caption="t('health.queues')" :columns="queueColumns" :rows="health.queues" row-key="name" density="compact" class="md:rounded-none md:border-0">
              <template #phone="{ row }"><HqRow code :title="row.name" :lines="[[`${t('health.pending')}: ${row.pending === null ? '–' : num(row.pending)}${row.delayed ? ` +${num(row.delayed)}` : ''}`, row.oldest_pending_at && `${t('health.oldest')}: ${ago(row.oldest_pending_at)}`]]"><template #end><span :class="row.failed ? 'font-semibold text-danger' : ''">{{ t('workspace.failed', { n: `${num(row.failed)}${failedCapped && row.failed ? '+' : ''}` }) }}</span></template></HqRow></template>
              <template #cell-name="{ row }"><span class="font-mono text-caption" dir="ltr">{{ row.name }}</span></template>
              <template #cell-pending="{ row }">{{ row.pending === null ? '–' : num(row.pending) }}<span v-if="row.delayed" class="text-muted"> +{{ num(row.delayed) }}</span></template>
              <template #cell-oldest_pending_at="{ row }"><span :class="late(row.oldest_pending_at) ? 'font-semibold text-danger' : 'text-muted'">{{ ago(row.oldest_pending_at) }}</span></template>
              <template #cell-failed="{ row }"><span :class="row.failed ? 'font-semibold text-danger' : ''">{{ num(row.failed) }}<template v-if="failedCapped && row.failed">+</template></span></template>
              <template #empty><UiEmptyState compact :title="t('states.health.noQueues')" /></template>
            </HqTable>
          </div>
          <template #footer>{{ t('health.failedHint', { max: failedCap }) }}</template>
        </HqCard>

        <HqCard :title="t('health.scheduler')" :sub="overdue ? t('health.overdueN', { n: num(overdue) }) : undefined" flush>
          <div class="min-w-0">
            <HqTable :caption="t('health.scheduler')" :columns="taskColumns" :rows="health.scheduler" row-key="task" density="compact" class="md:rounded-none md:border-0">
              <template #phone="{ row }"><HqRow code :title="row.task" :lines="[[everyText(row.expression), when(row.finished_at ?? row.started_at), row.runtime_ms !== null && `${num(row.runtime_ms)} ms`]]"><template #end><UiChip :tone="row.failed ? 'bad' : row.overdue ? 'warn' : 'ok'">{{ t(row.failed ? 'health.taskFailed' : row.overdue ? 'health.overdue' : 'health.onTime') }}</UiChip></template></HqRow></template>
              <template #cell-task="{ row }"><span class="font-mono text-caption break-all" dir="ltr">{{ row.task }}</span></template>
              <template #cell-expression="{ row }"><span v-if="cronWords(row.expression)" :title="row.expression">{{ everyText(row.expression) }}</span><HqCode v-else :value="row.expression" /></template>
              <template #cell-last="{ row }">{{ when(row.finished_at ?? row.started_at) }}<span v-if="row.runtime_ms !== null" class="block text-caption"><bdi dir="ltr">{{ num(row.runtime_ms) }} ms</bdi></span></template>
              <template #cell-state="{ row }"><UiChip :tone="row.failed ? 'bad' : row.overdue ? 'warn' : 'ok'">{{ t(row.failed ? 'health.taskFailed' : row.overdue ? 'health.overdue' : 'health.onTime') }}</UiChip></template>
              <template #empty><UiEmptyState compact :title="t('health.noRuns')" /></template>
            </HqTable>
          </div>
        </HqCard>

        <HqCard :title="t('health.webhooks')" flush>
          <div class="min-w-0">
            <HqTable :caption="t('health.webhooks')" :columns="webhookColumns" :rows="health.webhooks.totals" :row-key="(w) => `${w.source}/${w.provider}`" density="compact" class="md:rounded-none md:border-0">
              <template #phone="{ row }"><HqRow :title="`${row.source} · ${row.provider}`" :end="ago(row.oldest_at)" :lines="[[`${t('health.pending')}: ${num(row.pending)}`, `${t('health.parked')}: ${num(row.parked)}`]]" /></template>
              <template #cell-source="{ row }">{{ row.source }} · {{ row.provider }}</template>
              <template #cell-pending="{ row }">{{ num(row.pending) }}</template>
              <template #cell-parked="{ row }"><span :class="row.parked ? 'font-semibold text-danger' : ''">{{ num(row.parked) }}</span></template>
              <template #cell-oldest_at="{ row }">{{ ago(row.oldest_at) }}</template>
              <template #empty><UiEmptyState compact variant="done" :title="t('health.noBacklog')" /></template>
            </HqTable>
          </div>
          <ul v-if="health.webhooks.workspaces.length" class="divide-y divide-line-soft border-t border-line px-4">
            <li v-for="w in health.webhooks.workspaces" :key="`${w.workspace_id}/${w.source}/${w.provider}`" class="flex flex-wrap items-center gap-x-2 gap-y-1 py-2">
              <NuxtLink :to="`/workspaces/${w.workspace_id}?tab=channels`" class="min-w-0 font-medium break-words text-indigo hover:underline"><bdi>{{ w.workspace_name ?? w.workspace_id }}</bdi></NuxtLink>
              <span class="text-caption text-muted">{{ w.source }} · {{ w.provider }}</span>
              <span class="ms-auto text-caption" :class="w.parked ? 'text-danger' : ''">{{ t('health.backlog', { p: num(w.pending), k: num(w.parked) }) }} · {{ ago(w.oldest_at) }}</span>
            </li>
          </ul>
          <template #footer>{{ t('health.webhooksHint') }}</template>
        </HqCard>

        <HqCard :title="t('health.slow')" flush>
          <p v-if="!health.postgres || health.postgres.slow_queries === null" class="px-4 py-3 text-muted">{{ health.postgres ? t('health.noStatements') : t('health.unreadable') }}</p>
          <div v-else class="min-w-0">
            <HqTable :caption="t('health.slow')" :columns="queryColumns" :rows="health.postgres.slow_queries" :row-key="(q) => q.query" density="compact" class="md:rounded-none md:border-0">
              <template #phone="{ row }"><HqRow :lines="[`${t('health.calls')}: ${num(row.calls)}`]"><template #title><code class="line-clamp-2 font-mono text-xs font-normal break-all" dir="ltr">{{ row.query }}</code></template><template #end><bdi class="font-semibold text-ink" dir="ltr">{{ num(row.mean_ms) }} ms</bdi></template></HqRow></template>
              <template #cell-query="{ row }"><code class="line-clamp-2 font-mono text-xs break-all" dir="ltr" :title="row.query">{{ row.query }}</code></template>
              <template #cell-mean_ms="{ row }"><bdi class="whitespace-nowrap" dir="ltr">{{ num(row.mean_ms) }} ms</bdi></template>
              <template #cell-calls="{ row }">{{ num(row.calls) }}</template>
              <template #empty><UiEmptyState compact :title="t('health.noSlow')" /></template>
            </HqTable>
          </div>
        </HqCard>
      </div>

      <HqCard v-if="health.numbers" :title="t('health.numbers')" :sub="t('health.numbersLine', { green: num(health.numbers.totals.green ?? 0), yellow: num(health.numbers.totals.yellow ?? 0), red: num(health.numbers.totals.red ?? 0), unknown: num(health.numbers.totals.unknown ?? 0) })" flush>
        <UiEmptyState v-if="!badNumbers.length" compact variant="done" :title="t('health.numbersOk')" />
        <div v-else class="min-w-0">
          <HqTable :caption="t('health.numbers')" :columns="numberColumns" :rows="badNumbers" row-key="number_id" density="compact" class="md:rounded-none md:border-0">
            <template #phone="{ row }"><HqRow :to="`/workspaces/${row.workspace_id}?tab=channels`" :title="row.workspace_name ?? row.workspace_id" :lines="[row.display_phone_number ?? row.provider, [row.messaging_tier, when(row.checked_at)], row.check_error]"><template #end><UiChip :tone="qualityTone[row.quality]">{{ t(`health.quality.${row.quality}`) }}</UiChip></template></HqRow></template>
            <template #cell-number="{ row }"><NuxtLink :to="`/workspaces/${row.workspace_id}?tab=channels`" class="font-medium text-indigo hover:underline"><bdi>{{ row.workspace_name ?? row.workspace_id }}</bdi></NuxtLink><span class="block text-caption font-normal text-muted"><bdi dir="ltr">{{ row.display_phone_number ?? row.provider }}</bdi></span></template>
            <template #cell-quality="{ row }"><UiChip :tone="qualityTone[row.quality]">{{ t(`health.quality.${row.quality}`) }}</UiChip><span v-if="row.check_error" class="mt-0.5 block text-caption break-words text-danger" dir="ltr">{{ row.check_error }}</span></template>
            <template #cell-tier="{ row }"><bdi dir="ltr">{{ row.messaging_tier ?? '–' }}</bdi></template>
            <template #cell-checked_at="{ row }">{{ when(row.checked_at) }}</template>
          </HqTable>
        </div>
      </HqCard>
    </div>
  </UiFrame>
</template>
