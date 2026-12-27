/**
 * How many rows come back when one filter is taken off an empty list, by the filter's chip: for UiFilterNone's `leaves`.
 *
 *   const leaves = useWaysOut({
 *     key: () => (empty.value ? JSON.stringify(query.value) : null),
 *     applied: () => applied.value,
 *     ask: async (id) => { const n = await total(without(id)); return { n, words: words(n) } },
 *   })
 *
 * `key` null: the list has rows, or isn't here yet: nothing is asked. Else one small request for each filter the empty list offers
 * to take off (three at most), one after the other, and never again for the same list within `again` ms, whatever `fresh` says (it
 * changes when something moved). `ask` gives null for a number that isn't worth its request; a failure leaves the button without one.
 */
export function useWaysOut(opts: { key: () => string | null; applied: () => readonly AppliedFilter[]; ask: (id: string) => Promise<WayOut | null>; fresh?: () => unknown; again?: number }) {
  const leaves = ref<Record<string, WayOut>>({})
  let turn = 0
  let of: string | null = null
  let at = 0
  watch([opts.key, () => opts.fresh?.()], async ([key]) => {
    if (key === null) return void turn++
    if (key === of && Date.now() - at < (opts.again ?? 30_000)) return
    const mine = ++turn
    if (key !== of) leaves.value = {}
    of = key
    at = Date.now()
    for (const { id } of waysOut(opts.applied())) {
      const way = await opts.ask(id).catch(() => null)
      if (mine !== turn) return void (at = of === key ? 0 : at) // the list filled, or is another one: the rest was not asked
      if (way) leaves.value = { ...leaves.value, [id]: way }
    }
  }, { immediate: true })
  onScopeDispose(() => { turn++ })
  return leaves
}
