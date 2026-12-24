// Every page in the fake admin, Arabic and English, 1440 and 390 wide:  POLARIS=… node tests/fake-admin/shots.mjs <folder>
// Nothing but this machine is reached: any other request is refused and listed.
import { mkdir } from 'node:fs/promises'
import { chromium } from '@playwright/test'
import { states } from './data.mjs'
import { server } from './serve.mjs'

const out = process.argv[2] ?? 'test-results/shots'
const theme = process.argv[3] ?? 'admin' // or admin-next
const only = process.argv[4]?.split(',')
await mkdir(out, { recursive: true })
await new Promise((ready) => server.listen(3901, '127.0.0.1', ready))
const browser = await chromium.launch()
const trouble = []
for (const [width, height] of [[1440, 900], [390, 844]]) {
  for (const locale of ['en-US', 'ar-EG']) {
    const context = await browser.newContext({ viewport: { width, height }, locale })
    const outside = new Set()
    await context.route((url) => url.hostname !== '127.0.0.1', (route) => { outside.add(new URL(route.request().url()).hostname); return route.abort() })
    for (const state of Object.keys(states).filter((s) => !only || only.includes(s))) {
      const page = await context.newPage()
      page.on('pageerror', (e) => trouble.push(`${state} ${locale} ${width}: ${e.message}`))
      page.on('console', (m) => { if (['warning', 'error'].includes(m.type()) && !/ERR_FAILED|Icon Fetch Helper|status of 500/.test(m.text())) trouble.push(`${state}: ${m.text().slice(0, 300)}`) })
      await page.goto(`http://127.0.0.1:3901/admin?state=${state}&locale=${locale}&theme=${theme}`)
      const frame = page.frames().find((f) => f !== page.mainFrame())
      await frame.waitForSelector('s-page', { state: 'attached' })
      await page.waitForTimeout(700)
      const wide = await frame.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
      if (wide > 0) trouble.push(`${state} ${locale} ${width}: scrolls sideways by ${wide}px`)
      await page.screenshot({ path: `${out}/${state}-${locale.slice(0, 2)}-${width}.png` })
      await page.close()
    }
    if (outside.size) trouble.push(`asked ${[...outside].join(', ')} (refused)`)
    await context.close()
  }
}
await browser.close()
server.close()
console.log(trouble.length ? [...new Set(trouble)].join('\n') : 'no trouble')
