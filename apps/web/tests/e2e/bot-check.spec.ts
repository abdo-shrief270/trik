import { expect, test, type Page, type Route } from '@playwright/test'
// @ts-expect-error the visual run's API mock is plain JavaScript
import { mockApi, WORKSPACES } from '../visual/mock.mjs'

/**
 * The bot check on the sign-up and "forgot password" forms (#364) in a browser. The API and Cloudflare's script are
 * played here: `turnstile` below answers as the real one does, so nothing leaves this machine. Invented data only.
 */
const API = 'http://localhost:8080'
const KEY = '0x4AAAAAAAexample'
const json = (route: Route, status: number, body: unknown) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) })

interface Options {
  /** the server's site key; '' for none, null for a server without the edge's answer */
  key?: string | null
  /** what Cloudflare does: lets the visitor pass, wants a tick, never answers, or its script is blocked */
  cloudflare?: 'pass' | 'ask' | 'silent' | 'blocked'
  locale?: 'ar' | 'en'
  /** the API's answers to the form, in order; the last one repeats */
  answers?: { status: number; body?: unknown }[]
}

const FAKE = (mode: string) => `
  window.widgets = []
  window.turnstile = (() => {
    let n = 0
    const give = (w) => setTimeout(() => { if (!w.gone) { w.o.callback('token-' + (++n) + '-' + w.o.action) } }, 60)
    const go = (w) => {
      if ('${mode}' === 'pass') return give(w)
      if ('${mode}' !== 'ask') return
      setTimeout(() => {
        if (w.gone) return
        w.o['before-interactive-callback']()
        w.box.innerHTML = '<label style="display:flex;gap:8px;align-items:center;height:65px;border:1px solid #888;padding:0 12px"><input type="checkbox" id="human">Verify you are human</label>'
        w.box.querySelector('input').onchange = () => { w.box.innerHTML = ''; w.o['after-interactive-callback']?.(); give(w) }
      }, 60)
    }
    return {
      render: (box, o) => { const w = { box, o }; window.widgets.push(w); go(w); return String(window.widgets.length) },
      reset: (id) => { go(window.widgets[id - 1]) },
      remove: (id) => { const w = window.widgets[id - 1]; w.gone = true; w.box.innerHTML = '' },
    }
  })()`

async function open(page: Page, path: string, opts: Options = {}) {
  const { key = KEY, cloudflare = 'pass', locale = 'en', answers = [{ status: 200, body: { message: 'sent' } }] } = opts
  const s = { key, cloudflare, posts: [] as Record<string, unknown>[], scripts: 0 }
  await page.route('**/bot-check.json', (r) => (s.key === null ? r.fulfill({ contentType: 'text/html', body: '<!DOCTYPE html><html></html>' }) : json(r, 200, { siteKey: s.key })))
  await page.route('https://challenges.cloudflare.com/**', (r) => {
    s.scripts++
    return s.cloudflare === 'blocked' ? r.abort('blockedbyclient') : r.fulfill({ contentType: 'text/javascript', body: FAKE(s.cloudflare) })
  })
  let signedIn = false
  await page.route(`${API}/**`, (r) => {
    const at = new URL(r.request().url()).pathname.replace(/^\/v1/, '')
    if (at === '/sanctum/csrf-cookie') return r.fulfill({ status: 204 })
    if (at === '/auth/me' && signedIn) return json(r, 200, { user: { id: 'u1', name: 'Mona', email: 'mona@example.test', email_verified: true, locale }, workspaces: [], organizations: [] })
    if (at === '/auth/me') return json(r, 401, { status: 401, code: 'unauthenticated' })
    if (at === '/auth/register' || at === '/auth/forgot-password') {
      s.posts.push(r.request().postDataJSON() as Record<string, unknown>)
      const a = answers[Math.min(s.posts.length, answers.length) - 1]!
      if (at === '/auth/register' && a.status < 300) signedIn = true
      return json(r, a.status, a.body ?? {})
    }
    return json(r, 200, { data: [] })
  })
  await page.addInitScript((lang) => { document.cookie = `trik_locale=${lang}; path=/` }, locale)
  await page.goto(path)
  await expect(page.locator('main form')).toBeVisible({ timeout: 30_000 })
  return s
}
const check = (page: Page) => page.locator('[data-bot-check]')
const refused = { status: 422, body: { status: 422, code: 'bot-check-failed' } }
async function fillSignUp(page: Page) {
  const f = page.locator('main form input')
  for (const [i, v] of ['Mona Ahmed', 'Cotton House', 'mona@example.test', 'longpass1234'].entries()) await f.nth(i).fill(v)
}
async function shot(page: Page, name: string) {
  if (process.env.SCREENSHOTS) await page.screenshot({ path: `${process.env.SCREENSHOTS}/${name}.png` })
}

for (const key of ['', null]) {
  test(`without a site key (${key === null ? 'no edge' : 'empty'}) the forms are as they were`, async ({ page }) => {
    const s = await open(page, '/forgot-password', { key })
    await expect(check(page)).toHaveCount(0)
    await page.locator('main input[type=email]').fill('mona@example.test')
    await page.locator('main form button[type=submit]').click()
    await expect(page.getByRole('heading', { name: 'Check your email.' })).toBeVisible()
    expect(s.posts).toEqual([{ email: 'mona@example.test' }])
    expect(s.scripts).toBe(0)
    await expect(check(page)).toHaveCount(0)
  })
}

test('a site key that never arrives holds nobody up: the form sends', async ({ page }) => {
  const s = await open(page, '/forgot-password')
  await page.unroute('**/bot-check.json')
  await page.route('**/bot-check.json', () => {}) // asked, never answered
  await page.reload()
  await page.locator('main input[type=email]').fill('mona@example.test')
  await page.locator('main form button[type=submit]').click()
  await expect(page.getByRole('heading', { name: 'Check your email.' })).toBeVisible({ timeout: 15_000 })
  expect(s.posts).toEqual([{ email: 'mona@example.test' }])
})

test('a press before the token, and another language while Cloudflare is loading: one request, with the new widget\'s token', async ({ page }) => {
  let arrive = () => {}
  const late = new Promise<void>((resolve) => { arrive = resolve })
  const s = await open(page, '/forgot-password', { key: '' })
  s.key = KEY
  await page.route('https://challenges.cloudflare.com/**', async (r) => { await late; await r.fallback() })
  await page.reload()
  await page.locator('main input[type=email]').fill('mona@example.test')
  await page.locator('main form button[type=submit]').click()
  await page.getByRole('button', { name: 'العربية' }).click()
  await expect(page.locator('html')).toHaveAttribute('dir', 'rtl')
  expect(s.posts).toHaveLength(0)
  arrive()
  await expect.poll(() => s.posts).toEqual([{ email: 'mona@example.test', 'cf-turnstile-response': 'token-1-forgot_password' }])
  expect(await page.evaluate(() => (window as unknown as { widgets: { o: { language: string } }[] }).widgets.map((w) => w.o.language))).toEqual(['ar'])
})

test('leaving the page while a press waits for Cloudflare: nothing is sent later', async ({ page }) => {
  await page.clock.install()
  const s = await open(page, '/forgot-password', { cloudflare: 'silent' })
  await expect.poll(() => page.evaluate(() => (window as unknown as { widgets?: unknown[] }).widgets?.length)).toBe(1)
  await page.locator('main input[type=email]').fill('mona@example.test')
  await page.locator('main form button[type=submit]').click()
  await expect(page.locator('main form button[type=submit]')).toBeDisabled()
  await page.locator('main a[href^="/sign-in"]').click()
  await expect(page.locator('main input[type=password]')).toBeVisible()
  await page.clock.fastForward(25_000)
  await expect(page.locator('main input[type=password]')).toBeVisible()
  expect(s.posts).toHaveLength(0)
})

test('nobody sees it when Cloudflare lets them pass; sign-up carries the token of its own form', async ({ page }) => {
  const s = await open(page, '/sign-up', { answers: [{ status: 422, body: { status: 422, code: 'validation-failed', errors: { email: ['The email has already been taken.'] } } }, { status: 201, body: {} }] })
  await expect(check(page)).toHaveAttribute('data-state', 'ready')
  expect((await check(page).boundingBox())!.height).toBe(0)
  await fillSignUp(page)
  await page.locator('main form button[type=submit]').click()
  await expect(page.getByText('This email already has an account', { exact: false }).or(page.locator('[aria-invalid=true]')).first()).toBeVisible()
  // a token is good once: the second press has another
  await expect(check(page)).toHaveAttribute('data-state', 'ready')
  await page.locator('main form button[type=submit]').click()
  await expect.poll(() => s.posts.length).toBe(2)
  expect(s.posts.map((p) => p['cf-turnstile-response'])).toEqual(['token-1-register', 'token-2-register'])
  expect(s.scripts).toBe(1)
})

for (const locale of ['ar', 'en'] as const) {
  test(`a visitor Cloudflare is unsure about is asked for a tick, and told so (${locale})`, async ({ page }) => {
    const s = await open(page, '/forgot-password', { cloudflare: 'ask', locale })
    await expect(check(page).getByRole('status')).toHaveText(locale === 'ar' ? 'خطوة كمان: علّم على المربع عشان نتأكد إنك مش روبوت.' : 'One more step: tick the box to show you\'re not a robot.')
    expect(await page.evaluate(() => (window as unknown as { widgets: { o: Record<string, unknown> }[] }).widgets.at(-1)!.o)).toMatchObject({ action: 'forgot_password', language: locale, appearance: 'interaction-only' })
    await page.locator('main input[type=email]').fill('mona@example.test')
    await page.locator('main form button[type=submit]').click()
    await expect(page.getByRole('alert')).toContainText(locale === 'ar' ? 'علّم الأول على المربع' : 'First tick the box')
    await expect(check(page)).toBeFocused() // the next Tab is the box
    expect(s.posts).toHaveLength(0)
    await page.locator('#human').click() // it is gone at once, as Cloudflare's is
    await expect(check(page)).toHaveAttribute('data-state', 'ready')
    await page.locator('main form button[type=submit]').click()
    await expect.poll(() => s.posts).toEqual([{ email: 'mona@example.test', 'cf-turnstile-response': 'token-1-forgot_password' }])
  })

  test(`a script that can't load: it is said, the form still sends, and trying again works (${locale})`, async ({ page }) => {
    const s = await open(page, '/sign-up', { cloudflare: 'blocked', locale, answers: [refused, { status: 201, body: {} }] })
    await expect(check(page)).toContainText('Cloudflare')
    await expect(check(page).getByRole('link')).toHaveAttribute('href', locale === 'ar' ? 'https://trik.chat' : 'https://trik.chat/en')
    await shot(page, `blocked-${locale}`)
    await fillSignUp(page)
    await page.locator('main form button[type=submit]').click()
    // the API decides, not the page: with the check off there the account would be made
    await expect.poll(() => s.posts.length).toBe(1)
    expect(s.posts[0]).not.toHaveProperty('cf-turnstile-response')
    await expect(page.getByRole('alert')).toContainText(locale === 'ar' ? 'معرفناش نتأكد' : 'We couldn\'t check')
    s.cloudflare = 'pass'
    await check(page).locator('[data-bot-check-again]').click()
    await expect(check(page)).toHaveAttribute('data-state', 'ready')
    await page.locator('main form button[type=submit]').click()
    await expect.poll(() => s.posts.length).toBe(2)
    expect(s.posts[1]).toMatchObject({ 'cf-turnstile-response': 'token-1-register', email: 'mona@example.test' })
  })
}

test('turned on while the page was open: the check appears at the first refusal, and the next press works', async ({ page }) => {
  const s = await open(page, '/forgot-password', { key: '', answers: [refused, { status: 200 }] })
  s.key = KEY
  await page.locator('main input[type=email]').fill('mona@example.test')
  await page.locator('main form button[type=submit]').click()
  await expect(page.getByRole('alert')).toContainText('We couldn\'t check')
  await expect(check(page)).toHaveAttribute('data-state', 'ready')
  await page.locator('main form button[type=submit]').click()
  await expect(page.getByRole('heading', { name: 'Check your email.' })).toBeVisible()
  expect(s.posts[1]).toHaveProperty('cf-turnstile-response', 'token-1-forgot_password')
})

test('a page opened before the site key was set refuses Cloudflare\'s script by its own policy: "Try again" opens it anew', async ({ page }) => {
  let old = true
  await page.route((u) => u.pathname === '/forgot-password', async (r) => {
    const answer = await r.fetch()
    return r.fulfill({ response: answer, headers: { ...answer.headers(), ...(old ? { 'content-security-policy': 'script-src \'self\' \'unsafe-inline\'' } : {}) } })
  })
  const s = await open(page, '/forgot-password', { answers: [refused, { status: 200 }], key: '' })
  s.key = KEY
  old = false
  await page.locator('main input[type=email]').fill('mona@example.test')
  await page.locator('main form button[type=submit]').click()
  await expect(check(page)).toHaveAttribute('data-state', 'failed')
  await check(page).locator('[data-bot-check-again]').click()
  await expect(check(page)).toHaveAttribute('data-state', 'ready')
  await page.locator('main input[type=email]').fill('mona@example.test')
  await page.locator('main form button[type=submit]').click()
  await expect(page.getByRole('heading', { name: 'Check your email.' })).toBeVisible()
  expect(s.posts[1]).toHaveProperty('cf-turnstile-response', 'token-1-forgot_password')
})

test('the API can\'t reach Cloudflare: said in our words; another language asks Cloudflare in that language', async ({ page }) => {
  await open(page, '/forgot-password', { answers: [{ status: 503, body: { status: 503, code: 'bot-check-unavailable' } }] })
  await page.locator('main input[type=email]').fill('mona@example.test')
  await page.locator('main form button[type=submit]').click()
  await expect(page.getByRole('alert')).toContainText('isn\'t answering right now')
  await page.getByRole('button', { name: 'العربية' }).click()
  await expect.poll(() => page.evaluate(() => (window as unknown as { widgets: { o: { language: string } }[] }).widgets.at(-1)!.o.language)).toBe('ar')
})

test('the reset link in Settings › Security asks the API for the same: nothing is loaded before the press, and it carries a token', async ({ page }) => {
  await mockApi(page, 'web', undefined, 'en')
  let scripts = 0
  const posts: unknown[] = []
  await page.route('**/bot-check.json', (r) => json(r, 200, { siteKey: KEY }))
  await page.route('https://challenges.cloudflare.com/**', (r) => { scripts++; return r.fulfill({ contentType: 'text/javascript', body: FAKE('pass') }) })
  await page.route((u) => u.pathname.endsWith('/auth/forgot-password'), (r) => { posts.push(r.request().postDataJSON()); return json(r, 200, { message: 'sent' }) })
  await page.addInitScript((ws) => {
    localStorage.setItem('trik.workspace', ws)
    document.cookie = 'trik_locale=en; path=/'
  }, WORKSPACES[0] as string)
  await page.goto('/settings/security')
  const forgot = page.getByRole('button', { name: 'Forgot', exact: false }).first()
  await expect(forgot).toBeVisible({ timeout: 30_000 })
  await expect(check(page)).toHaveCount(0)
  expect(scripts).toBe(0)
  await forgot.click()
  await expect.poll(() => posts).toEqual([{ email: expect.any(String), 'cf-turnstile-response': 'token-1-forgot_password' }])
})
