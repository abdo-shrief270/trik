<script setup lang="ts">
import type { components } from '~/types/api'
import type { ReportFact } from '../../../components/ReportFacts.vue'
import type { ReportKpi } from '../../../components/ReportKpis.vue'

/**
 * Team performance (W22, #143): who answered how many customers, how fast, and how many orders they confirmed.
 * Supervisors, admins and owners see the team; an agent sees only their own numbers (`scope: own`), as a short
 * personal summary rather than a one-row table. The response times (#231) are the period's, from the same days.
 */
type Report = components['schemas']['AgentPerformanceReport']

const { t, num, money, time, locale } = useReportText()
const { can } = usePermissions()
const { enabled, view } = useFeatures()
const { range, key, timeZone } = useReportRange({ max: 92 })
const phone = usePhone()
const { lateCount, hasTarget } = useResponseTargets()

const report = useReport<Report>('agents', () => useApi().GET('/analytics/agents', { params: { ...inWorkspace(), query: { ...range.value } } }), [key])
const { data } = report
// how long first replies took on average, and who waits past the target right now: where the inbox is on
const times = useReportExtra('response-times', () => enabled('inbox') && can('analytics.reports.view'), () => useApi().GET('/team/response-times', {
  params: { ...inWorkspace(), query: { from: dayBounds(range.value.from, timeZone.value)!.from, to: dayBounds(range.value.to, timeZone.value)!.to } },
}), [key])
const people = useReportExtra('team-roles', () => enabled('inbox') && can('workspace.members.view'), () => useApi().GET('/team/agents', { params: inWorkspace() }))
const roleOf = (id: string) => {
  const role = people.data.value?.data.find((a) => a.user_id === id)?.role
  return role ? t(`roles.${role}`, role) : ''
}

const own = computed(() => data.value?.scope === 'own')
const me = computed(() => (own.value ? data.value?.agents[0] ?? null : null))
const { teams } = useTeams()
const team = ref('')
const teamOptions = computed(() => [{ value: '', label: t('reports.agents.allTeams') }, ...teams.value.map((x) => ({ value: x.id, label: x.name }))])
const agents = computed(() => {
  const members = teams.value.find((x) => x.id === team.value)?.member_ids
  return [...(data.value?.agents ?? [])].filter((a) => !members || members.includes(a.user_id)).sort((a, b) => b.conversations_handled - a.conversations_handled)
})
const idle = computed(() => agents.value.every((a) => !a.conversations_handled && !a.messages_sent && !a.confirmations && !a.resolved))
const sum = (f: (a: Report['agents'][number]) => number | null) => agents.value.reduce((n, a) => n + (f(a) ?? 0), 0)
/** Without everyone's revenue (it needs its own permission) a team total would be wrong: none is shown. */
const revenue = computed(() => (agents.value.some((a) => a.confirmed_revenue_minor === null) ? null : sum((a) => a.confirmed_revenue_minor)))
const nameOf = (a: Report['agents'][number]) => a.name ?? t('reports.agents.unnamed')

const kpis = computed<ReportKpi[]>(() => {
  const r = own.value ? me.value : null
  if (r) {
    return [
      { id: 'handled', label: t('reports.agents.handled'), value: r.conversations_handled, hint: t('reports.agents.messages', { n: num(r.messages_sent) }, r.messages_sent) },
      { id: 'first', label: t('reports.agents.firstResponse'), value: time(r.first_response_median_seconds), hint: t('reports.agents.firstHint', { n: num(r.first_responses) }, r.first_responses) },
      { id: 'resolved', label: t('reports.agents.resolved'), value: r.resolved, hint: t('reports.agents.resolutionHint', { v: time(r.resolution_median_seconds) }) },
      { id: 'confirmations', label: t('reports.agents.confirmations'), value: r.confirmations, hint: money(r.confirmed_revenue_minor) },
    ]
  }
  const first = times.data.value?.data.first_response
  const missed = sum((a) => a.targets_missed)
  return [
    { id: 'handled', label: t('reports.agents.handled'), value: sum((a) => a.conversations_handled), hint: t('reports.agents.messagesTeam', { n: num(sum((a) => a.messages_sent)) }, sum((a) => a.messages_sent)) },
    ...(!team.value && first?.average_seconds != null ? [{ id: 'first', label: t('responseTimes.firstResponse'), value: time(first.average_seconds), hint: t('reports.agents.firstHint', { n: num(first.count) }, first.count ?? 0) }] : [{ id: 'resolved', label: t('reports.agents.resolved'), value: sum((a) => a.resolved) }]),
    { id: 'missed', label: t('reports.agents.missed'), value: lateCount(missed) ?? '–', tone: missed ? 'warning' : 'default', hint: t(!missed && hasTarget.value === false ? 'reports.agents.noTarget' : 'reports.agents.missedHint') },
    { id: 'confirmations', label: t('reports.agents.confirmedByTeam'), value: sum((a) => a.confirmations), hint: revenue.value === null ? undefined : money(revenue.value) },
  ]
})
/** Late answers as a pattern and not a slip: three or more, on enough customers to say so. */
const isLate = (a: Report['agents'][number]) => a.targets_missed >= 3 && a.conversations_handled >= 10 && a.targets_missed / a.conversations_handled >= 0.15
/** The person with the most of them. */
const late = computed(() => {
  const worst = [...agents.value].filter(isLate).sort((a, b) => b.targets_missed - a.targets_missed)[0]
  return worst ? { name: nameOf(worst), n: num(worst.targets_missed), m: num(worst.conversations_handled) } : null
})
const overdue = computed(() => times.data.value?.data.overdue_now ?? 0)
const liveOn = computed(() => view('supervision') === 'on' && can('team.supervision.view'))

const columns = computed(() => [
  { id: 'name', label: t('reports.agents.agent'), primary: true },
  { id: 'handled', label: t('reports.agents.handled'), numeric: true },
  { id: 'first', label: t('reports.agents.firstResponse'), numeric: true },
  { id: 'resolved', label: t('reports.agents.resolved'), numeric: true },
  { id: 'missed', label: t('reports.agents.missed'), numeric: true },
  { id: 'confirmations', label: t('reports.agents.confirmations'), numeric: true },
])
interface Line { id: string; name: string; role: string; handled: string; messages: string; first: string; firsts: string; resolved: string; resolution: string; missed: number; late: boolean; confirmations: string; revenue: string }
const lines = computed<Line[]>(() => agents.value.map((a) => ({
  id: a.user_id, name: nameOf(a), role: roleOf(a.user_id), handled: num(a.conversations_handled), messages: t('reports.agents.messages', { n: num(a.messages_sent) }, a.messages_sent), first: time(a.first_response_median_seconds), firsts: t('reports.agents.firstHint', { n: num(a.first_responses) }, a.first_responses),
  resolved: num(a.resolved), resolution: a.resolution_median_seconds === null ? '' : t('reports.agents.resolutionHint', { v: time(a.resolution_median_seconds) }), missed: a.targets_missed, late: isLate(a),
  confirmations: num(a.confirmations), revenue: a.confirmed_revenue_minor === null ? '' : money(a.confirmed_revenue_minor),
})))
const { shown, left, more } = useMore(() => lines.value, 50, () => `${key.value}${team.value}`)
const whole = computed<Line>(() => ({ id: 'all', name: t('reports.agents.whole'), role: '', handled: num(sum((a) => a.conversations_handled)), messages: '', first: '', firsts: '', resolved: num(sum((a) => a.resolved)), resolution: '', missed: sum((a) => a.targets_missed), late: false, confirmations: num(sum((a) => a.confirmations)), revenue: revenue.value === null ? '' : money(revenue.value) }))
const rows = computed(() => (lines.value.length > 1 ? [...shown.value, whole.value] : shown.value))
const wholeFacts = computed<ReportFact[]>(() => [
  { id: 'handled', label: t('reports.agents.handled'), value: whole.value.handled }, { id: 'resolved', label: t('reports.agents.resolved'), value: whole.value.resolved },
  { id: 'missed', label: t('reports.agents.missed'), value: num(lateCount(whole.value.missed)) }, { id: 'confirmations', label: t('reports.agents.confirmations'), value: whole.value.confirmations, note: whole.value.revenue || undefined },
])
const card = (r: Line) => [
  { id: 'first', label: t('reports.agents.firstResponse'), value: r.first, note: r.firsts, tone: '' },
  { id: 'missed', label: t('reports.agents.missed'), value: num(lateCount(r.missed)), note: r.messages, tone: r.late ? 'text-danger' : '' },
  { id: 'resolved', label: t('reports.agents.resolved'), value: r.resolved, note: r.resolution, tone: '' },
  { id: 'confirmations', label: t('reports.agents.confirmations'), value: r.confirmations, note: r.revenue, tone: '' },
]
</script>

<template>
  <ReportsFrame report="agents" help="reports-agents" :max-days="92" :sub="own ? t('reports.sub.agentsOwn') : t('reports.sub.agents')" export-as="agents">
    <template v-if="!own && teams.length" #filters><ReportChip v-model="team" :label="t('reports.agents.team')" :options="teamOptions" /></template>
    <template #before><TeamTabs current="performance" /></template>

    <ReportBody :report="report">
      <template v-if="data">
        <!-- An agent: their own numbers, and a plain word on why there is nobody else here -->
        <div v-if="own" class="space-y-4">
          <UiAlert tone="info" icon="eye" :title="t('reports.agents.own.title')">{{ t('reports.agents.own.body') }}</UiAlert>
          <UiCard v-if="!me || idle"><UiEmptyState variant="filtered" icon="inbox" :title="t('reports.agents.own.emptyTitle')" :body="t('reports.agents.own.emptyBody')" /></UiCard>
          <template v-else>
            <ReportKpis :items="kpis" :label="t('reports.agents.title')">
              <template #help-first><UiHelp :title="t('reports.agents.firstResponse')" :text="t('reports.agents.medianHelp')" :href="helpUrl('reports-agents', locale)" /></template>
            </ReportKpis>
            <UiAlert v-if="me.targets_missed > 0" tone="warning">{{ t('reports.agents.own.missed', { n: num(me.targets_missed) }, me.targets_missed) }}</UiAlert>
          </template>
        </div>

        <UiCard v-else-if="!agents.length || idle"><UiEmptyState variant="filtered" icon="user" :title="t('reports.empty.title')" :body="t('reports.empty.agents')"><UiButton v-if="team" variant="secondary" size="sm" @click="team = ''">{{ t('ui.filters.clear') }}</UiButton></UiEmptyState></UiCard>
        <div v-else class="space-y-4">
          <ReportKpis :items="kpis" :label="t('reports.agents.title')" />
          <UiAlert v-if="late || overdue" tone="warning">
            <template v-if="late">{{ t('reports.agents.late', late) }}</template>
            <template v-if="overdue">{{ ' ' }}{{ t(`reports.agents.overdue.${pluralForm(overdue, locale)}`, { n: num(overdue) }) }} <NuxtLink :to="{ path: '/inbox', query: { od: '1' } }" class="font-medium text-indigo hover:underline">{{ t('reports.agents.seeWaiting') }}</NuxtLink><template v-if="liveOn || can('workspace.teams.view')"> ·</template></template>
            <template v-if="liveOn || can('workspace.teams.view')">{{ ' ' }}<NuxtLink v-if="liveOn" to="/reports/agents/live" class="font-medium text-indigo hover:underline">{{ t('reports.agents.seeLive') }}</NuxtLink><template v-if="liveOn && can('workspace.teams.view')"> · </template><NuxtLink v-if="can('workspace.teams.view')" :to="{ path: '/settings/team-hours', query: { tab: 'panel' } }" class="font-medium text-indigo hover:underline">{{ t('reports.agents.checkHours') }}</NuxtLink></template>
          </UiAlert>

          <section v-if="phone" :aria-label="t('reports.agents.title')" class="space-y-2.5">
            <header class="flex items-start justify-between gap-3">
              <div><h2 class="font-semibold">{{ t('reports.agents.title') }}</h2><p class="text-caption text-muted">{{ t('reports.agents.sorted') }}</p></div>
              <NuxtLink v-if="can('workspace.teams.view')" :to="{ path: '/settings/team-hours', query: { tab: 'assignment' } }" class="relative text-indigo hit-44">{{ t('responseTimes.setTargets') }}</NuxtLink>
            </header>
            <article v-for="r in shown" :key="r.id" class="rounded-card border border-line bg-surface p-3.5">
              <header class="flex items-center gap-2.5 border-b border-line-soft pb-2.5">
                <UiAvatar :id="r.id" :name="r.name" size="md" />
                <div class="min-w-0 flex-1"><h3 class="font-semibold break-words"><bdi>{{ r.name }}</bdi></h3><p v-if="r.role" class="text-caption text-muted">{{ r.role }}</p></div>
                <p class="shrink-0 text-h2 font-bold tabular-nums">{{ r.handled }}<span class="block text-caption font-normal text-muted">{{ t('reports.agents.handled') }}</span></p>
              </header>
              <dl class="mt-2.5 grid grid-cols-2 gap-x-3 gap-y-2.5">
                <div v-for="f in card(r)" :key="f.id"><dt class="text-caption text-muted">{{ f.label }}</dt><dd><span class="font-semibold tabular-nums" :class="f.tone">{{ f.value }}</span><span v-if="f.note" class="block text-caption text-muted">{{ f.note }}</span></dd></div>
              </dl>
            </article>
            <ReportMore :left="left" @more="more" />
            <UiCard v-if="lines.length > 1" :title="t('reports.agents.whole')"><ReportFacts :items="wholeFacts" /></UiCard>
          </section>
          <UiCard v-else class="min-w-0 overflow-hidden" flush :title="t('reports.agents.title')" :description="t('reports.agents.sorted')">
            <template #help><UiHelp :title="t('reports.agents.firstResponse')" :text="t('reports.agents.medianHelp')" :href="helpUrl('reports-agents', locale)" /></template>
            <template v-if="can('workspace.teams.view')" #actions><NuxtLink :to="{ path: '/settings/team-hours', query: { tab: 'assignment' } }" class="relative text-caption text-indigo hit-44 hover:underline">{{ t('responseTimes.setTargets') }}</NuxtLink></template>
            <UiTable class="!rounded-none !border-0 [&_[data-row-key=all]]:bg-surface-page [&_[data-row-key=all]]:font-semibold" :caption="t('reports.agents.title')" :columns="columns" :rows="rows">
              <template #cell-name="{ row }"><span class="inline-flex items-center gap-2.5"><UiAvatar v-if="row.id !== 'all'" :id="row.id" :name="row.name" size="xs" /><span class="min-w-0"><span class="block max-w-64 truncate font-semibold" :title="row.name"><bdi>{{ row.name }}</bdi></span><span v-if="row.role" class="block text-caption text-muted">{{ row.role }}</span></span></span></template>
              <template #cell-handled="{ row }"><span class="block">{{ row.handled }}</span><span class="block text-caption font-normal text-muted">{{ row.messages }}</span></template>
              <template #cell-first="{ row }"><span class="block">{{ row.first }}</span><span class="block text-caption text-muted">{{ row.firsts }}</span></template>
              <template #cell-resolved="{ row }"><span class="block">{{ row.resolved }}</span><span class="block text-caption text-muted">{{ row.resolution }}</span></template>
              <template #cell-missed="{ row }"><span :class="{ 'font-semibold text-warning': row.missed > 0 && !row.late && row.id !== 'all', 'font-semibold text-danger': row.late }">{{ num(lateCount(row.missed)) }}</span></template>
              <template #cell-confirmations="{ row }"><span class="block">{{ row.confirmations }}</span><span class="block text-caption text-muted">{{ row.revenue }}</span></template>
            </UiTable>
            <ReportMore :left="left" @more="more" />
          </UiCard>
          <p class="text-caption text-muted">{{ t('reports.agents.note') }} {{ t('reports.agents.medianHelp') }}</p>
        </div>
      </template>
    </ReportBody>
  </ReportsFrame>
</template>
