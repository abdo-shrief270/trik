import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import worker, { check, type Env } from '../src/worker/index'
import { probe } from '../src/worker/probe'
import { escapeHtml, page, safeJson } from '../src/worker/render'
import { history, summary } from '../src/worker/store'
import { fakeD1 } from './fakeD1'

const MINUTE = Date.parse('2026-12-04T10:00:00Z')
const INCIDENT = {
  id: '0193f000-0000-7000-8000-0000000000aa', kind: 'incident', status: 'identified', impact: 'major', components: ['whatsapp_sending'],
  title: { ar: 'تأخير في إرسال رسائل WhatsApp', en: 'Delays sending WhatsApp messages' }, started_at: '2026-12-04T09:40:00Z', resolved_at: null,
  scheduled_start: null, scheduled_end: null, updates: [{ status: 'identified', body: { ar: 'عرفنا السبب.', en: 'We found the cause.' }, at: '2026-12-04T09:50:00Z' }],
}
const status = (over: Record<string, string> = {}, incidents: unknown[] = [INCIDENT]) => ({ data: {
  overall: 'outage', incidents,
  components: Object.entries({ website: 'operational', web_app: 'operational', api: 'operational', whatsapp_receiving: 'operational', whatsapp_sending: 'outage', store_sync: 'operational', realtime: 'operational', email: 'operational', ...over }).map(([key, state]) => ({ key, state })),
} })

/** A fake Trik: which URLs answer what. */
function trik(answers: { site?: number; app?: number; ready?: number; status?: unknown }): typeof fetch {
  return (async (input: RequestInfo | URL) => {
    const url = String(input)
    const code = url.startsWith('https://trik.chat') ? answers.site ?? 200 : url.startsWith('https://app.') ? answers.app ?? 200 : url.endsWith('/readyz') ? answers.ready ?? 200 : 0
    if (url.endsWith('/v1/status')) return answers.status === undefined ? new Response('down', { status: 502 }) : Response.json(answers.status)
    return new Response('ok', { status: code })
  }) as typeof fetch
}

let env: Env
beforeEach(() => {
  env = { DB: fakeD1(), ASSETS: { fetch: async () => new Response('<html lang="ar" dir="rtl"><title>Trik Status</title><div id="app"><!--ssr--></div><!--boot--></html>') } as unknown as Fetcher,
    SITE_URL: 'https://trik.chat', APP_URL: 'https://app.trik.chat', API_URL: 'https://api.trik.chat' }
  vi.useFakeTimers({ toFake: ['setTimeout'] })
})
afterEach(() => vi.useRealTimers())

/** check(), with the 2 s retry pause skipped. */
async function run(at: number, fetcher: typeof fetch) {
  const p = check(env, at, fetcher)
  await vi.runAllTimersAsync()
  await p
}

describe('probes', () => {
  it('is up on 2xx, down otherwise, and tries a failure once more first', async () => {
    let calls = 0
    const flaky = (async () => (++calls === 1 ? new Response('', { status: 503 }) : new Response('ok'))) as typeof fetch
    const nap = async () => {}
    expect((await probe('https://x', flaky, nap)).state).toBe('operational')
    expect(calls).toBe(2)
    expect((await probe('https://x', (async () => new Response('', { status: 500 })) as typeof fetch, nap)).state).toBe('outage')
    expect((await probe('https://x', (async () => { throw new Error('dns') }) as typeof fetch, nap)).state).toBe('outage')
  })
})

describe('the minute check', () => {
  it('records every component once a minute, keeps incidents, and never counts a retried minute twice', async () => {
    await run(MINUTE, trik({ status: status() }))
    await run(MINUTE + 10_000, trik({ status: status() })) // the same minute, retried
    const s = await summary(env.DB, MINUTE + 30_000)
    expect(s.overall).toBe('outage')
    expect(s.components.find((c) => c.key === 'whatsapp_sending')?.state).toBe('outage')
    expect(s.incidents[0]?.title.en).toBe('Delays sending WhatsApp messages')
    const h = await history(env.DB, MINUTE)
    expect(h.days).toHaveLength(90)
    expect(h.components.whatsapp_sending.days.at(-1)).toEqual({ operational: 0, maintenance: 0, degraded: 0, outage: 1 })
    expect(h.components.api.uptime).toBe(1)
  })

  it('shows the server down with the API, and still shows the last incidents', async () => {
    await run(MINUTE, trik({ status: status() }))
    await run(MINUTE + 60_000, trik({ ready: 503 })) // the API and /v1/status are down
    const s = await summary(env.DB, MINUTE + 90_000)
    expect(s.components.filter((c) => c.state === 'outage').map((c) => c.key)).toEqual(['api', 'whatsapp_receiving', 'whatsapp_sending', 'store_sync', 'realtime', 'email'])
    expect(s.components.find((c) => c.key === 'website')?.state).toBe('operational')
    expect(s.incidents).toHaveLength(1)
  })

  it('says the page is stale when the checks stop', async () => {
    await run(MINUTE, trik({ status: status() }))
    expect((await summary(env.DB, MINUTE + 4 * 60_000)).stale).toBe(false)
    expect((await summary(env.DB, MINUTE + 6 * 60_000)).stale).toBe(true)
  })
})

describe('pages and the JSON API', () => {
  const caches = { default: { match: async () => undefined, put: async () => {} } }
  const ctx = { waitUntil: () => {} } as unknown as ExecutionContext
  beforeEach(() => vi.stubGlobal('caches', caches))
  afterEach(() => vi.unstubAllGlobals())
  const get = (path: string, method = 'GET') => worker.fetch(new Request(`https://status.trikhq.cloud${path}`, { method }), env, ctx)

  it('serves JSON with security and edge-cache headers', async () => {
    await run(MINUTE, trik({ status: status() }))
    const res = await get('/api/summary.json')
    expect(res.status).toBe(200)
    expect(res.headers.get('Cache-Control')).toBe('public, max-age=30, stale-while-revalidate=60')
    expect(res.headers.get('Content-Security-Policy')).toContain("script-src 'self'")
    expect(((await res.json()) as { overall: string }).overall).toBe('outage')
    expect((await get(`/api/incidents/${INCIDENT.id}.json`)).status).toBe(200)
    expect((await get('/api/incidents/nope.json')).status).toBe(404)
    expect((await get('/api/summary.json', 'POST')).status).toBe(405)
  })

  it('caches by path: an unknown query parameter never gets past the cache', async () => {
    const stored = new Map<string, Response>()
    vi.stubGlobal('caches', { default: {
      match: async (r: Request) => stored.get(r.url)?.clone(),
      put: async (r: Request, res: Response) => { stored.set(r.url, res) },
    } })
    await run(MINUTE, trik({ status: status() }))
    await get('/api/summary.json')
    const prepare = vi.spyOn(env.DB, 'prepare')
    for (const q of ['?x=1', '?utm_source=a&b=2', '?', '/']) expect((await get(`/api/summary.json${q}`)).status).toBe(200)
    expect(prepare).not.toHaveBeenCalled()
    prepare.mockRestore()
    await get('/en?ref=mail')
    expect([...stored.keys()]).toEqual(['https://status.trikhq.cloud/api/summary.json', 'https://status.trikhq.cloud/en'])
  })

  it('prerenders the summary in Arabic at / and English at /en', async () => {
    await run(MINUTE, trik({ status: status() }))
    const ar = await (await get('/')).text()
    expect(ar).toContain('dir="rtl"')
    expect(ar).toContain('فيه أنظمة واقفة')
    const en = await (await get('/en')).text()
    expect(en).toContain('dir="ltr"')
    expect(en).toContain('Some systems are down')
    expect(en).toContain('<script id="boot" type="application/json">')
    expect((await get('/en/nowhere')).status).toBe(404)
  })

  it('never lets incident text become HTML or script', async () => {
    const evil = { ...INCIDENT, title: { ar: '<img src=x onerror=alert(1)>', en: '</script><script>alert(1)</script>' } }
    await run(MINUTE, trik({ status: status({}, [evil]) }))
    const html = await (await get('/en')).text()
    expect(html).not.toContain('<script>alert(1)')
    expect(html).not.toContain('<img src=x')
    expect(escapeHtml('<a href="x">')).toBe('&lt;a href=&quot;x&quot;&gt;')
    expect(safeJson({ t: '</script>' })).not.toContain('</script>')
    expect(page('<html lang="ar" dir="rtl"><title>Trik Status</title><!--ssr--><!--boot-->', { checked_at: null, stale: true, overall: 'operational', components: [], incidents: [] }, 'en')).toContain('lang="en" dir="ltr"')
  })
})
