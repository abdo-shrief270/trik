<script setup lang="ts">
import type { components } from '~/types/api'
import type { SideItem } from '../../../ui/components/UiSideGroup.vue'
import type { TableColumn } from '../../../ui/components/UiTable.vue'
import type { Pipeline } from '../../composables/usePipeline'
import { isolate } from '../../../inbox/utils/bidi'
import { STAGE_DOT, closeDay, movedTotals, type Deal, type Stage } from '../../utils/deals'

/**
 * Deals (W14; #270, #271): sales that take a few steps, by stage. A board on a desktop (drag a card, or its Move menu), one stage
 * at a time on a phone (buttons to the next stage and back), or a list. `?view=list`, `?status=`, `?owner=me`,
 * `?deal=<id>` opens one, `?contact=<id>` starts one for a customer.
 */
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const { currency, timeZone } = useWorkspaceSettings()
const when = useWhen()
const { members, nameOf } = useInboxPeople()
const { pipeline, stages, reasons, allReasons, openDeals, pending, error, reload: reloadPipeline, set: setPipeline } = usePipeline()
const explain = useCrmError()
const { due } = useDealTasks()
const phone = useMediaQuery('(max-width: 47.99rem)', false)
useHead({ title: () => `${t('crm.deals.pageTitle')} · ${t('brand.name')}` })

const allowed = computed(() => can('contacts.deals.view'))
const mayManage = computed(() => can('contacts.deals.manage') && !session.suspended)
const num = (n: number) => formatNumber(n, locale.value)
const money = (amount: number) => formatMoney({ amount, currency: currency.value }, locale.value)
const text = (v: unknown) => (typeof v === 'string' && v ? v : undefined)
const setQuery = (q: Record<string, string | undefined>) => router.replace({ query: { ...route.query, ...q } })

const status = computed(() => { const s = text(route.query.status); return s === 'won' || s === 'lost' ? s : null })
const view = computed({ get: () => (route.query.view === 'list' || status.value ? 'list' : 'board'), set: (v: string) => void setQuery({ view: v === 'list' ? 'list' : undefined, status: undefined }) })
const owner = computed(() => text(route.query.owner))
const ownerName = computed(() => (!owner.value ? t('crm.owner.everyone') : owner.value === 'me' ? t('crm.owner.me') : nameOf(owner.value) ?? t('crm.owner.gone')))
const reasonOf = (d: Deal) => allReasons.value.find((r) => r.id === d.lost_reason_id)?.label ?? null
const stageOf = (d: Deal) => stages.value.find((s) => s.id === d.stage_id) ?? null

// ---- the board ------------------------------------------------------------------------------------------------------------
const board = useDealBoard(() => owner.value)
const current = ref<string | null>(null) // the stage a phone shows
const shownStage = computed(() => stages.value.find((s) => s.id === current.value) ?? stages.value[0] ?? null)
const step = (by: -1 | 1) => { const i = stages.value.findIndex((s) => s.id === shownStage.value?.id); current.value = stages.value[i + by]?.id ?? current.value }
const stageKey = computed(() => stages.value.map((s) => s.id).join())
watch([owner, () => session.workspaceId], () => { board.reset(); fetchBoard() })
watch([stageKey, view, phone, shownStage], fetchBoard, { immediate: true })
function fetchBoard() {
  if (view.value !== 'board') return
  for (const s of phone.value ? [shownStage.value] : stages.value) if (s && !board.column(s.id).loaded) void board.load(s.id)
}

// ---- the list --------------------------------------------------------------------------------------------------------------
const list = useCursorPages<Deal>((cursor) => readDeals({ status: status.value ?? 'open', owner: owner.value, per_page: 50 }, cursor), () => [view.value, status.value, owner.value, session.workspaceId, allowed.value].join(), () => view.value === 'list' && allowed.value, ['deals'])
const columns = computed<TableColumn[]>(() => [
  { id: 'title', label: t('crm.deals.title'), primary: true },
  { id: 'contact', label: t('crm.deals.customer') },
  { id: 'stage', label: t('crm.deals.stage') },
  { id: 'value', label: t('crm.deals.value'), numeric: true, class: 'whitespace-nowrap' },
  { id: 'owner', label: t('crm.owner.label') },
  { id: 'when', label: status.value ? t('crm.deals.closedOn') : t('crm.deals.close'), class: 'whitespace-nowrap' },
])

// ---- the last 30 days --------------------------------------------------------------------------------------------------------
const recent = ref<components['schemas']['PipelineReport'] | null>(null)
let recentRun = 0
async function loadRecent() {
  const mine = ++recentRun
  if (!allowed.value) return void (recent.value = null)
  try {
    const data = (await call(useApi().GET('/crm/pipeline/report', { params: inWorkspace() }))).data
    if (mine === recentRun) recent.value = data
  } catch {
    // a line of context: the page works without it
  }
}
watch([allowed, () => session.workspaceId], () => { recent.value = null; void loadRecent() }, { immediate: true })

// ---- one deal ---------------------------------------------------------------------------------------------------------------
const drawer = ref(false)
const picked = ref<Deal | null>(null)
const startIn = ref<string | null>(null)
const forContact = ref<components['schemas']['CrmCustomer'] | null>(null)
function show(d: Deal) { picked.value = d; drawer.value = true }
function add(stage: string | null = null) { picked.value = null; startIn.value = stage; drawer.value = true }
watch(() => [route.query.deal, route.query.contact, allowed.value] as const, async ([deal, contact, ok]) => {
  if (!ok) return
  // a deal pressed while the asked one was being read stays open
  const still = () => !drawer.value && route.query.deal === deal && route.query.contact === contact
  try {
    if (text(deal)) {
      const found = (await call(useApi().GET('/crm/deals/{deal}', { params: { ...inWorkspace(), path: { deal: text(deal)! } } }))).data
      if (still()) show(found)
    } else if (text(contact) && mayManage.value) {
      const c = (await call(useApi().GET('/contacts/{contact}', { params: { ...inWorkspace(), path: { contact: text(contact)! } } }))).data
      if (!still()) return
      forContact.value = { id: c.id, name: c.name, phone: c.phone }
      add()
    }
  } catch (e) {
    toast.error(e instanceof ApiError && e.status === 404 ? t('crm.deals.gone') : explain(e))
    void setQuery({ deal: undefined, contact: undefined })
  }
}, { immediate: true })
watch(() => session.workspaceId, () => { drawer.value = lostOpen.value = settings.value = reporting.value = false; picked.value = losing.value = null })
watch(drawer, (v) => { if (!v) { forContact.value = null; if (route.query.deal || route.query.contact) void setQuery({ deal: undefined, contact: undefined }) } })
function saved(d: Deal, isNew: boolean) {
  board.place(d)
  if (isNew && phone.value) current.value = d.stage_id
  if (view.value === 'list') { if (isNew) void list.reload(true); else list.replace(d) }
  void reloadPipeline()
}
function removed(d: Deal) {
  board.drop(d.id)
  list.remove(d.id)
  void reloadPipeline()
  void loadRecent()
}

// ---- moving ------------------------------------------------------------------------------------------------------------------
const losing = ref<{ deal: Deal; stage: Stage } | null>(null)
const lostOpen = ref(false)
const lostBusy = ref(false)
const lostFailure = ref('')
async function askMove(d: Deal, to: Stage): Promise<void> {
  if (d.stage_id === to.id || !mayManage.value) return
  if (to.kind === 'lost') {
    losing.value = { deal: d, stage: to }
    lostFailure.value = ''
    lostOpen.value = true
  } else await move(d, to)
}
async function move(d: Deal, to: Stage, lost?: { reason: string | null; note: string | null }): Promise<boolean> {
  const from = stageOf(d)
  const before = pipeline.value
  const workspace = session.workspaceId
  if (before) setPipeline({ ...before, stages: movedTotals(before.stages, d, to.id) })
  try {
    const done = await board.move(d, { stage_id: to.id, ...(lost ? { lost_reason_id: lost.reason, lost_note: lost.note } : {}) })
    if (workspace !== session.workspaceId) return true
    if (picked.value?.id === done.id) picked.value = done
    if (view.value === 'list') { if (done.status === (status.value ?? 'open')) list.replace(done); else list.remove(done.id) }
    // going back to a lost stage would need its reason again: no undo from there
    toast.success(t('crm.deals.moved', { deal: isolate(d.title), stage: isolate(to.name) }), from && from.kind !== 'lost' ? { action: { label: t('ui.undo'), onClick: () => void move(done, from) } } : undefined)
    void reloadPipeline()
    if (to.kind !== 'open' || from?.kind !== 'open') void loadRecent()
    return true
  } catch (e) {
    if (workspace !== session.workspaceId) return false
    if (before) setPipeline(before)
    void reloadPipeline()
    if (e instanceof ApiError && e.status === 404) { list.remove(d.id); if (picked.value?.id === d.id) drawer.value = false }
    if (lost) lostFailure.value = explain(e)
    else toast.error(explain(e))
    return false
  }
}
/** From a card's own menu or buttons: the card leaves its place, and the keyboard goes with it (or stays with the stage, on a phone). */
async function moveCard(d: Deal, to: Stage) {
  const moving = askMove(d, to)
  if (to.kind === 'lost' || d.stage_id === to.id) return
  const follow = async () => {
    await nextTick()
    await nextTick()
    const card = [...document.querySelectorAll<HTMLElement>('[data-deal]')].find((x) => x.dataset.deal === d.id)
    ;(card?.querySelector<HTMLElement>('h3 button') ?? document.querySelector<HTMLElement>('[data-shown-stage]'))?.focus()
  }
  await follow()
  await moving
  // refused: the card went back, and the focus must not be lost with it
  if (document.activeElement === document.body) await follow()
}
async function lose(reason: string | null, note: string | null) {
  if (!losing.value || lostBusy.value) return
  lostBusy.value = true
  if (await move(losing.value.deal, losing.value.stage, { reason, note })) lostOpen.value = false
  lostBusy.value = false
}
const dragging = ref<Deal | null>(null)
const over = ref<string | null>(null)
function dropOn(s: Stage) {
  const d = dragging.value
  over.value = null
  dragging.value = null
  if (d) void askMove(d, s)
}

const settings = ref(false)
const reporting = ref(false)
function pipelineSaved(p: Pipeline) {
  setPipeline(p)
  board.reset()
  void nextTick(fetchBoard)
}

const items = computed<SideItem[]>(() => [
  { key: 'open', label: t('crm.deals.allOpen'), count: openDeals.value?.count ?? null, active: !status.value && !owner.value },
  { key: 'mine', label: t('crm.deals.mine'), active: !status.value && owner.value === 'me' },
])
const closed = computed<SideItem[]>(() => [
  { key: 'won', label: t('crm.deals.allWon'), active: status.value === 'won' },
  { key: 'lost', label: t('crm.deals.allLost'), active: status.value === 'lost' },
])
function choose(key: string) {
  if (key === 'won' || key === 'lost') void setQuery({ status: key, owner: undefined })
  else void setQuery({ status: undefined, owner: key === 'mine' ? 'me' : undefined })
}
const waiting = useDelayedLoading(() => pending.value)
const empty = computed(() => !!pipeline.value && !owner.value && view.value === 'board' && stages.value.every((s) => !s.deals))
</script>

<template>
  <UiFrame :side-label="t('customers.menu')">
    <template #side>
      <CustomersSide current="deals">
        <UiSideGroup :title="t('crm.show')" :items="items" collapsible @select="choose" />
        <UiSideGroup :title="t('crm.closed')" :items="closed" collapsible @select="choose" />
      </CustomersSide>
    </template>
    <template #topbar>
      <h1 class="font-display text-h1 font-bold tracking-[-0.01em]">{{ t('crm.deals.pageTitle') }}</h1>
      <span v-if="openDeals" class="text-caption text-muted">{{ t('crm.deals.summary', { n: num(openDeals.count) }) }} · <bdi>{{ money(openDeals.value) }}</bdi></span>
      <div class="ms-auto flex items-center gap-2">
        <UiSegmented v-if="!phone" v-model="view" size="sm" :label="t('crm.deals.view')" :options="[{ value: 'board', label: t('crm.deals.board') }, { value: 'list', label: t('crm.deals.list') }]" />
        <UiButton v-if="can('contacts.pipeline.manage') && pipeline && !session.suspended" size="sm" variant="secondary" :aria-label="t('crm.pipeline.title')" data-pipeline @click="settings = true"><UiIcon name="sliders" :size="14" /><span class="max-md:hidden">{{ t('crm.pipeline.title') }}</span></UiButton>
        <UiButton v-if="mayManage && pipeline" size="sm" :aria-label="t('crm.deals.new')" data-new-deal @click="add()"><UiIcon name="plus" :size="14" /><span class="max-md:hidden">{{ t('crm.deals.new') }}</span></UiButton>
      </div>
    </template>

    <UiProblemState v-if="permsLoaded && !allowed" kind="permission" centered class="m-auto" :title="t('crm.deals.denied')" :body="t('crm.denied')" />
    <UiProblemState v-else-if="session.suspended" kind="suspended" centered class="m-auto" />
    <UiErrorState v-else-if="error && !pipeline" centered class="m-auto" :message="t(problemMessageKey(error.problem))" :request-id="error.problem.requestId" support-to="/support" @retry="reloadPipeline" />
    <UiSkeletonRows v-else-if="!pipeline" v-show="waiting" class="p-4" shape="cards" :rows="6" />
    <div v-else class="flex min-h-full flex-col gap-3 py-3 max-md:[&>*]:shrink-0 md:px-gutter">
      <UiSegmented v-if="phone" v-model="view" block class="mx-4 !w-auto sm:mx-5" :label="t('crm.deals.view')" :options="[{ value: 'board', label: t('crm.deals.byStage') }, { value: 'list', label: t('crm.deals.list') }]" />
      <div class="flex flex-wrap items-center gap-2 max-md:px-gutter">
        <UiMenu :label="t('crm.owner.label')">
          <template #trigger="{ toggle, attrs }"><UiFilterChip :label="t('crm.owner.label')" :value="ownerName" :active="!!owner" v-bind="attrs" @click="toggle" @clear="setQuery({ owner: undefined })" /></template>
          <template #default="{ close }">
            <div class="relative max-h-72 overflow-y-auto">
              <UiMenuItem :checked="!owner" @click="close(); setQuery({ owner: undefined })">{{ t('crm.owner.everyone') }}</UiMenuItem>
              <UiMenuItem :checked="owner === 'me'" @click="close(); setQuery({ owner: 'me' })">{{ t('crm.owner.me') }}</UiMenuItem>
              <UiMenuItem v-for="m in members.filter((x) => x.user_id && x.user_id !== session.user?.id)" :key="m.user_id" :checked="owner === m.user_id" @click="close(); setQuery({ owner: m.user_id })"><bdi>{{ m.name }}</bdi></UiMenuItem>
            </div>
          </template>
        </UiMenu>
        <UiFilterChip v-if="status" :label="t(`crm.deals.${status === 'won' ? 'allWon' : 'allLost'}`)" active clearable @click="setQuery({ status: undefined })" @clear="setQuery({ status: undefined })" />
        <p v-if="recent" class="ms-auto text-caption text-muted max-md:hidden">{{ t('crm.deals.last30', { won: num(recent.won.count), value: money(recent.won.value), lost: num(recent.lost.count), rate: formatPercent(recent.win_rate, locale, 0) }) }} · <button type="button" class="relative font-medium text-indigo hit-44 hover:underline" @click="reporting = true">{{ t('crm.report.action') }}</button></p>
      </div>

      <template v-if="view === 'board'">
        <UiEmptyState v-if="empty" class="mx-4 sm:mx-5 md:mx-0" variant="first-run" icon="coin" :title="t('crm.deals.emptyTitle')" :body="t('crm.deals.emptyBody')">
          <UiButton v-if="mayManage" size="sm" @click="add()"><UiIcon name="plus" :size="14" />{{ t('crm.deals.new') }}</UiButton>
        </UiEmptyState>

        <!-- a desktop: the stages side by side; the row scrolls when they do not fit -->
        <div v-else-if="!phone" class="relative min-h-0 flex-1 overflow-x-auto pb-2" data-board>
          <div class="flex items-start gap-2.5">
            <section
              v-for="s in stages" :key="s.id" :aria-label="s.name" :data-stage="s.kind"
              class="min-w-44 flex-1 basis-0 rounded-card border bg-surface-page p-2 transition-colors duration-fast"
              :class="over === s.id && dragging?.stage_id !== s.id ? 'border-indigo bg-surface-selected' : 'border-line'"
              @dragover="dragging && ($event.preventDefault(), over = s.id)" @dragleave.self="over = null" @drop.prevent="dropOn(s)"
            >
              <header class="mb-2 flex items-center gap-2 px-0.5">
                <span class="size-2 shrink-0 rounded-pill" :class="STAGE_DOT[s.kind]" aria-hidden="true" /><h2 class="min-w-0 truncate font-semibold"><bdi>{{ s.name }}</bdi></h2>
                <template v-if="!owner"><span class="text-caption text-muted tabular-nums">{{ num(s.deals) }}</span><bdi class="ms-auto shrink-0 text-caption text-muted tabular-nums">{{ money(s.value) }}</bdi></template>
              </header>
              <UiListMotion tag="div" class="space-y-2" :keys="board.column(s.id).rows.map((d) => d.id)">
                <DealCard v-for="d in board.column(s.id).rows" :key="d.id" :deal="d" :stages="stages" :task="due.get(d.id)" :owner="nameOf(d.owner_id)" :reason="reasonOf(d)" :may-move="mayManage" :phone="false" :current="drawer && picked?.id === d.id" @open="show(d)" @move="moveCard(d, $event)" @drag="dragging = $event ? d : null" />
              </UiListMotion>
              <div v-if="!board.column(s.id).loaded && !board.column(s.id).error" class="space-y-2" aria-hidden="true"><UiSkeleton v-for="i in 2" :key="i" class="h-28 w-full !rounded-card" /></div>
              <p v-else-if="board.column(s.id).error" class="px-1 py-2 text-caption text-muted">{{ t('crm.deals.stageFailed') }} <button type="button" class="relative font-medium text-indigo hit-44 hover:underline" @click="board.load(s.id)">{{ t('ui.error.retry') }}</button></p>
              <p v-else-if="!board.column(s.id).rows.length" class="px-1 py-2 text-caption text-muted">{{ t('crm.deals.stageEmpty') }}</p>
              <div class="flex flex-col items-start">
                <UiButton v-if="board.column(s.id).next" size="sm" variant="ghost" :loading="board.column(s.id).loading" class="mt-1.5 text-indigo" @click="board.load(s.id, true)">{{ owner ? t('ui.pagination.more') : t('crm.deals.more', { n: num(Math.max(1, s.deals - board.column(s.id).rows.length)) }) }}</UiButton>
                <UiButton v-if="mayManage && s.kind === 'open'" size="sm" variant="ghost" class="mt-1.5 !text-muted" :aria-label="t('crm.deals.addIn', { stage: s.name })" @click="add(s.id)"><UiIcon name="plus" :size="14" />{{ t('crm.deals.add') }}</UiButton>
              </div>
            </section>
          </div>
        </div>

        <!-- a phone: one stage at a time (W14-M) -->
        <template v-else-if="shownStage">
          <div class="relative flex gap-2 overflow-x-auto px-gutter" role="group" :aria-label="t('crm.pipeline.stages')">
            <button v-for="s in stages" :key="s.id" type="button" :aria-pressed="s.id === shownStage.id" class="min-h-14 shrink-0 rounded-control border px-3 py-1.5 text-start" :class="s.id === shownStage.id ? 'border-indigo/40 bg-indigo-soft text-indigo-strong' : 'border-outline'" @click="current = s.id">
              <span class="block font-medium"><bdi>{{ s.name }}</bdi><template v-if="!owner"> · {{ num(s.deals) }}</template></span><bdi v-if="!owner" class="block text-caption" :class="s.id === shownStage.id ? '' : 'text-muted'">{{ money(s.value) }}</bdi>
            </button>
          </div>
          <div class="flex items-center justify-between px-gutter">
            <UiButton icon="arrowStart" variant="ghost" :label="t('crm.deals.stageBefore')" :disabled="shownStage.id === stages[0]?.id" @click="step(-1)" />
            <div class="text-center"><h2 class="font-semibold outline-none" tabindex="-1" data-shown-stage><bdi>{{ shownStage.name }}</bdi></h2><p class="text-caption text-muted">{{ t('crm.deals.stageOf', { n: num(stages.indexOf(shownStage) + 1), total: num(stages.length) }) }}</p></div>
            <UiButton icon="arrowEnd" variant="ghost" :label="t('crm.deals.stageAfter')" :disabled="shownStage.id === stages.at(-1)?.id" @click="step(1)" />
          </div>
          <div class="space-y-2.5 px-gutter">
            <DealCard v-for="d in board.column(shownStage.id).rows" :key="d.id" :deal="d" :stages="stages" :task="due.get(d.id)" :owner="nameOf(d.owner_id)" :reason="reasonOf(d)" :may-move="mayManage" phone :current="false" @open="show(d)" @move="moveCard(d, $event)" />
            <div v-if="!board.column(shownStage.id).loaded && !board.column(shownStage.id).error" class="space-y-2.5" aria-hidden="true"><UiSkeleton v-for="i in 3" :key="i" class="h-32 w-full !rounded-card" /></div>
            <UiErrorState v-else-if="board.column(shownStage.id).error" compact :message="t('crm.deals.stageFailed')" @retry="board.load(shownStage.id)" />
            <p v-else-if="!board.column(shownStage.id).rows.length" class="py-4 text-center text-muted">{{ t('crm.deals.stageEmpty') }}</p>
            <UiButton v-if="board.column(shownStage.id).next" block variant="secondary" :loading="board.column(shownStage.id).loading" @click="board.load(shownStage.id, true)">{{ t('ui.pagination.more') }}</UiButton>
            <button v-if="mayManage && shownStage.kind === 'open'" type="button" class="flex min-h-11 w-full items-center justify-center gap-2 rounded-control border border-dashed border-line-strong" @click="add(shownStage.id)"><UiIcon name="plus" :size="16" /><span>{{ t('crm.deals.addIn', { stage: shownStage.name }) }}</span></button>
          </div>
        </template>
      </template>

      <UiTable
        v-else class="mx-4 sm:mx-5 md:mx-0" :caption="t('crm.deals.pageTitle')" :columns="columns" :rows="list.rows.value" stack :stack-below="720" clickable
        :loading="list.loading.value" :error="!!list.error.value" :loaded="list.rows.value.length" :has-more="list.hasMore.value" :loading-more="list.loadingMore.value" @row-click="show" @load-more="list.more"
      >
        <template #cell-title="{ row: d }"><button type="button" class="relative text-start font-medium hit-44 hover:underline" @click="show(d)"><bdi>{{ d.title }}</bdi></button><UiChip v-if="due.get(d.id)" class="ms-2" :tone="due.get(d.id) === 'overdue' ? 'bad' : 'warn'">{{ t(`crm.deals.task.${due.get(d.id)}`) }}</UiChip></template>
        <template #cell-contact="{ row: d }"><bdi>{{ d.contact.name || formatPhone(d.contact.phone) }}</bdi></template>
        <template #cell-stage="{ row: d }"><UiChip :tone="d.status === 'won' ? 'ok' : d.status === 'lost' ? 'mute' : 'info'"><bdi>{{ stageOf(d)?.name ?? '—' }}</bdi></UiChip></template>
        <template #cell-value="{ row: d }"><bdi>{{ formatMoney({ amount: d.value, currency: d.currency }, locale) }}</bdi></template>
        <template #cell-owner="{ row: d }"><bdi>{{ nameOf(d.owner_id) ?? '—' }}</bdi></template>
        <template #cell-when="{ row: d }">{{ status ? when(d.closed_at) : d.expected_close_on ? closeDay(d.expected_close_on, locale, todayIn(timeZone)) : '—' }}</template>
        <template #error><UiErrorState :message="t(problemMessageKey(list.error.value!.problem))" :request-id="list.error.value?.problem.requestId" support-to="/support" @retry="list.reload()" /></template>
        <template #empty><UiEmptyState :variant="owner || status ? 'filtered' : 'default'" icon="coin" :title="t('crm.deals.noneTitle')" :body="t('crm.deals.noneBody')"><UiButton v-if="owner || status" size="sm" variant="secondary" @click="setQuery({ owner: undefined, status: undefined })">{{ t('ui.filters.clear') }}</UiButton></UiEmptyState></template>
      </UiTable>

      <section v-if="phone && recent" class="mx-4 sm:mx-5 rounded-card border border-line px-4 py-3">
        <div class="flex items-center justify-between"><h2 class="font-semibold">{{ t('ui.dateRange.presets.last30') }}</h2><button type="button" class="relative font-medium text-indigo hit-44" @click="reporting = true">{{ t('crm.report.action') }}</button></div>
        <dl class="mt-2 divide-y divide-line-soft">
          <div class="flex justify-between py-2"><dt class="text-muted">{{ t('crm.report.won') }}</dt><dd>{{ num(recent.won.count) }} · <bdi>{{ money(recent.won.value) }}</bdi></dd></div>
          <div class="flex justify-between py-2"><dt class="text-muted">{{ t('crm.report.lost') }}</dt><dd>{{ num(recent.lost.count) }} · <bdi>{{ money(recent.lost.value) }}</bdi></dd></div>
          <div class="flex justify-between py-2"><dt class="text-muted">{{ t('crm.report.rate') }}</dt><dd>{{ formatPercent(recent.win_rate, locale, 0) }}</dd></div>
        </dl>
      </section>
    </div>

    <DealDrawer v-model="drawer" :deal="picked" :stages="stages" :start-in="startIn" :contact="forContact" :reason="picked ? reasonOf(picked) : null" :may-manage="mayManage" @saved="saved" @removed="removed" @move="(s) => { if (picked) void askMove(picked, s) }" />
    <DealLostDialog v-model="lostOpen" :deal="losing?.deal ?? null" :reasons="reasons" :loading="lostBusy" :failure="lostFailure" @submit="lose" />
    <PipelineDialog v-if="pipeline" v-model="settings" :pipeline="pipeline" @saved="pipelineSaved" />
    <PipelineReport v-model="reporting" />
  </UiFrame>
</template>
