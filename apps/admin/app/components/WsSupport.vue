<script setup lang="ts">
import type { components } from '~/types/api'

/** Support for one workspace (H27): the access the seller gives and its history, asking for it, their tickets, and staff's own notes. */
type Workspace = components['schemas']['AdminWorkspace']
type History = components['schemas']['AdminSupportAccessHistory']
type Ticket = components['schemas']['DeskTicket']
const props = defineProps<{ ws: Workspace }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const session = useAdminSession()
const api = useAdminApi()
const { when, num } = useWhen()

const history = ref<History | null>(null)
const historyFailed = ref(false)
async function loadHistory() {
  historyFailed.value = false
  try {
    history.value = (await adminCall(() => api.GET('/admin/workspaces/{workspace}/support-access', { params: { path: { workspace: props.ws.id } } }))).data
  } catch {
    historyFailed.value = !history.value // read again by itself: what is there stays
  }
}
// the desk has no filter by workspace: its search matches the name, and the answer is narrowed to this workspace's id
const tickets = ref<Ticket[] | null>(null)
const ticketsFailed = ref(false)
const mayDesk = computed(() => session.can('platform.desk.view'))
async function loadTickets() {
  if (!mayDesk.value) return
  ticketsFailed.value = false
  try {
    const res = await adminCall(() => api.GET('/admin/desk/tickets', { params: { query: { view: 'all', q: props.ws.name, per_page: 100 } } }))
    tickets.value = res.data.filter((x) => x.workspace_id === props.ws.id)
  } catch {
    ticketsFailed.value = !tickets.value
  }
}
onMounted(() => { loadHistory(); loadTickets() })
useLive('support_access', loadHistory, { gap: 2_000 })
useLive('desk', loadTickets, { gap: 5_000 })
/** The desk opens on this workspace's tickets: its search is kept in the tab, not in the address (a name is not for the history). */
function deskFor() {
  useState('desk-view').value = 'all'
  useState('desk-q').value = props.ws.name
}
const openTickets = computed(() => (tickets.value ?? []).filter((x) => ['new', 'open', 'waiting'].includes(x.status)).length)
const access = computed(() => props.ws.support_access)
const lines = computed(() => [
  ...(history.value?.requests ?? []).map((r) => ({ id: r.id, at: r.requested_at, title: t('access.asked', { mode: t(`access.modes.${r.mode}`), duration: t(`access.durations.${r.duration}`) }), sub: [r.requested_by, t(`access.states.${r.state}`)] })),
  ...(history.value?.grants ?? []).map((g) => ({ id: g.id, at: g.granted_at, title: t('access.granted', { mode: t(`access.modes.${g.mode}`) }), sub: [g.granted_by, g.ended ? t(`access.ended.${g.ended}`, { when: when(g.ended_at) }) : t('access.untilShort', { when: when(g.expires_at) })] })),
].sort((a, b) => (b.at ?? '').localeCompare(a.at ?? '')))
const columns = computed<HqColumn[]>(() => [
  { id: 'subject', label: t('desk.subject'), primary: true },
  { id: 'status', label: t('desk.status') },
  { id: 'assignee', label: t('desk.assignee') },
  { id: 'updated_at', label: t('desk.updated'), class: 'text-muted' },
])
function asked() {
  loadHistory()
  emit('changed')
}
</script>

<template>
  <WsTab>
    <HqCard :title="t('access.title')">
      <template #end><UiChip :tone="access.active ? 'ok' : access.pending_request ? 'warn' : 'mute'">{{ access.active ? t(`access.modes.${access.active.mode}`) : t(access.pending_request ? 'access.notAnswered' : 'access.none') }}</UiChip></template>
      <p>
        <template v-if="access.active">{{ t('access.until', { when: when(access.active.expires_at), by: access.active.granted_by ?? '–' }) }}</template>
        <template v-else-if="access.pending_request">{{ t('access.pending', { by: access.pending_request.requested_by, when: when(access.pending_request.expires_at) }) }}</template>
        <template v-else>{{ t('access.hint') }}</template>
      </p>
      <div v-if="session.can('platform.support.session')" class="mt-4 border-t border-line pt-4">
        <h3 class="mb-2.5 font-semibold">{{ t(access.pending_request || access.active ? 'access.askAgain' : 'access.request') }}</h3>
        <AccessForm :workspace-id="ws.id" @done="asked" />
      </div>
    </HqCard>
    <HqCard v-if="mayDesk" :title="t('desk.tickets')" :sub="tickets ? t('desk.ticketsLine', { n: num(tickets.length), open: num(openTickets) }) : undefined" flush>
      <template #end><NuxtLink to="/desk" class="text-caption font-medium text-indigo hover:underline" @click="deskFor">{{ t('desk.openDesk') }}</NuxtLink></template>
      <UiErrorState v-if="ticketsFailed" compact :message="t('states.error.list')" @retry="loadTickets" />
      <UiSkeletonRows v-else-if="!tickets" shape="table" :rows="3" />
      <UiEmptyState v-else-if="!tickets.length" compact icon="chat" :title="t('desk.noTickets')" />
      <div v-else class="min-w-0">
        <HqTable :caption="t('desk.tickets')" :columns="columns" :rows="tickets" :row-to="(x) => `/desk/${x.id}`" class="md:rounded-none md:border-0">
          <template #phone="{ row }"><HqRow :to="`/desk/${row.id}`" :title="row.subject" :lines="[[`#${row.number}`, row.assignee?.name ?? t('desk.nobody'), when(row.updated_at)]]"><template #end><UiChip :tone="chipOf(deskStatusTone[row.status])">{{ t(`desk.statuses.${row.status}`) }}</UiChip></template></HqRow></template>
          <template #cell-subject="{ row }"><bdi>#{{ row.number }}</bdi> · <span dir="auto">{{ row.subject }}</span></template>
          <template #cell-status="{ row }"><UiChip :tone="chipOf(deskStatusTone[row.status])">{{ t(`desk.statuses.${row.status}`) }}</UiChip></template>
          <template #cell-assignee="{ row }"><HqPerson v-if="row.assignee" :name="row.assignee.name" /><span v-else class="text-muted">{{ t('desk.nobody') }}</span></template>
          <template #cell-updated_at="{ row }">{{ when(row.updated_at) }}</template>
        </HqTable>
      </div>
    </HqCard>
    <template #side>
      <NotesPanel subject-type="workspace" :subject-id="ws.id" />
      <HqCard :title="t('access.history')">
        <p v-if="historyFailed" class="text-muted">{{ t('users.sec.failed') }}</p>
        <UiSkeletonRows v-else-if="!history" shape="lines" :rows="3" />
        <p v-else-if="!lines.length" class="text-muted">{{ t('access.noHistory') }}</p>
        <ul v-else class="divide-y divide-line-soft"><li v-for="l in lines" :key="l.id" class="py-2 first:pt-0 last:pb-0">{{ l.title }}<span class="block text-caption text-muted"><bdi>{{ l.sub[0] ?? '–' }}</bdi> · {{ when(l.at) }} · {{ l.sub[1] }}</span></li></ul>
        <p class="mt-2.5 text-caption text-muted">{{ t('access.historyHint') }}</p>
      </HqCard>
    </template>
  </WsTab>
</template>
