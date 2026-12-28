#!/usr/bin/env node
// The visual checks: screenshots of every page of the seller app, Trik HQ and the landing site, in Arabic and
// English, at 1440 and 390 px, from static builds with the API mocked from the contract (invented data only).
// The run FAILS when a page does not come up (never mounts, is empty, crashed), scrolls sideways, cuts content off at
// the edge, has a control without a name or a field without a label. How to run it and read the result: docs/frontend/visual-checks.md.
//
//   pnpm visual                       all three apps (builds them first)
//   pnpm visual web --no-build        one app, reusing its last `pnpm generate`
//   pnpm visual landing --filter 390  only the screenshots whose path matches the regular expression
//   pnpm visual admin --sweep         opens every menu, help bubble and tooltip of each page: none may be covered
//   pnpm visual --out /tmp/shots      where the screenshots and the report go (default tests/visual/output)
import { spawnSync } from 'node:child_process'
import fs from 'node:fs'
import http from 'node:http'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { chromium } from '@playwright/test'
import { audit, crash, failures, mounted } from './audit.mjs'
import { covered, sweep } from './overlays.mjs'
import { FIRST_ID, mockApi, uuid, WA_STATE, WORKSPACES } from './mock.mjs'
import { EXPECTED_ERRORS, jobsFor, KNOWN_FAILURES } from './pages.mjs'
import { ORDER_FORM_STATES, orderFormSteps } from './orderForm.mjs'

const HERE = path.dirname(fileURLToPath(import.meta.url))
const APPS_DIR = path.resolve(HERE, '../../..')
const APPS = ['web', 'admin', 'landing']
const PARALLEL = 4
// How long an app may take to mount after `load`: seconds of slack for a busy machine, then the shot fails.
const MOUNT_TIMEOUT = 30_000

// ---------- arguments ----------
const args = process.argv.slice(2)
const flag = (name) => { const i = args.indexOf(name); if (i < 0) return undefined; const [, v] = args.splice(i, 2); return v }
const has = (name) => { const i = args.indexOf(name); if (i >= 0) args.splice(i, 1); return i >= 0 }
if (has('--help') || has('-h')) {
  console.log('Usage: pnpm visual [web|admin|landing|all] [--no-build] [--sweep] [--filter <regex>] [--out <dir>]')
  process.exit(0)
}
const OUT = path.resolve(flag('--out') ?? process.env.VISUAL_OUT ?? path.join(HERE, 'output'))
const FILTER = new RegExp(flag('--filter') ?? '')
const BUILD = !has('--no-build')
const SWEEP = has('--sweep')
const which = args[0] ?? 'all'
if (which !== 'all' && !APPS.includes(which)) {
  console.error(`Unknown app "${which}". Use web, admin, landing or all.`)
  process.exit(2)
}
const apps = which === 'all' ? APPS : [which]

// ---------- static build ----------
function build(app) {
  const dir = path.join(APPS_DIR, app)
  if (!fs.existsSync(path.join(dir, 'node_modules'))) {
    console.error(`apps/${app} has no node_modules: run \`pnpm install\` there first.`)
    process.exit(2)
  }
  console.log(`building apps/${app} (pnpm generate)…`)
  // The kit preview pages (/dev/kit, /dev/frame, /dev/motion) are built in: production leaves them out, the visual
  // checks look at them. NUXT_PUBLIC_* are unset so the build talks to the default API origin, which is the one
  // the mock answers.
  const env = { ...Object.fromEntries(Object.entries(process.env).filter(([k]) => !k.startsWith('NUXT_PUBLIC_'))), TRIK_KIT_PREVIEW: '1' }
  const log = path.join(OUT, `build-${app}.log`)
  const res = spawnSync('pnpm', ['generate'], { cwd: dir, env, encoding: 'utf8' })
  fs.writeFileSync(log, `${res.stdout ?? ''}\n${res.stderr ?? ''}`)
  if (res.status !== 0) {
    console.error(`apps/${app} did not build. Log: ${log}`)
    process.exit(2)
  }
}

// ---------- static server with the single-page-app fallback ----------
const MIME = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json', '.svg': 'image/svg+xml', '.woff2': 'font/woff2', '.png': 'image/png', '.jpg': 'image/jpeg', '.webp': 'image/webp', '.txt': 'text/plain', '.ico': 'image/x-icon' }
function serve(dir) {
  return new Promise((resolve) => {
    const server = http.createServer((req, res) => {
      const pathname = decodeURIComponent(new URL(req.url, 'http://x').pathname)
      let file = path.join(dir, pathname)
      if (!file.startsWith(dir)) return res.writeHead(403).end()
      if (fs.existsSync(file) && fs.statSync(file).isDirectory()) file = path.join(file, 'index.html')
      if (!fs.existsSync(file)) file = path.extname(pathname) ? null : path.join(dir, '200.html')
      if (!file || !fs.existsSync(file)) return res.writeHead(404).end('not found')
      res.writeHead(200, { 'content-type': MIME[path.extname(file)] ?? 'application/octet-stream' })
      fs.createReadStream(file).pipe(res)
    })
    // Port 0: any free port, on loopback only.
    server.listen(0, '127.0.0.1', () => resolve({ server, base: `http://127.0.0.1:${server.address().port}` }))
  })
}

// ---------- one screenshot ----------
const fileOf = (job) => `${job.app}/${job.name}${job.variant ? '.' + job.variant : ''}-${job.locale}-${job.viewport.width}.png`

/** What a page needs before the picture: an open sheet, two ticked rows, a form submitted with mistakes. */
async function act(page, job) {
  const click = async (selector) => {
    const el = page.locator(selector).first()
    if (await el.isVisible().catch(() => false)) {
      await el.click()
      await page.waitForTimeout(500)
    }
  }
  if (job.name === 'inbox-filters') await click('main [data-inbox-filters], main [data-filters-open]')
  // a phone's sheet; wider, the folded side panel
  else if (/-filters$/.test(job.name)) await click((await page.locator('main [data-filters-open]:visible').count()) ? 'main [data-filters-open]' : 'main button[aria-haspopup=dialog]')
  // inbox tools
  if (job.name === 'inbox-search') {
    const search = page.locator('main [data-inbox-search] input').first()
    if (await search.isVisible().catch(() => false)) await search.fill('منى')
    await page.waitForTimeout(900)
  }
  // the command bar: Ctrl+K, or its button at the top of More on a phone
  if (job.name === 'command-search') {
    const button = page.locator('main [data-command-open]:visible').first()
    if (await button.count()) await button.click()
    else await page.keyboard.press('Control+k')
    await page.waitForTimeout(400)
    await page.keyboard.type('منى')
    await page.waitForTimeout(900)
  }
  if (job.name === 'orders-search') {
    const search = page.locator('main input[type=search]:visible').first()
    if (await search.isVisible().catch(() => false)) await search.fill('1048')
    await page.waitForTimeout(900)
  }
  if (job.name === 'inbox-bulk') {
    await click('main [data-select-toggle]')
    const boxes = page.locator('main input[data-select]')
    if ((await boxes.count()) > 2) {
      await boxes.nth(0).click()
      await boxes.nth(2).click({ modifiers: ['Shift'] })
      await page.waitForTimeout(300)
    }
  }
  // a phone keeps the reply tools behind "+"
  if (job.viewport.phone && ['inbox-note', 'inbox-assist', 'inbox-payment', 'inbox-create-order', 'inbox-tools'].includes(job.name)) await click('main [data-more-tools]')
  if (job.name === 'inbox-note') {
    await click('main [data-mode=note]')
    const note = page.locator('main textarea#note')
    if (await note.isVisible().catch(() => false)) await note.pressSequentially('راجع العنوان @')
    await page.waitForTimeout(400)
  }
  if (job.name === 'inbox-quick-reply') {
    const reply = page.locator('main textarea#reply')
    if (await reply.isVisible().catch(() => false)) await reply.pressSequentially('/')
    await page.waitForTimeout(700)
  }
  if (job.name === 'inbox-snooze') await click('main [data-tool=snooze]')
  if (job.name === 'inbox-tags') {
    await click('main [data-tool=priority]')
    await click('main [data-tool=tags]')
  }
  if (job.name === 'inbox-assist') await click('main [data-suggest]')
  if (job.name === 'inbox-payment') await click('main [data-payment]')
  if (job.name === 'inbox-block' || job.name === 'inbox-merge') {
    await click('main [data-customer-menu]')
    await click(job.name === 'inbox-block' ? 'main [data-quick-block]' : 'main [data-merge]')
    await page.waitForTimeout(400)
  }
  if (job.name === 'inbox-template') {
    await click('main [data-open-templates]')
    await click('main [data-template]:last-of-type')
  }
  if (job.name === 'comment-rule-new') {
    if (job.viewport.width < 1200) await click('main button[aria-haspopup=dialog][title]:not([data-inbox-side-open])')
    await click('main [data-new-rule]')
  }
  if (job.name === 'notifications-panel') await click(job.viewport.phone ? 'main [data-mentions]' : '[data-notify-bell]')
  if (job.state === 'collision') {
    const reply = page.locator('main textarea#reply')
    if (await reply.isVisible().catch(() => false)) {
      await reply.fill('تمام، هنغيّر العنوان ونشحن النهارده.')
      await reply.press('Enter')
    }
    await page.waitForTimeout(900)
  }
  // the settings pages' panels and dialogs: what opens each one
  const opens = {
    'settings-quick-replies-new': '[data-new-reply]', 'settings-tags-new': '[data-new-tag]', 'settings-shipping-rate': '[data-rate]', 'settings-shipping-courier': '[data-account]', 'settings-payments-connect': '[data-new-account]',
    'settings-selling-discount': '[data-discount]', 'settings-ai-review': '[data-ai-review]', 'settings-ai-question': '[data-new-faq]', 'settings-costs-products-new': '[data-new-cost]', 'settings-developers-key': '[data-key]', 'settings-developers-webhook': '[data-hook]', 'settings-social-rule': '[data-rule]',
  }
  if (opens[job.name]) await click(`main ${opens[job.name]}`)
  if (job.name === 'settings-chat-links-new') await click('main [data-new-link]')
  if (job.name === 'settings-chat-links-qr') await click('main [data-chat-link]')
  // two-step sign-in: the password, then (codes) a right code
  if (/^settings-two-factor-code/.test(job.name)) {
    await page.locator('main input[type=password]').fill('a sample password')
    await click('main form button[type=submit]')
    if (job.name.endsWith('codes')) { await page.locator('#otp').fill('482013'); await page.waitForTimeout(500) }
  }
  // team and hours
  if (job.name === 'settings-branches-open') await click('main [data-branch] >> nth=1')
  if (job.name === 'settings-team-hours-team-new') await click('main [data-new-team]')
  if (job.name === 'settings-team-hours-agent') await click('main [data-edit-agent]')
  if (job.name === 'inbox-assignment') await click('main [data-assignment-toggle]')
  if (job.name === 'shell-status') {
    if (job.viewport.phone) await click('nav button[aria-haspopup=dialog]:visible') // the tab bar's More, not the hidden rail's search
    else await click('[data-agent-status=rail]')
  }
  if (job.state === 'closedsheet') await click('main [data-open-templates]')
  if (job.name === 'inbox-order' && ORDER_FORM_STATES.includes(job.state)) await orderFormSteps(page, job.state, job.locale)
  if (job.name === 'inbox-create-order') await click('main [data-create-order]')
  if (job.name === 'confirmations-drawer') await click('main [data-row-key] button')
  // settings pack: the invitation's role picker, and "Change role" with one role's "what can this role do?" open
  if (job.name === 'settings-team-invite') await click('main [data-invite]')
  if (job.name === 'settings-team-new-role') await click('main [data-new-role]')
  if (job.name === 'settings-team-role') {
    if (job.viewport.phone) { await click('main [data-member-menu] button'); await click('[role=menu] [data-change-role]') } // a phone keeps it behind "⋯"
    else await click('main [data-change-role]')
    await click('dialog[open] li:nth-child(3) button[aria-expanded]')
  }
  // billing: the plan confirmation, and HQ's "Grant credit" and "New code" dialogs
  if (job.name === 'settings-billing-plan') await click('main #plans li:last-child button:not([disabled])')
  if (job.name === 'workspace-billing-credit') await click('main [data-billing-action=credit]')
  if (job.name === 'coupons-new') await click('main [data-new-code]') // on a desktop the form is beside the list already
  if (job.name === 'reels-new') {
    await click('main [data-new-link]') // beside the list on a desktop, like the codes
    await page.locator('[data-reel-form] input:visible').first().fill('Reel 8: prices')
  }
  // Trik HQ
  if (/^(workspaces|features|users|deletions|audit)-panel$/.test(job.name)) await click('main [data-row-key] td')
  if (job.name === 'releases-panel') await click(job.viewport.width >= 1200 ? 'main table li button[draggable=true]' : 'main section li button')
  if (job.name === 'releases-schedule') await click('main [data-schedule-release]')
  if (job.name === 'workspace-features-override') await click('main [data-row-key=campaigns] button')
  if (/^workspace-start-(ask|failed)$/.test(job.name)) {
    await click('main [data-start-turn-on]')
    await page.locator('dialog[open] input:not([inputmode=numeric])').first().fill(job.locale === 'ar' ? 'محل جديد، اتفقنا معاهم في مكالمة النهارده' : 'New shop, agreed on today’s call')
    const code = page.locator('dialog[open] input[inputmode=numeric]').first()
    if (await code.count()) { await code.click(); await page.keyboard.type(job.name.endsWith('ask') ? '482' : '482013') }
    if (job.name.endsWith('failed')) await click('dialog[open] button[type=submit]')
    await page.waitForTimeout(600)
  }
  if (job.name === 'workspace-suspend') {
    if (job.viewport.phone) await click('main [aria-haspopup=menu]')
    await click('[data-suspend]:visible')
  }
  if (job.name === 'feature-change') {
    // everyone, in steps: what changed, how many workspaces it touches, and the reason it still needs
    await page.locator('main input[type=radio][value=everyone]').first().check({ force: true })
    await page.waitForTimeout(900)
  }
  if (job.name === 'feature-emergency') await click('[data-emergency]:visible')
  if (job.name === 'plans-features-change') {
    const boxes = page.locator('main input[type=checkbox]')
    if ((await boxes.count()) > 1) await boxes.nth(1).click({ force: true })
    await page.waitForTimeout(900)
  }
  if (job.name === 'menu') await click(job.viewport.phone ? '[data-test=hq-menu]' : '[data-test=hq-account]')
  if (job.name === 'search') {
    await click(job.viewport.phone ? '[data-test=hq-topbar] button:not([data-test=hq-menu])' : '[data-test=hq-search]')
    const field = page.locator('dialog[open] input').first()
    if (await field.count()) await field.fill('بيت')
    await page.waitForTimeout(900)
  }
  if (job.name === 'plans-edit' || job.name === 'plans-confirm') await click('main [data-row-key] button')
  if (job.name === 'plans-confirm') {
    const fields = page.locator('form#plan-form input')
    await fields.nth(2).fill('599')
    await fields.last().fill('New prices from January')
    await click('button[form=plan-form]')
  }
  if (job.name === 'settings-workspace-search') {
    const search = page.locator('main input[type=search]').first()
    if (await search.count()) await search.fill('+3')
    await page.waitForTimeout(300)
  }
  // customers: the edit form, the block dialog, a new custom field, and a file checked by the import wizard
  if (job.name === 'contact-edit') await click('main [data-edit]:visible')
  // WhatsApp setup
  // with room on the plan, start the signup: the mock answers the demo provider (no real provider in a mock)
  if (job.name === 'settings-whatsapp-connect' && job.state === 'wasingle') await click('main [data-connect-start]:not([disabled])')
  if (job.name === 'settings-whatsapp-own-app') {
    if (job.state === 'oaneeds') await click('main [data-needs-own-app] button')
    else { await click('main [data-edit-number]'); await click('[data-own-app-card] [data-own-app-open]') }
    if (job.state === 'oamanual') await click('[data-own-app-renew]') // the verify token shows once
  }
  if (job.name === 'settings-whatsapp-own-app-new') {
    await click('main [data-own-app-new]')
    for (const [f, v] of Object.entries({ app_id: '4815162342108', app_secret: 'a1b2c3d4e5f60718293a4b5c6d7e8f90', external_id: '100200300400500', waba_id: '100200300400', access_token: 'EAABsampleTokenForThePicture' })) await page.locator(`[data-own-app=form] input`).nth(['app_id', 'app_secret', 'external_id', 'waba_id', 'access_token'].indexOf(f)).fill(v)
    await click('dialog[open] button[type=submit]:not([disabled])') // over the plan's numbers it can't be pressed
  }
  if (job.name === 'settings-whatsapp-edit') await click('main [data-edit-number]')
  if (job.name === 'settings-whatsapp-test-message') { await click('main [data-edit-number]'); await click('main [data-test-message]') }
  if (job.name === 'settings-whatsapp-delete') await click('main [data-delete-template]') // asks first
  if (job.name === 'settings-whatsapp-library-use') await click('main [data-use-template]')
  if (job.name === 'settings-whatsapp-template-new' || job.name === 'settings-whatsapp-template-invalid') {
    const invalid = job.name.endsWith('invalid')
    const body = page.locator('main [data-template-editor] textarea').first()
    if (await body.count()) {
      await page.locator('main [data-template-editor] input[autocomplete=off]').first().fill(invalid ? 'Order Reminder' : 'order_reminder_ar')
      await body.fill(invalid ? '{{1}} طلبك رقم {{3}} لسه مستني تأكيدك' : 'أهلاً {{1}} 👋 طلبك رقم {{2}} لسه مستني تأكيدك. تحب نكمّل ونشحنه؟')
      await page.waitForTimeout(200)
      const examples = page.locator('main [data-template-editor] form fieldset:nth-of-type(3) .grid input')
      if (!invalid) for (const [i, v] of ['منى', '1048'].entries()) if ((await examples.count()) > i) await examples.nth(i).fill(v)
      await click('main [data-add-button=quick_reply]')
      await click('main [data-add-button=url]')
      const texts = page.locator('main [data-editor-button]')
      if ((await texts.count()) > 1) {
        await texts.nth(0).locator('input').first().fill('أكّد الطلب')
        await texts.nth(1).locator('input').nth(0).fill('تابع الطلب')
        await texts.nth(1).locator('input').nth(1).fill(invalid ? 'http://store.example.test/orders' : 'https://store.example.test/orders')
      }
      if (invalid) await click('main [data-submit-template]')
      await page.waitForTimeout(300)
    }
  }
  if (job.name === 'contacts-panel') await click('main [data-row-key] td button')
  if (job.name === 'contacts-add') await click('main [data-add-customer]')
  if (job.name === 'contacts-save-segment') await click('main [data-save-segment]')
  if (job.name === 'deal-new') await click('main [data-new-deal]')
  if (job.name === 'deals-pipeline') await click('main [data-pipeline]')
  if (job.name === 'product') await click('main [data-row-key] td button, main li > button[aria-expanded]')
  if (job.name === 'product-new') await click('main [data-add-product]')
  if (job.name === 'products-collections') await click('main [data-collections]')
  // flag and block: buttons on a desktop, in the More menu on a phone
  if (job.name === 'contact-flag' || job.name === 'contact-block') {
    const flag = job.name === 'contact-flag'
    if (job.viewport.phone) {
      await click('main header button[aria-haspopup=menu]:visible')
      await click(`main [role=menu] [role=menuitem]:${flag ? 'first' : 'last'}-child`)
    } else await click(flag ? 'main [data-flag]' : 'main [data-block]')
  }
  if (job.name === 'settings-custom-fields-new') await click('main [data-add-field]')
  // reports: the custom dates of a report, the schedule dialog, and a campaign walked to its review step (the cost estimate)
  if (job.name === 'reports-costs-custom') await click('main header button[aria-haspopup=dialog]')
  if (job.name === 'reports-ads-connect') {
    if (job.viewport.phone || job.viewport.width >= 1200) await click('main section[aria-label] button.w-full')
  }
  if (job.name === 'reports-live-agent') await click('main [data-report] button[aria-expanded=false]')
  if (job.name === 'reports-quality-review') await click('main [data-review]')
  if (job.name === 'reports-quality-target') await click('main [data-set-target]')
  if (job.name === 'settings-report-emails-new') await click('main [data-add-schedule]')
  if (job.name === 'campaign-review') {
    // a draft without a template: pick the first one, let it save itself, and on a phone walk the steps to the review
    const template = page.locator('main [data-templates] input[type=radio]').first()
    if (await template.isVisible().catch(() => false)) await template.check()
    await page.waitForTimeout(1500)
    for (let i = 0; i < 3; i++) if (job.viewport.phone) await click('main [data-wizard-next]')
    await page.waitForTimeout(300)
  }
  // automations: a step's settings, the list of steps to add, one customer's run
  if (job.name === 'automation-step') await click('main [data-flow-node=hello]')
  if (job.name === 'automation-add') await click('main [data-add-step]')
  if (job.name === 'automation-run') await click(job.viewport.phone ? 'main ul li button.w-full' : 'main tbody tr button')
  if (job.name === 'contacts-import-check') {
    const file = page.locator('main input[type=file]').first()
    if (await file.count()) {
      await file.setInputFiles({ name: 'customers.csv', mimeType: 'text/csv', buffer: Buffer.from('موبايل,الاسم\n01012345678,منى أحمد\n') })
      await click('main form button[type=submit]')
      await page.waitForTimeout(500)
    }
  }
  if (job.name === 'contacts-search') {
    const search = page.locator('main input[type=search]').first()
    if (await search.count()) await search.fill('٠١٠')
    await page.waitForTimeout(600)
  }
  // orders and home
  if (job.name === 'orders-selected') {
    const boxes = page.locator('main tbody input[type=checkbox]')
    if ((await boxes.count()) > 0) await boxes.first().check({ force: true })
    await page.waitForTimeout(300)
  }
  if (job.name === 'order-new-filled') {
    await page.locator('#new-order input[type=tel]').fill('01012345680')
    const cells = page.locator('#new-items ~ * li').first().locator('input')
    for (const [n, v] of ['فستان كتان', 'بيج · S', '1', '1190'].entries()) await cells.nth(n).fill(v)
    await page.waitForTimeout(1700)
  }
  if (job.name === 'order-new-invalid') {
    await page.locator('#new-order button[type=submit]:visible').first().click()
    await page.waitForTimeout(300)
  }
  if (job.name === 'order-new-picker') await click('#new-items ~ * button[aria-haspopup=dialog]')
  if (job.name === 'returns-record') await click('main header button.ms-auto, main header div.ms-auto > button:last-child')
  if (job.name === 'returns-reschedule') await click('main [data-row-key] button.stacked\\:w-full')
  if (job.name === 'confirmations-selected') {
    const boxes = page.locator('main tbody input[type=checkbox], main li[data-row-key] input[type=checkbox]')
    if ((await boxes.count()) > 1) {
      await boxes.nth(0).check({ force: true })
      await boxes.nth(1).check({ force: true })
      await page.waitForTimeout(300)
    }
  }
  // access: the code step (right password, two digits typed), a sent reset link, the help menu, the details panel
  if (job.name === 'two-factor' || job.name === 'two-factor-recovery') {
    await page.locator('main input[type=email]').fill('nadine@example.test')
    await page.locator('main input[type=password]').fill('demo-password-1')
    await click('main form button[type=submit]')
    if (job.name === 'two-factor') await page.locator('main input[autocomplete=one-time-code]').pressSequentially('39a1')
    else await click('main [data-recovery]')
  }
  if (job.name === 'forgot-sent') {
    await page.locator('main input[type=email]').fill('nadine@example.test')
    await click('main form button[type=submit]')
  }
  // the session is asked for three times (about six seconds) before the app says it cannot open
  if (job.state === 'down' || job.state === 'updating') await page.locator('main h1').waitFor({ timeout: 12_000 })
  if (job.name === 'help-menu') await click('nav [data-help]')
  if (job.name === 'whats-new') await click('main [data-whats-new]')
  if (job.name === 'shortcuts') await click('main [data-shortcuts]')
  if (job.name === 'support-details' && job.viewport.width < 1200) await click('main [data-ui-frame-aside]')
  if (job.name === 'support-search') {
    await page.locator('main input[type=search]').first().fill('لا يوجد')
    await page.waitForTimeout(300)
  }
  if (job.variant === 'invalid') {
    // A password that meets one rule of three, so the live checklist shows both states; everything else empty.
    const password = page.locator('main input[autocomplete=new-password]').first()
    if (await password.count()) await password.fill('trik')
    await page.locator('main form button[type=submit]').first().click()
    await page.waitForTimeout(400)
  }
}

async function shoot(browser, base, job) {
  const file = fileOf(job)
  const { viewport, locale, app, state } = job
  const context = await browser.newContext({
    viewport: { width: viewport.width, height: viewport.height },
    deviceScaleFactor: 1,
    reducedMotion: 'reduce',
    // the landing has no theme switch: it follows the device
    ...(app === 'landing' ? { colorScheme: job.theme ?? 'light' } : {}),
    locale: locale === 'ar' ? 'ar-EG' : 'en-GB',
    timezoneId: 'Africa/Cairo',
    isMobile: viewport.phone,
    hasTouch: viewport.phone,
  })
  const page = await context.newPage()
  const errors = []
  // "Failed to load resource" is the browser logging a 401 / 404 / 500 answer: the mock gives those on purpose.
  page.on('console', (m) => m.type() === 'error' && !m.text().startsWith('Failed to load resource') && errors.push(m.text().slice(0, 160)))
  page.on('pageerror', (e) => errors.push(`page error: ${String(e).slice(0, 160)}`))
  if (app !== 'landing') {
    // the theme the person chose on this device (layers/ui/public/theme.js reads it before the first paint)
    await page.addInitScript((theme) => localStorage.setItem('trik.theme', theme), job.theme ?? 'light')
    await mockApi(page, app, state, locale)
    await page.addInitScript(([workspace, lang, isAdmin, signedIn, fake, pending]) => {
      if (isAdmin) {
        if (signedIn) sessionStorage.setItem('trik.admin.token', 'demo-token')
        document.cookie = `trik_admin_locale=${lang}; path=/`
      } else {
        localStorage.setItem('trik.workspace', workspace)
        document.cookie = `trik_locale=${lang}; path=/`
      }
      // the fake checkout page shows only for a payment the API said went through its fake gateway (this tab)
      if (fake) sessionStorage.setItem('trik.billing.checkout', JSON.stringify({ payment_id: fake, gateway: 'fake' }))
      // the WhatsApp signup this browser "started" before the provider sent it back (the return pages)
      if (pending) sessionStorage.setItem(`trik.wa.onboarding.${workspace}`, JSON.stringify(pending))
    }, [WORKSPACES[0], locale, app === 'admin', state !== 'signedout', job.name === 'billing-fake-checkout' ? FIRST_ID : null, /^settings-whatsapp-(return|forged)$/.test(job.name) ? { id: uuid('onboarding', 0), state: WA_STATE, provider: '360dialog', expiresAt: new Date(Date.now() + 3_000_000).toISOString() } : null])
  }
  let result
  try {
    await page.goto(base + job.url, { waitUntil: 'load', timeout: 30_000 })
    // `load` says the files arrived, not that the app is on screen: the pause below starts only when it is
    const alive = await page.waitForFunction(mounted, null, { timeout: MOUNT_TIMEOUT }).then(() => true, () => false)
    if (!alive) {
      fs.mkdirSync(path.join(OUT, app), { recursive: true })
      await page.screenshot({ path: path.join(OUT, file), fullPage: true })
      throw new Error(`the app did not mount in ${MOUNT_TIMEOUT / 1000} s`)
    }
    await page.waitForTimeout(state === 'loading' ? 1500 : 1800)
    if (app === 'landing') {
      // Scroll through once so everything revealed on scroll is in the picture.
      await page.evaluate(async () => {
        for (let y = 0; y < document.body.scrollHeight; y += 700) {
          scrollTo(0, y)
          await new Promise((r) => setTimeout(r, 60))
        }
        scrollTo(0, 0)
      })
      await page.waitForTimeout(400)
    }
    await act(page, job)
    fs.mkdirSync(path.join(OUT, app), { recursive: true })
    await page.screenshot({ path: path.join(OUT, file), fullPage: true })
    const swept = SWEEP ? await sweep(page) : undefined
    const overlays = swept?.found ?? await page.evaluate(covered)
    result = { ...(await page.evaluate(audit)), overlays, swept, expectFocusInvalid: job.variant === 'invalid', fits: !!job.fits }
    const crashed = await page.evaluate(crash)
    const expected = EXPECTED_ERRORS[job.name]
    if (expected ? !crashed.startsWith(String(expected)) : crashed) result.failed = expected ? `no ${expected} page: ${crashed || 'the app shows something else'}` : `the app crashed: ${crashed}`
  } catch (e) {
    result = { failed: String(e).replace(/^Error: /, '').slice(0, 200) }
  }
  await context.close()
  return { app, file, state, ...result, errors: [...new Set(errors)].slice(0, 4) }
}

// ---------- run ----------
fs.mkdirSync(OUT, { recursive: true })
if (BUILD) for (const app of apps) build(app)
for (const app of apps) {
  if (!fs.existsSync(path.join(APPS_DIR, app, '.output/public'))) {
    console.error(`apps/${app} has no static build (.output/public): run without --no-build.`)
    process.exit(2)
  }
}

let browser
try {
  // TRIK_CHROMIUM: use a Chromium that is already on the machine (a sandbox whose browser is not the build this
  // Playwright version downloads) instead of the one from `playwright install`.
  browser = await chromium.launch(process.env.TRIK_CHROMIUM ? { executablePath: process.env.TRIK_CHROMIUM } : {})
} catch (e) {
  console.error(`Chromium did not start: run \`pnpm exec playwright install chromium\` in apps/web (or set PLAYWRIGHT_BROWSERS_PATH).\n${String(e).split('\n')[0]}`)
  process.exit(2)
}

const report = []
for (const app of apps) {
  const { server, base } = await serve(path.join(APPS_DIR, app, '.output/public'))
  const jobs = jobsFor(app).filter((job) => FILTER.test(fileOf(job)))
  let next = 0
  await Promise.all(Array.from({ length: PARALLEL }, async () => {
    while (next < jobs.length) report.push(await shoot(browser, base, jobs[next++]))
  }))
  server.close()
}
await browser.close()

report.sort((a, b) => a.file.localeCompare(b.file))
const failing = report.map((r) => ({ file: r.file, why: failures(r) })).filter((r) => r.why.length)
const knownReason = (file) => KNOWN_FAILURES.find(([pattern]) => pattern.test(file))?.[1]
const failed = failing.filter((f) => !knownReason(f.file))
const known = failing.filter((f) => knownReason(f.file))
// A known failure that no longer fails: its entry should go (only judged on a full run of the app).
const stale = FILTER.source === '(?:)' ? KNOWN_FAILURES.filter(([pattern]) => report.some((r) => pattern.test(r.file)) && !known.some((f) => pattern.test(f.file))) : []
fs.writeFileSync(path.join(OUT, 'report.json'), JSON.stringify(report, null, 1))

const lines = ['# Visual checks', '', '| App | Screenshots | Failed | Known, not counted | Scroll sideways | Cut off | Unnamed controls | Unlabelled fields |', '|---|---|---|---|---|---|---|---|']
for (const app of apps) {
  const rows = report.filter((r) => r.app === app)
  const count = (f) => rows.filter((r) => !r.failed && f(r)).length
  const of = (list) => list.filter((f) => f.file.startsWith(app + '/')).length
  lines.push(`| ${app} | ${rows.length} | ${of(failed)} | ${of(known)} | ${count((r) => r.overflowX > 0)} | ${count((r) => r.overflowX <= 0 && r.clipped.length)} | ${count((r) => r.unnamed.length)} | ${count((r) => r.unlabelled.length)} |`)
}
lines.push('', failed.length ? `**${failed.length} of ${report.length} screenshots failed:**` : `No failures in ${report.length} screenshots${known.length ? ` (${known.length} known, below)` : ''}.`, '')
for (const f of failed) lines.push(`- \`${f.file}\`: ${f.why.join('; ')}`)
if (known.length) {
  lines.push('', 'Known failures (reported, not counted; listed in `tests/visual/pages.mjs`):', '')
  for (const f of known) lines.push(`- \`${f.file}\`: ${f.why.join('; ')}. ${knownReason(f.file)}`)
}
if (stale.length) {
  lines.push('', 'These known failures no longer fail: delete them from `KNOWN_FAILURES` in `tests/visual/pages.mjs`:', '')
  for (const [pattern, why] of stale) lines.push(`- \`${pattern.source}\`: ${why}`)
}
if (SWEEP) {
  const missed = report.flatMap((r) => r.swept?.missed ?? [])
  lines.push('', `Opened ${report.reduce((n, r) => n + (r.swept?.tried ?? 0), 0)} menus, bubbles, tooltips and folded parts; ${missed.length} could not be tried (\`swept.missed\` in report.json).`)
}
const withErrors = report.filter((r) => r.errors?.length)
if (withErrors.length) lines.push('', `Script errors in the console on ${withErrors.length} page(s) (not a failure; see report.json).`)
fs.writeFileSync(path.join(OUT, 'summary.md'), lines.join('\n') + '\n')
console.log('\n' + lines.join('\n'))
console.log(`\nScreenshots, report.json and summary.md: ${OUT}`)
process.exit(failed.length || !report.length ? 1 : 0)
