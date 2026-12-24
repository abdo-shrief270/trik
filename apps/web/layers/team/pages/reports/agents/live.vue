<script setup lang="ts">
import type { components } from '~/types/api'
import type { ReportKpi } from '../../../../analytics/components/ReportKpis.vue'
import { clockOffset, loadTone, minutesSince, shiftUntil, sortLive } from '../../../utils/team'

/**
 * The live view (W28, #277): who is here, how loaded they are and which customers wait right now, asked again every ten
 * seconds while the page is on screen and at once when someone's status changes. Picking a person shows who waits for them.
 */
type Live = components['schemas']['SupervisionLive']
type Agent = Live['agents'][number]

const { t, num, time, locale } = useReportText()
const { can } = usePermissions()
const { enabled } = useFeatures()
const { timeZone } = useWorkspaceSettings()
const { teams, nameOf: teamName } = useTeams()
const phone = usePhone()
const session = useSessionStore()

const tick = ref(0)
const report = useReport<Live>('live', () => useApi().GET('/team/supervision/live', { params: inWorkspace() }))
const { byId, roleOf } = useTeamPeople([tick])
// who has a customer past the target: the API knows the opening hours and which target counts, the minutes on screen don't
const overdueChats = useReportExtra('live-overdue', () => can('inbox.conversations.view') && enabled('inbox'), () => useApi().GET('/inbox/conversations', { params: { ...inWorkspace(), query: { overdue: true, status: 'open', snoozed: 'include', per_page: 100 } } }), [tick], true)
const overdueFor = computed(() => new Set((overdueChats.data.value?.data ?? []).map((c) => c.assignee_id)))
const inboxReports = () => can('analytics.reports.view') && enabled('inbox')
const times = useReportExtra('live-times', inboxReports, () => useApi().GET('/team/response-times', { params: { ...inWorkspace(), query: {} } }), [tick], true)
const performanceOn = () => enabled('reports') && can('analytics.reports.view')
const today = computed(() => todayIn(timeZone.value))
// the busiest of these reads: every five minutes is enough for "today"
const slow = ref(0)
const performance = useReportExtra('live-today', performanceOn, () => useApi().GET('/analytics/agents', { params: { ...inWorkspace(), query: { from: today.value, to: today.value } } }), [today, slow], true)

// the last answer stays on screen while the next one is asked for; `at` is when it came
const last = shallowRef<Live | null>(null)
watch(() => session.workspaceId, () => (last.value = null))
const data = computed(() => report.data.value ?? last.value)
// a failed round is only a word in the top bar; the page's own error is for when there is nothing to show
const shownReport = { ...report, data, failed: computed(() => report.failed.value && !data.value), pending: computed(() => report.pending.value && !data.value) }
// waits are counted on the server's clock: a computer that is ten minutes off must not add ten minutes to every wait
const offset = ref(0)
watch(() => times.data.value?.data.to, (to) => (offset.value = clockOffset(to, Date.now())))
const clock = () => Date.now() + offset.value
const at = ref(clock())
const now = ref(clock())
let asking = false
/** No permission, the feature turned off, a suspended workspace: asking again every ten seconds changes nothing. */
const refused = computed(() => [403, 404, 423].includes(report.error.value?.status ?? 0))
async function refresh() {
  if (asking || refused.value || document.visibilityState !== 'visible') return
  asking = true
  try { await report.refresh() } finally { asking = false }
}
watch(() => report.data.value, (d) => { if (d) { last.value = d; at.value = now.value = clock() } })
// the extras (names, targets) move slower than the queue: every sixth round, and after a move
let round = 0
let poll: ReturnType<typeof setInterval> | undefined
onMounted(() => (poll = setInterval(() => {
  now.value = clock()
  if (refused.value || document.visibilityState !== 'visible') return
  if (++round % 6 === 0) tick.value++
  if (round % 30 === 0) slow.value++
  void refresh()
}, 10_000)))
// back from another tab: what is on screen is as old as the time away
const back = () => { if (document.visibilityState === 'visible') { now.value = clock(); void refresh() } }
onMounted(() => document.addEventListener('visibilitychange', back))
onBeforeUnmount(() => { clearInterval(poll); document.removeEventListener('visibilitychange', back) })
const soon = settle(() => refresh(), 1500)
onRealtime((e) => { if (e.type === 'agent.status_changed' || e.type === 'conversation.response_overdue' || e.type === 'resync') soon() })
function moved() { tick.value++; void refresh() }

const team = ref('')
const onShift = ref(false)
const teamOptions = computed(() => [{ value: '', label: t('reports.agents.allTeams') }, ...teams.value.map((x) => ({ value: x.id, label: x.name }))])
const agents = computed(() => {
  const members = teams.value.find((x) => x.id === team.value)?.member_ids
  return sortLive((data.value?.agents ?? []).filter((a) => (!members || members.includes(a.user_id)) && (!onShift.value || a.on_shift)))
})
const picked = ref<string | null>(null)
const panel = ref(false)
const agent = computed(() => data.value?.agents.find((a) => a.user_id === picked.value) ?? null)
function pick(id: string | null) {
  picked.value = phone.value && picked.value === id ? null : id
  panel.value = !!id
}

const nameOf = (a: Agent) => a.name ?? t('reports.agents.unnamed')
const waitMinutes = (iso: string | null) => minutesSince(iso, now.value)
const wait = (iso: string | null) => { const m = waitMinutes(iso); return m === null ? '—' : time(m * 60) }
const kpis = computed<ReportKpi[]>(() => {
  const d = data.value
  if (!d) return []
  const online = d.agents.filter((a) => a.status === 'online').length
  const away = d.agents.filter((a) => a.status === 'away')
  const waiting = d.agents.reduce((n, a) => n + a.awaiting_reply, 0)
  const longest = sortLive(d.agents)[0]?.oldest_awaiting_since ?? null
  const overdue = times.data.value?.data.overdue_now
  return [
    { id: 'online', label: t('agentStatus.online'), value: t('reports.live.of', { n: num(online), max: num(d.agents.length) }), hint: away.length === 1 ? t('reports.live.oneAway', { name: nameOf(away[0]!) }) : away.length ? t('reports.live.away', { n: num(away.length) }) : undefined },
    { id: 'waiting', label: t('reports.live.waiting'), value: waiting, hint: longest ? t('reports.live.longest', { v: wait(longest) }) : d.queue.unassigned ? undefined : t('reports.live.nobodyWaits') },
    ...(overdue === undefined ? [] : [{ id: 'overdue', label: t('responseTimes.overdueNow'), value: overdue, tone: overdue ? 'danger' as const : 'default' as const, ...(overdue && can('inbox.conversations.view') ? { link: { to: { path: '/inbox', query: { od: '1' } }, label: t('reports.agents.seeWaiting') } } : {}) }]),
    { id: 'queue', label: t('reports.live.unassigned'), value: d.queue.unassigned, hint: d.queue.oldest_waiting_since ? t('reports.live.oldest', { v: wait(d.queue.oldest_waiting_since) }) : undefined },
  ]
})
const local = computed(() => ({ day: todayIn(timeZone.value, new Date(now.value)), time: new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: timeZone.value }).format(new Date(now.value)) }))
const rows = computed(() => agents.value.map((a) => {
  const person = byId(a.user_id)
  const until = shiftUntil(person?.shift, local.value)
  const first = performance.data.value?.data.agents.find((p) => p.user_id === a.user_id)?.first_response_median_seconds
  const since = person?.status === a.status ? person.status_changed_at : null
  return {
    id: a.user_id, a, name: nameOf(a), role: roleOf(a.user_id, a.role), status: a.status, statusText: t(`agentStatus.${a.status}`, a.status), since: since ? t('reports.live.since', { at: todayIn(timeZone.value, new Date(since)) === today.value ? formatTime(since, locale.value, timeZone.value) : formatDate(since, locale.value, 'short', timeZone.value) }) : '',
    shift: !a.on_shift ? t('reports.live.offShift') : until ? t('reports.live.until', { at: until }) : t('reports.live.onShift'), open: num(a.open_conversations), max: a.effective_capacity, waiting: num(a.awaiting_reply), longest: wait(a.oldest_awaiting_since), late: a.awaiting_reply > 0 && overdueFor.value.has(a.user_id), first: time(first),
  }
}))
const { shown, left, more } = useMore(() => rows.value, 50, () => `${team.value}${onShift.value}`)
const DOT: Record<string, string> = { online: 'bg-online', away: 'bg-risk-medium', offline: 'bg-line-strong' }
const TONE: Record<string, 'ok' | 'warn' | 'mute'> = { online: 'ok', away: 'warn', offline: 'mute' }
const columns = computed(() => [
  { id: 'name', label: t('reports.agents.agent') }, { id: 'status', label: t('reports.campaigns.status') }, { id: 'shift', label: t('reports.live.shift'), class: 'whitespace-nowrap' }, { id: 'open', label: t('reports.live.openChats'), numeric: true }, { id: 'waiting', label: t('reports.live.waiting'), numeric: true }, { id: 'longest', label: t('reports.live.longestWait'), numeric: true },
  ...(performanceOn() ? [{ id: 'first', label: t('reports.live.firstToday'), numeric: true }] : []),
])
const queue = computed(() => (data.value?.queue.by_team ?? []).map((q) => ({ id: q.team_id ?? 'none', team: q.team_id ? teamName(q.team_id) ?? t('reports.live.team') : t('reports.live.noTeam'), n: q.unassigned })).sort((a, b) => b.n - a.n))
const queueLink = (id: string) => ({ path: '/inbox', query: { f: 'unassigned', team: id } })
</script>

<template>
  <ReportsFrame v-model:aside-open="panel" report="agents" :ranged="false" help="team-and-hours" :help-label="t('reports.live.help')" :sub="t('reports.live.sub')" :aside-label="agent ? nameOf(agent) : undefined">
    <template #actions>
      <span class="inline-flex items-center gap-1.5 text-caption text-muted max-md:order-last max-md:w-full"><span class="size-2 rounded-pill" :class="report.failed.value ? 'bg-risk-medium' : 'bg-online'" aria-hidden="true" />{{ t(report.failed.value ? 'reports.live.stopped' : 'reports.live.updated', { at: formatTime(new Date(at), locale, timeZone) }) }}</span>
    </template>
    <template #before><TeamTabs current="live" /></template>
    <ReportBody :report="shownReport">
      <div v-if="data" class="space-y-4">
        <ReportKpis :items="kpis" :label="t('reports.team.live')" phone="cards" />

        <UiCard flush class="overflow-hidden max-md:!border-0 max-md:[&>header]:px-0" :title="t('reports.live.team')" :description="t('reports.live.sorted')">
          <template #actions><ReportChip v-if="teams.length" v-model="team" :label="t('reports.agents.team')" :options="teamOptions" /><UiButton size="sm" variant="secondary" class="max-md:h-9" :class="onShift ? '!border-indigo-soft !bg-indigo-soft !text-indigo-strong' : ''" :aria-pressed="onShift" @click="onShift = !onShift">{{ t('reports.live.onShiftOnly') }}</UiButton></template>
          <UiEmptyState v-if="!rows.length" compact :variant="team || onShift ? 'filtered' : 'default'" icon="users" :title="t(team || onShift ? 'reports.live.nobody' : 'reports.live.noAgents')"><UiButton v-if="team || onShift" size="sm" variant="secondary" @click="team = ''; onShift = false">{{ t('ui.filters.clear') }}</UiButton></UiEmptyState>
          <ul v-else-if="phone" class="divide-y divide-line-soft">
            <li v-for="r in shown" :key="r.id" :class="picked === r.id ? '-mx-4 bg-surface-selected px-4' : ''">
              <button type="button" class="flex w-full gap-3 py-3 text-start" :aria-expanded="picked === r.id" @click="pick(r.id)">
                <span class="relative shrink-0 self-start"><UiAvatar :id="r.id" :name="r.name" /><span class="absolute -end-0.5 -bottom-0.5 size-3 rounded-pill border-2 border-surface" :class="DOT[r.status]" aria-hidden="true" /></span>
                <span class="min-w-0 flex-1">
                  <span class="block"><bdi class="font-semibold">{{ r.name }}</bdi><span v-if="r.role" class="text-muted"> · {{ r.role }}</span></span>
                  <span class="block text-caption text-muted">{{ r.statusText }} {{ r.since }} · {{ r.shift }}</span>
                  <span class="mt-1 flex flex-wrap gap-x-3 gap-y-0.5 text-caption text-muted"><span>{{ t('reports.live.openChats') }} <b class="font-semibold text-ink">{{ r.max ? t('reports.live.of', { n: r.open, max: num(r.max) }) : r.open }}</b></span><span>{{ t('reports.live.waiting') }} <b class="font-semibold text-ink">{{ r.waiting }}</b></span><span>{{ t('reports.live.longestWait') }} <b class="font-semibold" :class="r.late ? 'text-danger' : 'text-ink'">{{ r.longest }}</b></span></span>
                </span>
                <UiIcon name="chevronDown" :size="16" class="mt-1 shrink-0 text-muted" :class="{ 'rotate-180': picked === r.id }" />
              </button>
              <LiveAgentPanel v-if="picked === r.id" inline :agent="r.a" :agents="data.agents" :now="now" :tick="tick" @moved="moved" />
            </li>
          </ul>
          <UiTable v-else class="!rounded-none !border-0" :caption="t('reports.live.team')" :columns="columns" :rows="shown" clickable :current="picked" @row-click="(r) => pick(r.id)">
            <template #cell-name="{ row }">
              <button type="button" class="relative flex items-center gap-2.5 text-start hit-44" :aria-expanded="picked === row.id" @click="pick(row.id)">
                <span class="relative shrink-0"><UiAvatar :id="row.id" :name="row.name" size="xs" /><span class="absolute -end-1 -bottom-1 size-2.5 rounded-pill border-2 border-surface" :class="DOT[row.status]" aria-hidden="true" /></span>
                <span class="min-w-0"><span class="block max-w-44 truncate font-semibold" :title="row.name"><bdi>{{ row.name }}</bdi></span><span class="block text-caption text-muted">{{ row.role }}</span></span>
              </button>
            </template>
            <template #cell-status="{ row }"><span class="flex flex-wrap items-center gap-x-1.5"><UiChip :tone="TONE[row.status] ?? 'mute'">{{ row.statusText }}</UiChip><span class="text-caption whitespace-nowrap text-muted">{{ row.since }}</span></span></template>
            <template #cell-open="{ row }"><span class="inline-flex items-center gap-2.5 whitespace-nowrap"><UiProgress v-if="row.max" class="w-[70px]" :value="row.a.open_conversations" :max="row.max" :label="t('reports.live.openChats')" :value-text="t('reports.live.of', { n: row.open, max: num(row.max) })" :tone="loadTone(row.a.open_conversations, row.max)" /><span><b class="font-semibold">{{ row.open }}</b><span class="text-muted">{{ ' ' }}{{ row.max ? t('reports.live.ofMax', { max: num(row.max) }) : `· ${t('reports.live.noLimit')}` }}</span></span></span></template>
            <template #cell-longest="{ row }"><span :class="{ 'font-semibold text-danger': row.late }">{{ row.longest }}</span></template>
          </UiTable>
          <ReportMore :left="left" @more="more" />
        </UiCard>

        <UiCard flush class="overflow-hidden" :title="t('reports.live.queue')" :description="t('reports.live.queueSub')">
          <template v-if="can('workspace.teams.view')" #actions><NuxtLink :to="{ path: '/settings/team-hours', query: { tab: 'assignment' } }" class="relative text-caption text-indigo hit-44 hover:underline">{{ t('reports.live.rules') }}</NuxtLink></template>
          <p v-if="!data.queue.unassigned" class="px-4 py-3 text-muted">{{ t('reports.live.queueEmpty') }}</p>
          <ul v-else class="divide-y divide-line-soft px-4"><li v-for="q in queue" :key="q.id" class="flex items-center justify-between gap-3 py-2.5"><bdi class="min-w-0 truncate" :class="{ 'text-muted': q.id === 'none' }">{{ q.team }}</bdi><span class="flex items-center gap-4"><span class="tabular-nums">{{ t('reports.live.chats', { v: num(q.n) }, q.n) }}</span><NuxtLink v-if="q.n && can('inbox.conversations.view')" :to="queueLink(q.id)" class="relative text-indigo hit-44 hover:underline">{{ t('inbox.mentions.open') }}</NuxtLink></span></li></ul>
        </UiCard>
        <p class="text-caption text-muted">{{ t('reports.live.note') }}</p>
      </div>
    </ReportBody>
    <template v-if="agent && data && !phone" #aside><LiveAgentPanel :agent="agent" :agents="data.agents" :now="now" :tick="tick" @moved="moved" @close="pick(null)" /></template>
  </ReportsFrame>
</template>
