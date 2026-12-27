import { expect, test, type Page } from '@playwright/test'
// @ts-expect-error the visual run's API mock is plain JavaScript
import { mockApi, WORKSPACES } from '../visual/mock.mjs'

/** The filters of orders, confirmations and customers in a browser, against the visual run's mocked API: what the API is asked, and what the address keeps. */
async function open(page: Page, address: string, api: string, width: number) {
  const asked: URLSearchParams[] = []
  page.on('request', (r) => { const u = new URL(r.url()); if (u.pathname === `/v1${api}`) asked.push(u.searchParams) })
  await page.setViewportSize({ width, height: 900 })
  await mockApi(page, 'web', 'data', 'en')
  await page.addInitScript((ws) => {
    localStorage.setItem('trik.workspace', ws)
    document.cookie = 'trik_locale=en; path=/'
  }, WORKSPACES[0] as string)
  await page.goto(address)
  await expect(page.locator('main h1').first()).toBeVisible({ timeout: 30_000 })
  await expect.poll(() => asked.length).toBeGreaterThan(0)
  return () => Object.fromEntries([...asked.at(-1)!].filter(([k]) => !['per_page', 'cursor'].includes(k)))
}

test('orders: filters add up beside the status, and "Clear all" leaves the status', async ({ page }) => {
  const last = await open(page, '/orders?status=confirming', '/orders', 1440)
  const side = page.locator('[data-filters-side]')
  await side.getByRole('checkbox', { name: 'COD', exact: false }).first().check()
  await side.getByRole('checkbox', { name: 'Bosta' }).check()
  await side.getByRole('checkbox', { name: 'Aramex' }).check()
  await expect.poll(last).toEqual({ status: 'confirming', payment: 'cod', courier: 'Bosta,Aramex' })
  await side.getByRole('radio', { name: 'Today' }).check()
  await expect.poll(() => Object.keys(last()).sort()).toEqual(['courier', 'payment', 'placed_from', 'placed_to', 'status'])
  await page.getByRole('button', { name: 'Remove filter: Bosta' }).click()
  await expect.poll(() => last().courier).toBe('Aramex')
  await side.getByRole('button', { name: 'Clear all' }).click()
  await expect.poll(last).toEqual({ status: 'confirming' })
  await expect(page).toHaveURL(/\/orders\?status=confirming$/)
})

test('orders: a filter typed in the search is offered, taken with the keyboard, and Enter still searches', async ({ page }) => {
  const last = await open(page, '/orders', '/orders', 1440)
  const box = page.getByRole('searchbox').first()
  await box.fill('mona bosta')
  await expect(page.locator('[data-offers]')).toContainText('Courier: Bosta')
  await box.press('ArrowDown')
  await page.keyboard.press('Enter')
  await expect(box).toHaveValue('mona')
  await expect.poll(last).toEqual({ courier: 'Bosta', q: 'mona' })
  await box.fill('paid online')
  await box.press('Enter')
  await expect(page.locator('[data-offers]')).toHaveCount(0)
  await expect.poll(last).toEqual({ courier: 'Bosta', q: 'paid online' })
})

test('orders on a phone: one sheet, chips, tabs', async ({ page }) => {
  const last = await open(page, '/orders', '/orders', 390)
  await page.getByRole('tab', { name: 'Confirming' }).click()
  await page.locator('[data-shortcuts]').getByRole('button', { name: 'Deposit + COD' }).click()
  await page.locator('[data-filters-open]').click()
  const sheet = page.locator('dialog[open]')
  await sheet.getByText('Address needs fixing').click()
  await sheet.locator('[data-filters-done]').click()
  await expect.poll(last).toEqual({ status: 'confirming', payment: 'deposit', needs_address_fix: 'true' })
  await expect(page.locator('[data-applied]').getByRole('button')).toHaveCount(2)
})

test('confirmations: the filters are in the address, and Back undoes nothing by surprise', async ({ page }) => {
  const last = await open(page, '/confirmations?stage=awaiting_customer&gov=C&risk=high,medium', '/orders/board', 1440)
  await expect.poll(last).toEqual({ stage: 'awaiting_customer', governorate: 'C', min_risk: '40' })
  const side = page.locator('[data-filters-side]')
  await side.getByRole('radio', { name: 'Mine' }).check()
  await side.getByRole('radio', { name: 'Giza' }).check()
  await side.getByLabel('Min amount').fill('500')
  await expect.poll(last).toEqual({ stage: 'awaiting_customer', governorate: 'GZ', min_risk: '40', owner: 'me', min_total: '50000' })
  await expect(page).toHaveURL(/gov=GZ/)
  await page.reload()
  await expect.poll(last).toEqual({ stage: 'awaiting_customer', governorate: 'GZ', min_risk: '40', owner: 'me', min_total: '50000' })
  // low stands alone
  await side.getByRole('checkbox', { name: 'Low' }).check()
  await expect.poll(() => last().risk).toBe('low')
  await page.locator('[data-filter-bar]').getByRole('button', { name: 'Clear all' }).click()
  await expect.poll(last).toEqual({ stage: 'awaiting_customer' })
})

test('customers: several filters, and one pressed off', async ({ page }) => {
  const last = await open(page, '/contacts?tier=vip', '/contacts', 1440)
  const side = page.locator('[data-filters-side]')
  await side.locator('[data-filter=marketing]').getByRole('radio', { name: 'Opted in' }).check()
  await side.getByRole('checkbox', { name: 'Blocked only' }).check()
  await expect.poll(last).toEqual({ 'tier': 'vip', 'consent[marketing]': 'granted', 'blocked': 'true' })
  await side.getByRole('radio', { name: 'VIP' }).first().click()
  await expect.poll(last).toEqual({ 'consent[marketing]': 'granted', 'blocked': 'true' })
})
