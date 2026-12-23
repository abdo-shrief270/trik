import { computed, reactive } from 'vue'
import { type Lang, translate } from '../shared/i18n'
import type { Component, DayCounts, Incident, State } from '../shared/status'
import { clockSkew } from '../shared/view'

/** The page's state: the language, the route, and what the API last said. A tiny router: no vue-router (size). */
export interface Summary {
  checked_at: string | null
  stale: boolean
  overall: State
  components: { key: Component; state: State }[]
  incidents: Incident[]
}
export interface History { days: string[]; components: Record<Component, { uptime: number | null; days: (DayCounts | null)[] }> }

/** Where one thing the page reads stands: asked for, here, not there (404), or it couldn't be read. */
export type Loaded = 'loading' | 'ready' | 'missing' | 'failed'

export function parse(path: string): { lang: Lang; route: string } {
  const lang: Lang = path === '/en' || path.startsWith('/en/') ? 'en' : 'ar'
  return { lang, route: (lang === 'en' ? path.slice(3) : path).replace(/\/+$/, '') || '/' }
}

export function incidentId(route: string): string | null {
  return /^\/incidents\/([0-9a-f-]{36})$/i.exec(route)?.[1] ?? null
}

export const store = reactive({
  ...parse(location.pathname),
  summary: null as Summary | null,
  history: null as History | null,
  incidents: null as Incident[] | null,
  incident: null as Incident | null,
  /** What each of them is doing; "failed" only while there is nothing to show instead. */
  loaded: { summary: 'loading' as Loaded, incidents: 'loading' as Loaded, incident: 'loading' as Loaded },
  /** The last refresh didn't get through (what is on screen is the last good copy). */
  failed: false,
  /** The clock the page's "ago" and "so far" are counted from: it moves with every refresh. */
  now: Date.now(),
})

export const t = (key: string, params?: Record<string, string | number>) => translate(store.lang, key, params)
export const dir = computed(() => (store.lang === 'ar' ? 'rtl' : 'ltr'))

/** A link inside the page, in the current language. */
export function href(route: string, lang: Lang = store.lang): string {
  return lang === 'en' ? `/en${route === '/' ? '' : route}` : route
}

export function go(path: string): void {
  history.pushState(null, '', path)
  Object.assign(store, parse(path))
  window.scrollTo(0, 0)
  void load()
}
addEventListener('popstate', () => {
  Object.assign(store, parse(location.pathname))
  void load()
})

type Got<T> = { is: 'ready'; data: T } | { is: 'missing' } | { is: 'failed' }

let skew = 0 // how far this device's clock is off (clockSkew)

async function get<T>(path: string): Promise<Got<T>> {
  try {
    const res = await fetch(path, { headers: { Accept: 'application/json' } })
    skew = clockSkew(res.headers.get('date'), Date.now())
    if (res.status === 404) return { is: 'missing' }
    return res.ok ? { is: 'ready', data: (await res.json()) as T } : { is: 'failed' }
  } catch {
    return { is: 'failed' }
  }
}

let lastLoad = 0

/**
 * Loads what the current route needs; the summary every minute while the tab is visible. A refresh that fails keeps
 * the last good copy on screen (`failed` says so); only a first load with nothing to show is "failed".
 */
export async function load(): Promise<void> {
  lastLoad = Date.now()
  const route = store.route
  const id = incidentId(route)
  let ok = true
  const keep = (got: Got<unknown>, had: boolean): Loaded => {
    if (got.is === 'failed') ok = false
    return got.is === 'failed' && had ? 'ready' : got.is
  }

  if (id && store.incident?.id !== id) {
    store.incident = null // never the previous incident under the new address
    store.loaded.incident = 'loading'
  }
  if (!store.summary) store.loaded.summary = 'loading'
  if (route === '/history' && !store.incidents) store.loaded.incidents = 'loading'

  const jobs: Promise<void>[] = [get<Summary>('/api/summary.json').then((got) => {
    if (got.is === 'ready') store.summary = got.data
    store.loaded.summary = keep(got, store.summary !== null)
  })]
  if (route === '/') {
    jobs.push(get<History>('/api/history.json').then((got) => {
      if (got.is === 'ready') store.history = got.data
      keep(got, true) // the bars are extra: the page stands without them
    }))
  }
  if (route === '/history') {
    jobs.push(get<Incident[]>('/api/incidents.json').then((got) => {
      if (got.is === 'ready') store.incidents = got.data
      store.loaded.incidents = keep(got, store.incidents !== null)
    }))
  }
  if (id) {
    jobs.push(get<Incident>(`/api/incidents/${id}.json`).then((got) => {
      if (incidentId(store.route) !== id) return // the reader moved on while it loaded
      if (got.is === 'ready') store.incident = got.data
      else if (got.is === 'missing') store.incident = null
      store.loaded.incident = keep(got, store.incident !== null)
    }))
  }
  await Promise.all(jobs)
  store.failed = !ok
  store.now = Date.now() + skew
}

/** Every minute while the tab is visible, and at once when the reader comes back to a tab that sat hidden. */
export function keepFresh(): void {
  setInterval(() => {
    if (document.visibilityState === 'visible') void load()
  }, 60_000)
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible' && Date.now() - lastLoad > 60_000) void load()
  })
}

function bootJson<T>(id: string): T | null {
  const el = document.getElementById(id)
  if (!el?.textContent) return null
  try {
    return JSON.parse(el.textContent) as T
  } catch {
    return null // the page loads it anyway
  }
}

/** The summary (and the 90 days) the Worker put in the page, so the first view needs no request and nothing jumps. */
export function boot(): void {
  store.summary = bootJson<Summary>('boot')
  store.history = bootJson<History>('boot-history')
  if (store.summary) store.loaded.summary = 'ready'
}
