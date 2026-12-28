import { expect, test, type Page, type Route, type WebSocketRoute } from '@playwright/test'
// @ts-expect-error the visual run's API mock is plain JavaScript
import { mockApi, WORKSPACES } from '../visual/mock.mjs'

/** Settings › Branches (#291) and what the branches do in Orders and Reports, against the visual run's mocked API. */
interface Sent { method: string; path: string; body: Record<string, unknown> | null }
async function open(page: Page, address: string, before?: () => Promise<unknown>) {
  const sent: Sent[] = []
  page.on('request', (r) => { const u = new URL(r.url()); if (u.pathname.startsWith('/v1/')) sent.push({ method: r.method(), path: u.pathname.slice(3) + u.search, body: r.method() === 'GET' ? null : r.postDataJSON() as Sent['body'] }) })
  await page.setViewportSize({ width: 1440, height: 900 })
  await mockApi(page, 'web', 'data', 'en')
  await before?.()
  await page.addInitScript((ws) => {
    localStorage.setItem('trik.workspace', ws)
    document.cookie = 'trik_locale=en; path=/'
  }, WORKSPACES[0] as string)
  await page.goto(address)
  await expect(page.locator('main h1').first()).toBeVisible({ timeout: 30_000 })
  return { sent, writes: () => sent.filter((s) => s.method !== 'GET' && s.path.startsWith('/team/branches')) }
}

test('a save sends only what was changed, and a refusal says what to do', async ({ page }) => {
  let refuse = false
  const { writes } = await open(page, '/settings/branches', () => page.route((u) => /\/v1\/team\/branches\/[^/]+$/.test(u.pathname), (r) => (refuse && r.request().method() === 'PATCH'
    ? r.fulfill({ status: 422, contentType: 'application/problem+json', headers: { 'access-control-allow-origin': new URL(page.url()).origin, 'access-control-allow-credentials': 'true' }, body: JSON.stringify({ code: 'branch-overlap', status: 422 }) })
    : r.fallback())))
  await page.locator('[data-branch]').nth(1).click()
  const name = page.getByRole('textbox', { name: 'Name' })
  await name.fill('Giza and October')
  refuse = true
  await page.getByRole('button', { name: 'Save branch' }).click()
  await expect(page.getByText('Another branch took one of these places meanwhile')).toBeVisible()
  await expect(name).toHaveValue('Giza and October') // what was typed stays
  expect(writes().map((w) => [w.method, w.body])).toEqual([['PATCH', { name: 'Giza and October' }]])
})

test('a branch is deleted only after a yes that says where its orders go', async ({ page }) => {
  const { writes } = await open(page, '/settings/branches')
  await page.locator('[data-branch]').first().click()
  await page.getByRole('button', { name: 'Delete', exact: true }).click()
  const ask = page.getByRole('alertdialog').or(page.locator('dialog[open]')).last()
  await expect(ask).toContainText('Its orders stay, without a branch.')
  await expect(ask).toContainText('New orders from its places go to')
  expect(writes()).toEqual([])
  await ask.getByRole('button', { name: 'Delete branch' }).click()
  await expect.poll(() => writes().map((w) => w.method)).toEqual(['DELETE'])
  await expect(page.getByRole('button', { name: 'Save branch' })).toHaveCount(0) // the panel closed
})

test('orders: one branch at a time, with its number, in the address', async ({ page }) => {
  const { sent } = await open(page, '/orders')
  const branch = page.locator('[data-filters-side]').getByRole('radio', { name: /فرع الجيزة/ })
  await branch.check()
  await expect(page).toHaveURL(/branch=[0-9a-f-]{36}/)
  await expect.poll(() => sent.some((s) => /^\/orders\?.*branch_id=/.test(s.path)) && sent.some((s) => /^\/orders\/counts\?.*branch_id=/.test(s.path))).toBe(true)
  await expect(page.getByRole('button', { name: /^Remove filter: .*فرع الجيزة/ })).toBeVisible()
})

test('the funnel by branch is downloaded by branch', async ({ page }) => {
  const { sent } = await open(page, '/reports/funnel')
  await page.getByRole('radio', { name: 'Branch' }).or(page.getByRole('tab', { name: 'Branch' })).or(page.getByRole('button', { name: 'Branch', exact: true })).first().click()
  await expect.poll(() => sent.some((s) => /^\/analytics\/funnel\?.*by=branch/.test(s.path))).toBe(true)
  await page.getByRole('button', { name: 'Download CSV' }).click()
  await expect.poll(() => sent.some((s) => /^\/analytics\/exports\/funnel\?.*by=branch/.test(s.path))).toBe(true)
})

interface Row { id: string; name: string; regions: string[]; districts: string[]; team_id: string | null; fallback: boolean }
const answer = (page: Page, body: unknown, status = 200) => ({ status, contentType: status < 400 ? 'application/json' : 'application/problem+json', headers: { 'access-control-allow-origin': new URL(page.url()).origin, 'access-control-allow-credentials': 'true' }, body: JSON.stringify(body) })
/** The branches as a server keeps them, which a teammate changes too, and the live connection that says so. */
async function shared(page: Page) {
  const sockets: WebSocketRoute[] = []
  const rows: Row[] = []
  await page.route((u) => u.pathname.endsWith('/realtime/token'), (r) => r.fulfill(answer(page, { data: { token: 't', expires_at: 0, channels: [] } })))
  await page.routeWebSocket('ws://localhost:8000/connection/websocket', (ws) => {
    sockets.push(ws)
    ws.onMessage((text) => {
      for (const line of String(text).split('\n')) {
        const m = JSON.parse(line || '{}') as { id?: number; connect?: object }
        if (m.connect) ws.send(JSON.stringify({ id: m.id, connect: { client: 'c', version: '6', expires: true, ttl: 600, ping: 25, pong: true, subs: { 'workspace:w1:teams': {} } } }))
      }
    })
  })
  const row = (id: number, name: string, regions: string[]): Row => ({ id: `01900000-0000-7000-8000-00000000000${id}`, name, regions, districts: [], team_id: null, fallback: false })
  rows.push(row(1, 'Alexandria', ['ALX']), row(2, 'Giza', ['GZ']))
  await page.route((u) => u.pathname.startsWith('/v1/team/branches'), (r: Route) => {
    const at = rows.findIndex((b) => r.request().url().includes(b.id))
    if (r.request().method() === 'GET') return r.fulfill(answer(page, { data: rows }))
    if (at < 0) return r.fulfill(answer(page, { code: 'not-found', status: 404 }, 404))
    rows[at] = { ...rows[at]!, ...r.request().postDataJSON() as Partial<Row> }
    return r.fulfill(answer(page, { data: rows[at] }))
  })
  return { rows, changed: async () => { await expect.poll(() => sockets.length).toBeGreaterThan(0); sockets.at(-1)!.send(JSON.stringify({ push: { channel: 'workspace:w1:teams', pub: { data: { type: 'changed', area: 'teams' } } } })) } }
}

test('two people change one branch: neither undoes the other, and what is typed stays', async ({ page }) => {
  let team!: Awaited<ReturnType<typeof shared>>
  const { writes } = await open(page, '/settings/branches', async () => { team = await shared(page) })
  const giza = team.rows[1]!
  await page.locator('[data-branch]', { hasText: 'Giza' }).click()
  const name = page.getByRole('textbox', { name: 'Name' })
  await name.fill('Giza west')
  const places = page.getByRole('combobox', { name: 'Whole governorates' })
  await places.click()
  await page.getByRole('listbox', { name: 'Whole governorates' }).getByRole('option', { name: 'Faiyum' }).click()
  await places.press('Escape')
  // a teammate adds Beni Suef to the same branch meanwhile
  team.rows[1] = { ...giza, regions: ['GZ', 'BNS'] }
  await team.changed()
  await expect(page.locator('main table').first()).toContainText('Beni Suef')
  await expect(name).toHaveValue('Giza west')
  await page.getByRole('button', { name: 'Save branch' }).click()
  await expect.poll(() => writes().map((w) => w.body)).toEqual([{ name: 'Giza west', regions: ['GZ', 'BNS', 'FYM'] }])
  // typed and taken back: the form then shows what the teammate changed while it was typed
  await name.fill('Giza west 2')
  team.rows[1] = { ...team.rows[1]!, name: 'Giza and Faiyum' }
  await team.changed()
  await expect(page.locator('main table').first()).toContainText('Giza and Faiyum')
  await name.fill('Giza west')
  await expect(name).toHaveValue('Giza and Faiyum')
})

test('settings: nothing says "you don\'t need this" before the branches are known', async ({ page }) => {
  let go!: () => void
  const held = new Promise<void>((done) => { go = done })
  await open(page, '/settings/branches', () => page.route('**/v1/workspace/features', async (r) => { await held; await r.fallback() }))
  await page.waitForTimeout(500)
  await expect(page.getByText('One place to ship from?')).toHaveCount(0)
  go()
  await expect(page.locator('[data-branch]').first()).toBeVisible()
})

test('orders: the export names the branch, and only a deleted one is called deleted', async ({ page }) => {
  await open(page, '/orders?branch=01900000-0000-7000-8000-00000000000f')
  await expect(page.getByRole('button', { name: 'Remove filter: A deleted branch' })).toBeVisible()
  await page.getByRole('button', { name: 'Export', exact: false }).first().click()
  await expect(page.getByRole('dialog').getByText('A deleted branch')).toBeVisible()
})

test('orders: a role that may not see the branches still sees that one narrows the list', async ({ page }) => {
  await open(page, '/orders?branch=01900000-0000-7000-8000-00000000000f', () => page.route('**/v1/workspace/permissions', (r) => r.fulfill(answer(page, { data: { permissions: ['orders.orders.view', 'workspace.members.view'] } }))))
  await expect(page.getByRole('button', { name: 'Remove filter: Branch' })).toBeVisible()
  await expect(page.locator('[data-filters-side]').getByText('Branch', { exact: true })).toHaveCount(0)
})

test('orders: another workspace does not keep this one\'s branch', async ({ page }) => {
  await open(page, '/orders?branch=01900000-0000-7000-8000-00000000000f&pay=cod')
  await expect(page.getByRole('button', { name: 'Remove filter: A deleted branch' })).toBeVisible()
  await page.keyboard.press('Control+2')
  await expect(page).toHaveURL(/\/orders\?pay=cod$/)
})
