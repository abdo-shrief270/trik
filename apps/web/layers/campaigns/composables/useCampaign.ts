import { isFinalPollError, nextPoll, POLL, type Campaign } from '../utils/campaigns'

/**
 * One campaign, kept fresh by the live area `campaigns`: its state and its counters. Only while live updates are away it asks
 * by itself for as long as something can still change (`nextPoll`: sending, scheduled, or receipts still arriving) and the tab is
 * visible, and gives up after a few failures in a row (`stalled`: the page offers "Refresh").
 */
export function useCampaign(id: Ref<string>) {
  const session = useSessionStore()
  const campaign = ref<Campaign | null>(null)
  const loading = ref(true)
  const error = ref<ApiError | null>(null)
  const stalled = ref(false)
  let failures = 0
  let timer: ReturnType<typeof setTimeout> | undefined
  let alive = true

  const fetchOne = async () => (await call(useApi().GET('/campaigns/{campaign}', { params: { ...inWorkspace(), path: { campaign: id.value } } }))).data

  function plan() {
    clearTimeout(timer)
    if (!alive) return
    if (liveConnected.value) return void (stalled.value = false)
    const delay = nextPoll(campaign.value, Date.now(), { failures, visible: document.visibilityState === 'visible' })
    stalled.value = failures >= POLL.maxFailures
    if (delay !== null) timer = setTimeout(tick, delay)
  }

  async function tick() {
    const asked = id.value
    try {
      const fresh = await fetchOne()
      if (!alive || asked !== id.value) return
      campaign.value = fresh
      failures = 0
    } catch (e) {
      if (!alive || asked !== id.value) return
      // gone or no longer ours to see: show that instead of stale numbers
      if (e instanceof ApiError && isFinalPollError(e.status)) {
        campaign.value = null
        error.value = e
        return
      }
      failures++
    }
    plan()
  }

  /** The first load, a retry, or "Refresh" after the poller stalled. */
  async function load() {
    clearTimeout(timer)
    loading.value = !campaign.value
    error.value = null
    failures = 0
    stalled.value = false
    const asked = id.value
    try {
      const fresh = await fetchOne()
      if (!alive || asked !== id.value) return
      campaign.value = fresh
    } catch (e) {
      if (!alive || asked !== id.value) return
      error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
    } finally {
      loading.value = false
    }
    plan()
  }

  /** After an action that answered with the campaign (cancel): show it and plan the next refresh. */
  function set(c: Campaign) {
    campaign.value = c
    failures = 0
    plan()
  }

  const onVisible = () => {
    if (document.visibilityState === 'visible' && campaign.value && !error.value) plan()
    else clearTimeout(timer)
  }
  onMounted(() => document.addEventListener('visibilitychange', onVisible))
  onBeforeUnmount(() => {
    alive = false
    clearTimeout(timer)
    document.removeEventListener('visibilitychange', onVisible)
  })
  useLive('campaigns', () => campaign.value && tick(), { poll: 0 })
  watch(liveConnected, () => campaign.value && !error.value && plan())
  watch([id, () => session.workspaceId], () => {
    campaign.value = null
    void load()
  }, { immediate: true })

  return { campaign, loading, error, stalled, load, set }
}
