/** How many pages a quiet refresh reads again, at most: beyond that the rest comes back with "Load more". */
const REFRESH_PAGES = 5

/** Two pages as one list: a page can overlap the one before while rows arrive. */
function joined<T extends { id: string }>(have: readonly T[], more: readonly T[]): T[] {
  const seen = new Set(have.map((x) => x.id))
  return [...have, ...more.filter((x) => !seen.has(x.id))]
}

/**
 * A list read a page at a time (keyset cursors): the first page when `key` changes, "Load more", and a quiet refresh
 * that keeps the rows on screen (after a live change in one of its `areas`, too). An answer that arrives after the list moved on is dropped.
 */
export function useCursorPages<T extends { id: string }>(
  read: (cursor?: string) => Promise<{ data: T[]; next: string | null }>,
  key: () => unknown,
  allowed: () => boolean = () => true,
  /** The areas (config/live.php) after which the list is read again, quietly. */
  areas: readonly string[] = [],
) {
  const { t } = useI18n()
  const toast = useToast()
  const rows = shallowRef<T[]>([])
  const next = ref<string | null>(null)
  const loading = ref(false)
  const loadingMore = ref(false)
  const error = ref<ApiError | null>(null)
  let run = 0

  async function reload(quiet = false) {
    const mine = ++run
    // a refresh in the middle of the first load is that load: nothing is on screen yet to keep
    if (loading.value) quiet = false
    // a quiet refresh reads as far as the list was read, so "Load more" is not undone under someone's eyes
    const had = quiet ? rows.value.length : 0
    if (!allowed()) {
      rows.value = []
      next.value = null
      loading.value = false
      return
    }
    if (!quiet) {
      rows.value = []
      next.value = null
    }
    loading.value = !quiet
    error.value = null
    try {
      let r = await read()
      let data = r.data
      for (let page = 1; r.next && data.length < had && page < REFRESH_PAGES && mine === run; page++) {
        r = await read(r.next)
        data = joined(data, r.data)
      }
      if (mine !== run) return
      rows.value = data
      next.value = r.next
    } catch (e) {
      // a quiet refresh that failed leaves the list as it was
      if (mine === run && !(quiet && rows.value.length)) error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
    } finally {
      if (mine === run) loading.value = false
    }
  }
  async function more() {
    if (!next.value || loadingMore.value) return
    const mine = run
    loadingMore.value = true
    try {
      const r = await read(next.value)
      if (mine !== run) return
      rows.value = joined(rows.value, r.data)
      next.value = r.next
    } catch (e) {
      if (mine === run) toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
    } finally {
      loadingMore.value = false
    }
  }
  /** Put a changed row in its place. */
  const replace = (row: T) => (rows.value = rows.value.map((x) => (x.id === row.id ? row : x)))
  const remove = (id: string) => (rows.value = rows.value.filter((x) => x.id !== id))
  watch(key, () => void reload(), { immediate: true })
  if (areas.length) useLive(areas, () => (loadingMore.value ? undefined : reload(true)), { when: allowed })
  return { rows, next, loading, loadingMore, error, reload, more, replace, remove, hasMore: computed(() => !!next.value) }
}

/**
 * Names for ids an answer carries without them (an alert's customer, a task's deal): each is read once and kept for
 * the page. One that cannot be read is `null`: the screen says "a customer" instead of an id.
 */
export function useNamed<T>(read: (id: string) => Promise<T>) {
  const found = shallowReactive(new Map<string, T | null>())
  const asked = new Set<string>()
  async function ask(ids: readonly (string | null | undefined)[]) {
    const wanted = [...new Set(ids)].filter((id): id is string => !!id && !asked.has(id))
    wanted.forEach((id) => asked.add(id))
    // four at a time: a page of rows must not open twenty connections at once
    const queue = [...wanted]
    await Promise.all(Array.from({ length: Math.min(4, queue.length) }, async () => {
      for (let id = queue.shift(); id; id = queue.shift()) {
        const result = await read(id).catch(() => null)
        found.set(id, result)
      }
    }))
  }
  const session = useSessionStore()
  watch(() => session.workspaceId, () => { found.clear(); asked.clear() })
  return { found, ask }
}
