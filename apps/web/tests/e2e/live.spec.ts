import { expect, test, type Page, type WebSocketRoute } from '@playwright/test'
// @ts-expect-error the visual run's API mock is plain JavaScript
import { mockApi, WORKSPACES } from '../visual/mock.mjs'

/**
 * Lists that read themselves again (docs/architecture/notes/2026-12-live-updates.md), with the real Centrifugo client and the server played
 * here: what somebody is doing meanwhile isn't touched, and a lost network takes nothing off the screen.
 */
interface Reply { data: { customer: { name: string | null } }[] }

async function openOrders(page: Page) {
  const live = { sockets: [] as WebSocketRoute[], reads: 0, name: null as string | null, away: false }
  await mockApi(page, 'web', 'default', 'en')
  await page.route((u) => u.port === '8080', (r) => (live.away ? r.abort('internetdisconnected') : r.fallback()))
  await page.route((u) => u.pathname.endsWith('/realtime/token'), (r) => (live.away ? r.abort('internetdisconnected') : r.fulfill({ status: 200, contentType: 'application/json', headers: { 'access-control-allow-origin': 'http://localhost:' + new URL(page.url()).port, 'access-control-allow-credentials': 'true' }, body: JSON.stringify({ data: { token: 't', expires_at: 0, channels: [] } }) })))
  await page.route((u) => /\/v1\/orders$/.test(u.pathname), async (r) => {
    if (live.away || r.request().method() !== 'GET') return r.fallback()
    live.reads++
    if (!live.name) return r.fallback()
    const url = r.request().url()
    const body = answers.get(url)
    if (!body) return r.fallback()
    const next = JSON.parse(body) as Reply
    next.data[0]!.customer.name = live.name
    await r.fulfill({ status: 200, contentType: 'application/json', headers: { 'access-control-allow-origin': 'http://localhost:' + new URL(page.url()).port, 'access-control-allow-credentials': 'true' }, body: JSON.stringify(next) })
  })
  const answers = new Map<string, string>()
  page.on('response', async (r) => { if (/\/v1\/orders$/.test(new URL(r.url()).pathname) && r.ok() && !answers.has(r.url())) answers.set(r.url(), await r.text().catch(() => '')) })
  await page.routeWebSocket('ws://localhost:8000/connection/websocket', (ws) => {
    if (live.away) return void ws.close({ code: 1011, reason: 'away' })
    live.sockets.push(ws)
    ws.onMessage((text) => {
      for (const line of String(text).split('\n')) {
        const m = JSON.parse(line || '{}') as { id?: number; connect?: object }
        if (m.connect) ws.send(JSON.stringify({ id: m.id, connect: { client: 'c', version: '6', expires: true, ttl: 600, ping: 25, pong: true, subs: { 'workspace:w1:orders': {} } } }))
      }
    })
  })
  await page.addInitScript((ws) => {
    localStorage.setItem('trik.workspace', ws)
    document.cookie = 'trik_locale=en; path=/'
  }, WORKSPACES[0] as string)
  await page.goto('/orders')
  await expect(page.locator('main table tbody tr[data-row-key]').first()).toBeVisible({ timeout: 30_000 })
  await expect.poll(() => live.sockets.length).toBeGreaterThan(0)
  return { live, changed: (area: string) => live.sockets.at(-1)!.send(JSON.stringify({ push: { channel: 'workspace:w1:orders', pub: { data: { type: 'changed', area } } } })) }
}
/** The element that scrolls around the list. */
const scroller = (page: Page) => page.locator('main table').evaluateHandle((el) => { let e: Element | null = el; while (e && !(e.scrollHeight > e.clientHeight + 50 && /auto|scroll/.test(getComputedStyle(e).overflowY))) e = e.parentElement; return e ?? document.scrollingElement! })

test('a change shows in the list, and the search somebody types in, the place they scrolled to and the focus stay', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 420 })
  const { live, changed } = await openOrders(page)
  const list = await scroller(page)
  await list.evaluate((e) => { e.scrollTop = 160 })
  const search = page.locator('main input[type=search]').first()
  await search.evaluate((e) => (e as HTMLElement).focus({ preventScroll: true }))
  const at = await list.evaluate((e) => e.scrollTop)
  expect(at).toBeGreaterThan(50)
  const reads = live.reads
  live.name = 'Farida Live'
  changed('orders')
  await expect(page.locator('main table tbody tr[data-row-key]').first()).toContainText('Farida Live')
  expect(live.reads).toBeGreaterThan(reads)
  expect(await list.evaluate((e) => e.scrollTop)).toBe(at)
  await expect(search).toBeFocused()
})

test('three minutes without network: the list stays, and what changed meanwhile comes with it', async ({ page }) => {
  await page.clock.install()
  const { live } = await openOrders(page)
  const rows = await page.locator('main table tbody tr[data-row-key]').count()
  live.away = true
  live.sockets.at(-1)!.close({ code: 1006, reason: 'gone' })
  for (let i = 0; i < 18; i++) {
    await page.clock.runFor(10_000)
    expect(await page.locator('main table tbody tr[data-row-key]').count()).toBe(rows)
  }
  await page.getByRole('button', { name: /more notices/ }).click() // the mock's day has more urgent ones
  await expect(page.getByText('Live updates are paused')).toBeVisible()
  live.away = false
  live.name = 'Farida Later'
  // the page's clock runs in small steps, so the answers, which take real time, come in between
  const later = (what: () => Promise<number>) => expect.poll(async () => { await page.clock.runFor(1_000); return what() }, { timeout: 30_000, intervals: [100] })
  await later(() => page.getByText('Live updates are paused').count()).toBe(0)
  await later(() => page.locator('main table tbody tr[data-row-key]').first().getByText('Farida Later').count()).toBe(1)
})
