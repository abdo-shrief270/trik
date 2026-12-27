<script setup lang="ts">
import type { components } from '~/types/api'

/** The audit log (H19): what staff did, to whom, from where, and whether a fresh code was asked. Filters live in the URL; the export is audited itself. */
type Event = components['schemas']['AdminAuditEvent']

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useAdminSession()
const api = useAdminApi()
const { when } = useWhen()
useHead({ title: () => `${t('nav.audit')} · Trik HQ` })

// the filters live in the URL (?target_type=user&target_id=…&action=…): a link from a user's page lands filtered,
// and a filtered log can be shared or reloaded
const filters = computed(() => auditFiltersFromQuery(route.query))
const action = ref(filters.value.action)
const { items, next, loading, loadingMore, failed, load, more, refresh } = useCursorList<Event>((cursor) =>
  adminCall(() => api.GET('/admin/audit', { params: { query: { per_page: 50, ...auditParams(filters.value), ...(cursor ? { cursor } : {}) } } })))
onMounted(() => load())
useLive('audit', refresh, { gap: 5_000 })
const key = computed(() => JSON.stringify(auditQuery(filters.value)))
watch(key, () => {
  action.value = filters.value.action
  load()
})
function set(patch: Partial<AuditFilters>) {
  const query = auditQuery({ ...filters.value, ...patch })
  if (JSON.stringify(query) === key.value) load() // the same filter: just refresh
  else router.replace({ query })
}
const model = (k: 'staff' | 'days') => computed({ get: () => filters.value[k], set: (v: string) => set({ [k]: v }) })
const staffFilter = model('staff')
const daysFilter = model('days')
/** another kind of target drops the id: it belonged to the old one */
const typeFilter = computed({ get: () => filters.value.targetType, set: (v: string) => set({ targetType: v, targetId: '' }) })
const types = computed(() => TARGET_TYPES.map((v) => ({ value: v, label: t(`audit.targets.${v}`) })))
const filtered = computed(() => key.value !== '{}')
function clearAll() {
  action.value = ''
  router.replace({ query: {} })
}
const staff = ref<{ value: string; label: string }[]>([])
onMounted(async () => {
  if (!session.can('platform.staff.view')) return
  try { staff.value = (await adminCall(() => api.GET('/admin/staff'))).data.map((s) => ({ value: s.user_id, label: s.name ?? s.email ?? s.user_id })) } catch { /* the filter by person is left out */ }
})
const periods = computed(() => AUDIT_DAYS.map((d) => ({ value: d, label: d === '1' ? t('audit.lastDay') : t('wa.lastDays', { n: d }, Number(d)) })))

const typeLabel = (type?: string | null) => {
  const k = targetTypeKey(type)
  return k ? t(k) : (type ?? '')
}
const checkLabel = (check: string) => {
  const k = checkLabelKey(check)
  return k ? t(k) : check
}
/** The details in one line, for a phone row. */
const detailText = (e: Event) => summaryParts(e.data_summary).map((p) => (p.kind === 'change' ? `${p.from} → ${p.to}` : p.kind === 'checks' ? `${t('audit.detail.checks')} ${p.checks.map(checkLabel).join(t('audit.detail.sep'))}` : `${t(`audit.detail.${p.kind}`)} ${p.value}`)).join(' · ')
const targetLink = (e: Event) => auditTargetLink(e.target, session.staff.value?.permissions)
const network = (e: Event) => networkOf((e.request as Record<string, unknown> | undefined)?.ip)
const columns = computed<HqColumn[]>(() => [
  { id: 'at', label: t('audit.when'), class: 'text-muted unstacked:whitespace-nowrap' },
  { id: 'who', label: t('audit.who') },
  { id: 'what', label: t('audit.what'), primary: true },
  { id: 'target', label: t('audit.target') },
  { id: 'details', label: t('audit.details') },
  { id: 'where', label: t('audit.where'), class: 'text-muted' },
])

const picked = ref<Event | null>(null)
const panel = ref(false)
function pick(e: Event) {
  picked.value = e
  panel.value = true
}
/** The rows on screen beside the picked one: the same person or the same target. */
const around = computed(() => {
  const e = picked.value
  if (!e) return []
  const i = items.value.findIndex((x) => x.id === e.id)
  return items.value.slice(Math.max(0, i - 6), i + 7).filter((x) => x.id !== e.id && (x.actor === e.actor || (!!e.target?.id && x.target?.id === e.target.id))).slice(0, 4)
})

const exporting = ref(false)
async function download() {
  exporting.value = true
  try {
    // CSV, not JSON: read as text; the export needs a fresh code and is a row of the log itself
    const { actions_only: _, ...rest } = auditParams(filters.value)
    const csv = await adminCall(() => api.GET('/admin/audit/export', { params: { query: { ...rest, ...(filters.value.everything ? {} : { actions_only: true }) } }, parseAs: 'text' }))
    const url = URL.createObjectURL(new Blob([csv as string], { type: 'text/csv;charset=utf-8' }))
    const a = document.createElement('a')
    a.href = url
    a.download = `trik-hq-audit-${cairoDay(new Date())}.csv`
    a.click()
    setTimeout(() => URL.revokeObjectURL(url), 10_000)
    useToast().success(t('audit.exported'))
  } catch (e) {
    useToast().error(e instanceof ApiError && e.code !== 'step-up-required' ? (Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic')) : t('audit.exportNeedsCode'))
  } finally {
    exporting.value = false
  }
}
</script>

<template>
  <UiFrame v-model:aside-open="panel" :title="t('nav.audit')" :aside-label="t('wa.event')">
    <template #topbar><HqSub>{{ t('audit.sub') }}</HqSub><UiButton class="ms-auto" size="sm" variant="secondary" :loading="exporting" @click="download"><UiIcon name="download" :size="14" />{{ t('audit.export') }}</UiButton></template>
    <HqFilterBar :label="t('ff.filters')">
      <UiSearchField v-model="action" class="w-full md:w-72" :label="t('audit.action')" :placeholder="t('audit.actionHint')" @search="set({ action })" />
      <HqFilter v-if="staff.length" v-model="staffFilter" :label="t('audit.who')" :options="staff" />
      <HqFilter v-model="typeFilter" :label="t('audit.target')" :options="types" />
      <HqFilter v-model="daysFilter" :label="t('wa.period')" :options="periods" />
      <UiFilterChip :label="t('audit.needed')" add :active="filters.stepUp" :aria-pressed="filters.stepUp" @click="set({ stepUp: !filters.stepUp })" @clear="set({ stepUp: false })" />
      <UiFilterChip :label="t('audit.requests')" add :active="filters.everything" :aria-pressed="filters.everything" @click="set({ everything: !filters.everything })" @clear="set({ everything: false })" />
      <UiFilterChip v-if="filters.workspace" :label="t('workspaces.name')" :value="shortId(filters.workspace)" active @clear="set({ workspace: '' })" />
      <UiFilterChip v-if="filters.targetId" :label="typeLabel(filters.targetType) || t('audit.target')" :value="shortId(filters.targetId)" active @clear="set({ targetId: '' })" />
    </HqFilterBar>
    <div class="min-w-0">
      <HqTable
        :caption="t('nav.audit')" :columns="columns" :rows="items" :stack-below="760" clickable :current="picked?.id" class="md:rounded-none md:border-x-0 md:border-t-0"
        :loading="loading" :error="failed" :loaded="items.length" :has-more="!!next && !loading" :loading-more="loadingMore" @load-more="more" @row-click="pick"
      >
        <template #phone="{ row }"><HqRow press :title="row.actor === 'system' ? t('users.sec.system') : row.actor.split('@')[0]" :end="when(row.at)" :lines="[[row.target?.type && typeLabel(row.target.type), row.target?.id && shortId(row.target.id)], [detailText(row), row.reason && `“${row.reason}”`], network(row) && `${t('audit.where')} \u2068${network(row)}\u2069`]" @press="pick(row)"><template #lead><UiAvatar :id="row.actor" :name="row.actor" size="sm" /></template><HqCode :value="auditSummary(row)" /></HqRow></template>
        <template #cell-at="{ row: e }">{{ when(e.at) }}</template>
        <template #cell-who="{ row: e }"><HqPerson :name="e.actor" /></template>
        <template #cell-what="{ row: e }"><button type="button" class="text-start hover:underline" @click="pick(e)"><HqCode :value="auditSummary(e)" /></button></template>
        <template #cell-target="{ row: e }">
          <template v-if="e.target?.id">
            <NuxtLink v-if="targetLink(e)" :to="targetLink(e)!" class="relative font-medium text-indigo hit-44 hover:underline" :title="e.target.id"><bdi>{{ shortId(e.target.id) }}</bdi></NuxtLink><bdi v-else :title="e.target.id">{{ shortId(e.target.id) }}</bdi>
            <span class="block text-caption text-muted">{{ typeLabel(e.target.type) }}</span>
          </template>
          <span v-else class="text-muted">–</span>
        </template>
        <template #cell-details="{ row: e }">
          <ul v-if="summaryParts(e.data_summary).length" class="flex flex-col gap-0.5">
            <li v-for="p in summaryParts(e.data_summary)" :key="p.kind">
              <template v-if="p.kind === 'change'"><span class="sr-only">{{ t('audit.detail.change', { from: p.from, to: p.to }) }}</span><bdi aria-hidden="true" dir="ltr" class="break-all">{{ p.from }} → {{ p.to }}</bdi></template>
              <template v-else-if="p.kind === 'checks'"><span class="text-muted">{{ t('audit.detail.checks') }}</span> {{ p.checks.map(checkLabel).join(t('audit.detail.sep')) }}</template>
              <template v-else><span class="text-muted">{{ t(`audit.detail.${p.kind}`) }}</span> <bdi dir="ltr" class="break-all">{{ p.value }}</bdi></template>
            </li>
          </ul>
          <p v-if="e.reason" class="break-words text-muted"><bdi>“{{ e.reason }}”</bdi></p>
          <span v-if="!summaryParts(e.data_summary).length && !e.reason" class="text-muted">–</span>
        </template>
        <template #cell-where="{ row: e }"><bdi class="font-mono text-caption" dir="ltr">{{ network(e) ?? '–' }}</bdi></template>
        <template #empty>
          <UiEmptyState v-if="filtered" variant="filtered" :title="t('audit.noneFiltered')" :body="t('states.empty.auditFilteredBody')"><UiButton variant="secondary" @click="clearAll">{{ t('states.empty.clearFilter') }}</UiButton></UiEmptyState>
          <UiEmptyState v-else icon="book" :title="t('states.empty.auditTitle')" :body="t('states.empty.auditBody')" />
        </template>
        <template #error><UiErrorState :message="t('states.error.list')" :retrying="loading" @retry="load()" /></template>
      </HqTable>
    </div>

    <template v-if="picked" #aside>
      <UiEndPanel :title="picked.action" :subtitle="t('wa.cairo', { when: when(picked.at) })" @close="picked = null">
        <UiEndPanelSection :title="t('wa.event')">
          <HqFacts>
            <HqFact v-if="picked.action === 'request'" :label="t('audit.what')"><HqCode :value="auditSummary(picked)" /></HqFact>
            <HqFact :label="t('audit.who')"><bdi class="break-all">{{ picked.actor === 'system' ? t('users.sec.system') : picked.actor }}</bdi></HqFact>
            <HqFact v-if="picked.target?.id" :label="t('audit.target')">{{ typeLabel(picked.target.type) }}<NuxtLink v-if="targetLink(picked)" :to="targetLink(picked)!" class="block font-mono text-xs break-all text-indigo hover:underline">{{ picked.target.id }}</NuxtLink><span v-else class="block font-mono text-xs break-all">{{ picked.target.id }}</span></HqFact>
            <HqFact :label="t('audit.where')"><bdi dir="ltr">{{ network(picked) ?? '–' }}</bdi></HqFact>
            <HqFact :label="t('audit.stepUp')"><UiChip :tone="picked.step_up ? 'ok' : 'mute'">{{ t(picked.step_up ? 'audit.stepUpYes' : 'audit.stepUpNo') }}</UiChip></HqFact>
          </HqFacts>
        </UiEndPanelSection>
        <UiEndPanelSection v-if="picked.reason || summaryParts(picked.data_summary).length" :title="t('audit.details')">
          <HqFacts v-if="summaryParts(picked.data_summary).length"><HqFact v-for="p in summaryParts(picked.data_summary)" :key="p.kind" :label="p.kind === 'change' ? t('wa.changed') : t(`audit.detail.${p.kind}`)"><bdi class="break-all">{{ p.kind === 'change' ? `${p.from} → ${p.to}` : p.kind === 'checks' ? p.checks.map(checkLabel).join(t('audit.detail.sep')) : p.value }}</bdi></HqFact></HqFacts>
          <p v-if="picked.reason" class="mt-1.5"><span class="block text-caption text-muted">{{ t('actions.reason') }}</span><span dir="auto">“{{ picked.reason }}”</span></p>
        </UiEndPanelSection>
        <UiEndPanelSection v-if="around.length" :title="t('audit.around')">
          <ul class="flex flex-col gap-2"><li v-for="e in around" :key="e.id"><button type="button" class="text-start" @click="pick(e)"><HqCode :value="auditSummary(e)" /><span class="block text-caption text-muted">{{ when(e.at) }} · {{ t(e.actor === picked.actor ? 'audit.sameStaff' : 'audit.sameTarget') }}</span></button></li></ul>
        </UiEndPanelSection>
        <UiButton v-if="picked.workspace_id && filters.workspace !== picked.workspace_id" size="sm" variant="secondary" @click="set({ workspace: picked.workspace_id! })">{{ t('audit.byWorkspace') }}</UiButton>
      </UiEndPanel>
    </template>
  </UiFrame>
</template>
