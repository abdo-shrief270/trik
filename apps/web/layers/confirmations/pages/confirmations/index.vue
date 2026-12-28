<script setup lang="ts">
import { resendConfirmation, useOpsError } from '../../../orders/composables/useOrderOps'
import type { CancelReasonCode } from '../../../orders/utils/orders'
import type { BoardOrder } from '../../composables/useBoard'
import { useBoard, useGovernorates } from '../../composables/useBoard'
import { RISK_BANDS, STAGES, boardFiltersFrom, boardFiltersOf, boardFiltersTo, boardQuery, boardViewFilters, confirmBlock, countsWithPinned, eligibleFor, emptyFilters, isStage, splitForConfirm, withPinned, type BoardFilters, type BulkAction } from '../../utils/board'
import type { SideItem } from '../../../ui/components/UiSideGroup.vue'
import { NO_REGION, REGIONS_MAX, regionChoices } from '../../../orders/utils/list'

// The confirmation board (W3, W8): the queue and filters in the side panel, orders with bulk actions, and the open
// order in the end panel. The stage and the filters live in the URL (`boardFiltersTo()`). Confirming plays the signature (M6): the request
// goes out at the press, the row keeps its Trik'd chip for a moment, then leaves.
const { t, te, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const { optIn, enabled, loaded: featuresLoaded } = useFeatures()
const { timeZone, currency, currencyKnown } = useWorkspaceSettings()
const governorates = useGovernorates()
useHead({ title: () => `${t('nav.confirmations')} · ${t('brand.name')}` })

const filters = ref<BoardFilters>(boardFiltersFrom(route.query))
// (another stage is not the saved view, `?v=`, any more, nor is the view's own stage without its filters)
let leaveView = false
watch(filters, (f) => {
  const v = leaveView || f.stage !== boardFiltersFrom(route.query).stage ? { v: undefined } : {}
  leaveView = false
  void router.replace({ query: { ...route.query, ...boardFiltersTo(f), ...v } })
}, { deep: true })
// Back, or a link from Home or the rail, changes the address: the board follows it.
watch(() => route.query, (q) => {
  const asked = boardFiltersFrom(q)
  if (route.path === '/confirmations' && JSON.stringify(asked) !== JSON.stringify(filters.value)) filters.value = asked
})
// The open queue in numbers: risk bands, cities, deposits collected today (GET /confirmation/summary).
const { data: summary, changed: summaryChanged } = useLiveCounts({
  key: () => (permsLoaded.value && can('orders.orders.view') && enabled('orders') ? 'board' : null),
  ask: async () => (await call(useApi().GET('/confirmation/summary', { params: inWorkspace() }))).data,
  areas: ['orders'],
})
const bands = computed(() => summary.value?.risk_bands ?? null)
const board = useBoard(filters)
const desk = useMediaQuery(FRAME_QUERY.desk)
const tablet = useMediaQuery(FRAME_QUERY.tablet)
const phone = computed(() => !tablet.value)

// ---- the confirm signature: a confirmed order keeps its row until its chip has been read ----
const pinned = reactive(new Map<string, { row: BoardOrder; index: number }>())
const list = ref<HTMLElement | null>(null)
const trikd = useTrikdRows((id) => {
  const at = rows.value.findIndex((o) => o.id === id)
  const hadFocus = focusedId() === id
  pinned.delete(id)
  // The row leaves now: keep the keyboard on the order that takes its place.
  if (hadFocus) void nextTick(() => focusRow(indexAfterRemoval(at, rows.value.length)))
})
const rows = computed(() => withPinned(board.rows.value, pinned))
// a single confirm moves the counts at the press; a bulk one's rows are still in the list, and counted, until it is done
const counts = computed(() => countsWithPinned(board.counts.value, filters.value.stage, [...pinned.keys()].filter((id) => !board.rows.value.some((o) => o.id === id)).length))
// Another list (stage, filters, workspace): a row that was still showing its chip belongs to the old one.
watch(() => [JSON.stringify(filters.value), session.workspaceId], () => { trikd.clear(); pinned.clear() })
// A row that is on its way out can't be ticked: "select all, cancel" must not reach an order confirmed a second ago.
const pick = (ids: Iterable<string>) => { board.selected.value = new Set([...ids].filter((id) => !pinned.has(id))) }
const firstConfirm = useFirstConfirm()

// ---- the side panel ----
const sideOpen = ref(false)
const stageItems = computed<SideItem[]>(() => STAGES.map((s) => ({ key: s, label: t(`board.stage.${s}`), count: counts.value[s] ?? 0, tone: s === 'needs_call' && (counts.value[s] ?? 0) > 0 ? 'danger' : 'default', active: !inView.value && s === filters.value.stage })))
/** The numbers beside the risk and the cities are of every order still to confirm: they show only while this stage holds all of those and no filter is on. Else the list would show fewer. */
const counted = computed(() => !Object.values({ ...boardFiltersTo(filters.value), stage: undefined }).some(Boolean) && ['new', 'awaiting_customer', 'needs_call'].includes(filters.value.stage) && summary.value?.open === board.counts.value[filters.value.stage])
/** The three bands with the seller's own limits in their names, and how many orders still to confirm each has. */
const riskOptions = computed(() => {
  const [high, medium] = [bands.value?.high_from ?? 60, bands.value?.medium_from ?? 40]
  const range = { high: t('board.band.from', { n: high }), medium: t('board.band.between', { from: medium, to: high - 1 }), low: t('board.band.under', { n: medium }) }
  return RISK_BANDS.map((b) => ({ value: b, label: `${t(`board.risk.${b}`)} ${range[b]}`, count: counted.value ? summary.value?.risk?.[b] : null, dot: { high: 'bg-danger', medium: 'bg-risk-medium', low: 'bg-success' }[b] }))
})
// the risk score is off here but the address still filters by it (a kept link, or turned off a moment ago): the filter's boxes are gone, and the API refuses the whole list with it
watch(() => featuresLoaded.value && !enabled('risk') && filters.value.risk.length > 0, (stale) => { if (stale) filters.value = { ...filters.value, risk: [] } }, { immediate: true })
/** The cities with the most orders still to confirm first; every other one after them. */
const cityOptions = computed(() => (governorates.options.value.length ? regionChoices(summary.value?.governorates.map((g) => ({ code: g.code ?? null, count: g.count })), governorates.options.value, filters.value.governorate, t('board.noGovernorate'), counted.value) : []))
/** Deposits that came in today, per currency. Null where deposits are off. */
const deposits = computed(() => {
  const list = summary.value?.deposits_today
  if (!list) return null
  const orders = list.reduce((n, d) => n + d.orders, 0)
  return { value: list.length ? list.map((d) => formatMoney(d, locale.value)).join(' + ') : formatMoney({ amount: 0, currency: currency.value }, locale.value), hint: t(`orders.count.${pluralForm(orders, locale.value)}`, { n: formatNumber(orders, locale.value) }) }
})
// (from a saved view it is the stage as it is: the filters were the view's)
function setStage(s: string) {
  if (!isStage(s)) return
  leaveView = inView.value
  filters.value = { ...(leaveView ? emptyFilters() : filters.value), stage: s }
}
const today = computed(() => todayIn(timeZone.value))

// ---- the filters: in the side panel, in a phone's sheet, and as chips above the list ----
const placedFilter = usePlacedFilter({ get: () => filters.value, set: (days) => { filters.value = { ...filters.value, ...days } }, today: () => today.value, title: () => t('orders.filter.placed') })
const placed = placedFilter.range
const all = computed<FilterField[]>(() => [
  placedFilter.field.value,
  { id: 'gov', title: t('board.governorate'), many: true, max: REGIONS_MAX, limit: 5, options: cityOptions.value, more: t('board.allGovernorates', { n: formatNumber(cityOptions.value.length - 1, locale.value) }) },
  { id: 'risk', title: t('board.minRisk'), many: true, options: enabled('risk') ? riskOptions.value : [] },
  { id: 'owner', title: t('board.owner'), many: false, required: true, options: [{ value: 'all', label: t('board.ownerAll') }, { value: 'me', label: t('board.ownerMe') }, { value: 'unassigned', label: t('board.ownerNone') }] },
])
const fields = computed(() => all.value.filter((f) => f.options.length))
const chosen = computed<Chosen>(() => ({ placed: [placedFilter.value.value], gov: filters.value.governorate, risk: filters.value.risk, owner: [filters.value.owner || 'all'] }))
/** The amounts as the query has them: what can't be read as money is no filter. */
const amounts = computed(() => amountWords(board.query.value))
function amountWords({ min_total: min, max_total: max }: { min_total?: number; max_total?: number }) {
  const money = (amount?: number) => (amount === undefined ? '' : formatMoney({ amount, currency: currency.value }, locale.value))
  if (min === undefined) return max === undefined ? '' : t('board.amountTo', { max: money(max) })
  return max === undefined ? t('board.amountFrom', { min: money(min) }) : `${money(min)} – ${money(max)}`
}
const nameOf = (field: string, v: string) => (field === 'risk' ? t('board.riskChip', { level: t(`board.risk.${v}`) }) : v === NO_REGION ? t('board.noGovernorate') : governorates.nameOf(v) ?? v)
const applied = computed(() => [...appliedFilters(all.value, chosen.value, nameOf), ...(amounts.value ? [{ id: 'amount', label: amounts.value }] : [])])
/** On a wider screen the dates have their own button in the top bar. */
const chips = computed(() => applied.value.filter((a) => filterOf(a.id).field !== 'placed'))
const quick = computed(() => shortcuts(fields.value, chosen.value, [['placed', 'today'], ...cityOptions.value.slice(0, 1).map((c) => ['gov', c.value] as const), ['risk', 'high'], ['owner', 'me']]))
/** The filters after a press on a value (the days are placedFilter's). */
function pressed(id: string, value: string): BoardFilters {
  const f = filters.value
  if (id === 'gov') return { ...f, governorate: pressValue(f.governorate, value, { many: true, max: REGIONS_MAX }) }
  if (id === 'risk') { const on = pressValue(f.risk, value, { many: true }); return { ...f, risk: RISK_BANDS.filter((b) => on.includes(b)) } }
  return { ...f, owner: value === 'me' || value === 'unassigned' ? value : '' }
}
function press(id: string, value: string) {
  if (id === 'placed') placedFilter.press(value)
  else filters.value = pressed(id, value)
}
const pressId = (id: string) => press(filterOf(id).field, filterOf(id).value)
/** The filters without one that is on, by its chip's id. */
function withoutOne(id: string): BoardFilters {
  const { field, value } = filterOf(id)
  if (field === 'amount') return { ...filters.value, minTotal: '', maxTotal: '' }
  if (field === 'placed') return { ...filters.value, placed: null, from: null, to: null }
  return pressed(field, field === 'owner' ? 'all' : value)
}
const remove = (id: string) => (filters.value = withoutOne(id))
const clearFilters = () => (filters.value = emptyFilters(filters.value.stage))
const sheet = ref(false)

// ---- saved views: the one the board shows now stands in for its stage (its own row, or tab) ----
const saved = useListViews('board')
const viewsOpen = ref(false)
const now = computed(() => boardViewFilters(filters.value, today.value, currencyKnown.value ? currency.value : null))
const openedView = computed(() => saved.views.value.find((v) => v.id === route.query.v) ?? null)
const activeView = computed(() => viewOnScreen(saved.views.value.filter((v) => v.usable), (v) => sameFilters(boardViewFilters(boardFiltersOf(v.filters, currency.value), today.value, currency.value), now.value), openedView.value?.id))
const inView = computed(() => !!activeView.value && applied.value.length > 0)
const viewAddress = (v: ListView) => ({ path: '/confirmations', query: { ...boardFiltersTo(boardFiltersOf(v.filters, currency.value)), v: v.id } })
const openView = (v: ListView) => void router.replace(viewAddress(v))
/** A view in words: its stage, then what narrows it. */
function describe(f: BoardFilters): string[] {
  const words = [placedFilter.describe(f), ...appliedFilters(all.value, { gov: f.governorate, risk: f.risk, owner: [f.owner || 'all'] }, nameOf).map((a) => a.label), amountWords(boardQuery(f, currency.value))]
  return [t('board.queueIs', { name: t(`board.stage.${f.stage}`) }), ...words.filter(Boolean)]
}
const describeView = (v: ListView) => describe(boardFiltersOf(v.filters, currency.value))
const stageTab = computed({
  get: () => (inView.value && activeView.value ? activeView.value.id : filters.value.stage as string),
  set: (id: string | undefined) => { const v = saved.views.value.find((x) => x.id === id); if (v) openView(v); else if (id) setStage(id) },
})
const tabs = computed(() => [...STAGES.map((s) => ({ id: s as string, label: t(`board.stage.${s}`), count: counts.value[s] ?? 0 })), ...saved.views.value.filter((v) => v.usable).map((v) => ({ id: v.id, label: v.name, icon: 'star' as const }))])
/** How many orders the filters leave in this stage: the board's counts come with its rows, under the same filters. */
const countWords = (n: number) => t(`orders.count.${pluralForm(n, locale.value)}`, { n: formatNumber(n, locale.value) })
const total = computed(() => (!board.error.value && rows.value.length ? countWords(board.hasMore.value ? counts.value[filters.value.stage] ?? 0 : rows.value.length) : ''))
/** What comes back to an empty board without each of its last filters. */
const leaves = useWaysOut({
  key: () => (applied.value.length && !board.loading.value && !board.error.value && !rows.value.length ? JSON.stringify(board.query.value) : null),
  applied: () => applied.value,
  fresh: () => summary.value,
  ask: async (id) => {
    const n = (await call(useApi().GET('/orders/board', { params: { ...inWorkspace(), query: { ...boardQuery(withoutOne(id), currencyKnown.value ? currency.value : null), per_page: 1 } } }))).counts[filters.value.stage]
    return n === undefined ? null : { n, words: countWords(n) }
  },
})

// ---- the numbers above the list: the confirmation report for the period (today unless a range is picked) ----
const canReport = computed(() => permsLoaded.value && can('analytics.reports.view'))
const { data: report, status: reportStatus } = useAsyncData(
  () => `board-report:${session.workspaceId}:${placed.value?.from ?? today.value}:${placed.value?.to ?? today.value}`,
  async () => {
    if (!canReport.value) return null
    try {
      return (await call(useApi().GET('/analytics/confirmation', { params: { ...inWorkspace(), query: { from: placed.value?.from ?? today.value, to: placed.value?.to ?? today.value } } }))).data ?? null
    } catch {
      return null // the numbers are a courtesy: the board works without them
    }
  },
  { watch: [canReport, placed, today, () => session.workspaceId] },
)
const showReport = computed(() => canReport.value && (!!report.value || reportStatus.value === 'pending'))
const kpis = computed(() => {
  const r = report.value
  if (!r) return null
  const byCustomer = r.by_channel?.whatsapp ?? 0
  const confirmed = r.totals?.confirmed ?? 0
  return {
    rate: r.confirmation_rate === null || r.confirmation_rate === undefined ? null : formatPercent(r.confirmation_rate, locale.value, 0),
    rateHint: t('board.kpi.rateHint', { confirmed: formatNumber(confirmed, locale.value), placed: formatNumber(r.totals?.placed ?? 0, locale.value) }, r.totals?.placed ?? 0),
    time: r.time_to_confirm?.median_minutes === null || r.time_to_confirm?.median_minutes === undefined ? null : formatDuration(r.time_to_confirm.median_minutes, locale.value, { h: t('board.unit.hShort'), min: t('board.unit.minShort') }),
    timeHint: r.time_to_confirm?.within_hour_share === null || r.time_to_confirm?.within_hour_share === undefined ? undefined : t('board.kpi.withinHour', { share: formatPercent(r.time_to_confirm.within_hour_share, locale.value, 0) }),
    self: confirmed ? formatPercent(byCustomer / confirmed, locale.value, 0) : null,
    selfHint: t('board.kpi.selfHint', { n: formatNumber(byCustomer, locale.value), total: formatNumber(confirmed, locale.value) }),
  }
})

// ---- the call queue (#193), where Trik turned it on ----
const callQueueOn = computed(() => optIn('call_queue') && can('confirmation.calls.work'))
const { data: callsDue, refresh: refreshCalls } = useAsyncData(
  () => `board-calls:${session.workspaceId}`,
  async () => {
    if (!callQueueOn.value) return null
    try {
      return (await call(useApi().GET('/calls', { params: { ...inWorkspace(), query: { scope: 'due', per_page: 1 } } }))).meta?.due ?? null
    } catch {
      return null
    }
  },
  { watch: [callQueueOn, () => session.workspaceId] },
)

// Putting orders in the queue needs the queue itself, not the right to work it.
const canCallQueue = computed(() => optIn('call_queue'))

// ---- the spreadsheet of this column, as it is filtered (feature `order_exports`, owners and admins) ----
const canExport = computed(() => optIn('order_exports') && can('orders.orders.export'))
const exporting = ref(false)
const exportChips = computed(() => {
  const [f, q] = [filters.value, board.query.value]
  return [
    t(`board.stage.${f.stage}`),
    ...(q.risk ? f.risk.map((b) => t('board.riskChip', { level: t(`board.risk.${b}`) })) : []),
    ...(f.owner ? [t(f.owner === 'me' ? 'board.ownerMe' : 'board.ownerNone')] : []),
    ...f.governorate.map((g) => nameOf('gov', g)),
    ...(amounts.value ? [amounts.value] : []),
    ...(placed.value ? [placedFilter.describe(f)] : []),
  ]
})

// Why the list is empty decides what it says: filters hide it, nothing has ever arrived, or the queue is done.
const emptyKind = computed<'filtered' | 'first-run' | 'done' | 'default'>(() => {
  if (applied.value.length) return 'filtered'
  if (STAGES.every((s) => !(board.counts.value[s] ?? 0))) return 'first-run'
  return ['new', 'awaiting_customer', 'needs_call'].includes(filters.value.stage) ? 'done' : 'default'
})

const canConfirm = computed(() => can('orders.orders.confirm'))
const canUpdate = computed(() => can('orders.orders.update'))
const busyBulk = ref<BulkAction | null>(null)
const explainOps = useOpsError()

// ---- the open order (the end panel) ----
const panel = ref<BoardOrder | null>(null)
const asideOpen = ref(false)
const panelBusy = ref<'cancel' | 'resend' | null>(null)
function show(o: BoardOrder) {
  panel.value = o
  asideOpen.value = true
}
function closePanel() {
  panel.value = null
  asideOpen.value = false
}
watch(asideOpen, (open) => { if (!open && !desk.value) panel.value = null })
// A change was approved or rejected, or a shipment booked, in the panel: show the order as it is now.
async function panelChanged(o: BoardOrder) {
  void board.refresh()
  try {
    const res = await call(useApi().GET('/orders/{order}', { params: { ...inWorkspace(), path: { order: o.id } } }))
    if (res.data && panel.value?.id === o.id) panel.value = { ...panel.value, ...res.data }
  } catch {
    // the board's own refresh shows it
  }
}
// The same when it changes elsewhere (the customer wrote what to change, a teammate decided it).
onRealtime((e) => {
  const o = panel.value
  if (o && ((e.type === 'change_request.updated' && e.order_id === o.id) || (e.type === 'order.updated' && e.id === o.id))) panelSoon()
})
const panelSoon = settle(() => panel.value && panelChanged(panel.value), 500)
watch(() => session.workspaceId, closePanel)

// "Resend confirmation" (#105): the confirmation message again, now.
async function resendOne(o: BoardOrder) {
  if (panelBusy.value) return
  panelBusy.value = 'resend'
  try {
    const result = await resendConfirmation(o.id)
    if (result === 'sent') toast.success(t('ops.next.resent', { n: orderNo(o.number) }))
    else if (result === 'skipped') toast.info(t('ops.next.resendSkipped'))
    else toast.error(explainOps(new ApiError({ status: 409, code: result.code })))
  } catch (e) {
    toast.error(explainOps(e))
  } finally {
    panelBusy.value = null
  }
}

function explain(e: unknown) {
  if (!(e instanceof ApiError)) return t('errors.generic')
  const k = `inbox.errors.${e.code}`
  return t(k) !== k ? t(k) : t(problemMessageKey(e.problem))
}

/** Confirm one order: the chip plays at once, the request goes out at once, and a refusal puts everything back. */
async function confirmOne(o: BoardOrder) {
  if (trikd.isPlaying(o.id) || confirmBlock(o)) return
  const index = board.rows.value.findIndex((x) => x.id === o.id)
  const hadFocusIn = focusedId() === o.id
  if (index >= 0 && filters.value.stage !== 'confirmed') pinned.set(o.id, { row: o, index })
  trikd.play(o.id)
  // The button goes away with the press: the row itself keeps the keyboard until it leaves (not its number, which a
  // second Enter would open).
  if (hadFocusIn) void nextTick(() => {
    const row = rowOf(o.id)
    if (!row || row.contains(document.activeElement)) return
    row.tabIndex = -1
    row.focus({ preventScroll: true })
  })
  try {
    if (!(await board.single(o, 'confirm'))) return
    if (panel.value?.id === o.id) panel.value = { ...panel.value, status: 'confirmed', stage: 'confirmed', next_action: null }
    void firstConfirm.celebrate()
  } catch (e) {
    const hadFocus = focusedId() === o.id
    trikd.fail(o.id)
    pinned.delete(o.id)
    toast.error(explain(e))
    // The failed confirm kept the row: give the keyboard back to it.
    if (hadFocus) void nextTick(() => {
      const row = rowOf(o.id)
      row?.querySelector<HTMLElement>('button, a')?.focus()
      row?.scrollIntoView({ block: 'nearest' })
    })
  }
}

// ---- bulk ----
const picked = computed(() => board.rows.value.filter((o) => board.selected.value.has(o.id)))
const split = computed(() => splitForConfirm(picked.value))
const numbers = (list: BoardOrder[]) => list.slice(0, 3).map((o) => `#${orderNo(o.number)}`).join(locale.value === 'ar' ? '، ' : ', ') + (list.length > 3 ? '…' : '')
const bulkNote = computed(() => {
  if (!eligibleFor('confirm', filters.value.stage) || filters.value.stage === 'confirmed') return ''
  const s = split.value
  const parts = [
    s.change.length ? t('board.bulk.note.change', { orders: numbers(s.change) }, s.change.length) : '',
    s.held.length ? t('board.bulk.note.held', { orders: numbers(s.held) }, s.held.length) : '',
    s.deposit.length ? t('board.bulk.note.deposit', { orders: numbers(s.deposit) }, s.deposit.length) : '',
    s.address.length ? t('board.bulk.note.address', { orders: numbers(s.address) }, s.address.length) : '',
  ].filter(Boolean)
  if (!parts.length) return ''
  return `${s.ok.length ? t('board.bulk.note.only', { orders: numbers(s.ok) }, s.ok.length) : t('board.bulk.note.none')} ${parts.join(' ')}`
})

/** Why the API refused an order, in the person's words: never its code. */
const whyNot = (code: string) => (te(`inbox.errors.${code}`) ? t(`inbox.errors.${code}`) : t(problemMessageKey({ status: 409, code } as ApiProblem)))
async function runBulk(action: BulkAction, reason?: string, code?: CancelReasonCode) {
  if (busyBulk.value) return
  busyBulk.value = action
  // Bulk confirm: the rows play the chip together (at most 8; the rest leave at once).
  const playing = action === 'confirm' && filters.value.stage !== 'confirmed' ? split.value.ok.slice(0, 8) : []
  for (const o of playing) {
    pinned.set(o.id, { row: o, index: board.rows.value.findIndex((x) => x.id === o.id) })
    trikd.play(o.id)
  }
  const stop = () => playing.forEach((o) => { trikd.fail(o.id); pinned.delete(o.id) })
  try {
    const s = await board.bulk(action, reason, code, action === 'confirm' ? split.value.ok.map((o) => o.id) : undefined)
    if (!s) return stop()
    for (const o of playing) if (!s.confirmed.includes(o.id)) { trikd.fail(o.id); pinned.delete(o.id) }
    const lines = [t(`board.bulk.done.${action}`, { n: s.done })]
    if (s.skipped) lines.push(t('board.bulk.skipped', { n: s.skipped }))
    for (const [code, n] of Object.entries(s.errors)) lines.push(t('board.bulk.failed', { n, reason: whyNot(code) }))
    if (s.notFound) lines.push(t('board.bulk.gone', { n: s.notFound }))
    if (s.stopped) lines.push(t('board.bulk.stopped', { reason: explain(s.stopped) }))
    summaryChanged()
    if (action === 'call') void refreshCalls()
    if (s.confirmed.length && action === 'confirm') void firstConfirm.celebrate()
    if (s.stopped || Object.keys(s.errors).length) toast.error(lines.join(' · '))
    else toast.success(lines.join(' · '))
  } catch (e) {
    stop()
    toast.error(explain(e))
  } finally {
    busyBulk.value = null
  }
}

// Cancel (one or many) asks first, with an optional reason.
const cancelTarget = ref<'bulk' | BoardOrder | null>(null)
const cancelReason = ref('')
const cancelCode = ref<CancelReasonCode | ''>('')
const cancelOpen = computed({ get: () => !!cancelTarget.value, set: (v) => { if (!v) cancelTarget.value = null } })
async function doCancel() {
  const target = cancelTarget.value
  const reason = cancelReason.value.trim() || undefined
  const code = cancelCode.value || undefined
  cancelTarget.value = null
  cancelReason.value = ''
  cancelCode.value = ''
  if (target === 'bulk') return runBulk('cancel', reason, code)
  if (!target) return
  panelBusy.value = 'cancel'
  try {
    if (!(await board.single(target, 'cancel', reason, code))) return
    toast.success(t('order.cancelledDone', { n: orderNo(target.number) }))
    if (panel.value?.id === target.id) closePanel()
  } catch (e) {
    toast.error(explain(e))
  } finally {
    panelBusy.value = null
  }
}

// Keyboard: J / K move between orders (focus goes to the order's number, so Enter opens it), C confirms, X ticks,
// / goes to the filters. Listed in the shortcuts sheet (`?`).
const rowOf = (id: string) => list.value?.querySelector<HTMLElement>(`[data-row-key="${CSS.escape(id)}"]`) ?? null
const focusedId = () => (document.activeElement as HTMLElement | null)?.closest<HTMLElement>('[data-row-key]')?.dataset.rowKey ?? null
const focused = () => rows.value.find((o) => o.id === focusedId()) ?? null
function focusRow(index: number) {
  const o = rows.value[index]
  const row = o && rowOf(o.id)
  if (!row) return false
  row.querySelector<HTMLElement>('button, a')?.focus()
  row.scrollIntoView({ block: 'nearest' })
}
const move = (delta: 1 | -1) => focusRow(moveIndex(rows.value.findIndex((o) => o.id === focusedId()), rows.value.length, delta))
useShortcuts({
  j: () => move(1),
  k: () => move(-1),
  o: () => (focused() ? show(focused()!) : false),
  enter: () => (focused() ? show(focused()!) : false),
  c: () => {
    const o = focused()
    if (!o || !canConfirm.value || !eligibleFor('confirm', filters.value.stage) || filters.value.stage === 'confirmed' || confirmBlock(o)) return false
    void confirmOne(o)
  },
  x: () => {
    const o = focused()
    if (!o || !canConfirm.value || pinned.has(o.id)) return false
    board.toggle(o.id)
  },
  '/': () => {
    if (phone.value) sheet.value = true
    else if (!desk.value) sideOpen.value = true
    else document.querySelector<HTMLElement>('[data-filters-side] input')?.focus()
  },
})
</script>

<template>
  <UiFrame v-model:side-open="sideOpen" v-model:aside-open="asideOpen" :title="t('nav.confirmations')" :side-label="t(phone ? 'board.menu' : 'board.filters')" :aside-label="t('board.panel.label')">
    <template #side>
      <UiSideGroup :title="t('board.queue')" :items="stageItems" collapsible @select="setStage" />
      <SavedViews class="mt-3.5" list="board" :active="inView ? activeView?.id ?? null : null" :to="viewAddress" @manage="viewsOpen = true" />
      <UiFilterSide v-if="!phone" :fields="fields" :chosen="chosen" :on="applied.length" @press="press" @clear="clearFilters">
        <BoardAmounts v-model="filters" class="px-2" :known="currencyKnown" />
      </UiFilterSide>
      <UiSideGroup
        class="mt-3.5"
        :title="t('board.also')"
        :items="[
          ...(callQueueOn ? [{ key: 'calls', label: t('calls.title'), icon: 'call' as const, to: '/confirmations/calls', count: callsDue }] : []),
          { key: 'rules', label: t('board.rules'), icon: 'sliders' as const, to: '/confirmations/settings' },
          ...(can('analytics.reports.view') ? [{ key: 'report', label: t('board.report'), icon: 'results' as const, to: '/reports/confirmation' }] : []),
        ]"
      />
    </template>

    <template #topbar>
      <UiDateRange v-if="!phone" v-model="placed" clearable :label="t('board.placed')" :today="today" :max="today" />
      <div class="ms-auto flex items-center gap-2">
        <UiButton v-if="callQueueOn" to="/confirmations/calls" variant="secondary" size="sm"><UiIcon name="call" :size="14" />{{ t('calls.title') }}<UiBadge v-if="callsDue" tone="alert" :count="callsDue" /></UiButton>
        <UiButton v-if="canExport" variant="secondary" size="sm" class="max-md:hidden" aria-haspopup="dialog" data-export-open @click="exporting = true"><UiIcon name="download" :size="14" />{{ t('customers.export.action') }}</UiButton>
        <UiButton size="sm" variant="secondary" class="max-desk:hidden" aria-haspopup="dialog" data-save-view-top @click="viewsOpen = true"><UiIcon name="star" :size="14" />{{ t('views.button') }}</UiButton>
        <UiButton to="/confirmations/settings" variant="secondary" size="sm" class="max-md:hidden"><UiIcon name="sliders" :size="14" />{{ t('board.rules') }}</UiButton>
        <UiHelp :title="t(`board.stage.${filters.stage}`)" :text="t(`help.stage.${filters.stage}`)" :href="helpUrl('board-stages', locale)" />
      </div>
    </template>

    <UiProblemState v-if="permsLoaded && !can('orders.orders.view')" kind="permission" centered class="m-gutter" :title="t('board.denied.title')" :body="t('board.denied.body')" />

    <div v-else class="flex min-h-full flex-col gap-3 py-4 md:px-gutter">
      <!-- The period's numbers, for people who see reports -->
      <div v-if="(showReport || deposits) && enabled('orders')" class="grid gap-3 px-gutter md:px-0 max-md:hidden" :class="showReport && deposits ? 'sm:grid-cols-2 xl:grid-cols-4' : 'sm:grid-cols-3'">
        <template v-if="showReport">
        <UiKpi :label="t('board.kpi.rate')" :value="kpis?.rate ?? null" :hint="kpis?.rateHint" :loading="!kpis" to="/reports/confirmation" />
        <UiKpi :label="t('board.kpi.time')" :value="kpis?.time ?? null" :hint="kpis?.timeHint" :loading="!kpis" />
        <UiKpi :label="t('board.kpi.self')" :value="kpis?.self ?? null" :hint="kpis?.selfHint" :loading="!kpis" />
        </template>
        <UiKpi v-if="deposits" :label="t('board.kpi.deposits')" :value="deposits.value" :hint="deposits.hint" data-kpi-deposits />
      </div>

      <template v-if="phone">
        <UiTabs id="board-stage" v-model="stageTab" class="-mt-4 px-gutter" :label="t('board.queue')" :tabs="tabs" data-status-tabs />
        <UiFilterBar class="px-gutter" button :applied="applied" :shortcuts="quick" :total="total" :note="saved.sharedWords(inView ? activeView : null)" @open="sheet = true" @remove="remove" @press="pressId" @clear="clearFilters" />
        <UiFilterSheet v-model="sheet" :fields="fields" :chosen="chosen" :on="applied.length" :done="total ? t('ui.filters.show', { count: total }) : t('shell.filters.done')" @press="press" @clear="clearFilters">
          <template #action><UiButton size="sm" variant="ghost" aria-haspopup="dialog" data-save-view @click="viewsOpen = true"><UiIcon name="star" :size="14" />{{ t('views.asView') }}</UiButton></template>
          <section class="mt-3.5"><h3 class="pb-1.5 text-caption font-semibold">{{ t('ui.dateRange.other') }}</h3><UiDateRange v-model="placed" clearable :label="t('orders.filter.placed')" :today="today" :max="today" /></section>
          <BoardAmounts v-model="filters" :known="currencyKnown" />
        </UiFilterSheet>
      </template>
      <div v-else class="flex min-h-7 flex-wrap items-center gap-x-3 gap-y-1.5 text-caption">
        <h2 class="font-semibold text-ink">{{ t(`board.stage.${filters.stage}`) }}</h2>
        <UiFilterBar :applied="chips" @remove="remove" @clear="clearFilters" />
        <p class="ms-auto flex items-center gap-1.5 text-muted max-desk:hidden" aria-hidden="true">
          <UiKbd>J</UiKbd><UiKbd>K</UiKbd>{{ t('board.keys.move') }}<UiKbd>X</UiKbd>{{ t('board.keys.select') }}<UiKbd>C</UiKbd>{{ t('board.keys.confirm') }}<UiKbd>?</UiKbd>
        </p>
      </div>

      <!-- Bulk actions: above the table; at the bottom of the screen on a phone -->
      <UiBulkBar
        v-if="board.selected.value.size && canConfirm"
        class="sticky z-sticky md:top-0 md:rounded-card md:border md:border-line max-md:bottom-0 max-md:order-last max-md:mt-auto max-md:-mb-4 max-md:border-t max-md:border-line"
        :count="board.selected.value.size"
        :total="board.rows.value.length"
        @clear="board.selected.value = new Set()"
        @select-all="board.toggleAll()"
      >
        <UiButton v-if="eligibleFor('confirm', filters.stage) && filters.stage !== 'confirmed'" size="sm" :loading="busyBulk === 'confirm'" :disabled="!!busyBulk || !split.ok.length" @click="runBulk('confirm')"><UiIcon name="check" :size="14" />{{ t('board.bulk.confirmN', { n: split.ok.length }) }}</UiButton>
        <UiButton v-if="eligibleFor('remind', filters.stage)" size="sm" variant="secondary" :loading="busyBulk === 'remind'" :disabled="!!busyBulk" @click="runBulk('remind')"><UiIcon name="bell" :size="14" />{{ t('board.bulk.remind') }}</UiButton>
        <UiButton v-if="canCallQueue && eligibleFor('call', filters.stage)" size="sm" variant="secondary" :loading="busyBulk === 'call'" :disabled="!!busyBulk" data-bulk-call @click="runBulk('call')"><UiIcon name="call" :size="14" />{{ t('board.bulk.call') }}</UiButton>
        <UiButton v-if="eligibleFor('cancel', filters.stage)" size="sm" variant="danger-quiet" :disabled="!!busyBulk" @click="cancelTarget = 'bulk'">{{ t('board.bulk.cancel') }}</UiButton>
        <template v-if="bulkNote" #note>{{ bulkNote }}</template>
      </UiBulkBar>

      <div ref="list" class="contents" v-bind="phone ? { 'id': tabPanelId('board-stage', stageTab), 'role': 'tabpanel', 'aria-labelledby': tabDomId('board-stage', stageTab) } : {}">
        <BoardCards
          v-if="phone && rows.length"
          :rows="rows"
          :stage="filters.stage"
          :selected="board.selected.value"
          :can-confirm="canConfirm"
          :can-update="canUpdate"
          :playing="trikd.playing.value"
          :governorate="governorates.nameOf"
          :bands="bands"
          :has-more="board.hasMore.value"
          :loading-more="board.loading.value && board.rows.value.length > 0"
          :total="counts[filters.stage] ?? null"
          @toggle="(id) => !pinned.has(id) && board.toggle(id)"
          @open="show"
          @confirm="confirmOne"
          @cancel="cancelTarget = $event"
          @resend="resendOne"
          @hold="(id, on) => trikd.hold(id, on)"
          @load-more="board.loadMore()"
        />
        <BoardTable
          v-else
          :class="phone ? 'mx-4 sm:mx-5' : ''"
          :rows="rows"
          :stage="filters.stage"
          :selected="board.selected.value"
          :can-confirm="canConfirm"
          :can-update="canUpdate"
          :playing="trikd.playing.value"
          :current="panel?.id ?? null"
          :compact="desk && !!panel"
          :governorate="governorates.nameOf"
          :bands="bands"
          :loading="board.loading.value && !rows.length"
          :failed="!!board.error.value"
          :has-more="board.hasMore.value"
          :loading-more="board.loading.value && board.rows.value.length > 0"
          :total="counts[filters.stage] ?? null"
          @update:selected="pick"
          @open="show"
          @confirm="confirmOne"
          @load-more="board.loadMore()"
        >
          <template #error>
            <UiErrorState :message="explain(board.error.value)" :request-id="board.error.value?.problem.requestId" :retrying="board.loading.value" support-to="/support" @retry="board.reload()" />
          </template>
          <template #empty>
            <UiFilterNone v-if="emptyKind === 'filtered'" :title="t('board.emptyFiltered')" :applied="applied" :leaves="leaves" @remove="remove" @clear="clearFilters" />
            <UiEmptyState
              v-else-if="emptyKind === 'first-run'"
              variant="first-run"
              art="parcel"
              :title="t('board.firstRun.title')"
              :body="t('board.firstRun.body')"
              :steps="[t('board.firstRun.step1'), t('board.firstRun.step2'), t('board.firstRun.step3')]"
              :learn-more-href="helpUrl('confirmation-board', locale)"
              :learn-more-label="t('board.firstRun.guide')"
            >
              <SetupHint :needs="['whatsapp', 'template', 'store', 'confirmation']">
                <UiButton v-if="can('commerce.stores.manage')" to="/settings/stores" size="sm">{{ t('board.firstRun.connect') }}</UiButton>
              </SetupHint>
              <UiButton v-if="can('orders.orders.create')" to="/orders/new" variant="secondary" size="sm"><UiIcon name="plus" :size="14" />{{ t('orders.new') }}</UiButton>
            </UiEmptyState>
            <UiEmptyState v-else :variant="emptyKind" :art="emptyKind === 'done' ? 'mark' : undefined" :icon="emptyKind === 'done' ? undefined : 'orders'" :title="t(`board.empty.${filters.stage}.title`)" :body="t(`board.empty.${filters.stage}.body`)" />
          </template>
        </BoardTable>
      </div>

      <UiModal v-model="cancelOpen" size="sm" :title="cancelTarget === 'bulk' ? t('board.bulk.cancelTitle', { n: board.selected.value.size }, board.selected.value.size) : t('order.cancelTitle', { n: orderNo((cancelTarget as BoardOrder | null)?.number) })">
        <p class="text-body text-muted">{{ t('order.cancelBody') }}</p>
        <div class="mt-4"><CancelReasonSelect v-model="cancelCode" /></div>
        <div class="mt-3"><UiInput v-model="cancelReason" :label="t('board.reason')" :hint="t('board.reasonHint')" /></div>
        <template #footer>
          <UiButton variant="secondary" @click="cancelTarget = null">{{ t('order.keep') }}</UiButton>
          <UiButton variant="danger" @click="doCancel">{{ t('order.cancelYes') }}</UiButton>
        </template>
      </UiModal>
      <ViewsDialog v-model="viewsOpen" list="board" :now="{ filters: now }" :keeps="describe(filters)" :describe="describeView" :active="activeView?.id ?? null" :opened="openedView?.id === activeView?.id ? null : openedView" @apply="openView" />
      <OrderExportsDialog v-if="canExport" v-model="exporting" kind="board" :body="board.query.value" :chips="exportChips" />
      <FirstConfirmMoment />
    </div>

    <template v-if="panel" #aside>
      <BoardOrderPanel
        :bands="bands"
        :order="panel"
        :can-confirm="canConfirm"
        :can-update="canUpdate"
        :can-reply="can('inbox.conversations.reply')"
        :can-book="can('couriers.shipments.create')"
        :busy="panelBusy"
        :playing="trikd.isPlaying(panel.id)"
        :governorate="governorates.nameOf"
        @close="closePanel"
        @confirm="confirmOne"
        @cancel="cancelTarget = $event"
        @resend="resendOne"
        @changed="panelChanged"
      />
    </template>
  </UiFrame>
</template>
