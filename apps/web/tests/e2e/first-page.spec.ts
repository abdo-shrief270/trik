import { expect, test, type Page } from '@playwright/test'

/** The first page when one of its scripts doesn't arrive (app/spa-loading-template.html): never white, always a way on. */
const box = (page: Page) => page.locator('#first-page')

async function api(page: Page) {
  await page.route('http://localhost:8080/**', (r) => r.fulfill({ status: 401, contentType: 'application/json', body: JSON.stringify({ status: 401, code: 'unauthenticated' }) }))
}
/** The entry script the page names, and one the app asks for by itself while it starts (its texts). */
const entry = (page: Page) => page.evaluate(() => new URL(document.querySelector<HTMLScriptElement>('script[type=module]')!.src).pathname)

for (const [cookie, language, words, again, dir] of [
  ['ar', 'en-US', 'مش قادرين نوصل لتريك. اتأكد من النت وجرّب تاني.', 'جرّب تاني', 'rtl'],
  ['', 'en-US', 'We can\'t reach Trik. Check your connection and try again.', 'Try again', 'ltr'],
  ['', 'ar', 'مش قادرين نوصل لتريك. اتأكد من النت وجرّب تاني.', 'جرّب تاني', 'rtl'],
] as const) {
  test(`the entry script is lost: said in the person's language (${cookie ? `cookie ${cookie}` : `browser ${language}`}), and "Try again" opens the app`, async ({ browser }) => {
    const context = await browser.newContext({ locale: language })
    const page = await context.newPage()
    await api(page)
    if (cookie) await page.addInitScript((l) => { document.cookie = `trik_locale=${l}; path=/` }, cookie)
    let lost = 0
    await page.route((u) => /^\/_nuxt\/.*\.js$/.test(u.pathname) && lost >= 0, async (r) => {
      if (r.request().resourceType() !== 'script' || lost < 0) return r.continue()
      lost++
      await r.abort('connectionreset')
    })
    await page.goto('/sign-in')
    await expect(box(page)).toContainText(words)
    await expect(box(page).locator('main')).toHaveAttribute('dir', dir)
    if (process.env.SCREENSHOTS) { await page.setViewportSize({ width: 390, height: 780 }); await page.screenshot({ path: `${process.env.SCREENSHOTS}/first-page-${cookie || `browser-${language}`}.png` }) }
    expect(await entry(page)).toMatch(/^\/_nuxt\//)
    expect(lost).toBeGreaterThan(0)
    lost = -1
    await box(page).getByRole('button', { name: again }).click()
    await expect(page.locator('main input[type=email]')).toBeVisible({ timeout: 30_000 })
    await expect(box(page)).toHaveCount(0)
    await context.close()
  })
}

test('the texts are lost: said, and never an app with the names of its texts on the buttons', async ({ page }) => {
  await api(page)
  await page.addInitScript(() => { document.cookie = 'trik_locale=en; path=/' })
  let lost = 0
  // the file with the English texts, whatever the build called it
  await page.route((u) => /^\/_nuxt\/.*\.js$/.test(u.pathname), async (r) => {
    const answer = await r.fetch()
    if (lost < 0 || !(await answer.text()).includes('Forgot your password?')) return r.fulfill({ response: answer })
    lost++
    await r.abort('connectionreset')
  })
  await page.goto('/sign-in')
  await expect(box(page)).toContainText('We can\'t reach Trik')
  expect(lost).toBeGreaterThan(0)
  await expect(page.locator('main input[type=email]')).toHaveCount(0)
  lost = -1
  await box(page).getByRole('button', { name: 'Try again' }).click()
  await expect(page.getByRole('button', { name: 'Sign in' })).toBeVisible({ timeout: 30_000 })
  await expect(box(page)).toHaveCount(0)
})

test('a script that never answers: after 20 seconds, not before; and it goes away when the app comes after all', async ({ page }) => {
  await api(page)
  await page.clock.install()
  let arrive = () => {}
  const late = new Promise<void>((resolve) => { arrive = resolve })
  await page.route((u) => /^\/_nuxt\/.*\.js$/.test(u.pathname), async (r) => { await late; await r.continue() })
  await page.goto('/sign-in', { waitUntil: 'commit' })
  await expect(box(page)).toBeAttached()
  // the box is there a moment before the script under it that starts the clock: that one runs before the page counts as read
  await page.waitForFunction(() => document.readyState !== 'loading')
  await page.clock.fastForward(19_000)
  await expect(box(page)).toBeHidden()
  await page.clock.fastForward(1_500)
  await expect(box(page)).toBeVisible()
  arrive()
  await expect(page.locator('main input[type=email]')).toBeVisible({ timeout: 30_000 })
  await expect(box(page)).toHaveCount(0)
})

test('a page that opens as it should never shows it', async ({ page }) => {
  await api(page)
  await page.goto('/sign-in')
  await expect(page.locator('main input[type=email]')).toBeVisible({ timeout: 30_000 })
  await expect(box(page)).toHaveCount(0)
})
