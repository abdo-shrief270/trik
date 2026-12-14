<script setup lang="ts">
import type { components } from '~/types/api'

type Event = components['schemas']['AdminAuditEvent']

const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useAdminSession()
useHead({ title: () => `${t('nav.audit')} · Trik admin` })

// the filters live in the URL (?target_type=user&target_id=…&action=…): a link from a user's page lands filtered,
// and a filtered log can be shared or reloaded
const filters = computed(() => auditFiltersFromQuery(route.query))
const action = ref(filters.value.action)
const items = ref<Event[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const loadingMore = ref(false)
const failed = ref(false)
let run = 0

async function load(cursor?: string) {
  const mine = ++run
  if (cursor) loadingMore.value = true
  else loading.value = true
  failed.value = false
  try {
    const res = await adminCall(() => useAdminApi().GET('/admin/audit', {
      params: { query: { per_page: 50, ...auditQuery(filters.value), ...(cursor ? { cursor } : {}) } },
    }))
    if (mine !== run) return // a newer filter answered first
    items.value = cursor ? [...items.value, ...res.data] : res.data
    next.value = res.meta?.next_cursor ?? null
  } catch {
    if (mine !== run) return
    if (cursor) useToast().error(t('states.error.more'))
    else {
      failed.value = true
      items.value = []
      next.value = null
    }
  } finally {
    if (mine === run) {
      loading.value = false
      loadingMore.value = false
    }
  }
}
onMounted(() => load())
watch(() => JSON.stringify(auditQuery(filters.value)), () => {
  action.value = filters.value.action
  load()
})

function apply() {
  const query = auditQuery({ ...filters.value, action: action.value })
  if (JSON.stringify(query) === JSON.stringify(auditQuery(filters.value))) load() // the same filter: just refresh
  else router.replace({ query })
}
const hasTarget = computed(() => !!(filters.value.targetType || filters.value.targetId))
function clearTarget() {
  router.replace({ query: auditQuery({ action: filters.value.action }) })
}
const filtered = computed(() => hasTarget.value || !!filters.value.action)
function clearAll() {
  action.value = ''
  router.replace({ query: {} })
}

// Cairo time, like the timeline and the user page that links here
const fmt = (iso: string) => new Intl.DateTimeFormat(intlLocale(locale.value), { dateStyle: 'medium', timeStyle: 'medium', timeZone: 'Africa/Cairo' }).format(new Date(iso))
const typeLabel = (type?: string | null) => {
  const key = targetTypeKey(type)
  return key ? t(key) : (type ?? '')
}
const checkLabel = (check: string) => {
  const key = checkLabelKey(check)
  return key ? t(key) : check
}
const targetLink = (e: Event) => auditTargetLink(e.target, session.staff.value?.permissions)
const columns = computed<HqColumn[]>(() => [
  { id: 'at', label: t('audit.when'), primary: true, class: 'md:whitespace-nowrap md:font-normal md:text-muted' },
  { id: 'who', label: t('audit.who') },
  { id: 'what', label: t('audit.what') },
  { id: 'target', label: t('audit.target') },
  { id: 'details', label: t('audit.details') },
  { id: 'where', label: t('audit.where') },
])
</script>

<template>
  <UiPage width="wide">
    <UiPageHeader :title="t('nav.audit')" :subtitle="t('audit.sub')">
      <form class="flex flex-wrap items-start gap-3" role="search" @submit.prevent="apply">
        <div class="min-w-0 flex-1 sm:w-80 sm:flex-none"><UiInput v-model="action" :label="t('audit.action')" :hint="t('audit.actionHint')" dir="ltr" /></div>
        <UiButton class="mt-6.5" type="submit" variant="secondary" :loading="loading">{{ t('audit.filter') }}</UiButton>
      </form>
      <div v-if="hasTarget" class="mt-4 flex flex-wrap items-center gap-2 text-sm">
        <span class="text-muted">{{ t('audit.filteredBy') }}</span>
        <span class="inline-flex max-w-full items-center gap-1 rounded-chip bg-indigo-soft py-1 ps-3 pe-1 font-medium text-indigo-strong">
          <span class="truncate">
            {{ t('audit.target') }}<template v-if="filters.targetType">: {{ typeLabel(filters.targetType) }}</template>{{ ' ' }}<bdi v-if="filters.targetId" class="font-mono text-caption" dir="ltr">{{ filters.targetId }}</bdi>
          </span>
          <button type="button" class="relative grid size-6 shrink-0 place-items-center rounded-chip hit-44 hover:bg-indigo/10" :aria-label="t('audit.clearTarget')" :title="t('audit.clearTarget')" @click="clearTarget">
            <UiIcon name="x" :size="14" />
          </button>
        </span>
      </div>
    </UiPageHeader>

    <UiTable
      :caption="t('nav.audit')" :columns="columns" :rows="items" stack
      :loading="loading" :error="failed"
      :loaded="items.length" :has-more="!!next && !loading" :loading-more="loadingMore" @load-more="next && load(next)"
    >
      <template #cell-at="{ row: e }">{{ fmt(e.at) }}</template>
      <template #cell-who="{ row: e }"><template v-if="e.actor === 'system'">{{ t('users.sec.system') }}</template><bdi v-else class="break-all" dir="ltr">{{ e.actor }}</bdi></template>
      <template #cell-what="{ row: e }"><bdi class="font-mono text-caption break-all" dir="ltr">{{ auditSummary(e) }}</bdi></template>
      <template #cell-target="{ row: e }">
        <template v-if="e.target?.id">
          <NuxtLink v-if="targetLink(e)" :to="targetLink(e)!" class="relative font-semibold whitespace-nowrap text-indigo hit-44 hover:underline" :title="e.target.id">
            {{ typeLabel(e.target.type) }} <bdi class="font-mono text-caption" dir="ltr">{{ shortId(e.target.id) }}</bdi>
          </NuxtLink>
          <span v-else class="whitespace-nowrap" :title="e.target.id">{{ typeLabel(e.target.type) }} <bdi class="font-mono text-caption text-muted" dir="ltr">{{ shortId(e.target.id) }}</bdi></span>
        </template>
        <span v-else class="text-muted" aria-hidden="true">–</span>
      </template>
      <template #cell-details="{ row: e }">
        <ul v-if="summaryParts(e.data_summary).length" class="flex flex-col gap-0.5">
          <li v-for="p in summaryParts(e.data_summary)" :key="p.kind">
            <template v-if="p.kind === 'change'">
              <span class="sr-only">{{ t('audit.detail.change', { from: p.from, to: p.to }) }}</span>
              <bdi aria-hidden="true" dir="ltr" class="break-all">{{ p.from }} → {{ p.to }}</bdi>
            </template>
            <template v-else-if="p.kind === 'checks'"><span class="text-muted">{{ t('audit.detail.checks') }}</span> {{ p.checks.map(checkLabel).join(t('audit.detail.sep')) }}</template>
            <template v-else><span class="text-muted">{{ t(`audit.detail.${p.kind}`) }}</span> <bdi dir="ltr" class="break-all">{{ p.value }}</bdi></template>
          </li>
        </ul>
        <p v-if="e.reason" class="break-words text-muted" dir="auto">“{{ e.reason }}”</p>
        <span v-if="!summaryParts(e.data_summary).length && !e.reason" class="text-muted" aria-hidden="true">–</span>
      </template>
      <template #cell-where="{ row: e }"><bdi class="font-mono text-caption break-all text-muted" dir="ltr">{{ (e.request as Record<string, unknown>)?.ip ?? '–' }}</bdi></template>
      <template #empty>
        <UiEmptyState v-if="filtered" variant="filtered" :title="t('audit.noneFiltered')" :body="t('states.empty.auditFilteredBody')">
          <UiButton variant="secondary" @click="clearAll">{{ t('states.empty.clearFilter') }}</UiButton>
        </UiEmptyState>
        <UiEmptyState v-else icon="book" :title="t('states.empty.auditTitle')" :body="t('states.empty.auditBody')" />
      </template>
      <template #error><UiErrorState :message="t('states.error.list')" :retrying="loading" @retry="load()" /></template>
    </UiTable>
  </UiPage>
</template>
