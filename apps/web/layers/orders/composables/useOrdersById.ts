import type { components } from '~/types/api'

type Order = components['schemas']['Order']

/**
 * Orders by id, asked for once each, a few at a time: the returns list carries only an order's id, and a page of
 * labels is a list of ids. `get(id)` is undefined until it arrives and null when it could not be read. A hundred of
 * them reach the API's 120 requests a minute: then it waits as long as the API says and goes on, so a label is never
 * missing because the others were asked for too fast.
 */
export function useOrdersById(ids: () => readonly string[], parallel = 6) {
  const orders = reactive(new Map<string, Order | null>())
  const session = useSessionStore()
  let queue: string[] = []
  let running = 0
  let resumeAt = 0
  let stopped = false
  let owner = session.workspaceId
  async function worker() {
    running++
    for (let id = queue.shift(); id; id = queue.shift()) {
      const workspace = owner
      let order: Order | null = null
      for (let tries = 0; tries < 4 && workspace === owner && !stopped; tries++) {
        const wait = resumeAt - Date.now()
        if (wait > 0) await new Promise((r) => setTimeout(r, wait))
        if (workspace !== owner || stopped) break
        try {
          order = (await call(useApi().GET('/orders/{order}', { params: { ...inWorkspace(), path: { order: id } } }))).data ?? null
          break
        } catch (e) {
          if (!isTransient(e)) break // shown as missing
          resumeAt = Math.max(resumeAt, Date.now() + Math.min(65, (e as ApiError).problem.retryAfter ?? 2 ** tries) * 1000)
        }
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
  onScopeDispose(() => { stopped = true; queue = [] })
  const pending = computed(() => ids().some((id) => !orders.has(id)))
  function refresh(id: string) {
    asked.add(id)
    queue.push(id)
    if (running < parallel) void worker()
  }
  return { get: (id: string) => orders.get(id), orders, pending, refresh }
}
