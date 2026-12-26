/**
 * Small pictures of products (#112). A shop's own site can't be shown on the app's pages (its security policy), so Trik
 * fetches each picture once and answers with a small one (GET /catalog/pictures, 20 at a time). One that is still being
 * fetched is asked for again twice; until then, and where there is none, the slot shows a parcel. Pictures are a nicety:
 * nothing waits for them and a failure is silent.
 *
 *   const pictures = useProductPictures(() => products.value.map((p) => p.id))
 *   <ProductPicture :src="pictures[p.id]" />
 */
const kept = reactive(new Map<string, { src: string | null; at: number }>())
const KEEP_MS = 30 * 60_000
const RETRIES = [2_000, 6_000]
const MAX_IDS = 20

export function useProductPictures(ids: () => readonly (string | null | undefined)[]): ComputedRef<Record<string, string | null>> {
  const session = useSessionStore()
  const keyOf = (id: string) => `${session.workspaceId}|${id}`
  const timers = new Set<ReturnType<typeof setTimeout>>()
  const asked = new Set<string>()
  let gone = false

  async function ask(wanted: string[], turn = 0) {
    const later: string[] = []
    for (let i = 0; i < wanted.length; i += MAX_IDS) {
      const some = wanted.slice(i, i + MAX_IDS)
      const problem = { ...lastProblem }
      try {
        const res = await call(useApi().GET('/catalog/pictures', { params: { ...inWorkspace(), query: { ids: some.join(',') } } }))
        for (const id of some) {
          const p = res.data[id]
          if (p?.state === 'pending') later.push(id)
          else kept.set(keyOf(id), { src: p?.src ?? null, at: Date.now() })
        }
      } catch {
        Object.assign(lastProblem, problem) // not a problem to send with a support request
        for (const id of some) asked.delete(id)
        return
      }
    }
    if (later.length && turn < RETRIES.length && !gone) {
      const timer = setTimeout(() => { timers.delete(timer); void ask(later, turn + 1) }, RETRIES[turn])
      timers.add(timer)
    } else for (const id of later) asked.delete(id) // the next time it is on the screen
  }

  watch(() => [...new Set(ids().filter((id): id is string => !!id))].join(), (list) => {
    const wanted = list.split(',').filter((id) => {
      const have = id ? kept.get(keyOf(id)) : undefined
      return id && !asked.has(id) && (!have || Date.now() - have.at > KEEP_MS)
    })
    for (const id of wanted) asked.add(id)
    if (wanted.length) void ask(wanted)
  }, { immediate: true })
  onScopeDispose(() => { gone = true; for (const t of timers) clearTimeout(t) })

  return computed(() => Object.fromEntries(ids().filter((id): id is string => !!id).map((id) => [id, kept.get(keyOf(id))?.src ?? null])))
}
