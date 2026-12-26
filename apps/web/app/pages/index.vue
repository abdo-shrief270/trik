<script setup lang="ts">
import type { ChecklistItem } from '../../layers/ui/components/UiChecklist.vue'
import type { SideItem } from '../../layers/ui/components/UiSideGroup.vue'
import type { NextItem } from '../../layers/orders/utils/home'
import { dayPart, hourIn, waitParts } from '../../layers/orders/utils/home'
import { presetRange } from '../../layers/analytics/utils/reports'
import { withPinned } from '../../layers/confirmations/utils/board'
import { useOpsError } from '../../layers/orders/composables/useOrderOps'

/**
 * Home (W2): the numbers that matter now, "Do next" (one list of the work that is waiting, what loses money first),
 * and what the month looks like. Setup comes first until the workspace can confirm orders. Everything is real: a
 * part whose feature is off, or that the member may not see, is not there.
 */
const { t, locale } = useI18n()
const session = useSessionStore()
const toast = useToast()
const { can } = usePermissions()
const { optIn } = useFeatures()
const { timeZone } = useWorkspaceSettings()
const explain = useOpsError()
useHead({ title: () => `${t('nav.home')} · ${t('brand.name')}` })

const firstName = computed(() => session.user?.name?.split(/\s+/)[0] ?? '')
const greeting = computed(() => t(`home.${dayPart(hourIn(timeZone.value))}`, { name: firstName.value }))
const date = computed(() => formatDate(new Date().toISOString(), locale.value, 'long', timeZone.value))

const work = useHomeWork()
const counts = computed(() => work.data.value?.counts ?? null)
const badges = computed(() => session.workspace?.badges)
const num = (n: number | undefined) => formatNumber(n ?? 0, locale.value)

// ---- the period of "Confirmed" (the confirmation report; people who can't see reports get the board's count) ----
const PERIODS = ['today', '7d', '30d'] as const
const period = ref<(typeof PERIODS)[number]>('today')
const canReport = computed(() => work.seesOrders.value && can('analytics.reports.view'))
const { data: report, status: reportStatus } = useAsyncData(
  () => `home-report:${session.workspaceId}:${period.value}`,
  async () => {
    if (!canReport.value) return null
    try {
      return (await call(useApi().GET('/analytics/confirmation', { params: { ...inWorkspace(), query: presetRange(period.value, timeZone.value) } }))).data ?? null
    } catch {
      return null
    }
  },
  { watch: [canReport, period, timeZone, () => session.workspaceId] },
)
const callsHint = computed(() => {
  if (!counts.value?.needs_call) return t('home.kpi.callsNone')
  const s = work.data.value?.oldestCall
  return s ? t('home.kpi.callsOldest', { time: waitParts(s).map((p) => t(`board.unit.${p.unit}`, { n: p.n })).join(' ') }) : undefined
})

// ---- do next: confirming plays the signature here (M6), then the row leaves ----
const pinned = reactive(new Map<string, { row: NextItem; index: number }>())
const next = ref<HTMLElement | null>(null)
const rowOf = (id: string) => next.value?.querySelector<HTMLElement>(`[data-row-key="${CSS.escape(id)}"]`) ?? null
const trikd = useTrikdRows((id) => {
  const at = items.value.findIndex((i) => i.id === id)
  const hadFocus = !!rowOf(id)?.contains(document.activeElement)
  pinned.delete(id)
  // The row leaves: the keyboard goes to the row that takes its place, or to the list's title when it was the last.
  if (hadFocus) void nextTick(() => {
    const row = items.value[Math.min(at, items.value.length - 1)]
    ;(row ? rowOf(row.id)?.querySelector<HTMLElement>('a, button') : next.value?.querySelector<HTMLElement>('h2'))?.focus()
  })
})
const firstConfirm = useFirstConfirm()
const confirmed = reactive(new Set<string>())
const items = computed(() => withPinned(work.items.value.filter((i) => !confirmed.has(i.id)), pinned))
async function confirm(item: NextItem) {
  if (!item.orderId || trikd.isPlaying(item.id)) return
  pinned.set(item.id, { row: item, index: items.value.findIndex((i) => i.id === item.id) })
  confirmed.add(item.id)
  // the button goes away with the press: keep the keyboard in the row until it leaves
  if (rowOf(item.id)?.contains(document.activeElement)) void nextTick(() => rowOf(item.id)?.focus({ preventScroll: true }))
  trikd.play(item.id)
  try {
    await call(useApi().POST('/orders/{order}/confirm', { params: { ...inWorkspace(), path: { order: item.orderId } } }))
    void work.refresh()
    void firstConfirm.celebrate()
  } catch (e) {
    trikd.fail(item.id)
    pinned.delete(item.id)
    confirmed.delete(item.id)
    toast.error(explain(e))
    void work.refresh()
  }
}
watch(() => session.workspaceId, () => { trikd.clear(); pinned.clear(); confirmed.clear() })

// ---- the side panel ----
const sideOpen = ref(false)
const tablet = useMediaQuery(FRAME_QUERY.tablet)
const board = (stage: string) => ({ path: '/confirmations', query: { stage } })
const waitingItems = computed<SideItem[]>(() => [
  { key: 'all', label: t('home.side.everything'), icon: 'home', to: '/', active: true },
  ...(work.seesInbox.value ? [
    { key: 'mine', label: t('home.side.mine'), icon: 'chat' as const, to: { path: '/inbox', query: { f: 'mine' } }, count: badges.value?.assigned_to_me ?? 0 },
    { key: 'mentions', label: t('home.side.mentions'), icon: 'bell' as const, to: { path: '/inbox', query: { mentions: '1' } } },
  ] : []),
])
const orderItems = computed<SideItem[]>(() => [
  { key: 'new', label: t('board.stage.new'), icon: 'orders', to: board('new'), count: counts.value?.new },
  { key: 'awaiting', label: t('home.kpi.awaiting'), icon: 'confirm', to: board('awaiting_customer'), count: counts.value?.awaiting_customer },
  { key: 'calls', label: t('board.stage.needs_call'), icon: 'call', to: board('needs_call'), count: counts.value?.needs_call, tone: counts.value?.needs_call ? 'danger' : 'default' },
  { key: 'fix', label: t('orders.needsFix'), icon: 'alert', to: { path: '/orders', query: { fix: '1' } } },
  ...(work.seesRescues.value ? [{ key: 'rescue', label: t('home.side.issues'), icon: 'truck' as const, to: '/orders/returns', count: work.rescueCount.value }] : []),
])
// Where work is waiting, when there is more than one workspace: the unread chats of each, one tap to switch.
const brandItems = computed<SideItem[]>(() => session.workspaces.map((w) => ({ key: w.id!, label: w.name ?? '', icon: 'store', count: w.badges?.unread ?? 0, active: w.id === session.workspaceId })))
function switchTo(id: string) {
  sideOpen.value = false
  if (id !== session.workspaceId) session.selectWorkspace(id)
}

// ---- setup: the kit's checklist; the next step opens with its one action, a step someone else must unblock says who ----
const { steps, status: setupStatus, complete, doneCount } = useSetup()
const showAll = ref(false)
// Who can connect a number or a store is led there by the guided setup (W50 to W52), at the step's own place in it; everyone
// else goes to the settings page the step names.
const guided = computed(() => can('whatsapp.numbers.manage') || can('commerce.stores.manage'))
const GUIDED: Partial<Record<(typeof steps.value)[number]['id'], string>> = { whatsapp: 'whatsapp', store: 'store', confirmation: 'rules' }
const stepTo = (s: (typeof steps.value)[number]) => (guided.value && GUIDED[s.id] ? `/setup?step=${GUIDED[s.id]}` : s.to)
const checklist = computed<ChecklistItem[]>(() => steps.value.map((s) => {
  const waiting = setupStatus.value === 'pending' && s.state === 'unknown'
  const note = s.state === 'pending' && s.id === 'team' ? t('home.state.invited') : s.state === 'noAccess' || s.state === 'needsEmail' || s.state === 'pending' ? t(`home.state.${s.state}`) : s.optional && s.state !== 'done' ? t('home.optional') : undefined
  return {
    id: s.id,
    title: t(`home.steps.${s.id}.title`),
    body: t(`home.steps.${s.id}.body`),
    state: s.state === 'done' ? 'done' : s.state === 'pending' ? 'pending' : s.state === 'todo' ? 'todo' : 'blocked',
    meta: waiting ? t('ui.loading') : note,
    actionLabel: s.state === 'todo' ? t(`home.steps.${s.id}.action`) : undefined,
    to: stepTo(s),
  }
}))
const loadError = computed(() => work.data.value?.failed ?? null)
</script>

<template>
  <UiFrame v-model:side-open="sideOpen" :title="tablet ? greeting : undefined" :side-label="t('home.side.lists')">
    <template #side>
      <UiButton v-if="work.seesOrders.value && can('orders.orders.create')" block to="/orders/new"><UiIcon name="plus" :size="16" />{{ t('orders.new') }}</UiButton>
      <UiSideGroup class="!mt-3.5" :title="t('home.side.waiting')" :items="waitingItems" collapsible />
      <UiSideGroup v-if="work.seesOrders.value" :title="t('home.side.orders')" :items="orderItems" collapsible />
      <UiSideGroup v-if="session.workspaces.length > 1" :title="t('home.side.brands')" :items="brandItems" collapsible @select="switchTo" />
    </template>

    <template v-if="tablet" #topbar>
      <span class="text-caption text-muted">{{ date }}</span>
      <UiMenu v-if="canReport" class="ms-auto" :label="t('home.period.label')" placement="end" width="w-44">
        <template #trigger="{ toggle, attrs }">
          <UiButton size="sm" variant="secondary" v-bind="attrs" @click="toggle"><UiIcon name="clock" :size="14" />{{ t(`home.period.${period}`) }}<UiIcon name="chevronDown" :size="14" /></UiButton>
        </template>
        <template #default="{ close }"><UiMenuItem v-for="p in PERIODS" :key="p" :checked="period === p" @click="period = p; close()">{{ t(`home.period.${p}`) }}</UiMenuItem></template>
      </UiMenu>
    </template>

    <!-- on a phone (W2-M) the page draws its own head: the workspace, the bell and Help, the greeting under them -->
    <AppTopBar v-if="!tablet" class="sticky top-0 z-sticky" />
    <div class="flex flex-col gap-5 px-gutter py-4 max-md:gap-3 max-md:pt-2 md:py-5">
      <header v-if="!tablet">
        <h1 class="font-display text-kpi font-bold">{{ greeting }}</h1>
        <div class="flex min-h-9 flex-wrap items-center gap-x-3 gap-y-1">
          <p class="text-caption text-muted">{{ date }}</p>
      <UiMenu v-if="canReport" class="ms-auto" :label="t('home.period.label')" placement="end" width="w-44">
            <template #trigger="{ toggle, attrs }">
              <UiButton size="sm" variant="secondary" v-bind="attrs" @click="toggle"><UiIcon name="clock" :size="14" />{{ t(`home.period.${period}`) }}<UiIcon name="chevronDown" :size="14" /></UiButton>
            </template>
            <template #default="{ close }"><UiMenuItem v-for="p in PERIODS" :key="p" :checked="period === p" @click="period = p; close()">{{ t(`home.period.${p}`) }}</UiMenuItem></template>
          </UiMenu>
        </div>
      </header>
      <!-- Setup comes first until the workspace can confirm orders -->
      <UiCard v-if="!complete" :aria-label="t('home.setupTitle')">
        <UiChecklist :title="t('home.setupTitle')" :steps="checklist" />
        <UiButton v-if="guided" class="mt-4" size="sm" variant="secondary" to="/setup" data-guided-setup><UiIcon name="rules" :size="14" />{{ t('home.setupGuided') }}</UiButton>
        <p class="mt-4 text-caption text-muted">
          {{ t('home.setupSub') }}
          <a :href="helpUrl('getting-started', locale)" target="_blank" rel="noopener" class="font-medium text-indigo hover:underline">{{ t('shell.help.start') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a>
        </p>
      </UiCard>

      <div v-if="work.seesOrders.value || work.seesInbox.value" class="grid grid-cols-2 gap-2 md:gap-3" :class="work.seesOrders.value ? 'lg:grid-cols-4' : ''">
        <template v-if="work.seesOrders.value">
          <UiKpi :label="t('home.kpi.awaiting')" :value="counts ? (counts.new ?? 0) + (counts.awaiting_customer ?? 0) : null" :loading="work.loading.value" :hint="counts ? t('home.kpi.awaitingHint', { asked: num(counts.awaiting_customer), fresh: num(counts.new) }) : undefined" :to="board(counts?.new ? 'new' : 'awaiting_customer')" />
          <UiKpi :label="t('home.kpi.calls')" :value="counts ? counts.needs_call ?? 0 : null" :loading="work.loading.value" :tone="counts?.needs_call ? 'danger' : 'default'" :hint="counts ? callsHint : undefined" :to="board('needs_call')" />
        </template>
        <UiKpi v-if="work.seesInbox.value" :label="t('home.kpi.mine')" :value="badges?.assigned_to_me ?? 0" :hint="t('home.kpi.mineHint', { n: num(badges?.unread) })" :to="{ path: '/inbox', query: { f: 'mine' } }" />
        <template v-if="work.seesOrders.value">
          <UiKpi v-if="canReport" :label="t(`home.kpi.confirmed.${period}`)" :value="report?.totals.confirmed ?? null" :loading="reportStatus === 'pending' && !report" tone="success" :hint="report ? t('home.kpi.confirmedHint', { placed: num(report.totals.placed) }, report.totals.placed) : undefined" to="/reports/confirmation" />
          <UiKpi v-else :label="t('home.kpi.confirmedBoard')" :value="counts ? counts.confirmed ?? 0 : null" :loading="work.loading.value" tone="success" :to="board('confirmed')" />
        </template>
      </div>

      <div class="grid items-start gap-5 desk:grid-cols-[minmax(0,1fr)_18.75rem]">
        <div class="flex min-w-0 flex-col gap-5">
          <section ref="next" class="overflow-hidden rounded-card border border-line bg-surface" aria-labelledby="do-next" :aria-busy="work.loading.value || undefined">
            <header class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5 border-b border-line px-4 py-3">
              <h2 id="do-next" tabindex="-1" class="text-title font-semibold outline-none">{{ t('home.next.title') }}</h2>
              <p class="text-caption text-muted max-md:order-last max-md:basis-full">{{ t('home.next.sub') }}</p>
              <NuxtLink v-if="work.seesOrders.value" to="/confirmations" class="relative ms-auto text-caption font-medium text-indigo hit-44 hover:underline">{{ t('home.next.all') }}</NuxtLink>
            </header>
            <UiSkeletonRows v-if="work.loading.value" shape="list" :rows="5" class="p-4" />
            <UiErrorState v-else-if="loadError && !items.length" compact class="p-4" :message="t(problemMessageKey(loadError.problem))" :request-id="loadError.problem.requestId" support-to="/support" @retry="work.refresh()" />
            <UiEmptyState v-else-if="!items.length" compact class="p-4" :variant="complete ? 'done' : 'default'" :art="complete ? 'mark' : undefined" :title="t('home.next.done')" :body="t('home.next.doneBody')" />
            <HomeNext
              v-else
              :items="items"
              :playing="trikd.playing.value"
              :can-confirm="can('orders.orders.confirm')"
              :can-update="can('orders.orders.update')"
              :can-reply="can('inbox.conversations.reply')"
              :call-queue="optIn('call_queue') && can('confirmation.calls.work')"
              @confirm="confirm"
              @hold="(id, on) => trikd.hold(id, on)"
            />
            <!-- the phone's way into the side panel's lists: address to fix, delivery issues, the other workspaces -->
            <button v-if="!tablet" type="button" class="flex min-h-11 w-full items-center gap-2 border-t border-line px-4 py-2 text-start font-medium text-indigo" aria-haspopup="dialog" :aria-expanded="sideOpen" @click="sideOpen = true">
              <UiIcon name="menu" :size="16" />{{ t('home.side.lists') }}
            </button>
          </section>
          <ResultsCard />
        </div>
        <div class="grid gap-3 md:max-desk:grid-cols-2">
          <HomeProfit />
          <HomeCost />
          <HomeTeam />
        </div>
      </div>

      <!-- Setup, once done: folded away -->
      <UiCard v-if="complete" :aria-label="t('home.setupTitle')">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <p class="flex items-center gap-2 font-semibold"><UiIcon name="checkCircle" :size="18" class="text-success" />{{ t('home.setupTitle') }}<span class="text-caption font-normal text-muted tabular-nums">{{ t('ui.checklist.progress', { done: doneCount, total: steps.length }) }}</span></p>
          <UiButton variant="ghost" size="sm" :aria-expanded="showAll" @click="showAll = !showAll">{{ showAll ? t('home.hideSteps') : t('home.showSteps') }}</UiButton>
        </div>
        <UiChecklist v-if="showAll" class="mt-4" :steps="checklist" />
      </UiCard>
      <FirstConfirmMoment />
    </div>
  </UiFrame>
</template>
