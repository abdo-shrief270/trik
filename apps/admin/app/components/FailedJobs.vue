<script setup lang="ts">
import type { components } from '~/types/api'
import type { ActionRequest } from './ActionDialog.vue'

/** Failed jobs (#425; H12): find them by class, fix the cause, then retry or forget up to a page at a time. Never their data: the class, the queue and the masked error. */
type FailedJob = components['schemas']['AdminFailedJob']
type JobsMeta = components['schemas']['AdminFailedJobsMeta']

const props = defineProps<{ watch?: FailedJobsWatch | null }>()
const emit = defineEmits<{ changed: [] }>()
const { t, locale } = useI18n()
const api = useAdminApi()
const { when } = useWhen()
const jobs = ref<FailedJob[]>([])
const next = ref<string | null>(null)
const jobFilter = ref('')
const searchedFor = ref('') // the job name of the rows on screen: "more" goes on with it, not with an edited box
const jobsMeta = ref<JobsMeta | null>(null)
const jobsProblem = ref<string | null>(null)
const jobsFailed = ref(false)
const selected = ref<string[]>([])
const dialog = ref<ActionRequest | null>(null)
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
onMounted(() => loadJobs())

const num = (n: number) => formatCount(n, locale.value)
const short = shortJob
// a filtered search can stop early (#504): say how far back it got, and let staff keep searching from there
const search = computed(() => failedJobsSearchState(jobsMeta.value, jobs.value.length, searchedFor.value !== ''))
const searchLine = computed(() => {
  const s = search.value
  if (s.kind === 'searched') return t('health.jobs.searchedBack', { when: searchedBackTo(s.at, locale.value) })
  if (s.kind === 'noMatch') return t('health.jobs.noMatchBack', { when: searchedBackTo(s.at, locale.value) })
  return ''
})
function clearFilter() {
  jobFilter.value = ''
  loadJobs()
}
function act(action: 'retry' | 'forget') {
  const ids = [...selected.value]
  dialog.value = {
    title: t(`health.jobs.${action}`, { n: num(ids.length) }),
    description: t(`health.jobs.${action}Hint`, { n: num(ids.length) }, ids.length),
    danger: action === 'forget',
    run: async ({ reason }) => {
      const res = await adminCall(() => (action === 'retry'
        ? api.POST('/admin/failed-jobs/retry', { body: { ids, reason } })
        : api.POST('/admin/failed-jobs/forget', { body: { ids, reason } })))
      useToast().success(t(`health.jobs.${action}Done`, { n: num(res.data.count) }))
      selected.value = []
      emit('changed')
      await loadJobs()
    },
  }
}

const jobColumns = computed<HqColumn[]>(() => [
  { id: 'job', label: t('health.jobs.job'), primary: true },
  { id: 'error', label: t('health.jobs.error') },
  { id: 'failed_at', label: t('health.jobs.when'), class: 'text-muted whitespace-nowrap' },
])
const sub = computed(() => (props.watch ? t('health.jobs.stored', { n: props.watch.total_estimate === null ? '–' : num(props.watch.total_estimate), size: humanBytes(props.watch.total_bytes) }) : undefined))
</script>

<template>
  <HqCard id="failed-jobs" :title="t('health.jobs.title')" :sub="sub" flush>
    <template #end><UiSearchField v-model="jobFilter" class="w-full md:w-72" :label="t('health.jobs.filter')" :placeholder="t('health.jobs.filterHint')" @search="loadJobs()" /></template>
    <div class="min-w-0">
      <HqTable
        v-model:selected="selected" class="md:rounded-none md:border-0" :caption="t('health.jobs.title')" :columns="jobColumns" :rows="jobs" selectable
        :row-label="(j) => short(j.job)" :loading="jobsLoading" :error="!!jobsProblem || jobsFailed"
      >
        <template #bulk>
          <span class="text-caption text-muted">{{ t('health.jobs.fixFirst') }}</span>
          <UiButton size="sm" @click="act('retry')">{{ t('health.jobs.retry', { n: num(selected.length) }) }}</UiButton>
          <UiButton size="sm" variant="danger-quiet" @click="act('forget')">{{ t('health.jobs.forget', { n: num(selected.length) }) }}</UiButton>
        </template>
        <template #phone="{ row }"><HqRow code :title="short(row.job)" :lines="[row.error, [row.queue, row.attempts ? `×${num(row.attempts)}` : '', when(row.failed_at)]]"><NuxtLink v-if="row.workspace_id" :to="`/workspaces/${row.workspace_id}`" class="text-caption font-medium text-indigo">{{ t('audit.targets.workspace') }}</NuxtLink></HqRow></template>
        <template #cell-job="{ row }">
          <span class="font-mono break-all" dir="ltr" :title="row.job">{{ short(row.job) }}</span>
          <span class="block text-caption font-normal text-muted"><bdi dir="ltr">{{ row.queue }}<template v-if="row.attempts"> · ×{{ num(row.attempts) }}</template></bdi></span>
          <NuxtLink v-if="row.workspace_id" :to="`/workspaces/${row.workspace_id}`" class="relative text-caption font-semibold text-indigo hit-44 hover:underline">{{ t('health.jobs.workspace') }}</NuxtLink>
        </template>
        <template #cell-error="{ row }"><span class="line-clamp-3 font-mono text-xs break-all md:max-w-xl" :title="row.error ?? undefined"><bdi dir="ltr">{{ row.error }}</bdi></span></template>
        <template #cell-failed_at="{ row }">{{ when(row.failed_at) }}</template>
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
      </HqTable>
    </div>
    <div class="flex flex-wrap items-center gap-3 px-4 py-2.5" :class="searchLine || next ? 'border-t border-line' : 'sr-only'">
      <!-- one sentence per search step, read out once; for "no match" the empty state above shows it -->
      <HqAnnounce class="text-caption text-muted" :text="searchLine" :visible="search.kind !== 'noMatch'" data-test="failed-jobs-search" />
      <UiButton v-if="next" size="sm" variant="secondary" :loading="jobsLoading" @click="loadJobs(next)">{{ t(searchLine ? 'health.jobs.keepSearching' : 'audit.more') }}</UiButton>
    </div>
  </HqCard>
  <ActionDialog v-if="dialog" v-bind="dialog" @close="dialog = null" @done="dialog = null" @stale="loadJobs()" />
</template>
