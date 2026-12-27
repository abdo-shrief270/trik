import { expect, test, type Page } from '@playwright/test'
// @ts-expect-error the visual run's API mock is plain JavaScript
import { mockApi, WORKSPACES } from '../visual/mock.mjs'

/** The inbox's filters in a browser, against the visual run's mocked API: they add up with each other and the queue, what the API is asked, and the marks a keyboard and a screen reader meet. */
async function openInbox(page: Page, address: string, width: number, state = 'data') {
  const asked: URLSearchParams[] = []
  page.on('request', (r) => { const u = new URL(r.url()); if (u.pathname === '/v1/inbox/conversations') asked.push(u.searchParams) })
  await page.setViewportSize({ width, height: 900 })
  await mockApi(page, 'web', state, 'en')
  await page.addInitScript((ws) => {
    localStorage.setItem('trik.workspace', ws)
    document.cookie = 'trik_locale=en; path=/'
  }, WORKSPACES[0] as string)
  await page.goto(address)
  await expect(page.locator('[data-inbox-list] [data-conversation]').first()).toBeVisible({ timeout: 30_000 })
  /** What the list asked for last: the filters only. */
  const last = () => Object.fromEntries([...asked.at(-1)!].filter(([k]) => !['per_page', 'cursor'].includes(k)))
  return { last }
}

test('WhatsApp, awaiting confirmation, a teammate and a queue are on together; a second press takes one off', async ({ page }) => {
  const { last } = await openInbox(page, '/inbox', 1440)
  const side = page.locator('[data-inbox-side]')
  // the numbers are of the whole open queue: they show until something narrows it
  await expect(side.locator('[data-filter=order] [data-check=awaiting_confirmation]')).toContainText('23')
  await side.getByRole('checkbox', { name: 'WhatsApp' }).check()
  await expect(side.locator('[data-filter=order] [data-check=awaiting_confirmation]')).not.toContainText('23')
  await side.getByRole('radio', { name: 'Awaiting confirmation' }).check()
  const teammate = side.locator('[data-filter=assignee] input').nth(1)
  await teammate.check()
  await side.getByRole('link', { name: 'Snoozed' }).click()
  await expect.poll(last).toEqual({ status: 'open', snoozed: 'only', channel: 'whatsapp', order: 'awaiting_confirmation', assignee: await teammate.inputValue() })
  await expect(side.getByRole('link', { name: 'Snoozed' })).toHaveAttribute('aria-current', 'page')
  await expect(side.getByRole('checkbox', { name: 'WhatsApp' })).toBeChecked()

  // pressed off: in the panel, then by its chip
  await side.getByRole('radio', { name: 'Awaiting confirmation' }).click()
  await expect(side.getByRole('radio', { name: 'Awaiting confirmation' })).not.toBeChecked()
  await page.getByRole('button', { name: 'Remove filter: WhatsApp' }).click()
  await expect.poll(last).toEqual({ status: 'open', snoozed: 'only', assignee: await teammate.inputValue() })
  await page.locator('[data-inbox-list] [data-filter-bar]').getByRole('button', { name: 'Clear all' }).click()
  await expect.poll(last).toEqual({ status: 'open', snoozed: 'only' })
})

test('the keyboard: Space ticks and unticks, also the round marks', async ({ page }) => {
  const { last } = await openInbox(page, '/inbox?f=open', 1440)
  const risk = page.locator('[data-inbox-side]').getByRole('radio', { name: 'High risk' })
  await risk.focus()
  await page.keyboard.press('Space')
  await expect(risk).toBeChecked()
  await expect.poll(last).toEqual({ status: 'open', order: 'high_risk' })
  await page.keyboard.press('Space')
  await expect(risk).not.toBeChecked()
  await expect.poll(last).toEqual({ status: 'open' })
  await page.keyboard.press('Space')
  await expect(risk).toBeChecked()
  // the arrows move the choice, as in any radio group
  await page.keyboard.press('ArrowDown')
  await expect.poll(last).toEqual({ status: 'open', order: 'no_reply' })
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
  await drawer.getByRole('radio', { name: 'No reply' }).check()
  await expect.poll(last).toEqual({ status: 'open', channel: 'whatsapp', order: 'no_reply' })
  await expect(drawer).toBeVisible()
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
  await sheet.locator('[data-filter=channel]').getByText('WhatsApp').click()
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
  await expect(keeps).toContainText('The channel filter is not kept')
})

test('the number beside the title is the queue\'s: it hides while a filter or a search narrows the list', async ({ page }) => {
  await openInbox(page, '/inbox', 1440)
  const count = page.locator('[data-queue-count]')
  await expect(count).toHaveText('47')
  await page.locator('[data-inbox-search] input').fill('mona')
  await expect(count).toHaveCount(0)
  await page.locator('[data-inbox-search] input').fill('')
  await expect(count).toHaveText('47')
  await page.locator('[data-inbox-side]').getByRole('checkbox', { name: 'WhatsApp' }).check()
  await expect(count).toHaveCount(0)
})
