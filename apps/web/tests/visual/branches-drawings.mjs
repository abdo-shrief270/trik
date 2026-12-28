#!/usr/bin/env node
// DRAWINGS ONLY (design/filters): raw pictures of today's screens and of the proposed filter drawings (/dev/filters),
// from static builds with the API mocked, then boards (several pictures with captions on one sheet).
//   node tests/visual/filters-drawings.mjs <rawDir> <outDir> [regex] [--boards-only]
import fs from 'node:fs'
import http from 'node:http'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { chromium } from '@playwright/test'
import { mounted } from './audit.mjs'
import { FIRST_ID as FIRST, mockApi, uuid, WORKSPACES } from './mock.mjs'

const APPS = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..')
const RAW = path.resolve(process.argv[2])
const OUT = path.resolve(process.argv[3])
const FILTER = new RegExp(process.argv[4] && !process.argv[4].startsWith('--') ? process.argv[4] : '')
const BOARDS_ONLY = process.argv.includes('--boards-only')
fs.mkdirSync(RAW, { recursive: true })
fs.mkdirSync(OUT, { recursive: true })
const MIME = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json', '.svg': 'image/svg+xml', '.woff2': 'font/woff2', '.png': 'image/png' }
const serve = (dir) => new Promise((done) => {
  const server = http.createServer((req, res) => {
    let file = path.join(dir, decodeURIComponent(new URL(req.url, 'http://x').pathname))
    if (!file.startsWith(dir) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) file = path.join(dir, '200.html')
    res.writeHead(200, { 'content-type': MIME[path.extname(file)] ?? 'application/octet-stream' })
    fs.createReadStream(file).pipe(res)
  }).listen(0, '127.0.0.1', () => done({ server, base: `http://127.0.0.1:${server.address().port}` }))
})

// Invented people only, and never a name like the owner's.
const NAMES = [['كريم عبد الله', 'كريم حسن'], ['Mohamed Abd El-Rahman El-Sayed Mostafa Ibrahim', 'Mohamed Hassan El-Sayed Mostafa Ibrahim'], ['Abdo Sherif', 'Salma Hassan'], ['Abdo', 'Salma'], ['Sherif', 'Hassan'], ['عبده', 'سلمى'], ['شريف', 'حسن'], ['Abdelrahman', 'Hassan'], ['عبد الرحمن', 'حسن']]
function proxied(page) {
  return {
    url: () => page.url(),
    route: (url, handler) => page.route(url, (route) => handler(new Proxy(route, { get(target, key) {
      if (key !== 'fulfill') { const v = target[key]; return typeof v === 'function' ? v.bind(target) : v }
      return (answer) => {
        if (typeof answer.body !== 'string' || !String(answer.contentType).includes('json')) return target.fulfill(answer)
        let text = answer.body
        const pathname = new URL(target.request().url()).pathname.replace(/^\/v1/, '')
        if (pathname === '/announcements') { try { text = JSON.stringify({ ...JSON.parse(text), data: [], maintenance: null }) } catch { /* as it is */ } }
        for (const [a, b] of NAMES) text = text.replaceAll(a, b)
        return target.fulfill({ ...answer, body: text })
      }
    } }))),
  }
}

const SHEET = 'main button[aria-haspopup=dialog]'
const BRANCH = uuid('branch', 1)
/** [file, app, url, steps?] — each is shot in ar and en, at `w`. */
const jobs = []
const add = (name, w, url, steps, app = 'web', state = 'data') => { for (const locale of ['ar', 'en']) jobs.push({ file: `${name}-${locale}-${w}`, app, url, w, locale, steps: steps ?? [], state }) }
for (const w of [1440, 390]) {
  add('list', w, '/settings/branches')
  add('open', w, '/settings/branches', [{ click: '[data-branch] >> nth=1' }])
  add('new', w, '/settings/branches', [{ click: '[data-new-branch]' }])
  add('empty', w, '/settings/branches', [], 'web', 'empty')
  add('norest', w, '/settings/branches', [], 'web', 'norest')
  add('order', w, '/orders/' + FIRST, [{ scroll: { sel: 'section[aria-labelledby=order-address] dl' } }])
  add('try', w, '/settings/branches', [{ select: ['main select', 'GZ.6-october', 1] }, { scroll: { sel: '[data-answer]' } }])
  add('places', w, '/settings/branches', [{ click: '[data-branch] >> nth=1' }, { click: '#branch-form [role=combobox]' }])
  add('report', w, '/reports/funnel', [{ click: 'main button:text-is("Branch"), main button:text-is("الفرع"), main [role=radio]:has-text("Branch"), main [role=radio]:has-text("الفرع")' }])
}
add('orders', 1440, '/orders?branch=' + BRANCH, [{ scroll: { sel: 'aside *, nav *, section *, h2, h3, button', text: ['Branch', 'الفرع'] } }])
add('orders', 390, '/orders?branch=' + BRANCH)
add('ordersheet', 390, '/orders?branch=' + BRANCH, [{ click: SHEET }, { scroll: { sel: 'dialog[open] *', text: ['Branch', 'الفرع'] } }])
if (!BOARDS_ONLY) {
  const browser = await chromium.launch(process.env.TRIK_CHROMIUM ? { executablePath: process.env.TRIK_CHROMIUM } : {})
  for (const app of ['web', 'admin']) {
    const mine = jobs.filter((j) => j.app === app && FILTER.test(j.file))
    if (!mine.length) continue
    const { server, base } = await serve(path.join(APPS, app, '.output/public'))
    for (const job of mine) {
      const phone = job.w === 390
      const context = await browser.newContext({ viewport: { width: job.w, height: phone ? 844 : 900 }, deviceScaleFactor: phone ? 2 : 1, reducedMotion: 'reduce', locale: job.locale === 'ar' ? 'ar-EG' : 'en-GB', timezoneId: 'Africa/Cairo', isMobile: phone, hasTouch: phone })
      const page = await context.newPage()
      page.on('pageerror', (e) => console.log(job.file, 'page error', String(e).slice(0, 300)))
      page.on('console', (m) => m.type() === 'error' && !m.text().startsWith('Failed to load resource') && console.log(job.file, 'console', m.text().slice(0, 300)))
      await mockApi(proxied(page), app, job.state, job.locale)
      await page.addInitScript(([workspace, lang, admin]) => {
        localStorage.setItem('trik.theme', 'light')
        if (admin) sessionStorage.setItem('trik.admin.token', 'demo-token')
        else localStorage.setItem('trik.workspace', workspace)
        document.cookie = `${admin ? 'trik_admin_locale' : 'trik_locale'}=${lang}; path=/`
      }, [WORKSPACES[0], job.locale, app === 'admin'])
      try {
        await page.goto(base + job.url, { waitUntil: 'load' })
        await page.waitForFunction(mounted, null, { timeout: 30_000 })
        await page.waitForTimeout(1800)
        for (const step of job.steps) {
          if (step.scroll) await page.evaluate((s) => [...document.querySelectorAll(s.sel)].find((e) => !s.text || s.text.includes(e.textContent.trim()))?.scrollIntoView({ block: 'center' }), step.scroll)
          else if (step.select) await page.locator(step.select[0]).nth(step.select[2] ?? 0).selectOption(step.select[1], { timeout: 5000 }).catch((e) => console.log(job.file, 'SELECT', String(e).slice(0, 160)))
          else if (step.key) await page.keyboard.press(step.key)
          else {
            const el = page.locator(step.click).first()
            if (await el.count()) await el.click({ force: true, timeout: 5000 }).catch((e) => console.log(job.file, 'CLICK', String(e).slice(0, 120)))
            else console.log(job.file, 'NOT FOUND', step.click)
          }
          await page.waitForTimeout(700)
        }
        await page.evaluate(() => document.activeElement instanceof HTMLElement && document.activeElement.blur())
        await page.waitForTimeout(150)
        await page.screenshot({ path: path.join(RAW, `${job.file}.png`) })
      } catch (e) { console.log(job.file, 'FAILED', String(e).slice(0, 200)) }
      await context.close()
    }
    server.close()
  }
  await browser.close()
}

// ---------- boards ----------
const boards = JSON.parse(fs.readFileSync(path.join(path.dirname(fileURLToPath(import.meta.url)), 'branches-boards.json'), 'utf8'))
const browser = await chromium.launch(process.env.TRIK_CHROMIUM ? { executablePath: process.env.TRIK_CHROMIUM } : {})
const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;')
for (const b of boards) {
  if (!FILTER.test(b.file) && !BOARDS_ONLY) continue
  const rows = b.rows.map((row) => `<div class="row">${row.map(([img, cap]) => {
    const file = path.join(RAW, `${img}.png`)
    if (!fs.existsSync(file)) { console.log(b.file, 'MISSING', img); return '' }
    const wide = /-1440$/.test(img)
    const src = `data:image/png;base64,${fs.readFileSync(file).toString('base64')}`
    return `<figure style="width:${wide ? (b.wide ?? 900) : 390}px"><figcaption>${esc(cap)}</figcaption><img src="${src}"></figure>`
  }).join('')}</div>`).join('')
  const html = `<!doctype html><meta charset="utf-8"><style>
    body{margin:0;padding:28px 32px 32px;background:#F3F4F6;font:14px/1.45 system-ui,'Segoe UI',sans-serif;color:#14121F;width:max-content}
    h1{font-size:22px;margin:0 0 2px} p.sub{margin:0 0 18px;color:#5F6673;max-width:1100px}
    .tag{display:inline-block;font-size:12px;font-weight:700;letter-spacing:.04em;padding:2px 8px;border-radius:4px;margin-inline-end:10px;vertical-align:3px;color:#fff;background:${b.kind === 'before' ? '#5F6673' : '#4F3BF0'}}
    .row{display:flex;gap:24px;margin-top:22px;align-items:flex-start}
    figure{margin:0} figcaption{font-weight:600;font-size:13.5px;margin-bottom:8px;min-height:38px;display:flex;align-items:flex-end}
    img{display:block;width:100%;border:1px solid #D9DCE1;border-radius:10px;box-shadow:0 1px 2px rgba(20,18,31,.06)}
  </style><h1><span class="tag">${b.kind === 'before' ? 'TODAY' : 'PROPOSED'}</span>${esc(b.title)}</h1><p class="sub">${esc(b.sub ?? '')}</p>${rows}`
  const page = await browser.newPage({ deviceScaleFactor: b.scale ?? 1.5 })
  await page.setContent(html)
  await page.waitForTimeout(300)
  await page.locator('body').screenshot({ path: path.join(OUT, `${b.file}.png`) })
  await page.close()
  console.log('board', b.file)
}
await browser.close()
