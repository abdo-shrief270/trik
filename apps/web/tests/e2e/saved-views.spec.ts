import { expect, test, type Page } from '@playwright/test'
// @ts-expect-error the visual run's API mock is plain JavaScript
import { mockApi, WORKSPACES } from '../visual/mock.mjs'

/** Saved views of the inbox, orders and the confirmation board in a browser: what is saved, who shares, who may change, and what the window says when the API refuses. */
interface Sent { method: string; path: string; body: Record<string, unknown> | null }
async function open(page: Page, address: string, width = 1440, change?: () => Promise<unknown>) {
  const sent: Sent[] = []
  page.on('request', (r) => { const u = new URL(r.url()); if (/views/.test(u.pathname) && ['POST', 'PATCH', 'DELETE'].includes(r.method())) sent.push({ method: r.method(), path: u.pathname, body: r.postDataJSON() as Sent['body'] }) })
  await page.setViewportSize({ width, height: 900 })
  await mockApi(page, 'web', 'data', 'en')
  await change?.()
  await page.addInitScript((ws) => {
    localStorage.setItem('trik.workspace', ws)
    document.cookie = 'trik_locale=en; path=/'
  }, WORKSPACES[0] as string)
  await page.goto(address)
  await expect(page.locator('h1').first()).toBeVisible({ timeout: 30_000 })
  return sent
}
const side = (page: Page) => page.locator('[data-saved-views]')
const refuse = (page: Page, path: string, method: string, status: number, code: string) => page.route(path, (r) => (r.request().method() === method ? r.fulfill({ status, contentType: 'application/problem+json', body: JSON.stringify({ code, status, title: code }) }) : r.fallback()))

test('orders: "today in Cairo" is saved for the team as today, and opens from the side panel', async ({ page }) => {
  const sent = await open(page, '/orders?status=confirming')
  const filters = page.locator('[data-filters-side]')
  await filters.getByRole('radio', { name: 'Today' }).check()
  await filters.getByRole('checkbox', { name: 'Giza' }).check()
  await page.locator('[data-save-view-top]').click()
  const window = page.locator('dialog[open]')
  await expect(window.locator('[data-view-keeps]')).toContainText('Status: Confirming')
  await expect(window.locator('[data-view-keeps]')).toContainText('Today')
  await expect(window).toContainText('Only you can change it; shop owners and admins can delete it.')
  await window.getByLabel('Name').fill('Giza today')
  await window.getByRole('switch', { name: 'Share it with the team' }).click()
  await window.getByRole('button', { name: 'Save', exact: true }).click()
  await expect(window).toHaveCount(0)
  expect(sent).toEqual([{ method: 'POST', path: '/v1/order-views', body: { name: 'Giza today', kind: 'orders', shared: true, filters: { status: 'confirming', governorate: 'GZ', placed: 'today' } } }])
  const row = side(page).getByRole('link', { name: 'Giza today' })
  await expect(row).toHaveAttribute('aria-current', 'page')
  // its status is not a second current row
  await expect(page.getByRole('button', { name: /^Confirming/ })).toHaveAttribute('aria-pressed', 'false')
  await page.getByRole('button', { name: /^Shipped/ }).click()
  await expect(page).toHaveURL(/\/orders\?status=shipped$/) // from a view, a status is the status as it is
  await row.click()
  await expect(page).toHaveURL(/placed=today/)
  await expect(page.locator('[data-applied]')).toContainText('Giza')
})

test('a teammate\'s view: who shares it, and only the bin for the shop\'s owner', async ({ page }) => {
  const sent = await open(page, '/orders')
  const shared = side(page).getByRole('link').nth(1)
  await expect(shared).toContainText('كريم حسن')
  await shared.click()
  await expect(page).toHaveURL(/gov=C/)
  await side(page).locator('[data-save-view]').click()
  const row = page.locator('dialog[open] [data-view-row]').nth(1)
  await expect(row).toContainText('Shared by كريم حسن')
  await expect(row.locator('[data-view-edit]')).toHaveCount(0)
  await row.locator('[data-view-delete]').click()
  await expect(page.getByRole('dialog').last()).toContainText('It goes for the whole team')
  await page.getByRole('button', { name: 'Delete view' }).click()
  await expect(page.locator('[data-view-row]')).toHaveCount(1)
  expect(sent.map((s) => s.method)).toEqual(['DELETE'])
  // the list stays as it is: the view is gone, its filters are still on
  await page.keyboard.press('Escape')
  await expect(page.locator('[data-applied]')).toContainText('Cairo')
})

test('the inbox: a search is never shared, and the window says so before Save', async ({ page }) => {
  const sent = await open(page, '/inbox')
  await page.locator('[data-inbox-search] input').fill('mona')
  await expect(page.locator('[data-inbox-list] [data-conversation]').first()).toBeVisible()
  await page.locator('[data-inbox-side] [data-save-view]').click()
  const window = page.locator('dialog[open]')
  await expect(window.getByRole('switch', { name: 'Share it with the team' })).toBeDisabled()
  await expect(window).toContainText('a search is never shared')
  await window.getByLabel('Name').fill('Mona')
  await window.getByRole('button', { name: 'Save', exact: true }).click()
  await expect(window).toHaveCount(0)
  expect(sent[0]!.body).toMatchObject({ name: 'Mona', shared: false, sort: 'newest', filters: { q: 'mona' } })
})

test('orders: what is searched for is not saved, and the window says so', async ({ page }) => {
  await open(page, '/orders')
  await page.getByRole('searchbox').first().fill('mona')
  await page.getByRole('searchbox').first().press('Enter')
  await page.locator('[data-save-view-top]').click()
  await expect(page.locator('dialog[open] [data-view-keeps]')).toContainText('The search isn\'t saved')
  await expect(page.locator('dialog[open]').getByRole('switch')).toBeEnabled()
})

test('changing a view: its name, then the filters it was changed to; the rest is not sent', async ({ page }) => {
  const sent = await open(page, '/confirmations')
  const own = side(page).getByRole('link').first()
  await own.click()
  await expect(page).toHaveURL(/gov=GZ/)
  await page.locator('[data-filters-side]').getByRole('checkbox', { name: 'Cairo' }).check()
  await side(page).locator('[data-save-view]').click()
  const window = page.locator('dialog[open]')
  await window.locator('[data-view-edit]').first().click()
  await window.getByLabel('Name').fill('Giza')
  await window.getByRole('button', { name: 'Save changes' }).click()
  await expect(window.locator('[data-view-row]').first()).toContainText('Giza')
  // the view that is open was changed: one press puts the list's filters in it
  await expect(window.locator('[data-view-changed]')).toContainText('You changed "Giza"')
  await window.getByRole('button', { name: 'Update the view' }).click()
  await expect(window).toHaveCount(0)
  expect(sent.map((s) => s.body)).toEqual([{ name: 'Giza' }, { filters: { stage: 'needs_call', governorate: 'GZ,C', risk: 'high,medium' } }])
  await expect(own).toHaveAttribute('aria-current', 'page')
})

test('every refusal is said in the window, which stays as it was filled in', async ({ page }) => {
  await open(page, '/orders')
  await page.locator('[data-save-view-top]').click()
  const window = page.locator('dialog[open]')
  const name = window.getByLabel('Name')
  for (const [status, code, words] of [[409, 'view-exists', 'You already have a view with this name'], [422, 'too-many-views', 'You have 20 saved views here'], [422, 'too-many-shared-views', 'The team shares 50 views here'], [422, 'search-not-shareable', 'can\'t be shared'], [422, 'validation-failed', 'isn\'t accepted any more']] as const) {
    await refuse(page, '**/v1/order-views**', 'POST', status, code)
    await name.fill('Cairo')
    await window.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(window).toContainText(words)
    await expect(name).toHaveValue('Cairo')
  }
})

test('a name the API refuses is said at its box, and one with tags is only text', async ({ page }) => {
  await open(page, '/orders')
  await page.locator('[data-save-view-top]').click()
  const window = page.locator('dialog[open]')
  const refuseName = (r: import('@playwright/test').Route) => (r.request().method() === 'POST' ? r.fulfill({ status: 422, contentType: 'application/problem+json', body: JSON.stringify({ code: 'validation-failed', status: 422, title: 'Invalid', errors: { name: ['The name format is invalid.'] } }) }) : r.fallback())
  await page.route('**/v1/order-views**', refuseName)
  await window.getByLabel('Name').fill('<b>Cairo</b>')
  await window.getByRole('button', { name: 'Save', exact: true }).click()
  await expect(window.getByLabel('Name')).toHaveAttribute('aria-invalid', 'true')
  await expect(window).toContainText('This name can\'t be used')
  await page.unroute('**/v1/order-views**', refuseName)
  await window.getByRole('button', { name: 'Save', exact: true }).click()
  await expect(side(page).getByRole('link', { name: '<b>Cairo</b>' })).toBeVisible()
  await expect(page.getByText('View "<b>Cairo</b>" saved.').first()).toBeVisible()
})

test('a view this role can\'t use is there, locked, and says why', async ({ page }) => {
  await open(page, '/orders', 1440, () => page.route('**/v1/order-views?**', (r) => r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [{ id: 'v1', kind: 'orders', name: 'Losses', filters: { profit: 'loss' }, shared: true, author_id: 'x', mine: false, can_change: false, can_delete: false, author_left: false, usable: false }, { id: 'v2', kind: 'orders', name: 'Old giant', filters: { courier: 'Bosta' }, shared: true, author_id: 'y', mine: false, can_change: true, can_delete: true, author_left: true, usable: true }] }) })))
  await expect(side(page).getByRole('link', { name: 'Losses' })).toHaveCount(0)
  await side(page).getByRole('button', { name: 'Losses' }).click()
  const window = page.locator('dialog[open]')
  await expect(window.locator('[data-view-row]').first()).toContainText('it uses a filter your role can\'t see')
  await expect(window.locator('[data-view]').first()).toBeDisabled()
  await expect(window.locator('[data-view-row]').nth(1)).toContainText('Its author left the team')
  await window.locator('[data-view-edit]').click()
  await expect(window).toContainText('When you change it, it becomes yours')
})

test('a phone: the view is a tab with a star, and says that the team has it', async ({ page }) => {
  await open(page, '/orders', 390)
  await page.locator('[data-status-tabs]').getByRole('tab', { name: 'القاهرة النهارده' }).click() // (the views come after the statuses)
  await expect(page).toHaveURL(/placed=today/)
  await expect(page.locator('[data-filters-note]')).toContainText('Shared by كريم حسن')
  await page.locator('[data-filters-open]').click()
  await page.locator('dialog[open] [data-save-view]').click()
  await expect(page.locator('[data-view-keeps]')).toContainText('Cairo')
})

test('a view that a teammate shares shows by itself, and one they delete goes', async ({ page }) => {
  let views: object[] = []
  await page.clock.install()
  await open(page, '/orders', 1440, () => page.route('**/v1/order-views?**', (r) => r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: views }) })))
  await expect(side(page).getByRole('link')).toHaveCount(0)
  views = [{ id: 'v1', kind: 'orders', name: 'Bosta today', filters: { courier: 'Bosta', placed: 'today' }, shared: true, author_id: 'x', mine: false, can_change: false, can_delete: false, author_left: false, usable: true }]
  // no live connection in this mock: read again by the clock
  await expect.poll(async () => { await page.clock.runFor(20_000); return side(page).getByRole('link').count() }).toBe(1)
  views = []
  await expect.poll(async () => { await page.clock.runFor(20_000); return side(page).getByRole('link').count() }).toBe(0)
})

for (const [address, status] of [['/orders', 'Confirming'], ['/confirmations', 'Needs a call']] as const) {
  test(`${address}: from a view, its own status without the filters is not the view with a change`, async ({ page }) => {
    await open(page, address)
    await side(page).getByRole('link').nth(address === '/orders' ? 1 : 0).click()
    await expect(page).toHaveURL(/[?&]v=/)
    await page.getByRole('button', { name: new RegExp(`^${status}`) }).click()
    await expect(page.locator('[data-applied]')).toHaveCount(0)
    await expect(page).not.toHaveURL(/[?&]v=/)
    await page.locator('[data-saved-views] [data-save-view]').click()
    await expect(page.locator('dialog[open] [data-view-keeps]')).toBeVisible()
    await expect(page.locator('[data-view-changed]')).toHaveCount(0)
  })
}

test('a view deleted elsewhere while its name was typed: said, and what was typed stays', async ({ page }) => {
  await open(page, '/orders')
  await page.locator('[data-save-view-top]').click()
  const window = page.locator('dialog[open]')
  await window.locator('[data-view-edit]').first().click()
  await window.getByLabel('Name').fill('Late deposits, my words')
  await refuse(page, '**/v1/order-views/**', 'PATCH', 404, 'not-found')
  await page.route('**/v1/order-views?**', (r) => r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) }))
  await window.getByRole('button', { name: 'Save changes' }).click()
  await expect(window.locator('[data-view-error]')).toContainText('isn\'t there any more')
  await expect(window.locator('[data-view-row]')).toHaveCount(0)
  await expect(window.getByLabel('Name')).toHaveValue('Late deposits, my words')
})
