import { expect, test, type Page } from '@playwright/test'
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
