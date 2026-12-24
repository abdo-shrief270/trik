import type { FeatureEffect } from '~/utils/features'

/**
 * What a change would do, asked from the API while it is being written (H21 to H25): `source` is the change as a string,
 * or null when there is nothing to ask yet; it is asked again 400 ms after it stops changing, and only the newest answer
 * counts. Nothing is saved on an old answer: `ready` is false while one is on its way or failed, and `confirm()` asks
 * once more right before saving. It returns false when the numbers moved meanwhile (the new ones are then on screen).
 */
export function useFeaturePreview(source: () => string | null, ask: () => Promise<{ data: FeatureEffect }>, explain: (p: ApiProblem) => string | null) {
  const effect = ref<FeatureEffect | null>(null)
  const busy = ref(false)
  const failed = ref(false)
  const why = ref<string | null>(null)
  let run = 0
  let timer: ReturnType<typeof setTimeout> | undefined

  async function read(mine: number) {
    try {
      const res = (await ask()).data
      if (mine === run) effect.value = res
    } catch (e) {
      if (mine !== run) return
      effect.value = null
      failed.value = true
      why.value = e instanceof ApiError ? explain(e.problem) ?? Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? null : null
    } finally {
      if (mine === run) busy.value = false
    }
  }
  function again(wait = 0) {
    clearTimeout(timer)
    const mine = ++run
    failed.value = false
    why.value = null
    if (source() === null) {
      effect.value = null
      busy.value = false
      return
    }
    busy.value = true
    timer = setTimeout(() => read(mine), wait)
  }
  watch(source, () => again(400), { immediate: true })
  onBeforeUnmount(() => {
    run++
    clearTimeout(timer)
  })

  /** Throws when the API can't say: then nothing may be saved either. */
  async function confirm(): Promise<boolean> {
    const mine = run
    const shown = effect.value
    const now = (await ask()).data
    if (mine === run) effect.value = now
    return mine === run && !!shown && sameEffect(shown, now)
  }
  const ready = computed(() => !!effect.value && !busy.value && !failed.value)
  return { effect, busy, failed, why, ready, again: () => again(), confirm }
}
