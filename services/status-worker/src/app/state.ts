import { computed, reactive } from 'vue'
import { type Lang, translate } from '../shared/i18n'
import type { Component, DayCounts, Incident, State } from '../shared/status'

/** The page's state: the language, the route, and what the API last said. A tiny router: no vue-router (size). */
export interface Summary {
  checked_at: string | null
  stale: boolean
  overall: State
  components: { key: Component; state: State }[]
  incidents: Incident[]
}
export interface History { days: string[]; components: Record<Component, { uptime: number | null; days: (DayCounts | null)[] }> }

function parse(path: string): { lang: Lang; route: string } {
  const lang: Lang = path === '/en' || path.startsWith('/en/') ? 'en' : 'ar'
  return { lang, route: (lang === 'en' ? path.slice(3) : path).replace(/\/+$/, '') || '/' }
}

export const store = reactive({
  ...parse(location.pathname),
  summary: null as Summary | null,
  history: null as History | null,
  incidents: null as Incident[] | null,
  incident: null as Incident | null,
  failed: false,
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

async function get<T>(path: string): Promise<T | null> {
  const res = await fetch(path, { headers: { Accept: 'application/json' } })
  return res.ok ? ((await res.json()) as T) : null
}

/** Loads what the current route needs; the summary every minute while the tab is visible. */
export async function load(): Promise<void> {
  try {
    const route = store.route
    const jobs: Promise<unknown>[] = [get<Summary>('/api/summary.json').then((s) => s && (store.summary = s))]
    if (route === '/') jobs.push(get<History>('/api/history.json').then((h) => (store.history = h)))
    if (route === '/history') jobs.push(get<Incident[]>('/api/incidents.json').then((i) => (store.incidents = i)))
    const m = /^\/incidents\/([0-9a-f-]{36})$/i.exec(route)
    if (m) jobs.push(get<Incident>(`/api/incidents/${m[1]}.json`).then((i) => (store.incident = i)))
    await Promise.all(jobs)
    store.failed = false
  } catch {
    store.failed = true
  }
}

/** The prerendered summary the Worker put in the page (so the first view needs no request). */
export function boot(): void {
  const el = document.getElementById('boot')
  if (el?.textContent) {
    try {
      store.summary = JSON.parse(el.textContent) as Summary
    } catch { /* the page loads it anyway */ }
  }
}
