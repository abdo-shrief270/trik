const keyOf = (row: unknown) => { const r = row as { id?: unknown; user_id?: unknown }; return r.id ?? r.user_id ?? row }
/** The fresh first page, and under it the older rows it doesn't hold. */
function rowsOver<T>(have: readonly T[], fresh: readonly T[], more: boolean): T[] {
  if (!more) return [...fresh]
  const seen = new Set(fresh.map(keyOf))
  return [...fresh, ...have.slice(fresh.length).filter((x) => !seen.has(keyOf(x)))]
}
/**
 * A cursor list: the first page, "load more", and only the newest answer counts (a slow search never overwrites a
 * newer one). A failed first page is an error state; a failed "more" is a toast and the rows stay.
 */
export function useCursorList<T>(fetch: (cursor?: string) => Promise<{ data: T[]; meta?: { next_cursor?: string | null } | null }>) {
  const { t } = useI18n()
  const items = shallowRef<T[]>([])
  const next = ref<string | null>(null)
  const loading = ref(false)
  const loadingMore = ref(false)
  const failed = ref(false)
  let run = 0
  async function load(cursor?: string) {
    const mine = ++run
    if (cursor) loadingMore.value = true
    else loading.value = true
    failed.value = false
    try {
      const res = await fetch(cursor)
      if (mine !== run) return
      items.value = cursor ? [...items.value, ...res.data] : res.data
      next.value = res.meta?.next_cursor ?? null
    } catch {
      if (mine !== run) return
      if (cursor) useToast().error(t('states.error.more'))
      else {
        items.value = []
        next.value = null
        failed.value = true
      }
    } finally {
      if (mine === run) {
        loading.value = false
        loadingMore.value = false
      }
    }
  }
  const more = () => { if (next.value) load(next.value) }
  /** After a live change: the first page again, over the rows that are there. A failure changes nothing. */
  async function refresh() {
    if (loading.value || loadingMore.value || failed.value) return
    const mine = run
    const res = await fetch()
    if (mine !== run) return
    const cursor = res.meta?.next_cursor ?? null
    if (items.value.length <= res.data.length) next.value = cursor
    items.value = rowsOver(items.value, res.data, cursor !== null)
  }
  return { items, next, loading, loadingMore, failed, load, more, refresh }
}
