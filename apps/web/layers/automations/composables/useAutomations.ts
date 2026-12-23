import { reorder, type Automation, type Recipe, type SummaryRow } from '../utils/automations'

/**
 * The workspace's automations that are not archived, in the order keyword rules answer (`sort=priority`), with their
 * recent numbers (GET /automations/summary: one call for all of them). A workspace keeps at most 200, so the whole
 * list is loaded (two pages of 100; never more than MAX_PAGES): the list page counts and searches it, and the
 * builder's side panel lists it. Archived ones are asked for page by page, only when that filter is opened.
 */
const MAX_PAGES = 5

export function useAutomations() {
  const session = useSessionStore()
  const rows = useState<Automation[]>('automations-rows', () => [])
  const summary = useState<SummaryRow[]>('automations-summary', () => [])
  const days = useState<number>('automations-days', () => 30)
  const owner = useState<string | null>('automations-ws', () => null)
  const loading = useState<boolean>('automations-loading', () => false)
  const error = useState<ApiProblem | null>('automations-error', () => null)
  /** The API answers 404 where Automations is not turned on for the workspace. */
  const unavailable = useState<boolean>('automations-unavailable', () => false)
  /** The list is longer than what was loaded (more than MAX_PAGES pages: not expected, the limit is 200). */
  const truncated = useState<boolean>('automations-truncated', () => false)

  async function loadRows(): Promise<Automation[]> {
    const out: Automation[] = []
    let cursor: string | undefined
    for (let page = 0; page < MAX_PAGES; page++) {
      const res = await call(useApi().GET('/automations', { params: { ...inWorkspace(), query: { sort: 'priority', per_page: 100, ...(cursor ? { cursor } : {}) } } }))
      out.push(...(res.data ?? []))
      cursor = res.meta?.next_cursor ?? undefined
      if (!cursor) break
    }
    truncated.value = !!cursor
    return out
  }
  async function loadSummary() {
    try {
      const res = await call(useApi().GET('/automations/summary', { params: { ...inWorkspace(), query: { days: days.value } } }))
      summary.value = res.data ?? []
    } catch {
      summary.value = [] // the numbers are extra: the list still shows
    }
  }
  async function load() {
    const workspace = session.workspaceId
    if (!workspace) return
    loading.value = true
    error.value = null
    unavailable.value = false
    if (owner.value !== workspace) { rows.value = []; summary.value = [] }
    try {
      const [list] = await Promise.all([loadRows(), loadSummary()])
      if (workspace !== session.workspaceId) return
      rows.value = list
      owner.value = workspace
    } catch (e) {
      if (workspace !== session.workspaceId) return
      if (e instanceof ApiError && e.status === 404) unavailable.value = true
      else error.value = e instanceof ApiError ? e.problem : toProblem(0, null)
    } finally {
      if (workspace === session.workspaceId) loading.value = false
    }
  }
  /** Loads once per workspace; a page that needs fresh numbers calls `load()`. */
  function ensure() {
    if (owner.value !== session.workspaceId && !loading.value) void load()
  }

  /** Puts a changed automation back in the list (or adds it, or drops it when archived). */
  function patch(a: Automation) {
    const rest = rows.value.filter((r) => r.id !== a.id)
    rows.value = a.status === 'archived' ? rest : [...rest, a].sort((x, y) => x.priority - y.priority || (x.created_at < y.created_at ? 1 : -1))
  }

  /** Moves one up or down the answer order, saving the priorities that change. Returns false when it failed. */
  async function move(id: string, by: -1 | 1): Promise<boolean> {
    const changes = reorder(rows.value, id, by)
    if (!changes.length) return true
    const before = rows.value
    rows.value = rows.value.map((r) => ({ ...r, priority: changes.find((c) => c.id === r.id)?.priority ?? r.priority })).sort((x, y) => x.priority - y.priority || (x.created_at < y.created_at ? 1 : -1))
    try {
      for (const c of changes) await call(useApi().PATCH('/automations/{automation}', { params: { ...inWorkspace(), path: { automation: c.id } }, body: { priority: c.priority } }))
      return true
    } catch {
      rows.value = before
      void load()
      return false
    }
  }

  const byId = computed(() => new Map(summary.value.map((s) => [s.automation_id, s])))
  return { rows, summary: byId, days, loading, error, unavailable, truncated, load, loadSummary, ensure, patch, move }
}

/** The recipe library (static on the server: asked once per workspace). */
export function useAutomationRecipes() {
  const session = useSessionStore()
  const recipes = useState<Recipe[]>('automation-recipes', () => [])
  const owner = useState<string | null>('automation-recipes-ws', () => null)
  const failed = useState<boolean>('automation-recipes-failed', () => false)
  const loading = useState<boolean>('automation-recipes-loading', () => false)
  async function load() {
    const workspace = session.workspaceId
    if (!workspace) return
    loading.value = true
    failed.value = false
    try {
      const res = await call(useApi().GET('/automations/recipes', { params: inWorkspace() }))
      if (workspace !== session.workspaceId) return
      recipes.value = res.data ?? []
      owner.value = workspace
    } catch {
      if (workspace === session.workspaceId) { recipes.value = []; failed.value = true }
    } finally {
      if (workspace === session.workspaceId) loading.value = false
    }
  }
  function ensure() {
    if (owner.value !== session.workspaceId && !loading.value) void load()
  }
  return { recipes, failed, loading, load, ensure }
}
