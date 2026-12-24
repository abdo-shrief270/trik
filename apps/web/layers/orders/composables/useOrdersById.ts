import type { components } from '~/types/api'
import { inChunks } from '../../confirmations/utils/board'

type Order = components['schemas']['Order']

/** The most orders one request may name (GET /orders/by-ids). */
export const ORDERS_BY_ID_MAX = 100

/**
 * Orders by id, all in one request (a hundred at most): the returns list carries only an order's id, and a page of
 * labels is a list of ids. `get(id)` is undefined until it arrives and null when it could not be read (`missing`: not
 * an order of this workspace, or a failure). A request the API was too busy for is asked again, as late as it says.
 */
export function useOrdersById(ids: () => readonly string[]) {
  const orders = reactive(new Map<string, Order | null>())
  const session = useSessionStore()
  let stopped = false
  let owner = session.workspaceId
  const asked = new Set<string>()
  async function read(list: readonly string[]) {
    const workspace = owner
    let found: Order[] = []
    for (let tries = 0; tries < 4; tries++) {
      try {
        found = (await call(useApi().GET('/orders/by-ids', { params: { ...inWorkspace(), query: { ids: list.join(',') } } }))).data ?? []
        break
      } catch (e) {
        if (!isTransient(e)) break // shown as missing
        await new Promise((r) => setTimeout(r, Math.min(65, (e as ApiError).problem.retryAfter ?? 2 ** tries) * 1000))
        if (workspace !== owner || stopped) return
      }
    }
    if (workspace !== owner || stopped) return
    const byId = new Map(found.map((o) => [o.id, o]))
    for (const id of list) orders.set(id, byId.get(id) ?? null)
  }
  watch(() => [session.workspaceId, ...ids()].join(), () => {
    if (owner !== session.workspaceId) { owner = session.workspaceId; orders.clear(); asked.clear() }
    const fresh = ids().filter((id) => !asked.has(id))
    for (const id of fresh) asked.add(id)
    for (const list of inChunks(fresh, ORDERS_BY_ID_MAX)) void read(list)
  }, { immediate: true })
  onScopeDispose(() => { stopped = true })
  const pending = computed(() => ids().some((id) => !orders.has(id)))
  const missing = computed(() => ids().filter((id) => orders.get(id) === null))
  function refresh(id: string) {
    asked.add(id)
    void read([id])
  }
  return { get: (id: string) => orders.get(id), orders, pending, missing, refresh }
}
