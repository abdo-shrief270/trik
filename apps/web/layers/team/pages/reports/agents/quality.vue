<script setup lang="ts">
import type { components } from '~/types/api'
import type { ReportFact } from '../../../../analytics/components/ReportFacts.vue'
import { shiftDay } from '../../../../analytics/utils/reports'
import { agentScores, bpToPercent, monthElapsed, monthRange, scoreTone, shiftMonth } from '../../../utils/team'

/**
 * Quality, targets and commission (W29, #280, #281): the scores of reviewed conversations, the reviews themselves, and each agent's
 * monthly target with what they earned. Someone who only answers customers sees their own page: their target, reviews,
 * coaching notes and time in the app.
 */
type Review = components['schemas']['QualityReview']
type Target = components['schemas']['AgentTarget']
type Checklist = components['schemas']['QualityChecklist']
interface Targets { data: Target[]; meta?: { scope: 'all' | 'own' } }

const { t, num, money, isolate, locale, currency } = useReportText()
const { can, loaded: permsLoaded } = usePermissions()
const session = useSessionStore()
const { timeZone } = useWorkspaceSettings()
const { teams } = useTeams()
const { people, nameOf } = useTeamPeople()
const phone = usePhone()

const quality = computed(() => can('team.quality.view'))
const targetsOn = computed(() => can('team.targets.view'))
/** Nothing of the team's: the person's own page. */
const mine = computed(() => permsLoaded.value && !quality.value && !targetsOn.value)
const today = computed(() => todayIn(timeZone.value))
const month = ref(today.value.slice(0, 7))
const monthName = (m: string) => monthLabel(`${m}-01`, locale.value)
// next month too: targets are set before it starts
const months = computed(() => Array.from({ length: 13 }, (_, i) => shiftMonth(today.value.slice(0, 7), 1 - i)).map((m) => ({ value: m, label: monthName(m) })))
const elapsed = computed(() => monthElapsed(month.value, today.value))
const team = ref('')
const teamOptions = computed(() => [{ value: '', label: t('reports.agents.allTeams') }, ...teams.value.map((x) => ({ value: x.id, label: x.name }))])
const inTeam = (id: string) => { const m = teams.value.find((x) => x.id === team.value)?.member_ids; return !m || m.includes(id) }

const reload = ref(0)
// scores
const every = ref<string>('week')
const trendFrom = computed(() => (every.value === 'week' ? shiftDay(today.value, -83) : `${shiftMonth(today.value.slice(0, 7), -11)}-01`))
const trend = useReport<{ agent_id: string; period: string; reviews: number; average: number }[]>('quality-trend', () => useApi().GET('/team/quality/scores', { params: { ...inWorkspace(), query: { from: trendFrom.value, to: today.value, interval: every.value as 'week' | 'month' } } }), [every, reload, quality])
const inMonth = useReportExtra('quality-month', () => quality.value && month.value <= today.value.slice(0, 7), () => { const r = monthRange(month.value); return useApi().GET('/team/quality/scores', { params: { ...inWorkspace(), query: { from: r.from, to: r.to > today.value ? today.value : r.to, interval: 'month' } } }) }, [month, reload])
const checklists = useReportExtra('checklists', () => quality.value, () => useApi().GET('/team/quality/checklists', { params: { ...inWorkspace(), query: { archived: '1' } } }), [reload], true)
const lists = computed<Checklist[]>(() => checklists.data.value?.data ?? [])
const scoreRows = computed(() => {
  const long = agentScores(trend.data.value ?? [])
  const now = agentScores(inMonth.data.value?.data ?? [])
  // a count that could not be read is not zero reviews
  const known = !!inMonth.data.value || month.value > today.value.slice(0, 7)
  const ids = [...new Set([...people.value.map((p) => p.user_id), ...long.keys(), ...now.keys()])].filter(inTeam)
  return ids.map((id) => { const s = now.get(id); return { id, name: nameOf(id), reviews: known ? s?.reviews ?? 0 : null, score: s ? Math.round(s.average) : null, trend: long.get(id)?.trend.map((x) => x.value) ?? [] } }).sort((a, b) => (b.score ?? -1) - (a.score ?? -1) || b.trend.length - a.trend.length)
})
const scoreAll = computed(() => {
  const n = scoreRows.value.some((r) => r.reviews === null) ? null : scoreRows.value.reduce((x, r) => x + (r.reviews ?? 0), 0)
  return { n, score: n ? Math.round(scoreRows.value.reduce((x, r) => x + (r.score ?? 0) * (r.reviews ?? 0), 0) / n) : null }
})
const scoreColumns = computed(() => [{ id: 'name', label: t('reports.agents.agent') }, { id: 'reviews', label: t('reports.quality.reviewsIn', { month: monthName(month.value) }), numeric: true }, { id: 'score', label: t('reports.quality.average') }, { id: 'trend', label: t(`reports.quality.last.${every.value}`), class: 'max-xl:hidden' }, ...(can('team.quality.review') ? [{ id: 'act', label: t('reports.quality.reviewChat'), hideLabel: true, align: 'end' as const }] : [])])
const { shown: scoresShown, left: scoresLeft, more: moreScores } = useMore(() => scoreRows.value, 20, () => team.value)

// reviews
const who = ref('')
const reviews = ref<Review[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const failed = ref(false)
let run = 0
async function loadReviews(older = false) {
  if (!quality.value) return
  const go = ++run
  loading.value = true
  failed.value = false
  if (!older) { reviews.value = []; next.value = null }
  try {
    const res = await call(useApi().GET('/team/quality/reviews', { params: { ...inWorkspace(), query: { per_page: 10, ...(who.value ? { agent_id: who.value } : {}), ...(older && next.value ? { before: next.value } : {}) } } }))
    if (go !== run) return
    reviews.value = older ? [...reviews.value, ...res.data] : res.data
    next.value = res.meta.next_before
  } catch {
    if (go === run) failed.value = true
  } finally {
    if (go === run) loading.value = false
  }
}
watch([quality, who, () => session.workspaceId], () => void loadReviews(), { immediate: true })
// a colleague reviewed a chat, or set a target
useLive('quality', async () => {
  void report.refresh()
  const go = run
  if (!quality.value || loading.value) return
  const res = await call(useApi().GET('/team/quality/reviews', { params: { ...inWorkspace(), query: { per_page: 10, ...(who.value ? { agent_id: who.value } : {}) } } }))
  if (go !== run) return
  if (reviews.value.length <= res.data.length) next.value = res.meta.next_before
  reviews.value = firstPageOver(reviews.value, res.data, !!res.meta.next_before)
}, { gap: 5_000 })
const whoOptions = computed(() => [{ value: '', label: t('reports.all') }, ...people.value.map((p) => ({ value: p.user_id, label: nameOf(p.user_id) }))])
const listName = (id: string) => lists.value.find((c) => c.id === id)?.name ?? '–'
const when = (iso: string) => (todayIn(timeZone.value, new Date(iso)) === today.value ? t('reports.quality.todayAt', { at: formatTime(iso, locale.value, timeZone.value) }) : formatDate(iso, locale.value, 'short', timeZone.value))
const reviewer = (id: string) => (id === session.user?.id ? session.user?.name ?? '' : nameOf(id))
const reviewColumns = computed(() => [{ id: 'when', label: t('reports.quality.when'), class: 'whitespace-nowrap' }, { id: 'agent', label: t('reports.agents.agent') }, { id: 'list', label: t('reports.quality.checklist') }, { id: 'score', label: t('reports.quality.score'), numeric: true }, { id: 'by', label: t('reports.quality.reviewer') }, { id: 'comment', label: t('reports.quality.commentShort') }])

// the end panel: a new review, or one that was made
const panel = ref(false)
const picked = ref<{ agent: { id: string; name: string }; review: Review | null } | null>(null)
function startReview(id: string) { picked.value = { agent: { id, name: nameOf(id) }, review: null }; panel.value = true }
function showReview(r: Review) { picked.value = { agent: { id: r.agent_id, name: nameOf(r.agent_id) }, review: r }; panel.value = true }
function closePanel() { picked.value = null; panel.value = false }
function saved() { closePanel(); reload.value++; void loadReviews() }
const managing = ref(false)

// targets
const report = useReport<Targets>('targets', async () => {
  if (!targetsOn.value) return { response: new Response(null, { status: 200 }), data: { data: { data: [] } } }
  const res = await useApi().GET('/team/targets', { params: { ...inWorkspace(), query: { month: month.value } } })
  return { ...res, data: res.data ? { data: res.data as Targets } : undefined }
}, [month, reload, targetsOn])
const targets = computed(() => (report.data.value?.data ?? []).filter((r) => inTeam(r.user_id)))
const all = computed(() => report.data.value?.meta?.scope !== 'own')
const cur = computed(() => targets.value[0]?.currency ?? currency.value)
const amount = (minor: number | null) => (minor === null ? null : num(minorToMajor(minor, cur.value), 0))
const rule = (c: Target['commission']) => [c.per_delivered ? t('reports.targets.rulePer', { v: money(c.per_delivered, cur.value) }) : '', c.rate_bp ? t('reports.targets.ruleRate', { p: bpToPercent(c.rate_bp) }) : ''].filter(Boolean).join(' + ') || t('reports.targets.noRule')
const MEASURES = ['confirmed_orders', 'delivered_orders', 'delivered_value'] as const
const LABEL = { confirmed_orders: 'confirmed', delivered_orders: 'delivered', delivered_value: 'value' } as const
const cell = (r: Target, m: (typeof MEASURES)[number]) => ({ value: m === 'delivered_value' ? amount(r.results?.[m] ?? null) ?? '–' : num(r.results?.[m]), target: r.targets[m] === null ? null : m === 'delivered_value' ? amount(r.targets[m]) : num(r.targets[m]), progress: r.progress?.[m] ?? null })
const targetRows = computed(() => targets.value.map((r) => ({ id: r.user_id, name: nameOf(r.user_id, r.name), row: r as Target | null })))
const totals = computed(() => MEASURES.map((m) => {
  const got = targets.value.reduce((n, r) => n + (r.results?.[m] ?? 0), 0)
  const want = targets.value.reduce((n, r) => n + (r.targets[m] ?? 0), 0)
  // "of 200" is only the team's target when everyone has one: else results without a target would count towards it
  const whole = want > 0 && targets.value.every((r) => r.targets[m] !== null)
  const show = (n: number) => (m === 'delivered_value' ? amount(n)! : num(n))
  return { id: m as string, label: t(`reports.targets.${LABEL[m]}`), value: whole ? t('reports.live.of', { n: show(got), max: show(want) }) : show(got) }
}))
const earned = computed(() => targets.value.reduce((n, r) => n + (r.commission.amount ?? 0), 0))
const targetColumns = computed(() => [{ id: 'name', label: t('reports.agents.agent') }, ...MEASURES.map((m) => ({ id: m as string, label: t(`reports.targets.${LABEL[m]}`) + (m === 'delivered_value' ? ` (${currencyLabel(cur.value, locale.value)})` : ''), numeric: true })), { id: 'rule', label: t('reports.targets.rule') }, { id: 'earned', label: t('reports.targets.earned'), numeric: true }, ...(can('team.targets.manage') ? [{ id: 'act', label: t('reports.targets.set'), hideLabel: true }] : [])])
const { shown: targetsShown, left: targetsLeft, more: moreTargets } = useMore(() => targetRows.value, 20, () => `${team.value}${month.value}`)
const targetLines = computed(() => (targetRows.value.length > 1 ? [...targetsShown.value, { id: 'all', name: t('reports.agents.whole'), row: null }] : targetsShown.value))
const totalFacts = computed<ReportFact[]>(() => [...totals.value, { id: 'earned', label: t('reports.targets.earned'), value: money(earned.value, cur.value) }])
const setting = ref(false)
const setFor = ref<string | null>(null)
function setTarget(id: string | null) { setFor.value = id; setting.value = true }
const canSet = computed(() => can('team.targets.manage') && people.value.length > 0)
</script>

<template>
  <ReportsFrame v-model:aside-open="panel" report="agents" :ranged="false" :sub="t(mine ? 'reports.quality.subMine' : 'reports.quality.sub')" help="team-and-hours" :aside-label="t('reports.quality.reviewTitle')">
    <template v-if="!mine" #filters><ReportChip v-model="month" icon="calendar" bare :label="t('reports.quality.month')" :options="months" /><ReportChip v-if="teams.length" v-model="team" :label="t('reports.agents.team')" :options="teamOptions" /></template>
    <template #before><TeamTabs current="quality" /></template>

    <OwnQuality v-if="mine" />
    <div v-else-if="permsLoaded" class="space-y-4">
      <template v-if="quality">
        <ReportBody :report="trend">
          <UiCard flush class="overflow-hidden" :title="t('reports.quality.scores')" :description="t('reports.quality.scoresSub')">
            <template #actions><UiSegmented v-model="every" size="sm" class="max-xl:hidden" :label="t('reports.quality.every')" :options="[{ value: 'week', label: t('reports.quality.byWeek') }, { value: 'month', label: t('reports.quality.byMonth') }]" /><UiButton size="sm" variant="secondary" data-checklists @click="managing = true"><UiIcon name="rules" :size="14" />{{ t('reports.quality.checklists.title') }}</UiButton></template>
            <UiEmptyState v-if="!scoreRows.length" compact icon="star" :title="t('reports.quality.noScores')" :body="t('reports.quality.noScoresBody')" />
            <ul v-else-if="phone" class="divide-y divide-line-soft px-4">
              <li v-for="r in scoresShown" :key="r.id" class="flex items-center gap-2.5 py-3"><UiAvatar :id="r.id" :name="r.name" /><span class="min-w-0 flex-1"><span class="block truncate font-semibold"><bdi>{{ r.name }}</bdi></span><span class="block text-caption text-muted">{{ t('reports.quality.reviewsN', { n: num(r.reviews) }) }}</span></span><UiChip v-if="r.score !== null" :tone="scoreTone(r.score)">{{ num(r.score) }}</UiChip><UiButton v-if="can('team.quality.review') && r.id !== session.user?.id" size="sm" variant="secondary" class="max-md:h-10" data-review @click="startReview(r.id)">{{ t('reports.quality.reviewChat') }}</UiButton></li>
              <li class="flex items-center justify-between py-3"><span>{{ t('reports.agents.whole') }}</span><span class="text-caption text-muted">{{ t('reports.quality.reviewsN', { n: num(scoreAll.n) }) }} <b class="ms-2 text-h2 text-ink">{{ num(scoreAll.score) }}</b></span></li>
            </ul>
            <UiTable v-else class="!rounded-none !border-0 [&_[data-row-key=all]]:bg-surface-page [&_[data-row-key=all]]:font-semibold" :caption="t('reports.quality.scores')" :columns="scoreColumns" :rows="[...scoresShown, { id: 'all', name: t('reports.agents.whole'), reviews: scoreAll.n, score: scoreAll.score, trend: [] }]">
              <template #cell-name="{ row }"><span class="flex items-center gap-2.5"><UiAvatar v-if="row.id !== 'all'" :id="row.id" :name="row.name" size="xs" /><span class="max-w-56 truncate font-semibold" :title="row.name"><bdi>{{ row.name }}</bdi></span></span></template>
              <template #cell-reviews="{ row }">{{ num(row.reviews) }}</template>
              <template #cell-score="{ row }"><span v-if="row.score === null" class="text-muted">–</span><template v-else-if="row.id === 'all'">{{ num(row.score) }}</template><UiChip v-else :tone="scoreTone(row.score)">{{ num(row.score) }}</UiChip></template>
              <template #cell-trend="{ row }"><ScoreLine v-if="row.trend.length > 1" :values="row.trend" :bad="row.trend.at(-1)! < 70" :title="t('reports.quality.trend', { from: num(row.trend[0]), to: num(row.trend.at(-1)) })" /><template v-else>{{ ' ' }}</template></template>
              <template #cell-act="{ row }"><UiButton v-if="row.id !== 'all' && row.id !== session.user?.id" size="sm" variant="secondary" data-review @click="startReview(row.id)">{{ t('reports.quality.reviewChat') }}</UiButton><template v-else>{{ ' ' }}</template></template>
            </UiTable>
            <div class="max-md:px-4"><ReportMore :left="scoresLeft" @more="moreScores" /></div>
          </UiCard>
        </ReportBody>

        <UiCard flush class="overflow-hidden" :title="t('reports.quality.reviews')" :description="t('reports.quality.newest')">
          <template v-if="people.length" #actions><ReportChip v-model="who" :label="t('reports.agents.agent')" :options="whoOptions" /></template>
          <div v-if="failed && !reviews.length" class="p-4"><UiErrorState compact :message="t('errors.generic')" @retry="loadReviews()" /></div>
          <UiSkeletonRows v-else-if="loading && !reviews.length" shape="table" class="p-4" />
          <p v-else-if="!reviews.length" class="px-4 py-3 text-muted">{{ t('reports.quality.noReviews') }}</p>
          <div v-else-if="phone" class="px-4"><ReportRows :label="t('reports.quality.reviews')" pick :rows="reviews.map((r) => ({ id: r.id, title: nameOf(r.agent_id), sub: [listName(r.checklist_id), when(r.created_at), reviewer(r.reviewer_id)].map(isolate).join(' · '), chip: { tone: scoreTone(r.score), text: num(r.score) }, line: r.comment ?? '' }))" @pick="(id) => showReview(reviews.find((r) => r.id === id)!)" /></div>
          <UiTable v-else class="!rounded-none !border-0" :caption="t('reports.quality.reviews')" :columns="reviewColumns" :rows="reviews" clickable :current="picked?.review?.id ?? null" @row-click="showReview">
            <template #cell-when="{ row }"><button type="button" class="relative hit-44 hover:text-indigo" @click="showReview(row)">{{ when(row.created_at) }}</button></template>
            <template #cell-agent="{ row }"><span class="flex items-center gap-2"><UiAvatar :id="row.agent_id" :name="nameOf(row.agent_id)" size="xs" /><span class="max-w-40 truncate"><bdi>{{ nameOf(row.agent_id) }}</bdi></span></span></template>
            <template #cell-list="{ row }"><bdi>{{ listName(row.checklist_id) }}</bdi></template>
            <template #cell-score="{ row }"><UiChip :tone="scoreTone(row.score)">{{ num(row.score) }}</UiChip></template>
            <template #cell-by="{ row }"><bdi>{{ reviewer(row.reviewer_id) }}</bdi></template>
            <template #cell-comment="{ row }"><span class="line-clamp-2 max-w-80 text-caption break-words" :class="{ 'text-muted': !row.comment }" dir="auto">{{ row.comment ?? t('reports.quality.noComment') }}</span></template>
          </UiTable>
          <div v-if="next" class="border-t border-line px-4 py-2"><UiButton size="sm" :variant="phone ? 'secondary' : 'ghost'" :block="phone" :class="phone ? '' : '!text-indigo'" :loading="loading" @click="loadReviews(true)">{{ t('reports.quality.older') }}</UiButton></div>
        </UiCard>
      </template>

      <ReportBody v-if="targetsOn" :report="report">
        <UiCard flush class="overflow-hidden max-md:!border-0 max-md:!bg-transparent max-md:[&>header]:px-0" :title="t('reports.targets.title')" :description="monthName(month)">
          <template v-if="canSet && all" #actions><UiButton size="sm" variant="secondary" data-set-target @click="setTarget(null)">{{ t('reports.targets.setAll') }}</UiButton></template>
          <UiEmptyState v-if="!targetRows.length" compact icon="flag" :title="t('reports.targets.none')" :body="t('reports.targets.noneBody')" />
          <div v-else-if="phone" class="space-y-2.5 pt-2">
            <article v-for="r in targetRows.slice(0, targetsShown.length)" :key="r.id" class="space-y-2.5 rounded-card border border-line bg-surface p-3.5">
              <header class="flex items-center gap-2.5"><UiAvatar :id="r.id" :name="r.name" /><h3 class="min-w-0 flex-1 truncate font-semibold"><bdi>{{ r.name }}</bdi></h3><p class="text-end"><bdi class="font-semibold text-success">{{ money(r.row!.commission.amount, cur) }}</bdi><span class="block text-caption text-muted">{{ t('reports.targets.earned') }}</span></p><UiButton v-if="canSet" icon="edit" variant="ghost" :label="t('reports.targets.setOne', { name: r.name })" @click="setTarget(r.id)" /></header>
              <TargetBar v-for="m in MEASURES" :key="m" show-label :label="t(`reports.targets.${LABEL[m]}`)" v-bind="cell(r.row!, m)" :elapsed="elapsed.share" />
              <p class="text-caption text-muted">{{ rule(r.row!.commission) }}</p>
            </article>
            <UiCard v-if="targetRows.length > 1" :title="t('reports.agents.whole')"><ReportFacts :items="totalFacts" /></UiCard>
          </div>
          <UiTable v-else class="!rounded-none !border-0 [&_[data-row-key=all]]:bg-surface-page [&_[data-row-key=all]]:font-semibold" :caption="t('reports.targets.title')" :columns="targetColumns" :rows="targetLines">
            <template #cell-name="{ row }"><span class="flex items-center gap-2.5"><UiAvatar v-if="row.row" :id="row.id" :name="row.name" size="xs" /><span class="max-w-48 truncate font-semibold" :title="row.name"><bdi>{{ row.name }}</bdi></span></span></template>
            <template v-for="(m, i) in MEASURES" :key="m" #[`cell-${m}`]="{ row }"><TargetBar v-if="row.row" class="ms-auto w-28" :label="t(`reports.targets.${LABEL[m]}`)" v-bind="cell(row.row, m)" :elapsed="elapsed.share" /><bdi v-else class="whitespace-nowrap">{{ totals[i]!.value }}</bdi></template>
            <template #cell-rule="{ row }"><template v-if="row.row">{{ rule(row.row.commission) }}</template><template v-else>{{ ' ' }}</template></template>
            <template #cell-earned="{ row }"><bdi class="font-semibold whitespace-nowrap">{{ money(row.row ? row.row.commission.amount : earned, cur) }}</bdi></template>
            <template #cell-act="{ row }"><UiButton v-if="row.row" icon="edit" size="sm" variant="ghost" :label="t('reports.targets.setOne', { name: row.name })" @click="setTarget(row.id)" /><template v-else>{{ ' ' }}</template></template>
          </UiTable>
          <ReportMore :left="targetsLeft" @more="moreTargets" />
          <p v-if="targetRows.length" class="border-t border-line px-4 py-2.5 text-caption text-muted max-md:mt-2.5 max-md:border-0 max-md:px-0"><template v-if="elapsed.share > 0 && elapsed.share < 1">{{ t('reports.targets.mark', { n: num(elapsed.day), days: num(elapsed.days) }) }}{{ ' ' }}</template>{{ t('reports.targets.note') }}</p>
        </UiCard>
      </ReportBody>
    </div>

    <ChecklistsDialog v-if="quality" v-model="managing" :checklists="lists" @changed="reload++" />
    <TargetDialog v-if="canSet" v-model="setting" :people="people.map((p) => ({ id: p.user_id, name: nameOf(p.user_id) }))" :rows="report.data.value?.data ?? []" :month="month" :month-name="monthName(month)" :pick="setFor" :currency="cur" @saved="reload++" />
    <!-- on a phone a review takes the whole screen, not a strip at the bottom -->
    <UiModal v-if="phone" :model-value="!!picked" side :title="picked ? `${t(picked.review ? 'reports.quality.review' : 'reports.quality.reviewTitle')} · ${picked.agent.name}` : ''" @update:model-value="(v) => !v && closePanel()"><ReviewPanel v-if="picked" inline :agent="picked.agent" :review="picked.review" :checklists="lists" @close="closePanel" @saved="saved" /></UiModal>
    <template v-if="picked && !phone" #aside><ReviewPanel :agent="picked.agent" :review="picked.review" :checklists="lists" @close="closePanel" @saved="saved" /></template>
  </ReportsFrame>
</template>
