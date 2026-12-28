import { expect, test, type BrowserContext, type Page } from '@playwright/test'
import { Customer, RUN, courier, errorsInTheLog, linkInMail, meta, shop, told, words } from './world'

/**
 * One seller on a copy of Trik, with nothing of Trik played by the test: the built app, the real API, workers, scheduler, database and live
 * updates (stack.sh). world.ts plays the people around the seller. Every step checks what the seller sees; what "comes by itself" is waited for on
 * a page that was open before and is not loaded again.
 */
test.describe.configure({ mode: 'serial' })

const t = words('ar')
const SELLER = { name: 'سلمى فؤاد', email: `salma.${RUN}@journey.test`, password: `Journey-${RUN}-Pass9` }
const hala = new Customer('هالة منصور')
const nada = new Customer('ندى يوسف')
const majed = new Customer('ماجد حسين')
const GIZA = { address: '12 شارع التحرير، الدور 3، شقة 7', city: 'الدقي', province: 'Giza', code: 'GZ' }
const ALEXANDRIA = { address: '8 شارع فوزي معاذ، الدور 2، شقة 4', city: 'سموحة', province: 'Alexandria', code: 'ALX' }
const TEMPLATE = 'order_confirmation_ar'

let seller: BrowserContext
/** The tabs the seller keeps open. */
let settings: Page, orders: Page, order: Page, chat: Page
let first: { number: string; gid: string }

/** What no step may cause, in any tab: collected here, and asked for after each step. */
const wrong: string[] = []
/** What the live connections said so far, and the tabs that have one. */
let live = 0
const connected = new WeakSet<Page>()
async function watched(c: BrowserContext) {
  await c.route((u) => u.hostname !== 'localhost', async (route) => {
    const url = route.request().url()
    // the seller is at Shopify now, and presses Install
    if (new URL(url).hostname === shop.domain) return route.fulfill({ contentType: 'text/html', body: `<h1>Install Trik?</h1><a href="${shop.approval(url)}">Install</a>` })
    wrong.push(`the app asked for ${url}`)
    await route.abort()
  })
  c.on('page', (p) => {
    p.on('pageerror', (e) => wrong.push(`${p.url()}: ${e.stack ?? e}`))
    p.on('response', (r) => { if (r.status() >= 500) wrong.push(`${r.request().method()} ${r.url()} answered ${r.status()}`) })
    p.on('websocket', (ws) => ws.on('framereceived', (f) => {
      if (/"connect":\s*\{/.test(String(f.payload))) connected.add(p)
      if (String(f.payload).includes('"push"')) live++
    }))
  })
  return c
}
/** A new tab on this address, with its live connection. */
async function tab(c: BrowserContext, path: string) {
  const page = await c.newPage()
  await page.goto(path)
  await keep(page)
  return page
}
/** From here on the page must change by itself: `stays` says later that it was never loaded again. */
async function keep(page: Page) {
  await expect.poll(() => connected.has(page), 'the live connection is there').toBe(true)
  await page.evaluate(() => { document.documentElement.dataset.journey = 'open' })
}
const stays = (page: Page) => expect(page.locator('html'), 'the page was not loaded again').toHaveAttribute('data-journey', 'open')
const row = (page: Page, customer: Customer) => page.locator('main table tbody tr[data-row-key]', { hasText: customer.name })
/**
 * The numbers beside the statuses of Orders, on a page just opened. The API keeps them for 10 seconds (OrderCounts) and such a page shows what it kept
 * until the next change of an order, so it is opened again until they are fresh.
 */
const beside = (page: Page, counts: Record<string, number>) => expect(async () => {
  await page.goto('/orders')
  for (const [label, n] of Object.entries(counts)) await expect(page.getByRole('button', { name: new RegExp(`^${label}\\s*${n}$`) })).toBeVisible({ timeout: 3_000 })
}).toPass({ timeout: 25_000 })
/** A message in the open conversation, with what is said about it (sent, delivered, read). */
const bubble = (page: Page, text: string) => page.locator('main div.flex', { has: page.getByText(text, { exact: true }) }).last()
/** The numbers of the funnel in Results, from the top. */
const STAGES = ['placed', 'contacted', 'confirmed', 'shipped', 'delivered'] as const
async function funnel(page: Page, say = t) {
  await page.goto('/reports/funnel')
  return (counts: number[]) => Promise.all(STAGES.map((s, i) => expect(page.getByRole('listitem').filter({ has: page.getByText(say(`reports.funnel.stage.${s}`), { exact: true }) }).first(), `the funnel's "${s}"`).toHaveText(new RegExp(`^${say(`reports.funnel.stage.${s}`)}\\s*${counts[i]}\\D`))))
}

test.beforeAll(async ({ browser }) => {
  seller = await watched(await browser.newContext())
  await meta.hasNumber()
})
test.afterEach(() => { expect(wrong.splice(0), 'nothing broke behind the screen').toEqual([]) })
test.afterAll(() => seller.close())

test('1. Sign up, and confirm the email with the link that came', async () => {
  settings = await seller.newPage()
  await settings.goto('/sign-up')
  await expect(settings.locator('html')).toHaveAttribute('dir', 'rtl')
  await settings.getByLabel(t('auth.name')).fill(SELLER.name)
  await settings.getByLabel(t('auth.workspaceName')).fill('متجر الرحلة')
  await settings.getByLabel(t('auth.email')).fill(SELLER.email)
  await settings.getByLabel(t('auth.password'), { exact: true }).fill(SELLER.password)
  await settings.getByRole('button', { name: t('auth.createAccount') }).click()
  await expect(settings.getByRole('heading', { level: 1 })).toContainText(SELLER.name.split(' ')[0]!)
  await settings.goto(await linkInMail(SELLER.email, /http:\/\/localhost:\d+\/v1\/auth\/email\/verify\S+/))
  await expect(settings.getByRole('heading', { name: t('verify.doneTitle') })).toBeVisible()
})

test('2. Connect WhatsApp, and the first message arrives', async () => {
  await settings.goto('/settings/whatsapp')
  await settings.getByRole('button', { name: t('whatsapp.ownApp.offerAction') }).click()
  const form = settings.getByRole('dialog')
  for (const [field, value] of Object.entries({ app_id: meta.app, app_secret: meta.secret, external_id: meta.number, waba_id: meta.account, access_token: meta.token })) await form.getByLabel(t(`whatsapp.ownApp.fields.${field}`)).fill(value)
  await form.getByRole('button', { name: t('whatsapp.ownApp.connect') }).click()
  await expect(form.getByText(t('whatsapp.ownApp.steps.waiting'))).toBeVisible()
  await majed.writes('السلام عليكم')
  await expect(form.getByText(t('whatsapp.ownApp.steps.receiving'))).toBeVisible()
  await form.getByRole('button', { name: t('whatsapp.done') }).click()
})

test('3. Send the confirmation message to Meta, get its yes, and turn confirmations on', async () => {
  await settings.goto('/settings/whatsapp?tab=library')
  await settings.locator('[data-use-template]').first().click()
  await settings.getByRole('dialog').getByRole('button', { name: t('whatsapp.library.useThis') }).click()
  await settings.locator('[data-submit-template]').click()
  const template = settings.locator('main [data-template]', { hasText: TEMPLATE })
  await expect(template).toContainText(t('whatsapp.manager.status.pending'))
  await meta.approves(TEMPLATE)
  await expect(template).toContainText(t('whatsapp.manager.status.approved'))

  await settings.goto('/confirmations/settings')
  await settings.getByLabel(t('rules.template'), { exact: true }).selectOption(TEMPLATE)
  await settings.getByRole('button', { name: t('rules.save') }).click()
  const on = settings.getByRole('switch', { name: t('rules.enabled') })
  await on.click() // off, and not to be pressed, until the message is saved
  await expect(on).toBeChecked()
})

test('4. Connect the Shopify store', async () => {
  await settings.goto('/settings/stores')
  await settings.getByPlaceholder('yourshop.myshopify.com').fill(shop.domain)
  await settings.getByRole('button', { name: t('stores.connectShopify') }).click()
  await settings.getByRole('link', { name: 'Install' }).click()
  await expect(settings).toHaveURL(/^http:\/\/localhost:\d+\/settings\/stores/)
  await expect(settings.locator('main tr', { hasText: shop.domain })).toContainText(t('stores.status.active'))
})

test('5. Connect a courier', async () => {
  await settings.goto('/settings/shipping')
  await settings.getByRole('button', { name: t('connect.new.courier') }).first().click()
  await settings.getByLabel(t('connect.fields.api_key')).fill(courier.key)
  await settings.getByRole('button', { name: t('connect.connect'), exact: true }).click()
  const once = settings.getByRole('dialog', { name: t('connect.secretTitle') })
  await expect(once).toContainText(t('connect.secretNote', { name: 'Fake courier' }))
  courier.secret = (await once.locator('code').innerText()).trim()
  await once.getByRole('button', { name: t('settingsUi.secret.done') }).click()
  await settings.locator('[data-account]').click()
  courier.url = (await settings.locator('code', { hasText: '/webhooks/couriers/' }).innerText()).trim()
})

test('6. A customer buys in the store: the order shows in Orders by itself', async () => {
  orders = await tab(seller, '/orders')
  await expect(orders.getByRole('heading', { name: t('orders.empty.title') })).toBeVisible()
  const before = live
  first = await shop.sells(hala, GIZA)
  await expect(row(orders, hala)).toContainText(`#${first.number}`)
  await expect(row(orders, hala)).toContainText('510')
  await stays(orders)
  expect(live, 'the live connection said it').toBeGreaterThan(before)
})

test('7. The confirmation message goes out, is delivered and read', async () => {
  const asked = await hala.gets((m) => m.type === 'template', 'the confirmation message')
  expect(asked.template!.name).toBe(TEMPLATE)
  expect(asked.template!.components[0]!.parameters.map((p) => p.text)).toEqual([hala.name, `#${first.number}`, '510 ج.م'])
  await expect(row(orders, hala)).toContainText(t('order.status.confirming'))

  chat = await tab(seller, '/inbox')
  await chat.locator('[data-conversation]', { hasText: hala.name }).click()
  const message = bubble(chat, TEMPLATE)
  await expect(message).toContainText(t('inbox.status.sent'))
  await hala.receipt(asked, 'delivered')
  await expect(message).toContainText(t('inbox.status.delivered'))
  await hala.receipt(asked, 'read')
  await expect(message).toContainText(t('inbox.status.read'))
  await stays(chat)
})

test('8. The customer presses Confirm: the order turns confirmed on the open screen, and the store is told', async () => {
  await row(orders, hala).getByText(hala.name).click()
  order = orders
  const head = order.locator('main header').first()
  await expect(head).toContainText(first.number)
  await expect(head).toContainText(t('order.status.confirming'))
  await hala.taps((await hala.received())[0]!, 0, 'تأكيد')
  await expect(head).toContainText(t('ui.trikd'))
  await expect(order.getByText(t('board.run.outcomeName.confirmed'))).toBeVisible()
  await stays(order)
  await hala.gets((m) => m.type === 'text', 'the thank you')
  await expect.poll(async () => (await told()).shopify.find((c) => c.what === 'tagsAdd')?.variables, { message: 'Shopify tags the order' }).toEqual({ id: first.gid, tags: ['trik-confirmed'] })
})

test('9. The customer writes, and the seller answers from the inbox', async () => {
  await hala.writes('ممكن أستلم بعد الساعة 5؟')
  await expect(bubble(chat, 'ممكن أستلم بعد الساعة 5؟')).toBeVisible()
  const answer = 'أكيد، المندوب هيكلمك بعد 5.'
  await chat.getByRole('textbox', { name: t('inbox.replyLabel'), exact: true }).fill(answer)
  await chat.getByRole('button', { name: t('inbox.send'), exact: true }).click()
  const got = await hala.gets((m) => m.text?.body === answer, 'the answer')
  await expect(bubble(chat, answer)).toContainText(t('inbox.status.sent'))
  await hala.receipt(got, 'delivered')
  await expect(bubble(chat, answer)).toContainText(t('inbox.status.delivered'))
  await stays(chat)
})

test('10. The order is shipped and delivered, on the open order page', async () => {
  const head = order.locator('main header').first()
  const shipment = order.getByRole('region', { name: t('ops.shipment.title') })
  await shipment.getByRole('button', { name: t('ops.shipment.bookWith', { courier: '' }) }).click()
  const parcel = (await shipment.getByText(/^FAKE[A-Z0-9]{12}$/).innerText()).trim()
  const step = shipment.locator('[aria-current=step]')
  await courier.reports(parcel, 'PICKED_UP')
  await expect(step).toContainText(t('ops.delivery.picked_up'))
  await expect(head).toContainText(t('order.status.shipped'))
  await courier.reports(parcel, 'OUT_FOR_DELIVERY')
  await expect(step).toContainText(t('ops.delivery.out_for_delivery'))
  await hala.gets((m) => !!m.text?.body.includes(parcel), 'the message that the order is on its way')
  await courier.reports(parcel, 'DELIVERED')
  await expect(head).toContainText(t('order.status.delivered'))
  await stays(order)
})

test('11. The orders and the report say the same', async () => {
  const report = await seller.newPage()
  await beside(report, { [t('orders.all')]: 1, [t('order.status.delivered')]: 1 })
  await (await funnel(report))([1, 1, 1, 1, 1])
  await report.close()
})

test('12. A branch gets the orders of its governorate, and is found by them, until it is deleted', async () => {
  const name = 'فرع إسكندرية'
  await settings.goto('/settings/branches')
  await settings.getByRole('button', { name: t('branches.new') }).first().click()
  await settings.getByRole('textbox', { name: t('branches.name'), exact: true }).fill(name)
  const places = settings.getByRole('combobox', { name: t('branches.governorates') })
  await places.click()
  await settings.getByRole('listbox', { name: t('branches.governorates') }).getByRole('option', { name: 'الإسكندرية' }).click()
  await places.press('Escape')
  await settings.getByRole('button', { name: t('branches.save') }).click()
  await expect(settings.locator('main table').first()).toContainText(name)

  const list = await tab(seller, '/orders')
  const filter = list.locator('[data-filters-side]').getByRole('radio', { name: new RegExp(`^${name}`) })
  await expect(filter).toBeVisible()
  const second = await shop.sells(nada, ALEXANDRIA)
  await expect(row(list, nada)).toContainText(`#${second.number}`)
  await filter.check()
  await expect(row(list, hala)).toHaveCount(0)
  await expect(row(list, nada)).toBeVisible()
  await expect(list.locator('[data-filters-side] label', { hasText: name })).toHaveText(new RegExp(`${name}\\s*1$`))
  await stays(list)
  await row(list, nada).getByText(nada.name).click()
  await expect(list.getByRole('definition').filter({ hasText: name })).toBeVisible()

  await (await funnel(list))([2, 2, 1, 1, 1])
  await list.getByRole('radio', { name: t('reports.funnel.by.branch') }).click()
  await expect(list.locator('main table tr', { hasText: name })).toHaveText(new RegExp(`${name}\\s*1\\s*0`))

  await settings.getByRole('button', { name: t('settingsUi.delete'), exact: true }).click()
  await settings.getByRole('dialog').or(settings.getByRole('alertdialog')).getByRole('button', { name: t('branches.delete.confirm') }).click()
  await expect(settings.locator('main')).not.toContainText(name)
  await list.goto('/orders')
  await expect(row(list, nada)).toBeVisible() // the order stays, without a branch
  await expect(list.locator('[data-filters-side]')).not.toContainText(name)
  await list.close()
})

test('13. On a phone: an order arrives, the customer confirms, and the seller sees both', async ({ browser }) => {
  const phone = await watched(await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true }))
  const page = await signedIn(phone, t, '/orders')
  await keep(page)
  await expect(page.getByText(hala.name).first()).toBeVisible()
  const third = await shop.sells(majed, GIZA)
  await page.getByText(majed.name).first().tap()
  await expect(page.locator('main h1')).toHaveText(`#${third.number}`)
  await majed.taps(await majed.gets((m) => m.type === 'template', 'the confirmation message'), 0, 'تأكيد')
  await expect(page.locator('main').getByText(t('ui.trikd')).filter({ visible: true }).first()).toBeVisible()
  await stays(page)
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth), 'nothing is wider than the phone').toBeLessThanOrEqual(0)
  await phone.close()
})

test('14. The same shop in English', async ({ browser }) => {
  const en = words('en')
  const other = await watched(await browser.newContext())
  const page = await signedIn(other, en, '/orders', 'English')
  await expect(page.locator('html')).toHaveAttribute('dir', 'ltr')
  await expect(row(page, hala)).toContainText(en('order.status.delivered'))
  await expect(row(page, nada)).toContainText(en('order.status.confirming'))
  await expect(row(page, majed)).toContainText(en('ui.trikd'))
  await beside(page, { [en('orders.all')]: 3, [en('order.status.confirming')]: 1, [en('order.status.confirmed')]: 1, [en('order.status.delivered')]: 1 })
  await (await funnel(page, en))([3, 3, 2, 1, 1])
  await other.close()
})

test('15. Nothing failed behind the screens, and Trik asked nobody it should not', async () => {
  expect((await told()).refused, 'calls nobody here answers').toEqual([])
  expect(errorsInTheLog(), 'errors in the log of the API and its workers').toEqual([])
})

async function signedIn(c: BrowserContext, say: typeof t, path: string, language?: string) {
  const page = await c.newPage()
  await page.goto(`/sign-in?next=${encodeURIComponent(path)}`)
  if (language) await page.getByRole('button', { name: language }).click()
  await page.getByLabel(say('auth.email')).fill(SELLER.email)
  await page.getByLabel(say('auth.password'), { exact: true }).fill(SELLER.password)
  await page.getByRole('button', { name: say('auth.signIn'), exact: true }).click()
  await expect(page).toHaveURL((u) => u.pathname === path)
  return page
}
