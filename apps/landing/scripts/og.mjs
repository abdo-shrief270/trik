#!/usr/bin/env node
// Draws the share pictures (public/og/<page>-<ar|en>.png, 1200 × 630) with the built site's own fonts and colours, in a browser: nothing
// else shapes Arabic right. Run after a headline or a price changed, and commit the pictures (the images are not made in CI or in the
// release's image: neither has a browser):
//
//   pnpm generate && pnpm og          (CHROME_PATH=… for a browser other than the machine's Chrome)
import { mkdirSync, readdirSync, readFileSync, writeFileSync } from 'node:fs'
import path from 'node:path'
import { chromium } from 'playwright-core'
import { OG_HEIGHT, OG_WIDTH } from '../app/utils/og.ts'
import { ogCards } from './ogCards.mjs'

const ROOT = path.resolve(import.meta.dirname, '..')
const SITE = path.join(ROOT, '.output/public')
const OUT = path.join(ROOT, 'public/og')
const TYPES = { '.css': 'text/css', '.woff2': 'font/woff2' }
const styles = readdirSync(path.join(SITE, '_nuxt')).filter((f) => f.endsWith('.css')).map((f) => `<link rel="stylesheet" href="/_nuxt/${f}">`).join('')
  + (readFileSync(path.join(SITE, 'index.html'), 'utf8').match(/<style[^>]*>.*?<\/style>/gs) ?? []).join('') // the fonts' @font-face rules
const esc = (s) => s.replaceAll('&', '&amp;').replaceAll('<', '&lt;')
// The mark on indigo: the third tick is lime, as in components/BrandMark.vue
const TICKS = [['M3 19 L11 27 L27 9', 'rgb(255 255 255 / .42)'], ['M15 19 L23 27 L39 9', 'rgb(255 255 255 / .78)'], ['M27 19 L35 27 L51 9', 'var(--trik-color-lime)']]
const mark = (width, attributes = '') => `<svg ${attributes} width="${width}" height="${Math.round((width * 24) / 54)}" viewBox="0 6 54 24"><g fill="none" stroke-width="7" stroke-linecap="round" stroke-linejoin="round">${TICKS.map(([d, c]) => `<path d="${d}" style="stroke:${c}"/>`).join('')}</g></svg>`

const card = (c) => `<!DOCTYPE html><html lang="${c.locale}" dir="${c.locale === 'ar' ? 'rtl' : 'ltr'}" data-theme="light"><head><meta charset="utf-8">${styles}<style>
body { width: ${OG_WIDTH}px; height: ${OG_HEIGHT}px; overflow: hidden; background: var(--trik-color-indigo); color: #fff; }
main { position: relative; height: 100%; padding: 60px 72px 56px; display: flex; flex-direction: column; }
.top { display: flex; align-items: center; gap: 18px; font-size: 38px; font-weight: 700; line-height: 1; }
.eyebrow { margin: auto 0 14px; padding-top: 18px; font-size: 27px; font-weight: 600; color: rgb(255 255 255 / .82); }
h1 { margin: 0; max-width: 960px; font-size: ${c.plans ? 60 : 76}px; font-weight: 700; line-height: ${c.locale === 'ar' ? 1.3 : 1.08}; white-space: pre-line; text-wrap: balance; }
.sub { margin: 22px 0 auto; max-width: 940px; font-size: 29px; line-height: 1.5; color: rgb(255 255 255 / .88); text-wrap: pretty; }
ul { margin: 34px 0 auto; padding: 0; list-style: none; display: flex; gap: 20px; }
li { flex: 1; border: 2px solid rgb(255 255 255 / .28); border-radius: 16px; padding: 20px 26px; }
li p { margin: 0; font-size: 27px; font-weight: 600; } li strong { font-size: 46px; font-weight: 700; white-space: nowrap; } li small { font-size: 25px; white-space: nowrap; color: rgb(255 255 255 / .82); }
.site { padding-top: 18px; font-size: 28px; font-weight: 600; color: rgb(255 255 255 / .88); }
</style></head><body><main>
<div class="top">${mark(84)}<span>${esc(c.brand)}</span></div>
<p class="eyebrow">${esc(c.eyebrow)}</p><h1 class="font-display">${esc(c.title)}</h1>
${c.plans ? `<ul>${c.plans.map((p) => `<li><p>${esc(p.name)}</p><strong>${esc(p.price)}</strong> <small>${esc(p.per)}</small></li>`).join('')}</ul>` : `<p class="sub">${esc(c.sub)}</p>`}
<div class="site" dir="ltr" style="text-align:${c.locale === 'ar' ? 'right' : 'left'}">trik.chat</div>
</main></body></html>`

const browser = await chromium.launch(process.env.CHROME_PATH ? { executablePath: process.env.CHROME_PATH } : { channel: 'chrome' })
const page = await browser.newPage({ viewport: { width: OG_WIDTH, height: OG_HEIGHT } })
let html = ''
await page.route('**/*', (route) => {
  const url = new URL(route.request().url())
  if (url.hostname !== 'site.test') return route.abort() // nothing leaves
  if (url.pathname === '/') return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html })
  return route.fulfill({ contentType: TYPES[path.extname(url.pathname)] ?? 'application/octet-stream', body: readFileSync(path.join(SITE, url.pathname)) })
})
mkdirSync(OUT, { recursive: true })
const cards = ogCards()
for (const c of cards) {
  html = card(c)
  await page.goto('http://site.test/', { waitUntil: 'load' })
  await page.evaluate(() => document.fonts.ready)
  const font = c.locale === 'ar' ? 'Cairo' : 'Geist'
  const drawn = await page.evaluate((name) => [...document.fonts].some((f) => f.family.replaceAll('"', '') === name && f.weight === '700' && f.status === 'loaded'), font)
  if (!drawn) throw new Error(`${c.file}: ${font} did not load`)
  const over = await page.evaluate(() => document.querySelector('main').scrollHeight > innerHeight || document.querySelector('.site').getBoundingClientRect().bottom > innerHeight)
  if (over) throw new Error(`${c.file}: the text doesn't fit`)
  await page.screenshot({ path: path.join(OUT, c.file) })
}
await browser.close()
writeFileSync(path.join(import.meta.dirname, 'og-cards.json'), `${JSON.stringify(cards, null, 2)}\n`)
console.log(`${cards.length} pictures in public/og`)
