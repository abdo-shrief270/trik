import type { components } from '~/types/api'

type Order = components['schemas']['Order']

/**
 * Orders by id, asked for once each, a few at a time: the returns list carries only an order's id, and a page of
 * labels is a list of ids. `get(id)` is undefined until it arrives and null when it could not be read.
 */
export function useOrdersById(ids: () => readonly string[], parallel = 6) {
  const orders = reactive(new Map<string, Order | null>())
  const session = useSessionStore()
  let queue: string[] = []
  let running = 0
  let owner = session.workspaceId
  async function worker() {
    running++
    for (let id = queue.shift(); id; id = queue.shift()) {
      const workspace = owner
      let order: Order | null = null
      try {
        order = (await call(useApi().GET('/orders/{order}', { params: { ...inWorkspace(), path: { order: id } } }))).data ?? null
      } catch {
        // shown as missing
      }
      if (workspace === owner) orders.set(id, order)
    }
    running--
  }
  const asked = new Set<string>()
  watch(() => [session.workspaceId, ...ids()].join(), () => {
    if (owner !== session.workspaceId) { owner = session.workspaceId; orders.clear(); asked.clear(); queue = [] }
    for (const id of ids()) if (!asked.has(id)) { asked.add(id); queue.push(id) }
    while (running < parallel && queue.length) void worker()
  }, { immediate: true })
  onScopeDispose(() => { queue = [] })
  const pending = computed(() => ids().some((id) => !orders.has(id)))
  function refresh(id: string) {
    asked.add(id)
    queue.push(id)
    if (running < parallel) void worker()
  }
  return { get: (id: string) => orders.get(id), orders, pending, refresh }
}
