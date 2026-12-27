import type { Deal } from '../utils/deals'
import { dealTasks, type Task } from '../utils/tasks'

export interface MoveBody { stage_id: string; lost_reason_id?: string | null; lost_note?: string | null }

/** The words for a failed deal, pipeline or task call. */
export function useCrmError() {
  const { t, te } = useI18n()
  return (e: unknown): string => {
    if (!(e instanceof ApiError)) return t('errors.generic')
    const key = `crm.errors.${e.code}`
    return te(key) ? t(key) : e.status === 422 ? t('crm.errors.invalid') : t(problemMessageKey(e.problem))
  }
}

/** One page of deals, for a board column or the list. */
export async function readDeals(query: { stage?: string; status?: 'open' | 'won' | 'lost'; owner?: string; per_page?: number }, cursor?: string): Promise<{ data: Deal[]; next: string | null }> {
  const res = await call(useApi().GET('/crm/deals', { params: { ...inWorkspace(), query: { ...query, ...(cursor ? { cursor } : {}) } } }))
  return { data: res.data ?? [], next: res.meta?.next_cursor ?? null }
}

export interface Column { rows: Deal[]; next: string | null; loading: boolean; error: ApiError | null; loaded: boolean }

/**
 * The board's columns: each stage's deals, newest in the stage first, read a few at a time. `move` puts the card in
 * its new column at once and takes it back when the API refuses.
 */
export function useDealBoard(owner: () => string | undefined) {
  const columns = reactive<Record<string, Column>>({})
  const PER = 10
  let run = 0
  let moves = 0
  /** Where a card was put while pages were being read: an answer asked for before that knows only its old place. */
  const placed = new Map<string, number>()
  const blank = (): Column => ({ rows: [], next: null, loading: false, error: null, loaded: false })
  const EMPTY: Readonly<Column> = Object.freeze(blank())
  /** What a column shows (nothing yet when it was never asked for: a render must not create it). */
  const column = (stage: string): Readonly<Column> => columns[stage] ?? EMPTY
  /** The column to write to: read back from the reactive object, so the first load redraws too. */
  function own(stage: string): Column {
    if (!columns[stage]) columns[stage] = blank()
    return columns[stage]
  }

  /** `quiet`: a live change. The cards "Load more" brought stay, and so does everything when there is no answer. */
  async function load(stage: string, more = false, quiet = false) {
    const c = own(stage)
    if (c.loading) return
    const mine = run
    const since = moves
    c.loading = true
    c.error = null
    try {
      const r = await readDeals({ stage, owner: owner(), per_page: PER }, more ? c.next ?? undefined : undefined)
      if (mine !== run) return
      const later = (d: Deal) => (placed.get(d.id) ?? 0) > since
      const kept = c.rows.filter((d) => more || later(d))
      const seen = new Set(kept.map((d) => d.id))
      const rows = [...kept, ...r.data.filter((d) => !seen.has(d.id) && !later(d))]
      if (quiet && r.next && c.rows.length > rows.length) {
        const elsewhere = new Set(Object.values(columns).filter((x) => x !== c).flatMap((x) => x.rows.map((d) => d.id)))
        c.rows = firstPageOver(c.rows, rows, true).filter((d) => !elsewhere.has(d.id))
      } else {
        c.rows = rows
        c.next = r.next
      }
      c.loaded = true
    } catch (e) {
      if (mine === run && !quiet) c.error = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
    } finally {
      if (mine === run) c.loading = false
    }
  }
  // a teammate moved a card, a won deal came in: each open column's first page again
  useLive('deals', () => Promise.all(Object.keys(columns).filter((stage) => columns[stage]!.loaded).map((stage) => load(stage, false, true))), { gap: 2_000 })
  function reset() {
    run++
    placed.clear()
    for (const k of Object.keys(columns)) Reflect.deleteProperty(columns, k)
  }
  /**
   * Put a deal where it belongs now: the top of its column (it is the newest there), or in its old place when the
   * stage is the same. `index`: back where it was, after a refused move.
   */
  function place(deal: Deal, index = 0) {
    placed.set(deal.id, ++moves)
    const at = column(deal.stage_id).rows.findIndex((d) => d.id === deal.id)
    for (const c of Object.values(columns)) if (c !== columns[deal.stage_id]) c.rows = c.rows.filter((d) => d.id !== deal.id)
    const c = own(deal.stage_id)
    c.rows = at >= 0 ? c.rows.map((d) => (d.id === deal.id ? deal : d)) : [...c.rows.slice(0, index), deal, ...c.rows.slice(index)]
  }
  function drop(id: string) {
    placed.set(id, ++moves)
    for (const c of Object.values(columns)) c.rows = c.rows.filter((d) => d.id !== id)
  }
  // One deal's moves go out one after the other, or the first answer to arrive would win over the last thing asked.
  const queue = new Map<string, Promise<unknown>>()
  /** The deal as the API last told it, to go back to when a move is refused. */
  const known = new Map<string, Deal>()
  async function move(deal: Deal, body: MoveBody): Promise<Deal> {
    const mine = run
    const params = { ...inWorkspace(), path: { deal: deal.id } }
    const index = Math.max(0, column(deal.stage_id).rows.findIndex((d) => d.id === deal.id))
    if (!queue.has(deal.id)) known.set(deal.id, deal)
    place({ ...deal, stage_id: body.stage_id })
    const request = (queue.get(deal.id) ?? Promise.resolve()).catch(() => {}).then(() => call(useApi().POST('/crm/deals/{deal}/move', { params, body })))
    queue.set(deal.id, request)
    /** Moved again since: the card stays where the last move put it. */
    const last = () => mine === run && queue.get(deal.id) === request
    try {
      const saved = (await request).data
      known.set(deal.id, saved)
      if (last()) place(saved)
      return saved
    } catch (e) {
      if (last()) {
        if (e instanceof ApiError && e.status === 404) drop(deal.id)
        else { const back = known.get(deal.id) ?? deal; place(back, back.stage_id === deal.stage_id ? index : 0) }
      }
      throw e
    } finally {
      if (queue.get(deal.id) === request) { queue.delete(deal.id); known.delete(deal.id) }
    }
  }
  return { columns, column, load, reset, place, drop, move }
}

/** Which deals have a task that is overdue or due today: the first hundred open tasks (the API lists the oldest due first). */
export function useDealTasks() {
  const session = useSessionStore()
  const { can } = usePermissions()
  const { view } = useFeatures()
  const { timeZone } = useWorkspaceSettings()
  const tasks = shallowRef<Task[]>([])
  const now = useMinuteClock()
  let run = 0
  async function reload() {
    const mine = ++run
    if (view('crm') !== 'on' || !can('contacts.tasks.view')) return void (tasks.value = [])
    try {
      const data = (await call(useApi().GET('/crm/tasks', { params: { ...inWorkspace(), query: { per_page: 100 } } }))).data ?? []
      if (mine === run) tasks.value = data
    } catch {
      // the cards work without the chip
    }
  }
  watch([() => session.workspaceId, () => can('contacts.tasks.view'), () => view('crm')], reload, { immediate: true })
  useLive('tasks', reload)
  return { due: computed(() => dealTasks(tasks.value, new Date(now.value), timeZone.value)), reload }
}
