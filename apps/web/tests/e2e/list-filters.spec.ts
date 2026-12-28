import { expect, test, type Page } from '@playwright/test'
// @ts-expect-error the visual run's API mock is plain JavaScript
import { mockApi, WORKSPACES } from '../visual/mock.mjs'

/** (`per_page=1` is an empty board asking what comes back without a filter.) The filters of orders, confirmations and customers in a browser, against the visual run's mocked API: what the API is asked, and what the address keeps. */
async function open(page: Page, address: string, api: string, width: number, change?: () => Promise<unknown>) {
  const asked: URLSearchParams[] = []
  page.on('request', (r) => { const u = new URL(r.url()); if (u.pathname === `/v1${api}` && u.searchParams.get('per_page') !== '1') asked.push(u.searchParams) })
  await page.setViewportSize({ width, height: 900 })
  await mockApi(page, 'web', 'data', 'en')
  await change?.()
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
  const last = await open(page, '/orders?status=shipped', '/orders', 1440)
  const side = page.locator('[data-filters-side]')
  await side.getByRole('checkbox', { name: 'COD', exact: false }).first().check()
  await side.getByRole('checkbox', { name: 'Bosta' }).check()
  await side.getByRole('checkbox', { name: 'Aramex' }).check()
  await expect.poll(last).toEqual({ status: 'shipped', payment: 'cod', courier: 'Bosta,Aramex' })
  await side.getByRole('radio', { name: 'Today' }).check()
  await expect.poll(last).toEqual({ status: 'shipped', payment: 'cod', courier: 'Bosta,Aramex', placed: 'today' })
  await expect(page).toHaveURL(/placed=today/)
  await page.getByRole('button', { name: 'Remove filter: Bosta' }).click()
  await expect.poll(() => last().courier).toBe('Aramex')
  await side.getByRole('button', { name: 'Clear all' }).click()
  await expect.poll(last).toEqual({ status: 'shipped' })
  await expect(page).toHaveURL(/\/orders\?status=shipped$/)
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
  await expect.poll(last).toEqual({ stage: 'awaiting_customer', governorate: 'C', risk: 'high,medium' })
  const side = page.locator('[data-filters-side]')
  await side.getByRole('radio', { name: 'Mine' }).check()
  await side.getByRole('checkbox', { name: 'Giza' }).check()
  await side.getByLabel('Min amount').fill('500')
  await expect.poll(last).toEqual({ stage: 'awaiting_customer', governorate: 'C,GZ', risk: 'high,medium', owner: 'me', min_total: '50000' })
  await expect(page).toHaveURL(/gov=C(,|%2C)GZ/)
  await page.reload()
  await expect.poll(last).toEqual({ stage: 'awaiting_customer', governorate: 'C,GZ', risk: 'high,medium', owner: 'me', min_total: '50000' })
  // low beside another band, and one of two cities off again
  await side.getByRole('checkbox', { name: 'Low' }).check()
  await side.getByRole('checkbox', { name: 'Medium' }).uncheck()
  await side.getByRole('checkbox', { name: 'Cairo' }).uncheck()
  await expect.poll(last).toEqual({ stage: 'awaiting_customer', governorate: 'GZ', risk: 'high,low', owner: 'me', min_total: '50000' })
  await page.locator('[data-filter-bar]').getByRole('button', { name: 'Clear all' }).click()
  await expect.poll(last).toEqual({ stage: 'awaiting_customer' })
})

test('orders: governorates with the most orders first, all of them, and the ones without one', async ({ page }) => {
  const last = await open(page, '/orders?status=confirming&from=2026-01-01&to=2027-12-31', '/orders', 1440)
  expect(last()).toEqual({ status: 'confirming', placed_from: '2026-01-01', placed_to: '2027-12-31' }) // a link from before
  const group = page.locator('[data-filters-side] [data-filter=governorate]')
  await expect(group.locator('[data-check]').first()).toContainText('Cairo')
  await expect(group.getByRole('checkbox')).toHaveCount(5)
  await group.getByRole('button', { name: 'All governorates (27)' }).click()
  await expect(group.getByRole('checkbox')).toHaveCount(28)
  await group.getByRole('checkbox', { name: 'Cairo' }).check()
  const promised = Number((await group.locator('[data-check=none]').textContent())!.match(/(\d+)\s*$/)![1])
  const cairo = Number((await group.locator('[data-check=C]').textContent())!.match(/(\d+)\s*$/)![1])
  await group.getByRole('checkbox', { name: 'No governorate' }).check()
  await expect.poll(() => last().governorate).toBe('C,none')
  await expect(page.locator('[data-orders-total]')).toContainText(`${promised + cairo} orders`)
})

test('orders: an empty list says how many come back without each filter', async ({ page }) => {
  await open(page, '/orders?status=confirming&gov=C&courier=Aramex', '/orders', 1440)
  const ways = page.locator('[data-filters-none] [data-way-out]')
  await expect(ways.first()).toHaveText(/^Remove "\u2068Aramex\u2069" → \d+ orders?$/)
  const back = (await ways.first().textContent())!.match(/→ (.*)$/)![1]!
  await ways.first().click()
  await expect(page.locator('[data-orders-total]')).toContainText(back)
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

const answer = (status: number, body: unknown) => ({ status, contentType: status >= 400 ? 'application/problem+json' : 'application/json', body: JSON.stringify(body) })

test('confirmations: a kept link by risk, where the risk score is off, opens the board without that filter', async ({ page }) => {
  const last = await open(page, '/confirmations?stage=needs_call&risk=high', '/orders/board', 1440, async () => {
    await page.route('**/v1/workspace/features', (r) => r.fulfill(answer(200, { data: { features: { inbox: true, orders: true, risk: false } } })))
    // as the API does (BoardFilters::normalize)
    await page.route('**/v1/orders/board**', (r) => (new URL(r.request().url()).searchParams.has('risk') ? r.fulfill(answer(422, { code: 'validation-failed', status: 422, title: 'Invalid' })) : r.fallback()))
  })
  await expect.poll(last).toEqual({ stage: 'needs_call' })
  await expect(page.locator('[data-row-key]').first()).toBeVisible()
  await expect(page).toHaveURL(/\/confirmations\?stage=needs_call$/)
})

test('confirmations: a number beside the risk shows only where the list would show that many', async ({ page }) => {
  let still = 29
  await open(page, '/confirmations?stage=new', '/orders/board', 1440, () => page.route('**/v1/confirmation/summary', (r) => r.fulfill(answer(200, { data: { open: still, risk: { high: 4, medium: 1, low: 1, unscored: 0 }, risk_bands: { high_from: 60, medium_from: 40 }, governorates: [{ code: 'C', count: 6 }], deposits_today: null } }))))
  const high = page.locator('[data-filters-side] [data-check=high]')
  await expect(high).toContainText('High (60+)')
  await expect(high).toHaveText(/\)\s*$/) // 29 orders to confirm, 6 of them here: "4" would not be this list's
  still = 6
  await page.reload()
  await expect(high).toHaveText(/\)\s*4$/)
  await page.locator('[data-filters-side]').getByRole('radio', { name: 'Mine' }).check()
  await expect(high).toHaveText(/\)\s*$/)
})

test('orders: the size of the list is never the one of the filters before', async ({ page }) => {
  let release = () => {}
  const held = new Promise<void>((done) => (release = done))
  await open(page, '/orders', '/orders', 1440, async () => {
    // the real API's counts follow the filters (OrderCounts); the list does not wait for them
    await page.route('**/v1/orders/counts**', async (r) => {
      if (!new URL(r.request().url()).searchParams.has('payment')) return r.fallback()
      await held
      return r.fulfill(answer(200, { data: { total: 412, status: { confirming: 412 }, payment: { cod: 412, prepaid: 0, deposit: 0 }, courier: [], source: {}, profit: null } }))
    })
    const row = (n: number) => ({ id: `00000000-0000-4000-8000-00000000000${n}`, number: `10${n}`, status: 'confirming', contact_id: null, customer: { name: 'Mona', phone: null }, items: [], total: { amount: 1000, currency: 'EGP' }, payment_method: 'cod', placed_at: '2026-12-01T10:00:00Z' })
    await page.route(/\/v1\/orders\?/, (r) => r.fulfill(answer(200, { data: [row(1), row(2)], meta: { per_page: 50, next_cursor: new URL(r.request().url()).searchParams.has('cursor') ? null : 'more', prev_cursor: null } })))
  })
  const [total, main] = [page.locator('[data-orders-total]'), page.locator('main')]
  await expect(total).toHaveText('1,284 orders')
  await expect(main).toContainText('Showing 2 of 1,284')
  await page.locator('[data-filters-side] [data-check=cod] input').check()
  await expect(total).toHaveCount(0)
  await expect(main).toContainText('Showing 2')
  await expect(main).not.toContainText('Showing 2 of')
  release()
  await expect(total).toHaveText('412 orders')
  await expect(main).toContainText('Showing 2 of 412')
  // everything is here: what is on screen is the size
  await page.getByRole('button', { name: 'Load more' }).click()
  await expect(total).toHaveText('2 orders')
})

test('customers: "All customers" takes the filters off, in the address and in the list', async ({ page }) => {
  const last = await open(page, '/contacts?tier=vip', '/contacts', 1440)
  await expect(page.locator('[data-applied]')).toBeVisible()
  await page.locator('[data-customers-side]').getByRole('link', { name: 'All customers' }).click()
  await expect.poll(last).toEqual({})
  await expect(page.locator('[data-applied]')).toHaveCount(0)
})

test('orders: an offered filter stays under a press that would take the focus away (Safari)', async ({ page }) => {
  await open(page, '/orders', '/orders', 390)
  const box = page.getByRole('searchbox').first()
  await box.click()
  await box.pressSequentially('bosta')
  // Safari does not focus a pressed button: unless the press is prevented, the box loses the focus to nothing
  expect(await page.locator('[data-offer]').first().evaluate((el) => el.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true })))).toBe(false)
  await page.locator('[data-offer]').first().click()
  await expect(page.locator('[data-applied]')).toContainText('Bosta')
})

test('a governorate of a kept link has its chip, to be taken off, also when the names of the governorates can\'t be read', async ({ page }) => {
  const last = await open(page, '/orders?gov=C&status=shipped', '/orders', 1440, () => page.route('**/v1/addresses/governorates', (r) => r.fulfill({ status: 500, contentType: 'application/problem+json', body: JSON.stringify({ code: 'server-error', status: 500 }) })))
  await expect.poll(last).toEqual({ status: 'shipped', governorate: 'C' })
  await page.locator('[data-applied]').getByRole('button', { name: 'Remove filter: C' }).click()
  await expect.poll(last).toEqual({ status: 'shipped' })
})
