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
  let whole = true // every filter of `of` was asked about
  watch([opts.key, () => opts.fresh?.()], async ([key]) => {
    if (key === null) {
      turn++
      if (!whole) at = 0 // the list filled, or loads again: the rest is asked when it is empty after all
      return
    }
    if (key === of && Date.now() - at < (opts.again ?? 30_000)) return
    const mine = ++turn
    if (key !== of) leaves.value = {}
    of = key
    at = Date.now()
    whole = false
    for (const { id } of waysOut(opts.applied())) {
      const way = await opts.ask(id).catch(() => null)
      if (mine !== turn) return
      if (way) leaves.value = { ...leaves.value, [id]: way }
    }
    whole = true
  }, { immediate: true })
  onScopeDispose(() => { turn++ })
  return leaves
}
