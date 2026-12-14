<script setup lang="ts">
import type { components } from '~/types/api'
import type { TableColumn } from '../../../ui/components/UiTable.vue'
import { NO_FILTERS, actionLabel, actionOptions, auditDetail, auditQuery, datesReversed, filterCount, type AuditActionInfo, type AuditFilters } from '../../utils/audit'
import { zoneName } from '../../utils/workspace'

type AuditEvent = components['schemas']['AuditEvent']

/**
 * The workspace audit log (#87): who changed what in the team and the settings, newest first. Filters: the person,
 * what happened (one action or a whole group), and a range of days on the workspace's clock.
 */
const { t, te, locale } = useI18n()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const { timeZone } = useWorkspaceSettings()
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

const columns = computed<TableColumn[]>(() => [
  { id: 'action', label: t('audit.col.action'), primary: true },
  { id: 'actor', label: t('audit.col.actor') },
  { id: 'target', label: t('audit.col.target') },
  { id: 'at', label: t('audit.col.at'), class: 'whitespace-nowrap' },
])
const label = (e: AuditEvent) => actionLabel(e.action ?? '', actions.value, locale.value)
const detail = (e: AuditEvent) => auditDetail(e.data)
</script>

<template>
  <SettingsFrame>
    <UiCard v-if="permsLoaded && !allowed">
      <UiEmptyState icon="eyeOff" :title="t('audit.noAccess.title')" :body="t('audit.noAccess.body')" />
    </UiCard>

    <section v-else aria-labelledby="audit-title">
      <header class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
          <h2 id="audit-title" class="flex items-center gap-1.5 text-title font-bold">
            {{ t('audit.title') }}
            <UiHelp :title="t('audit.title')" :href="helpUrl('audit-log', locale)">{{ t('audit.help') }}</UiHelp>
          </h2>
          <p class="mt-1 text-body text-muted">{{ t('audit.sub') }}</p>
        </div>
      </header>

      <form class="mt-5 grid gap-4 sm:grid-cols-2" :aria-label="t('audit.filters.label')" @submit.prevent>
        <UiSelect v-if="people.length" v-model="filters.actor" :label="t('audit.filters.actor')" :options="peopleChoices" />
        <UiSelect v-if="actions.length" v-model="filters.action" :label="t('audit.filters.action')" :options="actionChoices" />
        <UiDateField v-model="filters.from" :label="t('audit.filters.from')" :max="filters.to || today" />
        <UiDateField v-model="filters.to" :label="t('audit.filters.to')" :min="filters.from || undefined" :max="today" :error="reversed ? t('audit.filters.reversed') : undefined" />
      </form>
      <p class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-caption text-muted">
        <span>{{ t('audit.filters.zone', { zone: zoneName(timeZone) }) }} <bdi dir="ltr">({{ zoneOffsetLabel(timeZone) }})</bdi></span>
        <UiButton v-if="active" variant="ghost" size="sm" @click="clearFilters">{{ t('ui.filters.clear') }}</UiButton>
      </p>

      <UiTable
        class="mt-4"
        :caption="t('audit.title')"
        :columns="columns"
        :rows="rows"
        stack
        :stack-below="640"
        :loading="loading && !rows.length"
        :error="!!error"
        :skeleton-rows="6"
        :loaded="rows.length"
        :has-more="!!next"
        :loading-more="loadingMore"
        @load-more="loadMore"
      >
        <template #cell-action="{ row: e }">
          <span class="font-semibold">{{ label(e) }}</span>
          <AuditDetailLine :detail="detail(e)" />
        </template>
        <template #cell-actor="{ row: e }"><bdi>{{ e.actor?.name ?? t('audit.system') }}</bdi></template>
        <template #cell-target="{ row: e }"><bdi>{{ e.subject?.name ?? '—' }}</bdi></template>
        <template #cell-at="{ row: e }"><span class="text-muted tabular-nums">{{ formatDateTime(e.at, locale, timeZone) }}</span></template>

        <template #error>
          <UiErrorState :message="t(problemMessageKey(error!.problem))" :request-id="error?.problem.requestId" :retrying="loading" support-to="/support" @retry="reload" />
        </template>
        <template #empty>
          <UiEmptyState v-if="active" variant="filtered" :title="t('audit.empty.filtered')" :body="t('audit.empty.filteredBody')">
            <UiButton variant="secondary" size="sm" @click="clearFilters">{{ t('ui.filters.clear') }}</UiButton>
          </UiEmptyState>
          <UiEmptyState v-else icon="clock" :title="t('audit.empty.title')" :body="t('audit.empty.body')" />
        </template>
      </UiTable>
    </section>
  </SettingsFrame>
</template>
