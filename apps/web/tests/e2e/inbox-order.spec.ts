import { expect, test, type Page } from '@playwright/test'
// @ts-expect-error the visual run's API mock is plain JavaScript
import { FIRST_ID, mockApi, WORKSPACES } from '../visual/mock.mjs'

/**
 * The order form inside a chat (#112) in a browser, against the visual run's mocked API (no backend needed): what is sent, once,
 * on a double press and after a lost answer; what ran out; and that nothing typed is lost. Invented data only.
 */
interface Sent { form_id: string; version: string; sell_without_stock: boolean; items: Record<string, unknown>[]; [k: string]: unknown }

async function openForm(page: Page, state = 'orderchosen') {
  const sent: { body: Sent; key: string | undefined }[] = []
  page.on('request', (r) => {
    if (r.method() === 'POST' && /\/order-form$/.test(new URL(r.url()).pathname)) sent.push({ body: r.postDataJSON() as Sent, key: r.headers()['idempotency-key'] })
  })
  await mockApi(page, 'web', state, 'en')
  await page.addInitScript((ws) => {
    localStorage.setItem('trik.workspace', ws)
    document.cookie = 'trik_locale=en; path=/'
  }, WORKSPACES[0] as string)
  await page.goto(`/inbox?c=${FIRST_ID}&p=order`)
  const form = page.locator('[data-order-form]')
  await expect(form.locator('[data-order-items]')).toBeVisible({ timeout: 30_000 })
  return { form, sent }
}
async function pickDress(page: Page, size = 'Beige · M') {
  const form = page.locator('[data-order-form]')
  await form.locator('[data-order-search]').click()
  await form.getByRole('button', { name: size }).click()
  await form.locator('footer button').click()
  await expect(form.locator('[data-order-line]')).toHaveCount(1)
}

test('an order goes out once, on Trik\'s price, however often the button is pressed', async ({ page }) => {
  const { form, sent } = await openForm(page)
  await expect(form.locator('[data-order-send]')).toBeDisabled()
  await pickDress(page)
  await form.locator('[data-order-summary] input').first().fill('50')
  await expect(form.locator('[data-order-total]')).toContainText('1,200')
  await form.locator('[data-order-send]').dblclick()
  await expect(form.locator('[data-order-saved]')).toBeVisible()
  expect(sent).toHaveLength(1)
  expect(sent[0]!.body.items).toEqual([{ product_id: expect.any(String), variant_id: 'v2', quantity: 1 }])
  expect(sent[0]!.body).toMatchObject({ discount: 5000, payment: 'cod', sell_without_stock: false, version: expect.any(String) })
  expect(sent[0]!.body).not.toHaveProperty('total')
  // the draft is gone with the order
  await page.reload()
  await expect(form.locator('[data-order-search]')).toBeVisible({ timeout: 30_000 })
  await expect(form.locator('[data-order-line]')).toHaveCount(0)
})

test('a lost answer: the same form is sent again, and everything typed is still there, also after a reload', async ({ page }) => {
  const { form, sent } = await openForm(page, 'orderlost')
  await pickDress(page)
  await form.locator('[data-order-summary] input').first().fill('50')
  await form.locator('[data-order-send]').click()
  await expect(form.getByRole('alert')).toContainText('won\'t be made twice')
  await form.locator('[data-order-send]').click()
  await expect.poll(() => sent.length).toBe(2)
  expect(sent[1]!.body.form_id).toBe(sent[0]!.body.form_id)
  expect(sent[1]!.key).toBe(sent[0]!.key)
  await page.reload()
  await expect(form.locator('[data-order-line]')).toHaveCount(1, { timeout: 30_000 })
  await expect(form.locator('[data-order-summary] input').first()).toHaveValue('50')
  await expect(form.locator('[data-order-send]')).toBeEnabled()
  await form.locator('[data-order-send]').click()
  await expect.poll(() => sent.length).toBe(3)
  expect(sent[2]!.body.form_id).toBe(sent[0]!.body.form_id)
})

test('a sold out size warns, offers the others, and can be sent knowingly', async ({ page }) => {
  const { form, sent } = await openForm(page, 'ordersoldout')
  await pickDress(page)
  await expect(form.locator('[data-order-short]')).toContainText('Beige · M is out of stock')
  await expect(form.locator('[data-order-short] button')).toHaveCount(2)
  await expect(form.locator('[data-order-send]')).toContainText('Send anyway')
  await form.locator('[data-order-send]').click()
  await expect(form.locator('[data-order-saved]')).toContainText('Sold without stock')
  expect(sent[0]!.body.sell_without_stock).toBe(true)
})

test('a price that changed is shown before anything is saved', async ({ page }) => {
  const { form } = await openForm(page, 'orderchanged')
  await pickDress(page)
  await expect(form.locator('[data-order-total]')).toContainText('1,250')
  await form.locator('[data-order-send]').click()
  await expect(form.getByRole('alert')).toContainText('changed since')
  await expect(form.locator('[data-order-total]')).toContainText('1,300')
  await expect(form.locator('[data-order-saved]')).toHaveCount(0)
})

test('a shop without products types the item and the fee; a paid order says that nothing is sent', async ({ page }) => {
  const { form, sent } = await openForm(page, 'orderplain')
  const items = form.locator('[data-order-items] input')
  await items.nth(0).fill('Linen dress')
  await items.nth(2).fill('1190')
  await expect(form.locator('[data-order-send]')).toContainText('Save the order')
  await form.locator('[data-order-items] [role=group] button').first().click()
  await expect(form.locator('[data-order-why]')).toContainText('Enter the delivery fee first')
  await form.locator('[data-order-delivery] input').last().fill('60')
  await form.locator('[data-order-payment]').getByText('Paid', { exact: true }).click()
  await expect(form.locator('[data-order-why]')).toContainText('gets no message')
  await form.locator('[data-order-send]').click()
  await expect(form.locator('[data-order-saved]')).toContainText('saved as paid')
  expect(sent[0]!.body.items).toEqual([{ title: 'Linen dress', variant: null, unit_price: 119000, quantity: 1 }])
  expect(sent[0]!.body).toMatchObject({ shipping: 6000, payment: 'paid' })
})
