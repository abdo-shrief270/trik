// The built site in a real browser: the link's name reaches the WhatsApp buttons, the first page's too, and what is counted.
// Only a browser shows this: the buttons come as HTML without a name, and Vue keeps what the HTML says while it hydrates.
//
//   NUXT_PUBLIC_WHATSAPP_NUMBER=201000000000 NUXT_PUBLIC_SITE_EVENTS_URL=/v1/site/events pnpm generate && pnpm test:browser
//
// Uses the Chrome of the machine (GitHub's runners have one), or the browser at CHROME_PATH.
import assert from 'node:assert/strict'
import { readFileSync, statSync } from 'node:fs'
import http from 'node:http'
import path from 'node:path'
import { after, afterEach, before, beforeEach, test } from 'node:test'
import { chromium } from 'playwright-core'

const SITE = path.resolve(import.meta.dirname, '../../.output/public')
const TYPES = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json', '.svg': 'image/svg+xml', '.woff2': 'font/woff2' }
const WHATSAPP = 'a[href^="https://wa.me/"]'

let server, browser, context, page, origin
/** What the site sent: "visit reel1", in order. */
let events = []

function file(url) {
  const at = path.join(SITE, decodeURIComponent(new URL(url, 'http://site').pathname))
  return [at, path.join(at, 'index.html')].find((f) => statSync(f, { throwIfNoEntry: false })?.isFile()) ?? path.join(SITE, '404.html')
}

before(async () => {
  server = http.createServer((req, res) => {
    if (req.method !== 'POST') {
      const found = file(req.url)
      res.writeHead(200, { 'content-type': TYPES[path.extname(found)] ?? 'application/octet-stream' }).end(readFileSync(found))
      return
    }
    let body = ''
    req.on('data', (part) => { body += part }).on('end', () => {
      assert.equal(req.url, '/v1/site/events')
      assert.equal(req.headers['content-type'], 'application/json')
      assert.equal(req.headers.cookie, undefined)
      assert.equal(req.headers.referer, undefined)
      const sent = JSON.parse(body)
      assert.deepEqual(Object.keys(sent), ['event', 'source'])
      events.push(`${sent.event} ${sent.source}`)
      res.writeHead(204).end()
    })
  })
  await new Promise((done) => { server.listen(0, '127.0.0.1', done) })
  origin = `http://127.0.0.1:${server.address().port}`
  // a visitor's browser: the site counts nothing in one that a program drives
  browser = await chromium.launch({
    ...(process.env.CHROME_PATH ? { executablePath: process.env.CHROME_PATH } : { channel: 'chrome' }),
    args: ['--disable-blink-features=AutomationControlled'],
  })
})
after(async () => {
  await browser?.close()
  server?.close()
})

beforeEach(async () => {
  events = []
  context = await browser.newContext()
  await context.route((url) => url.origin !== origin, (route) => route.fulfill({ status: 200, contentType: 'text/html', body: '' })) // nothing leaves
  page = await context.newPage()
})
afterEach(() => context.close())

/** The messages of the page's WhatsApp links, once each. */
const messages = async () => [...new Set(await page.locator(WHATSAPP).evaluateAll((links) => links.map((a) => new URL(a.href).searchParams.get('text'))))]
async function until(what, done) {
  const end = Date.now() + 15_000
  while (!(await done())) {
    if (Date.now() > end) assert.fail(`${what}: ${JSON.stringify({ events, messages: await messages() })}`)
    await page.waitForTimeout(50)
  }
}
const named = (name) => until(`every button says ${name}`, async () => { const all = await messages(); return all.length > 0 && all.every((m) => m.includes(name)) })
const sent = (...list) => until(`the site sent ${list}`, () => events.join() === list.join())
/** Long enough for anything more to have been sent. */
const quiet = () => page.waitForTimeout(700)

for (const [entry, says] of [['/', 'وصلتلكم من reel1.'], ['/en', 'I found you through reel1.'], ['/features/confirmation', 'وصلتلكم من reel1.'], ['/en/pricing', 'I found you through reel1.'], ['/help', 'وصلتلكم من reel1.'], ['/en/help/getting-started', 'I found you through reel1.'], ['/privacy', 'وصلتلكم من reel1.']]) {
  test(`the first page's buttons say the reel: ${entry}?r=reel1`, async () => {
    const problems = []
    page.on('pageerror', (e) => problems.push(e.message))
    page.on('console', (m) => { if (/hydration/i.test(m.text())) problems.push(m.text()) })
    await page.goto(`${origin}${entry}?r=reel1`)
    await named(says)
    await sent('visit reel1')
    assert.deepEqual(problems, [])
    assert.deepEqual(await context.cookies(), [])
  })
}

test('the name stays while the visitor moves between pages and languages, and one press is counted', async () => {
  await page.goto(`${origin}/en?r=reel1`)
  await sent('visit reel1')
  await page.locator('footer a[href="/en/pricing"]').click()
  await page.waitForURL('**/en/pricing')
  await sent('visit reel1', 'page reel1')
  await named('reel1')
  await page.locator('a[href="/pricing"]:visible').first().click()
  await page.waitForURL(`${origin}/pricing`)
  await named('وصلتلكم من reel1.')
  await page.goBack()
  await page.waitForURL('**/en/pricing')
  await named('I found you through reel1.')
  await sent('visit reel1', 'page reel1', 'page reel1', 'page reel1')
  for (let i = 0; i < 2; i++) await page.locator(`${WHATSAPP}:visible`).first().click()
  await quiet()
  assert.equal(events.filter((e) => e === 'whatsapp reel1').length, 1)
  assert.equal(events.length, 5)
})

test('a press before the browser was ever idle still has its visit', async () => {
  await page.addInitScript(() => { window.requestIdleCallback = () => 0 })
  await page.goto(`${origin}/?r=reel1`)
  await named('reel1')
  assert.deepEqual(events, [])
  await page.locator(`${WHATSAPP}:visible`).first().click()
  await sent('visit reel1', 'whatsapp reel1')
})

test('reloading is not another visit, and a visit without a named link says nothing about one', async () => {
  await page.goto(`${origin}/`)
  await sent('visit null')
  await page.reload()
  await quiet()
  assert.deepEqual(events, ['visit null'])
  assert.ok((await messages()).every((m) => !m.includes('وصلتلكم')))
})

for (const [signal, value] of [['doNotTrack', '1'], ['globalPrivacyControl', true]]) {
  test(`whoever asks not to be tracked is not counted, and their message has no name: ${signal}`, async () => {
    await page.addInitScript(([key, set]) => Object.defineProperty(Navigator.prototype, key, { configurable: true, get: () => set }), [signal, value])
    await page.goto(`${origin}/?r=reel1`)
    await quiet()
    await page.locator(`${WHATSAPP}:visible`).first().click()
    await quiet()
    assert.deepEqual(events, [])
    assert.ok((await messages()).every((m) => !m.includes('reel1')))
  })
}
