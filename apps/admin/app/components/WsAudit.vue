<script setup lang="ts">
import type { components } from '~/types/api'

/** What happened to a workspace, by whom (H28): Trik staff's actions and its own team's, one list. Facts only: never raw data, a message or a full address. */
type Event = components['schemas']['AdminWorkspaceAuditEvent']
const props = defineProps<{ ws: components['schemas']['AdminWorkspace'] }>()
const { t, te } = useI18n()
const session = useAdminSession()
const { when } = useWhen()

const who = ref('all')
const days = ref('30')
const action = ref('')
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
    const res = await adminCall(() => useAdminApi().GET('/admin/workspaces/{workspace}/audit', { params: { path: { workspace: props.ws.id }, query: { per_page: 50, who: who.value as 'all', days: Number(days.value), ...(action.value.trim() ? { action: action.value.trim() } : {}), ...(cursor ? { cursor } : {}) } } }))
    if (mine !== run) return
    items.value = cursor ? [...items.value, ...res.data] : res.data
    next.value = res.meta?.next_cursor ?? null
  } catch {
    if (mine !== run) return
    if (cursor) useToast().error(t('states.error.more'))
    else { items.value = []; next.value = null; failed.value = true }
  } finally {
    if (mine === run) { loading.value = false; loadingMore.value = false }
  }
}
onMounted(() => load())
watch([who, days], () => load())
useLive(['workspaces', 'features', 'support_access'], async () => {
  const mine = run
  if (loading.value || loadingMore.value || items.value.length > 50 || action.value.trim()) return
  const res = await adminCall(() => useAdminApi().GET('/admin/workspaces/{workspace}/audit', { params: { path: { workspace: props.ws.id }, query: { per_page: 50, who: who.value as 'all', days: Number(days.value) } } }), false, true)
  if (mine !== run) return
  items.value = res.data
  next.value = res.meta?.next_cursor ?? null
}, { gap: 10_000 })
const sides = computed(() => (['all', 'staff', 'team'] as const).map((s) => ({ id: s, label: t(`wa.who.${s}`) })))
const periods = computed(() => ['7', '30', '90', '365'].map((d) => ({ value: d, label: t('wa.lastDays', { n: d }, Number(d)) })))
const facts = (e: Event) => Object.entries(e.data_summary ?? {}).filter(([, v]) => v !== '')
const KEYS: Record<string, string> = { from: 'wa.fact.from', to: 'wa.fact.to', role: 'states.staff.role', status: 'workspace.state', mode: 'wa.fact.mode', duration: 'wa.fact.duration' }
const factLabel = (k: string) => (KEYS[k] ? t(KEYS[k]) : k)
const factValue = (k: string, v: string) => (k === 'mode' && te(`access.modes.${v}`) ? t(`access.modes.${v}`) : k === 'duration' && te(`access.durations.${v}`) ? t(`access.durations.${v}`) : v)
const roleWord = (r: string) => (te(`workspace.roles.${r}`) ? t(`workspace.roles.${r}`) : r)
/** "off → on · Mode: View only" */
const line = (e: Event) => {
  const all = facts(e)
  const [from, to] = ['from', 'to'].map((k) => all.find(([x]) => x === k)?.[1])
  return [...(from && to ? [`${from} → ${to}`] : []), ...all.filter(([k]) => !(from && to && (k === 'from' || k === 'to'))).map(([k, v]) => `${factLabel(k)}: ${factValue(k, v)}`)].join(' · ')
}
const columns = computed<HqColumn[]>(() => [
  { id: 'at', label: t('audit.when'), class: 'text-muted unstacked:whitespace-nowrap' },
  { id: 'who', label: t('audit.who') },
  { id: 'action', label: t('audit.what'), primary: true },
  { id: 'details', label: t('audit.details') },
  { id: 'network', label: t('wa.network'), class: 'text-muted' },
])
const picked = ref<Event | null>(null)
const panel = ref(false)
function pick(e: Event) {
  picked.value = e
  panel.value = true
}
async function copy(e: Event) {
  const text = [when(e.at), e.actor ?? 'system', e.action, line(e), e.reason ? `“${e.reason}”` : '', e.network ?? ''].filter(Boolean).join('\n')
  try { await navigator.clipboard.writeText(text); useToast().success(t('states.copied')) } catch { useToast().error(t('states.copyFailed')) }
}
</script>

<template>
  <WsTab v-model:open="panel" :panel-label="t('wa.event')">
    <template #bar>
      <HqFilterBar :label="t('ff.filters')">
        <UiSearchField v-model="action" class="w-full md:w-72" :label="t('wa.action')" :placeholder="t('wa.actionHint')" @search="load()" />
        <UiFilterChips v-model="who" :label="t('audit.who')" :chips="sides" class="max-w-full" />
        <HqFilter v-model="days" :label="t('wa.period')" :options="periods" sticky />
        <template v-if="session.can('platform.audit.view')" #end><NuxtLink :to="{ path: '/audit', query: { workspace_id: ws.id } }" class="font-medium text-indigo hover:underline">{{ t('wa.inLog') }}</NuxtLink></template>
      </HqFilterBar>
    </template>
    <HqTable
      :caption="t('workspace.tabs.audit')" :columns="columns" :rows="items" clickable :loading="loading" :error="failed" :current="picked?.id"
      :loaded="items.length" :has-more="!!next && !loading" :loading-more="loadingMore" @load-more="next && load(next)" @row-click="pick"
    >
      <template #phone="{ row }"><HqRow press :end="when(row.at)" :lines="[[line(row), row.reason && `“${row.reason}”`]]" @press="pick(row)"><template #title><bdi>{{ (row.source === 'staff' ? row.actor?.split('@')[0] : row.actor) ?? t('users.sec.system') }}</bdi> <UiChip v-if="row.source === 'staff'" tone="info">{{ t('shell.staff') }}</UiChip></template><HqCode :value="row.action" /><bdi class="text-caption text-muted" dir="ltr">{{ row.network }}</bdi></HqRow></template>
      <template #cell-at="{ row }">{{ when(row.at) }}</template>
      <template #cell-who="{ row }"><span v-if="row.source === 'staff'" class="inline-flex flex-wrap items-center gap-1.5"><HqPerson :name="row.actor" /><UiChip tone="info">{{ t('shell.staff') }}</UiChip></span><span v-else><bdi class="font-medium">{{ row.actor ?? t('users.sec.system') }}</bdi><span v-if="row.actor_role" class="block text-caption text-muted">{{ roleWord(row.actor_role) }}</span></span></template>
      <template #cell-action="{ row }"><button type="button" class="text-start hover:underline" @click="pick(row)"><HqCode :value="row.action" /></button></template>
      <template #cell-details="{ row }"><span class="break-words">{{ line(row) }}<span v-if="row.reason" dir="auto"> “{{ row.reason }}”</span><span v-if="!line(row) && !row.reason" class="text-muted">–</span></span></template>
      <template #cell-network="{ row }"><bdi class="font-mono text-caption" dir="ltr">{{ row.network ?? '–' }}</bdi></template>
      <template #empty>
        <UiEmptyState v-if="action || who !== 'all'" variant="filtered" :title="t('audit.noneFiltered')" :body="t('states.empty.auditFilteredBody')"><UiButton variant="secondary" @click="action = ''; who === 'all' ? load() : (who = 'all')">{{ t('states.empty.clearFilter') }}</UiButton></UiEmptyState>
        <UiEmptyState v-else icon="book" :title="t('wa.none')" :body="t('wa.noneBody')" />
      </template>
      <template #error><UiErrorState :message="t('states.error.list')" :retrying="loading" @retry="load()" /></template>
    </HqTable>
    <p class="text-caption text-muted">{{ t('wa.hint') }}</p>

    <template v-if="picked" #panel>
      <UiEndPanel :title="picked.action" :subtitle="t('wa.cairo', { when: when(picked.at) })" @close="picked = null">
        <UiEndPanelSection :title="t('audit.who')">
          <HqFacts>
            <HqFact :label="t(picked.source === 'staff' ? 'shell.staff' : 'workspace.member')"><bdi>{{ picked.actor ?? t('users.sec.system') }}</bdi></HqFact>
            <HqFact v-if="picked.actor_role" :label="t('states.staff.role')" :value="roleWord(picked.actor_role)" />
            <HqFact :label="t('wa.network')"><bdi dir="ltr">{{ picked.network ?? '–' }}</bdi></HqFact>
          </HqFacts>
        </UiEndPanelSection>
        <UiEndPanelSection :title="t('wa.changed')">
          <HqFacts>
            <HqFact v-for="[k, v] in facts(picked)" :key="k" :label="factLabel(k)" :value="factValue(k, v)" />
            <HqFact v-if="picked.target?.id" :label="t('audit.target')"><span>{{ picked.target.type }}</span> <HqCode :value="picked.target.id" /></HqFact>
          </HqFacts>
          <p v-if="picked.reason" class="mt-2"><span class="block text-caption text-muted">{{ t('actions.reason') }}</span><span dir="auto">“{{ picked.reason }}”</span></p>
          <p v-if="!facts(picked).length && !picked.reason && !picked.target?.id" class="text-muted">{{ t('wa.nothing') }}</p>
        </UiEndPanelSection>
        <NuxtLink v-if="picked.subject_user_id && session.can('platform.users.view')" :to="`/users/${picked.subject_user_id}`" class="text-caption font-medium text-indigo hover:underline">{{ t('workspace.openUser') }}</NuxtLink>
        <div><UiButton size="sm" variant="secondary" @click="copy(picked)"><UiIcon name="copy" :size="14" />{{ t('wa.copy') }}</UiButton></div>
      </UiEndPanel>
    </template>
  </WsTab>
</template>
