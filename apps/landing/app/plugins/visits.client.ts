/**
 * Counts visits, pages and WhatsApp presses as daily totals (#177), and remembers which link the visitor came through
 * while they move between pages. No cookie, no storage, no id: the privacy page ("This website") says exactly this, so
 * change both together. Nothing waits for the count: it is sent when the browser is idle, and no answer is fine.
 */
export default defineNuxtPlugin((nuxtApp) => {
  if (asksForPrivacy(navigator as Navigator & { globalPrivacyControl?: boolean })) return

  const endpoint = String(useRuntimeConfig().public.siteEventsUrl || '')
  const source = useSource()
  const found = sourceIn(location.search) // before any navigation drops the query
  const [entry] = performance.getEntriesByType('navigation') as PerformanceNavigationTiming[]
  let first = firstEvent(entry?.type, document.referrer, location.origin)

  function send(event: SiteEvent) {
    if (!endpoint || navigator.webdriver) return
    fetch(endpoint, {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
      body: JSON.stringify({ event, source: found }),
      credentials: 'omit',
      referrerPolicy: 'no-referrer',
      keepalive: true,
    }).catch(() => {})
  }

  // The page's HTML was made without a source. Only once it is hydrated ('app:mounted' is too early on a page that loads
  // something first: Vue then keeps the links as they are in the HTML).
  nuxtApp.hook('app:suspense:resolve', () => {
    source.value = found
  })
  function arrive() {
    if (first) send(first)
    first = null
  }
  onNuxtReady(arrive)
  useRouter().afterEach((to, from, failure) => {
    if (!failure && to.path !== from.path && from.matched.length) send('page')
  })

  // every link to WhatsApp, wherever it is on the page; one press a visit, so that the rate is a share of the visits
  let pressed = false
  const press = (event: MouseEvent) => {
    if (pressed || event.button > 1 || !(event.target as Element).closest?.('a[href^="https://wa.me/"]')) return
    pressed = true
    arrive() // pressed before the browser was idle: a press always has its visit
    send('whatsapp')
  }
  document.addEventListener('click', press, true)
  document.addEventListener('auxclick', press, true) // the middle button: a new tab
})
