<script setup lang="ts">
import type { components } from '~/types/api'

/** System health (#425): what used to take an ssh session. Refreshes every 30 seconds while open. */
type Health = components['schemas']['AdminHealth']
type FailedJob = components['schemas']['AdminFailedJob']

const { t, locale } = useI18n()
const api = useAdminApi()
useHead({ title: () => `${t('nav.health')} · Trik admin` })

const health = ref<Health | null>(null)
const failed = ref(false)
const jobs = ref<FailedJob[]>([])
const next = ref<string | null>(null)
const jobFilter = ref('')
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
async function loadJobs(cursor?: string) {
  const res = await adminCall(() => api.GET('/admin/failed-jobs', { params: { query: { per_page: 50, ...(jobFilter.value.trim() ? { job: jobFilter.value.trim() } : {}), ...(cursor ? { cursor } : {}) } } }))
  jobs.value = cursor ? [...jobs.value, ...res.data] : res.data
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
const bytes = (n?: number | null) => (n == null ? '–' : n >= 1e9 ? `${(n / 1e9).toFixed(1)} GB` : n >= 1e6 ? `${(n / 1e6).toFixed(0)} MB` : `${Math.round(n / 1e3)} KB`)
const allSelected = computed(() => jobs.value.length > 0 && selected.value.length === jobs.value.length)
function toggleAll() {
  selected.value = allSelected.value ? [] : jobs.value.map((j) => j.id)
}
const short = (job: string) => job.split('\\').pop() ?? job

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
    <UiSpinner v-if="!health && !failed" class="mt-8" />

    <template v-if="health">
      <!-- infrastructure -->
      <dl class="mt-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-2xl border border-line bg-white p-4">
          <dt class="text-xs text-muted">Postgres</dt>
          <dd v-if="health.postgres" class="mt-1 font-medium">{{ t('health.pg', { n: health.postgres.connections, max: health.postgres.max_connections, size: bytes(health.postgres.size_bytes) }) }}</dd>
          <dd v-else class="mt-1 text-danger">{{ t('health.unreadable') }}</dd>
          <dd v-if="health.postgres?.longest_active_seconds.length" class="text-xs text-muted">{{ t('health.longest', { s: health.postgres.longest_active_seconds[0] }) }}</dd>
        </div>
        <div class="rounded-2xl border border-line bg-white p-4">
          <dt class="text-xs text-muted">Redis</dt>
          <dd v-if="health.redis" class="mt-1 font-medium" :class="health.redis.max_bytes && health.redis.used_bytes / health.redis.max_bytes > 0.8 ? 'text-danger' : ''">
            {{ bytes(health.redis.used_bytes) }}<template v-if="health.redis.max_bytes"> / {{ bytes(health.redis.max_bytes) }}</template> · {{ t('health.clients', { n: health.redis.clients }) }}
          </dd>
          <dd v-else class="mt-1 text-danger">{{ t('health.unreadable') }}</dd>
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
            <thead class="text-muted"><tr><th class="text-start font-semibold">{{ t('health.queue') }}</th><th class="text-start font-semibold">{{ t('health.pending') }}</th><th class="text-start font-semibold">{{ t('health.oldest') }}</th><th class="text-start font-semibold">{{ t('health.failedN') }}</th></tr></thead>
            <tbody class="divide-y divide-line">
              <tr v-for="q in health.queues" :key="q.name">
                <td class="py-2 font-mono" dir="ltr">{{ q.name }}</td>
                <td>{{ q.pending ?? '–' }}<span v-if="q.delayed" class="text-muted"> +{{ q.delayed }}</span></td>
                <td :class="q.oldest_pending_at && Date.now() - Date.parse(q.oldest_pending_at) > 300_000 ? 'text-danger' : 'text-muted'">{{ ago(q.oldest_pending_at) }}</td>
                <td :class="q.failed ? 'text-danger' : ''">{{ q.failed }}</td>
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
              <span class="ms-auto text-muted">{{ ago(s.finished_at ?? s.started_at) }}<template v-if="s.runtime_ms !== null"> · {{ s.runtime_ms }} ms</template></span>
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
        <div class="w-80"><UiInput v-model="jobFilter" :label="t('health.jobs.filter')" /></div>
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
                <span class="font-mono" dir="ltr">{{ short(j.job) }}</span>
                <div class="text-xs text-muted" dir="ltr">{{ j.queue }}<template v-if="j.attempts"> · ×{{ j.attempts }}</template></div>
                <NuxtLink v-if="j.workspace_id" :to="`/workspaces/${j.workspace_id}`" class="text-xs text-indigo-strong hover:underline">{{ t('health.jobs.workspace') }}</NuxtLink>
              </td>
              <td class="px-4 py-3 font-mono text-xs" dir="ltr">{{ j.error }}</td>
              <td class="px-4 py-3 text-muted">{{ ago(j.failed_at) }}</td>
            </tr>
            <tr v-if="!jobs.length"><td colspan="4" class="px-4 py-8 text-center text-muted">{{ t('health.jobs.none') }}</td></tr>
          </tbody>
        </table>
      </div>
      <div v-if="next" class="mt-4 flex justify-center"><UiButton variant="secondary" @click="loadJobs(next)">{{ t('audit.more') }}</UiButton></div>
    </section>
    <ActionDialog v-if="dialog" v-bind="dialog" @close="dialog = null" @done="dialog = null" />
  </div>
</template>
