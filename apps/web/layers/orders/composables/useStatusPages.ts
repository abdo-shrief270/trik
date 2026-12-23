/**
 * One list built from several statuses of a cursor-paged endpoint that filters by one status at a time (delivery
 * rescues "waiting for the customer" are three statuses): newest first, "load more" asks each status that has more.
 * An answer for a list the person has already left is dropped.
 */
interface Row { id: string; created_at?: string }
export function useStatusPages<T extends Row>(key: () => { statuses: readonly string[]; on: boolean }, fetchPage: (status: string, cursor?: string) => Promise<{ data?: T[]; meta?: { next_cursor?: string | null } }>) {
  const rows = ref<T[]>([]) as Ref<T[]>
  const cursors = ref<Record<string, string>>({})
  const loading = ref(false)
  const loaded = ref(false)
  const error = ref<ApiError | null>(null)
  let turn = 0
  const newest = (list: T[]) => [...new Map(list.map((r) => [r.id, r])).values()].sort((a, b) => (b.created_at ?? '').localeCompare(a.created_at ?? ''))

  async function ask(statuses: readonly string[], from: Record<string, string>) {
    const pages = await Promise.all(statuses.map(async (s) => ({ s, page: await fetchPage(s, from[s]) })))
    return {
      data: pages.flatMap((p) => p.page.data ?? []),
      next: Object.fromEntries(pages.filter((p) => p.page.meta?.next_cursor).map((p) => [p.s, p.page.meta!.next_cursor!])),
    }
  }
  async function run(work: () => Promise<void>, mine: number) {
    loading.value = true
    try {
      await work()
      if (mine === turn) error.value = null
    } catch (e) {
      if (mine === turn) error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
    } finally {
      if (mine === turn) { loading.value = false; loaded.value = true }
    }
  }
  /** `quiet`: keep what is on screen while asking (a live update). */
  async function reload(quiet = false) {
    const mine = ++turn
    const { statuses, on } = key()
    if (!quiet) { rows.value = []; cursors.value = {}; loaded.value = false; error.value = null }
    if (!on) { loading.value = false; return }
    await run(async () => {
      const r = await ask(statuses, {})
      if (mine !== turn) return
      rows.value = newest(r.data)
      cursors.value = r.next
    }, mine)
  }
  async function more() {
    const statuses = Object.keys(cursors.value)
    if (!statuses.length || loading.value) return
    const mine = turn
    await run(async () => {
      const r = await ask(statuses, cursors.value)
      if (mine !== turn) return
      rows.value = newest([...rows.value, ...r.data])
      cursors.value = r.next
    }, mine)
  }
  const session = useSessionStore()
  watch(() => `${session.workspaceId}:${JSON.stringify(key())}`, () => void reload(), { immediate: true })
  return { rows, loading, loaded, error, hasMore: computed(() => Object.keys(cursors.value).length > 0), reload, more }
}
