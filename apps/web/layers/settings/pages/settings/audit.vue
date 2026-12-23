<script setup lang="ts">
import type { components } from '~/types/api'
import type { SettingsColumn } from '../../utils/phoneTable'
import { NO_FILTERS, actionLabel, actionOptions, auditDetail, auditQuery, csvFile, datesReversed, filterCount, type AuditActionInfo, type AuditFilters } from '../../utils/audit'
import { zoneName } from '../../utils/workspace'

type AuditEvent = components['schemas']['AuditEvent']

/**
 * S29, the workspace audit log (#87): who changed what in the team and the settings, newest first. Filters: the person,
 * what happened (one action or a whole group), and a range of days on the workspace's clock.
 */
const { t, te, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
const { timeZone } = useWorkspaceSettings()
const when = useWhen()
useHead({ title: () => `${t('audit.title')} · ${t('brand.name')}` })

const allowed = computed(() => can('workspace.audit.view'))

// ---- what the filters offer
const { data: actions } = useAsyncData(
  () => `audit-actions:${session.workspaceId}`,
  async (): Promise<AuditActionInfo[]> => {
    if (!allowed.value) return []
    try {
      return (await call(useApi().GET('/workspace/audit/actions', { params: inWorkspace() }))).data ?? []
    } catch {
      return [] // rows then show the stored action, and the filter is left out
    }
  },
  { watch: [() => session.workspaceId, allowed], default: () => [] },
)
const { data: people } = useAsyncData(
  () => `audit-people:${session.workspaceId}`,
  async (): Promise<{ value: string; label: string }[]> => {
    if (!allowed.value || !can('workspace.members.view')) return []
    try {
      const res = await call(useApi().GET('/workspace/members', { params: { ...inWorkspace(), query: { per_page: 100 } } }))
      return (res.data ?? []).flatMap((m) => (m.user_id ? [{ value: m.user_id, label: m.name || m.email || m.user_id }] : []))
    } catch {
      return []
    }
  },
  { watch: [() => session.workspaceId, allowed], default: () => [] },
)

const groupName = (group: string) => (te(`audit.groups.${group}`) ? t(`audit.groups.${group}`) : group)
const actionChoices = computed(() => [
  { value: '', label: t('audit.filters.anything') },
  ...actionOptions(actions.value, locale.value, {
    groupName,
    wholeGroup: (name) => t('audit.filters.wholeGroup', { group: name }),
    inGroup: (name, label) => t('audit.filters.inGroup', { group: name, action: label }),
  }),
])
const peopleChoices = computed(() => [{ value: '', label: t('audit.filters.anyone') }, ...people.value])

// ---- the list
const filters = reactive<AuditFilters>({ ...NO_FILTERS })
const reversed = computed(() => datesReversed(filters))
const today = computed(() => todayIn(timeZone.value))
const active = computed(() => filterCount(filters))

const rows = ref<AuditEvent[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const loadingMore = ref(false)
const error = ref<ApiError | null>(null)
let run = 0

async function page(cursor?: string) {
  const res = await call(useApi().GET('/workspace/audit', {
    params: { ...inWorkspace(), query: { per_page: 50, ...auditQuery(filters, timeZone.value), ...(cursor ? { cursor } : {}) } },
  }))
  return { data: res.data ?? [], next: res.meta?.next_cursor ?? null }
}
async function reload() {
  if (!allowed.value || reversed.value) return
  const mine = ++run
  loading.value = true
  error.value = null
  try {
    const r = await page()
    if (mine !== run) return // a newer filter answered first
    rows.value = r.data
    next.value = r.next
  } catch (e) {
    if (mine !== run) return
    rows.value = []
    next.value = null
    error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    if (mine === run) loading.value = false
  }
}
async function loadMore() {
  if (!next.value || loadingMore.value) return
  const mine = run
  loadingMore.value = true
  try {
    const r = await page(next.value) // the same filters go with the cursor
    if (mine !== run) return
    rows.value = [...rows.value, ...r.data.filter((e) => !rows.value.some((x) => x.id === e.id))]
    next.value = r.next
  } catch (e) {
    useToast().error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    loadingMore.value = false
  }
}
function clearFilters() {
  Object.assign(filters, NO_FILTERS)
}
watch([() => ({ ...filters }), () => session.workspaceId, allowed, timeZone], reload, { immediate: true, deep: true })

const columns = computed<SettingsColumn[]>(() => [
  { id: 'action', label: t('audit.col.action'), primary: true },
  { id: 'area', phone: 'foot', label: t('auditPage.area') },
  { id: 'actor', label: t('audit.col.actor') },
  { id: 'target', label: t('auditPage.target'), phoneEmpty: (e) => !(e as AuditEvent).subject?.name },
  { id: 'at', phone: 'end', label: t('audit.col.at'), class: 'whitespace-nowrap' },
])
const label = (e: AuditEvent) => actionLabel(e.action ?? '', actions.value, locale.value)
const detail = (e: AuditEvent) => auditDetail(e.data)
const area = (e: AuditEvent) => groupName((e.action ?? '').split('.')[0] ?? '')

// ---- the lines that match the filters, as a CSV made here (the API pages them; up to MAX_EXPORT lines)
const MAX_EXPORT = 5000
const exporting = ref(false)
async function exportCsv() {
  if (exporting.value || reversed.value) return
  exporting.value = true
  try {
    const all: AuditEvent[] = []
    let cursor: string | undefined
    do {
      const r = await page(cursor)
      all.push(...r.data)
      cursor = r.next ?? undefined
    } while (cursor && all.length < MAX_EXPORT)
    const head = [t('audit.col.at'), t('audit.col.action'), t('auditPage.area'), t('audit.col.actor'), t('auditPage.target')]
    const csv = csvFile([head, ...all.slice(0, MAX_EXPORT).map((e) => [e.at ?? '', label(e), area(e), e.actor?.name ?? t('audit.system'), e.subject?.name ?? ''])])
    const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }))
    const a = Object.assign(document.createElement('a'), { href: url, download: `trik-audit-${today.value}.csv` })
    a.click()
    setTimeout(() => URL.revokeObjectURL(url), 1000)
    if (cursor) useToast().info(t('auditPage.exportCut', { n: formatNumber(MAX_EXPORT, locale.value) }))
  } catch (e) {
    useToast().error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    exporting.value = false
  }
}
</script>

<template>
  <SettingsFrame :title="t('audit.title')" :subtitle="t('audit.sub')" wide permission="workspace.audit.view">
    <template v-if="rows.length" #actions><UiButton variant="secondary" :loading="exporting" @click="exportCsv"><UiIcon name="download" :size="16" /><span class="max-md:sr-only">{{ t('auditPage.export') }}</span></UiButton></template>
    <form class="grid grid-cols-2 items-end gap-2.5 md:flex md:flex-wrap" :aria-label="t('audit.filters.label')" @submit.prevent>
      <UiSelect v-if="people.length" v-model="filters.actor" class="max-md:col-span-2 md:w-48" :label="t('audit.filters.actor')" :options="peopleChoices" />
      <UiSelect v-if="actions.length" v-model="filters.action" class="max-md:col-span-2 md:w-64" :label="t('audit.filters.action')" :options="actionChoices" />
      <UiDateField v-model="filters.from" class="md:w-40" :label="t('audit.filters.from')" :max="filters.to || today" />
      <UiDateField v-model="filters.to" class="md:w-40" :label="t('audit.filters.to')" :min="filters.from || undefined" :max="today" :error="reversed ? t('audit.filters.reversed') : undefined" />
      <UiButton v-if="active" variant="ghost" size="sm" class="md:mb-1" @click="clearFilters">{{ t('ui.filters.clear') }}</UiButton>
    </form>

    <SettingsTable
card
      :caption="t('audit.title')" :columns="columns" :rows="rows" :stack-below="640" :loading="loading && !rows.length" :error="!!error" :skeleton-rows="8"
      :loaded="rows.length" :has-more="!!next" :loading-more="loadingMore" @load-more="loadMore"
    >
      <template #cell-action="{ row: e }"><span class="font-medium">{{ label(e) }}</span><AuditDetailLine :detail="detail(e)" /></template>
      <template #cell-area="{ row: e }"><UiChip>{{ area(e) }}</UiChip></template>
      <template #cell-actor="{ row: e }"><span v-if="e.actor?.name" class="inline-flex items-center gap-2"><UiAvatar :name="e.actor.name" size="xs" /><bdi>{{ e.actor.name }}</bdi></span><span v-else class="text-muted">{{ t('audit.system') }}</span></template>
      <template #cell-target="{ row: e }"><bdi>{{ e.subject?.name ?? '—' }}</bdi></template>
      <template #cell-at="{ row: e }"><span class="text-muted tabular-nums">{{ when(e.at, true) }}</span></template>
      <template #error><UiErrorState compact :message="t(problemMessageKey(error!.problem))" :request-id="error?.problem.requestId" :retrying="loading" support-to="/support" @retry="reload" /></template>
      <template #empty>
        <UiEmptyState v-if="active" variant="filtered" :title="t('audit.empty.filtered')" :body="t('audit.empty.filteredBody')"><UiButton variant="secondary" size="sm" @click="clearFilters">{{ t('ui.filters.clear') }}</UiButton></UiEmptyState>
        <UiEmptyState v-else icon="clock" :title="t('audit.empty.title')" :body="t('audit.empty.body')" />
      </template>
    </SettingsTable>
    <p class="text-caption text-muted">{{ t('audit.help') }} {{ t('audit.filters.zone', { zone: zoneName(timeZone) }) }} <bdi dir="ltr">({{ zoneOffsetLabel(timeZone) }})</bdi>. <a :href="helpUrl('audit-log', locale)" target="_blank" rel="noopener" class="text-indigo hover:underline">{{ t('settingsUi.guide') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a></p>
  </SettingsFrame>
</template>
