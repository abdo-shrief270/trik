const READ_TIMEOUT = 20_000

/**
 * Reads the data of a page a shop's customer opened with a secret link. Not through useApi(): no cookies, no workspace,
 * nothing of a seller who may be signed in on the same browser. `missing` is every kind of "no such link" (the API
 * answers one 404 for all of them), `failed` is worth trying again. `readAt`: when the last answer came.
 *
 * Read again every AGAIN_MS while somebody looks and `moving` says that something can still change. By the clock on purpose: a customer
 * has no account, and a live connection (the library, and one more open socket per link in a campaign) costs a phone more than it is worth.
 */
const AGAIN_MS = 15_000

export function useShopperPage<T>(path: 'pay' | 'track', token: string, pattern: RegExp, moving: (data: T) => boolean = () => false) {
  const base = useRuntimeConfig().public.apiBase.replace(/\/$/, '')
  const data = shallowRef<T | null>(null)
  const status = ref<'loading' | 'ready' | 'missing' | 'busy' | 'failed'>('loading')
  const working = ref(false)
  const readAt = ref(0)

  async function load() {
    if (working.value) return
    if (!pattern.test(token)) { status.value = 'missing'; return }
    working.value = true
    // a network that never answers must not leave the page on its skeleton, with no way to try again
    const giveUp = new AbortController()
    const timer = setTimeout(() => giveUp.abort(), READ_TIMEOUT)
    try {
      const res = await fetch(`${base}/${path}/${token}`, { credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer', headers: { Accept: 'application/json' }, signal: giveUp.signal })
      if (res.ok) {
        data.value = ((await res.json()) as { data: T }).data
        readAt.value = Date.now()
        status.value = 'ready'
      } else if (res.status === 404) {
        data.value = null
        status.value = 'missing'
      } else if (!data.value) {
        status.value = res.status === 429 ? 'busy' : 'failed'
      }
    } catch {
      // a page that is already on screen stays there: the next return to it asks again
      if (!data.value) status.value = 'failed'
    } finally {
      clearTimeout(timer)
      working.value = false
    }
  }

  // Back from the payment company's page, or from another app: what is true may have changed.
  function onReturn() { if (document.visibilityState === 'visible' && status.value !== 'missing') void load() }
  let again: ReturnType<typeof setInterval> | undefined
  onMounted(() => {
    void load()
    again = setInterval(() => document.visibilityState === 'visible' && data.value && moving(data.value) && Date.now() - readAt.value >= AGAIN_MS && void load(), 5_000)
    document.addEventListener('visibilitychange', onReturn)
    window.addEventListener('pageshow', onPageShow)
  })
  function onPageShow(e: PageTransitionEvent) { if (e.persisted) onReturn() }
  onBeforeUnmount(() => {
    clearInterval(again)
    document.removeEventListener('visibilitychange', onReturn)
    window.removeEventListener('pageshow', onPageShow)
  })
  return { data, status, working, readAt: readonly(readAt), load }
}
