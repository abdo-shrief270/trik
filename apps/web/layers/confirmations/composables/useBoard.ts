import type { CancelReasonCode } from '../../orders/utils/orders'
import type { components } from '~/types/api'
import { attemptKeys } from '../../orders/utils/ops'
import { BULK_MAX, boardQuery, eligibleFor, inChunks, summarizeBulk, withoutOrder, type BandLimits, type BoardFilters, type BulkAction, type BulkResult, type Stage } from '../utils/board'
import type { Ladder } from '../utils/ladder'

export type BoardOrder = components['schemas']['Order'] & { waiting_seconds?: number; ladder?: Ladder | null }
export type Counts = Partial<Record<Stage, number>>

/**
 * The confirmation board for the current filters: one stage, paged, plus the counts of every stage.
 * Refreshes every 20 s while the tab is visible; a selection survives refreshes (minus orders that left).
 * `bands`: the seller's own risk bands (High and medium together need them).
 */
export function useBoard(filters: Ref<BoardFilters>, bands: () => BandLimits | null = () => null) {
  const session = useSessionStore()
  const { currency, currencyKnown } = useWorkspaceSettings()
  const query = computed(() => boardQuery(filters.value, bands(), currencyKnown.value ? currency.value : null))
  const rows = ref<BoardOrder[]>([])
  const counts = ref<Counts>({})
  const next = ref<string | null>(null)
  const loading = ref(false)
  const error = ref<ApiError | null>(null)
  const selected = ref<Set<string>>(new Set())
  // Orders a confirm or cancel is moving out of this stage right now: a refresh that lands first must not bring them back.
  const leaving = new Set<string>()
  // Which list is on screen (stage, filters, workspace): an answer for a list the person has already left is dropped.
  let list = 0

  async function page(cursor?: string) {
    const res = await call(useApi().GET('/orders/board', {
      params: { ...inWorkspace(), query: { ...query.value, per_page: 50, ...(cursor ? { cursor } : {}) } },
    }))
    return { data: ((res.data ?? []) as BoardOrder[]).filter((o) => !leaving.has(o.id)), counts: (res.counts ?? {}) as Counts, next: res.meta?.next_cursor ?? null }
  }

  async function reload() {
    const mine = ++list
    rows.value = []
    next.value = null
    selected.value = new Set()
    loading.value = true
    error.value = null
    try {
      const r = await page()
      if (mine !== list) return
      rows.value = r.data
      counts.value = r.counts
      next.value = r.next
    } catch (e) {
      if (mine === list) error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
    } finally {
      if (mine === list) loading.value = false
    }
  }

  async function loadMore() {
    if (!next.value || loading.value) return
    const mine = list
    loading.value = true
    try {
      const r = await page(next.value)
      if (mine !== list) return
      rows.value = [...rows.value, ...r.data.filter((o) => !rows.value.some((x) => x.id === o.id))]
      counts.value = r.counts
      next.value = r.next
    } finally {
      if (mine === list) loading.value = false
    }
  }

  /** Background refresh of the first page; orders that left the stage drop out of the list and selection. */
  async function refresh() {
    const mine = list
    try {
      const r = await page()
      if (mine !== list) return
      const firstIds = new Set(r.data.map((o) => o.id))
      const beyond = rows.value.slice(r.data.length).filter((o) => !firstIds.has(o.id))
      rows.value = [...r.data, ...beyond]
      counts.value = r.counts
      const still = new Set(rows.value.map((o) => o.id))
      selected.value = new Set([...selected.value].filter((id) => still.has(id)))
    } catch {
      // the next refresh will try again
    }
  }

  function toggle(id: string) {
    const s = new Set(selected.value)
    if (s.has(id)) s.delete(id)
    else s.add(id)
    selected.value = s
  }
  const allSelected = computed(() => rows.value.length > 0 && rows.value.every((o) => selected.value.has(o.id)))
  function toggleAll() {
    selected.value = allSelected.value ? new Set() : new Set(rows.value.map((o) => o.id))
  }

  // One key per bulk attempt: pressing again after a lost connection is the same attempt, so nobody is reminded twice.
  const bulkKeys = attemptKeys()
  /**
   * Runs a bulk action on the ticked orders that are on screen, or on `only` some of them, 100 at a time (the API's
   * limit). What it was not asked for stays ticked. If a later batch fails, what went through is reported with the
   * error beside it (`stopped`), and the orders it did not reach stay ticked.
   */
  async function bulk(action: BulkAction, reason?: string, reasonCode?: CancelReasonCode, only?: readonly string[]) {
    if (!eligibleFor(action, filters.value.stage)) return null
    const from = filters.value.stage
    const workspace = session.workspaceId
    const onScreen = new Set(rows.value.map((o) => o.id))
    const ids = [...selected.value].filter((id) => onScreen.has(id) && (!only || only.includes(id)))
    if (!ids.length) return null
    const results: BulkResult[] = []
    let stopped: unknown
    for (const batch of inChunks(ids, BULK_MAX)) {
      if (session.workspaceId !== workspace) break // these orders are the other workspace's
      try {
        results.push(...await send(action, batch, reason, reasonCode))
      } catch (e) {
        // it may have gone through all the same (a lost answer): the refresh below shows how things stand
        stopped = e
        break
      }
      if (filters.value.stage === from) selected.value = new Set([...selected.value].filter((id) => !batch.includes(id)))
    }
    await refresh()
    if (stopped && !results.length) throw stopped
    // which orders the action went through for: the page plays the confirm signature on those
    return { ...summarizeBulk(results), confirmed: results.filter((r) => r.result === 'ok').map((r) => r.order_id ?? ''), stopped }
  }
  async function send(action: BulkAction, ids: string[], reason?: string, reasonCode?: CancelReasonCode): Promise<BulkResult[]> {
    const payload = { action, order_ids: ids, ...(reason ? { reason } : {}), ...(reasonCode ? { reason_code: reasonCode } : {}) }
    try {
      const res = await call(useApi().POST('/confirmation/bulk', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': bulkKeys.keyFor(payload) } }, body: payload }))
      bulkKeys.done()
      return res.data ?? []
    } catch (e) {
      bulkKeys.failed(e instanceof ApiError ? e.problem : null)
      throw e
    }
  }

  /**
   * Confirm or cancel one order. The row leaves the list and the stage counts move at once (the API has no undo,
   * so there is no "Undo": a failure puts the row back and the caller says why). The server's answer then replaces
   * the guess. False when the order is already on its way (a second press, a slow network): nothing was sent.
   */
  async function single(order: BoardOrder, action: 'confirm' | 'cancel', reason?: string, reasonCode?: CancelReasonCode): Promise<boolean> {
    if (leaving.has(order.id)) return false
    const p = { ...inWorkspace(), path: { order: order.id } }
    const [from, mine] = [filters.value.stage, list]
    const to: Stage = action === 'confirm' ? 'confirmed' : 'cancelled'
    const countsBefore = counts.value
    let index = -1
    leaving.add(order.id)
    if (from !== to) {
      const moved = withoutOrder(rows.value, counts.value, order.id, from, to)
      index = moved.index
      rows.value = moved.rows
      counts.value = moved.counts
      if (selected.value.has(order.id)) selected.value = new Set([...selected.value].filter((id) => id !== order.id))
    }
    try {
      if (action === 'confirm') await call(useApi().POST('/orders/{order}/confirm', { params: p }))
      else await call(useApi().POST('/orders/{order}/cancel', { params: p, body: { ...(reason ? { reason } : {}), ...(reasonCode ? { reason_code: reasonCode } : {}) } }))
    } catch (e) {
      leaving.delete(order.id)
      // Back where it was, unless the list was reloaded meanwhile (another stage or filter).
      if (index >= 0 && list === mine && !rows.value.some((o) => o.id === order.id)) {
        rows.value = [...rows.value.slice(0, index), order, ...rows.value.slice(index)]
        counts.value = countsBefore
      }
      void refresh()
      throw e
    }
    leaving.delete(order.id)
    await refresh()
    return true
  }

  // Filters typed into inputs settle before reloading.
  let debounce: ReturnType<typeof setTimeout> | undefined
  watch(() => JSON.stringify(query.value), () => {
    clearTimeout(debounce)
    debounce = setTimeout(reload, 300)
  })
  watch(() => session.workspaceId, reload)
  onMounted(reload)

  // orders move live (order.updated, confirmation.escalated on inbox:{workspace}); poll only while that's down
  const soon = settle(refresh, 500)
  onRealtime((e) => (e.type === 'order.updated' || e.type === 'confirmation.escalated' || e.type === 'change_request.updated' || e.type === 'resync') && soon())
  let timer: ReturnType<typeof setInterval> | undefined
  onMounted(() => (timer = setInterval(() => document.visibilityState === 'visible' && !realtimeConnected.value && refresh(), 20_000)))
  onBeforeUnmount(() => {
    clearInterval(timer)
    clearTimeout(debounce)
  })

  return { rows, query, counts, loading, error, selected, allSelected, hasMore: computed(() => !!next.value), reload, loadMore, refresh, toggle, toggleAll, bulk, single }
}

/** Egypt's governorates (public endpoint), named in the current language. */
export function useGovernorates() {
  const { locale } = useI18n()
  const { data } = useAsyncData('governorates', async () => (await call(useApi().GET('/addresses/governorates'))).data ?? [], { default: () => [] })
  const options = computed(() => data.value.map((g) => ({ value: g.code ?? '', label: (locale.value === 'ar' ? g.name_ar : g.name_en) ?? g.code ?? '' })).sort((a, b) => a.label.localeCompare(b.label, locale.value)))
  const nameOf = (code?: string | null) => (code ? options.value.find((o) => o.value === code)?.label ?? code : null)
  return { options, nameOf }
}
