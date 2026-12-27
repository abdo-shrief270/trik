import type { components } from '~/types/api'

type Handoff = components['schemas']['CourierHandoff']

/**
 * Hand confirmed orders to couriers in one go (#195): the API books each on its suggested courier (else the default
 * account) in the background, and the live area `handoffs` says when one is through (asked every few seconds without it). `ship(ids)` resolves with the result, or
 * null when it could not start (the error is in `error`). An answer lost while polling changes nothing: the bookings
 * go on, and the last progress seen is the result.
 */
export function useHandoff() {
  const running = ref(false)
  const progress = ref<Handoff | null>(null)
  const error = ref<ApiError | null>(null)
  let stopped = false
  onScopeDispose(() => { stopped = true })
  /** Ends the pause between two questions: the API said that something moved. */
  let wake = () => {}
  useLive('handoffs', () => wake(), { gap: 500, poll: 0, when: () => running.value })

  async function ship(orderIds: string[]): Promise<Handoff | null> {
    if (running.value || !orderIds.length) return null
    running.value = true
    error.value = null
    progress.value = null
    try {
      const started = await call(useApi().POST('/couriers/handoffs', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': crypto.randomUUID() } }, body: { order_ids: orderIds.slice(0, 100) } }))
      let handoff = started.data ?? null
      progress.value = handoff
      // each order is booked by its own job: ask again until all are through (two minutes at most)
      const until = Date.now() + 120_000
      while (handoff?.id && handoff.status !== 'done' && Date.now() < until && !stopped) {
        await new Promise<void>((r) => { wake = r; setTimeout(r, liveConnected.value ? 5_000 : 2_000) })
        try {
          handoff = (await call(useApi().GET('/couriers/handoffs/{handoff}', { params: { ...inWorkspace(), path: { handoff: handoff.id } } }))).data ?? handoff
          progress.value = handoff
        } catch (e) {
          if (!isTransient(e)) break
        }
      }
      return handoff
    } catch (e) {
      error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
      return null
    } finally {
      running.value = false
    }
  }
  return { running, progress, error, ship }
}
