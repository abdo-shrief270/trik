import { expect, test, type Page } from '@playwright/test'
// @ts-expect-error the visual run's API mock is plain JavaScript
import { mockApi, WORKSPACES } from '../visual/mock.mjs'

/** The inbox's filters in a browser, against the visual run's mocked API: they add up with each other and the queue, what the API is asked, and the marks a keyboard and a screen reader meet. */
async function openInbox(page: Page, address: string, width: number, state = 'data', change?: () => Promise<unknown>) {
  const asked: URLSearchParams[] = []
  page.on('request', (r) => { const u = new URL(r.url()); if (u.pathname === '/v1/inbox/conversations') asked.push(u.searchParams) })
  await page.setViewportSize({ width, height: 900 })
  await mockApi(page, 'web', state, 'en')
  await change?.()
  await page.addInitScript((ws) => {
    localStorage.setItem('trik.workspace', ws)
    document.cookie = 'trik_locale=en; path=/'
  }, WORKSPACES[0] as string)
  await page.goto(address)
  await expect(page.locator('[data-inbox-list] [data-conversation], [data-filters-none]').first()).toBeVisible({ timeout: 30_000 })
  /** What the list asked for last: the filters only. */
  const last = () => Object.fromEntries([...asked.at(-1)!].filter(([k]) => !['per_page', 'cursor'].includes(k)))
  return { last }
}

/** The number beside a filter, and how many conversations the list really has. */
const beside = async (page: Page, check: string) => Number((await page.locator(`[data-inbox-side] [data-check="${check}"]`).textContent())!.match(/(\d+)\s*$/)?.[1])
const rows = (page: Page) => page.locator('[data-inbox-list] [data-conversation-row]').count()

test('WhatsApp, awaiting confirmation, a teammate and a queue are on together; a second press takes one off', async ({ page }) => {
  const { last } = await openInbox(page, '/inbox', 1440)
  const side = page.locator('[data-inbox-side]')
  await expect(side.locator('[data-check=awaiting_confirmation]')).toContainText(/\d+$/)
  await side.getByRole('checkbox', { name: 'WhatsApp' }).check()
  await side.getByRole('checkbox', { name: 'Awaiting confirmation' }).check()
  const teammate = side.locator('[data-filter=assignee] input').nth(1)
  await teammate.check()
  await side.getByRole('link', { name: 'Snoozed' }).click()
  await expect.poll(last).toEqual({ status: 'open', snoozed: 'only', channel: 'whatsapp', order: 'awaiting_confirmation', assignee: await teammate.inputValue() })
  await expect(side.getByRole('link', { name: 'Snoozed' })).toHaveAttribute('aria-current', 'page')
  await expect(side.getByRole('checkbox', { name: 'WhatsApp' })).toBeChecked()

  // pressed off: in the panel, then by its chip
  await side.getByRole('checkbox', { name: 'Awaiting confirmation' }).uncheck()
  await page.getByRole('button', { name: 'Remove filter: WhatsApp' }).click()
  await expect.poll(last).toEqual({ status: 'open', snoozed: 'only', assignee: await teammate.inputValue() })
  await page.locator('[data-inbox-list] [data-filter-bar]').getByRole('button', { name: 'Clear all' }).click()
  await expect.poll(last).toEqual({ status: 'open', snoozed: 'only' })
})

test('several values in one filter, and the numbers follow the others: each says what the list shows after its press', async ({ page }) => {
  const { last } = await openInbox(page, '/inbox?f=open&or=awaiting_confirmation', 1440)
  const side = page.locator('[data-inbox-side]')
  const people = side.locator('[data-filter=assignee] input')
  const [mona, karim] = [await people.nth(0).inputValue(), await people.nth(1).inputValue()]
  await expect(side.locator(`[data-check="${karim}"]`)).toContainText(/\d+$/)
  const promised = await beside(page, karim)
  expect(promised).toBeGreaterThan(0)
  await people.nth(1).check()
  await expect.poll(() => rows(page)).toBe(promised)
  await expect(page.locator('[data-queue-count]')).toHaveText(String(promised))
  // the other teammates' numbers stay: a second one adds to the first
  const more = await beside(page, mona)
  await people.nth(0).check()
  await expect.poll(last).toEqual({ status: 'open', order: 'awaiting_confirmation', assignee: `${karim},${mona}` })
  await expect.poll(() => rows(page)).toBe(promised + more)
  // the queues are whole, whatever is on
  await expect(side.getByRole('link', { name: 'All open' })).toContainText('47')
})

test('a WhatsApp number and another channel are one group; all of WhatsApp takes the numbers\' place', async ({ page }) => {
  const { last } = await openInbox(page, '/inbox', 1440)
  const group = page.locator('[data-inbox-side] [data-filter=channel]')
  await expect(group.locator('h3')).toHaveText('Channel and number')
  const number = group.locator('input').nth(1)
  const id = await number.inputValue()
  await number.check()
  await group.getByRole('checkbox', { name: 'Instagram' }).check()
  await expect.poll(last).toEqual({ status: 'open', number: id, channel: 'instagram' })
  await group.getByRole('checkbox', { name: 'WhatsApp' }).check()
  await expect.poll(last).toEqual({ status: 'open', channel: 'whatsapp,instagram' })
  await expect(number).not.toBeChecked()
})

test('the keyboard: Space ticks and unticks', async ({ page }) => {
  const { last } = await openInbox(page, '/inbox?f=open', 1440)
  const risk = page.locator('[data-inbox-side]').getByRole('checkbox', { name: 'High risk' })
  await risk.focus()
  await page.keyboard.press('Space')
  await expect(risk).toBeChecked()
  await expect.poll(last).toEqual({ status: 'open', order: 'high_risk' })
  await page.keyboard.press('Space')
  await expect(risk).not.toBeChecked()
  await expect.poll(last).toEqual({ status: 'open' })
})

test('from 1,000 a number is 999+, and one that is only "at least" says so', async ({ page }) => {
  let partial = false
  await openInbox(page, '/inbox', 1440, 'data', () => page.route('**/v1/inbox/counts**', async (r) => {
    const q = new URL(r.request().url()).searchParams
    const n = partial ? 120 : 4312
    await r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: { queues: { open: 41_000, mine: 7, unassigned: 3, mentions: 0, snoozed: 4 }, total: q.has('tag') ? n : 41_000, partial, channels: { whatsapp: n, messenger: 0, instagram: 12, webchat: 0 }, numbers: [], teammates: [], orders: null, comments: null }, meta: { refresh_after: 1 } }) })
  }))
  const side = page.locator('[data-inbox-side]')
  await expect(side.getByRole('link', { name: 'All open' })).toContainText('999+')
  await expect(side.locator('[data-check=whatsapp]')).toContainText('999+')
  await expect(side.locator('[data-check=instagram]')).toContainText('12')
  partial = true
  await side.locator('[data-filter=tag] input').first().check()
  await expect(side.locator('[data-check=whatsapp]')).toContainText('120+')
})

test('an empty list says what is on and what comes back without each; a press takes it off', async ({ page }) => {
  const asked: string[] = []
  page.on('request', (r) => { const u = new URL(r.url()); if (u.pathname === '/v1/inbox/counts') asked.push(u.search) })
  await openInbox(page, '/inbox?f=open&ch=whatsapp&or=awaiting_deposit,high_risk&un=1&pr=urgent', 1440)
  const none = page.locator('[data-filters-none]')
  await expect(none).toContainText('Filters on: Awaiting deposit, High risk, WhatsApp, Urgent, Unread')
  // (\u2068 and \u2069 keep a name in the other script apart from the number after it)
  await expect(none.locator('[data-way-out]').first()).toHaveText(/^Remove "\u2068[^"]+\u2069" → [1-9]\d* conversations?$/)
  await page.waitForLoadState('networkidle')
  const [way] = await none.locator('[data-way-out]').allTextContents()
  expect(asked.length).toBeLessThanOrEqual(5) // the numbers beside the filters, and one for each button
  // one that brings nothing back is no way out
  for (const text of await none.locator('[data-way-out]').allTextContents()) expect(text).not.toContain('→ 0')
  await none.locator('[data-way-out]').first().click()
  await expect.poll(() => rows(page)).toBe(Number(way!.match(/→ (\d+)/)![1]))
})

test('nothing found by a search with filters: only the list without the search is counted (30 searches a minute)', async ({ page }) => {
  const searches: string[] = []
  page.on('request', (r) => { const u = new URL(r.url()); if (u.pathname === '/v1/inbox/counts' && u.searchParams.has('q')) searches.push(u.search) })
  await openInbox(page, '/inbox?f=open&ch=whatsapp&pr=urgent', 1440, 'data', async () => {
    await page.route('**/v1/inbox/conversations?**', (r) => (new URL(r.request().url()).searchParams.has('q') ? r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [], meta: { per_page: 30, next_cursor: null, prev_cursor: null } }) }) : r.fallback()))
  })
  await page.locator('[data-inbox-search] input').fill('zzzz')
  const none = page.locator('[data-filters-none]')
  await expect(none).toContainText('"zzzz"')
  await expect(none.locator('[data-way-out]').first()).toHaveText(/^Remove "\u2068zzzz\u2069" → \d+ conversations?$/)
  expect(searches).toHaveLength(1)
  await none.locator('[data-way-out]').first().click()
  await expect(page.locator('[data-inbox-search] input')).toHaveValue('')
  await expect(page.locator('[data-inbox-list] [data-conversation]').first()).toBeVisible()
})

test('a teammate leaves "Assigned to me", and the panel says so first', async ({ page }) => {
  const { last } = await openInbox(page, '/inbox?f=mine', 1440)
  const people = page.locator('[data-inbox-side] [data-filter=assignee]')
  await expect(people).toContainText('Pick a teammate and the list goes back to All open')
  await people.locator('input').nth(1).check()
  await expect.poll(last).toEqual({ status: 'open', assignee: await people.locator('input').nth(1).inputValue() })
  await expect(page.locator('[data-inbox-side]').getByRole('link', { name: 'All open' })).toHaveAttribute('aria-current', 'page')
})

test('an old link still opens its list; a saved view is a row of its own, and its queue leaves it', async ({ page }) => {
  const { last } = await openInbox(page, '/inbox?f=open&or=no_reply&pr=urgent', 1440)
  expect(last()).toEqual({ status: 'open', order: 'no_reply', priority: 'urgent' })
  const side = page.locator('[data-inbox-side]')
  await side.locator('[data-inbox-views]').getByRole('link').first().click()
  await expect.poll(() => Object.keys(last()).sort()).toEqual(['priority', 'status', 'tag'])
  await expect(side.locator('[aria-current=page]')).toHaveCount(1)
  await expect(side.locator('[data-inbox-views] [aria-current=page]')).toHaveCount(1)
  await side.getByRole('link', { name: 'All open' }).click()
  await expect.poll(last).toEqual({ status: 'open' })
})

test('a tablet: the panel stays open while filters are ticked, and closes on a queue', async ({ page }) => {
  const { last } = await openInbox(page, '/inbox', 1024)
  await page.locator('[data-inbox-side-open]').click()
  const drawer = page.locator('dialog[open] [data-inbox-side]')
  await drawer.getByRole('checkbox', { name: 'WhatsApp' }).check()
  await drawer.getByRole('checkbox', { name: 'No reply' }).check()
  await expect.poll(last).toEqual({ status: 'open', channel: 'whatsapp', order: 'no_reply' })
  await expect(drawer).toBeVisible()
  // "Clear all" is for picking others: the panel stays too
  await drawer.getByRole('button', { name: 'Clear all' }).click()
  await expect.poll(last).toEqual({ status: 'open' })
  await expect(drawer).toBeVisible()
  await drawer.getByRole('checkbox', { name: 'WhatsApp' }).check()
  await drawer.getByRole('checkbox', { name: 'No reply' }).check()
  await drawer.getByRole('link', { name: 'Closed' }).click()
  await expect(drawer).toHaveCount(0)
  await expect.poll(last).toEqual({ status: 'closed', channel: 'whatsapp', order: 'no_reply' })
})

test('a phone: queues as tabs, the filters in one sheet, and a view saved from it', async ({ page }) => {
  const { last } = await openInbox(page, '/inbox', 390)
  await page.locator('[data-shortcuts]').getByRole('button', { name: 'Unread' }).click()
  await expect.poll(last).toEqual({ status: 'open', unread: 'true' })
  await page.locator('[data-filters-open]').click()
  const sheet = page.locator('dialog[open]')
  await sheet.locator('[data-filter=channel]').getByText('WhatsApp', { exact: true }).click()
  await expect(sheet.locator('[data-filters-done]')).toHaveText(/^Show \d+ conversations?$/)
  await sheet.getByRole('searchbox').fill('high')
  await sheet.getByText('High risk').click()
  await sheet.locator('[data-filters-done]').click()
  await expect(sheet).toHaveCount(0)
  await expect.poll(last).toEqual({ status: 'open', unread: 'true', channel: 'whatsapp', order: 'high_risk' })
  await expect(page.locator('[data-applied]').getByRole('button')).toHaveCount(3)
  await page.getByRole('tab', { name: 'Assigned to me' }).click()
  await expect.poll(last).toEqual({ status: 'open', assignee: 'me', unread: 'true', channel: 'whatsapp', order: 'high_risk' })

  await page.locator('[data-filters-open]').click()
  await page.locator('dialog[open] [data-save-view]').click()
  const keeps = page.locator('[data-view-keeps]')
  await expect(keeps).toContainText('Queue: Assigned to me')
  await expect(keeps).toContainText('High risk')
  await expect(keeps).toContainText('WhatsApp')
})

test('the number beside the title is the queue\'s, and the list\'s own while a filter or a search narrows it', async ({ page }) => {
  await openInbox(page, '/inbox', 1440)
  const count = page.locator('[data-queue-count]')
  await expect(count).toHaveText('47')
  await page.locator('[data-inbox-side]').getByRole('checkbox', { name: 'Instagram' }).check()
  await expect(count).not.toHaveText('47')
  await expect.poll(async () => Number(await count.textContent())).toBe(await rows(page))
  await page.locator('[data-inbox-side]').getByRole('checkbox', { name: 'Instagram' }).uncheck()
  await expect(count).toHaveText('47')
})
