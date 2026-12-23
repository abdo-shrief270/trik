import { combine, inMaintenance, parseServerStatus, type ServerStatus } from '../shared/status'
import { fetchJson, probe } from './probe'
import { page } from './render'
import { history, incident, incidents, lastServer, prune, recordMinute, saveServer, summary } from './store'

export interface Env {
  DB: D1Database
  ASSETS: Fetcher
  SITE_URL: string
  APP_URL: string
  API_URL: string
}

/**
 * The public status page (ADR 0014 §5, #441), on Cloudflare: it keeps working when Trik's server doesn't.
 *
 * - `scheduled` (every minute): probes the website, the web app and the API's readiness from Cloudflare's network,
 *   reads `/v1/status` for the server's own component states and the published incidents, and records the minute.
 * - `fetch`: the JSON API the page reads (`/api/summary.json`, `/api/history.json`, `/api/incidents.json`,
 *   `/api/incidents/{id}.json`), the pages (prerendered with the current summary), and the SPA's files.
 *   Everything is cached at the edge for 30 s; it never shows errors, hostnames or anything internal.
 */
export default {
  async scheduled(event: ScheduledController, env: Env, ctx: ExecutionContext): Promise<void> {
    ctx.waitUntil(check(env, event.scheduledTime))
  },

  async fetch(request: Request, env: Env, ctx: ExecutionContext): Promise<Response> {
    const url = new URL(request.url)
    if (request.method !== 'GET' && request.method !== 'HEAD') return new Response('Method not allowed', { status: 405, headers: { Allow: 'GET, HEAD' } })

    // the SPA's built files (hashed names): straight from static assets
    if (/\.[a-z0-9]+$/i.test(url.pathname) && !url.pathname.startsWith('/api/')) return withHeaders(await env.ASSETS.fetch(request), false)

    const cache = (caches as unknown as { default: Cache }).default // Cloudflare's edge cache (the DOM types don't know it)
    // by path only: no page or endpoint reads a query parameter, so `?anything` must not get past the cache to D1
    const key = new Request(url.origin + pathOf(url), { method: 'GET' })
    const hit = await cache.match(key)
    if (hit) return hit

    const res = await route(url, env)
    if (res.status === 200) {
      // the edge copy expires after 30 s exactly (the Cache API would keep serving a stale-while-revalidate copy)
      const stored = new Response(res.clone().body, res)
      stored.headers.set('Cache-Control', 'public, max-age=30')
      ctx.waitUntil(cache.put(key, stored))
    }
    return res
  },
} satisfies ExportedHandler<Env>

/** One minute's check. Exported for tests. */
export async function check(env: Env, scheduledTime: number, fetcher: typeof fetch = fetch): Promise<void> {
  const minute = Math.floor(scheduledTime / 60_000)
  const [website, webApp, api, raw] = await Promise.all([
    probe(env.SITE_URL, fetcher),
    probe(env.APP_URL, fetcher),
    probe(`${env.API_URL}/readyz`, fetcher),
    fetchJson(`${env.API_URL}/v1/status`, fetcher),
  ])
  const fresh = parseServerStatus(raw)
  if (fresh) await saveServer(env.DB, fresh, Math.floor(scheduledTime / 1000))
  // when the API can't answer, the last copy still says which maintenance is running (it may be why)
  const known: ServerStatus | null = fresh ?? (await lastServer(env.DB))?.server ?? null
  const states = combine({ website: website.state, web_app: webApp.state, api: api.state }, fresh, inMaintenance(known?.incidents ?? [], new Date(scheduledTime)))
  await recordMinute(env.DB, minute, states)
  if (minute % 60 === 0) await prune(env.DB, minute)
}

/** The path without the slashes at its end: what the answer depends on. */
function pathOf(url: URL): string {
  return url.pathname.replace(/\/+$/, '') || '/'
}

async function route(url: URL, env: Env): Promise<Response> {
  const now = Date.now()
  const path = pathOf(url)
  if (path === '/api/summary.json') return json(await summary(env.DB, now))
  if (path === '/api/history.json') return json(await history(env.DB, now))
  if (path === '/api/incidents.json') return json(await incidents(env.DB))
  const m = /^\/api\/incidents\/([0-9a-f-]{36})\.json$/i.exec(path)
  if (m) {
    const found = await incident(env.DB, m[1]!)
    return found ? json(found) : json({ error: 'not-found' }, 404)
  }
  if (path.startsWith('/api/')) return json({ error: 'not-found' }, 404)

  // pages: / (Arabic), /en, /incidents/{id}, /history, and the same under /en
  const lang = path === '/en' || path.startsWith('/en/') ? 'en' : 'ar'
  const rest = lang === 'en' ? path.slice(3) || '/' : path
  const known = rest === '/' || rest === '/history' || /^\/incidents\/[0-9a-f-]{36}$/i.test(rest)
  const template = await (await env.ASSETS.fetch(new Request(new URL('/index.html', url)))).text()
  // the home page carries its 90 days too, so the bars are there before (and without) JavaScript
  const html = page(template, await summary(env.DB, now), lang, { route: known ? rest : null, history: rest === '/' ? await history(env.DB, now) : null, now })
  return withHeaders(new Response(html, {
    status: known ? 200 : 404,
    headers: { 'Content-Type': 'text/html; charset=utf-8' },
  }), true)
}

function json(body: unknown, status = 200): Response {
  return withHeaders(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json; charset=utf-8' } }), true)
}

const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'"

/** Security headers on everything; cache headers for the edge (30 s, then 60 s served stale while refreshing). */
function withHeaders(res: Response, edgeCache: boolean): Response {
  const out = new Response(res.body, res)
  out.headers.set('Content-Security-Policy', CSP)
  out.headers.set('X-Content-Type-Options', 'nosniff')
  out.headers.set('Referrer-Policy', 'no-referrer')
  out.headers.set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains')
  out.headers.set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
  if (edgeCache) out.headers.set('Cache-Control', 'public, max-age=30, stale-while-revalidate=60')
  return out
}
