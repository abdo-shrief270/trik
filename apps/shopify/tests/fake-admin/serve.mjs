/*
 * A stand-in for the Shopify admin, to look at the pages without a shop: a frame like Shopify's, a fake App Bridge, and the
 * API's answers from data.mjs. Nothing here talks to Shopify. Its component library is the real one, from a local copy:
 *   curl -o /some/folder/polaris-2.js https://cdn.shopify.com/shopifycloud/polaris-2.js      (a public file; never commit it)
 *   pnpm build && POLARIS=/some/folder/polaris-2.js node tests/fake-admin/serve.mjs
 * then http://127.0.0.1:3900/admin?state=SH4&locale=ar
 */
import { readFile } from 'node:fs/promises'
import { createServer } from 'node:http'
import { states } from './data.mjs'

const root = new URL('../../', import.meta.url).pathname
const ar = (locale) => locale.startsWith('ar')

/** App Bridge as far as the pages use it: the same names, answered here; the menu and the title go to the frame around. */
const bridge = (locale) => `
  globalThis.shopify = {
    config: { shop: 'beit-el-otn.myshopify.com', locale: ${JSON.stringify(locale)}, apiKey: 'fake' }, ready: Promise.resolve(),
    idToken: async () => 'header.payload.signature',
    toast: { show: (text) => parent.postMessage({ toast: text }, location.origin) },
    saveBar: { show: async () => parent.postMessage({ saveBar: true }, location.origin), hide: async () => parent.postMessage({ saveBar: false }, location.origin) },
  }
  customElements.define('s-app-nav', class extends HTMLElement { connectedCallback() { this.style.display = 'none' } })
  customElements.define('ui-save-bar', class extends HTMLElement { connectedCallback() { this.style.display = 'none' } })
`

const inside = (state, locale, theme) => `<!doctype html><html lang="${ar(locale) ? 'ar' : 'en'}" dir="${ar(locale) ? 'rtl' : 'ltr'}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">
<meta name="shopify-api-key" content="fake"><meta name="trik-app" content="https://app.trik.test"><script>globalThis.__shopifyAdminTheme='${theme}'; ${bridge(locale)}</script>
<script src="/polaris-2.js"></script><link rel="stylesheet" href="/assets/app.css"><script type="module" src="/assets/app.js"></script></head><body><div id="app"></div></body></html>`

const admin = (state, locale, theme) => {
  const T = (en, arabic) => (ar(locale) ? arabic : en)
  const at = states[state].path ?? '/'
  const item = (text, on, sub) => `<div class="n${on ? ' on' : ''}${sub ? ' sub' : ''}">${text}</div>`
  return `<!doctype html><html lang="${ar(locale) ? 'ar' : 'en'}" dir="${ar(locale) ? 'rtl' : 'ltr'}"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Fake admin</title>
<style>*{box-sizing:border-box}body{margin:0;height:100vh;display:flex;flex-direction:column;font:14px/1.5 system-ui,sans-serif;background:#1d1d1f}header{height:52px;display:flex;align-items:center;justify-content:space-between;color:#fff;padding:0 18px}
main{flex:1;display:flex;min-height:0;background:#ebebeb;border-radius:12px 12px 0 0;overflow:hidden}nav{width:220px;padding:12px 9px}.n{padding:6px 11px;border-radius:8px}.on{background:#fff;font-weight:600}.sub{padding-inline-start:34px}iframe{flex:1;border:0}.title{display:flex;align-items:center;justify-content:space-between;padding:14px 24px 0;font-size:18px;font-weight:650;min-height:44px}.title span{background:#1c1a2b;color:#fff;border-radius:8px;padding:5px 14px;font-size:13px}.page{flex:1;min-width:0;display:flex;flex-direction:column;background:${theme === 'admin' ? '#f1f1f1' : '#fff'}}@media(max-width:700px){nav{display:none}main{border-radius:0}}</style>
<header><b>Shopify (${T('stand-in', 'تمثيل')})</b><span id="bar">${T('Beit El Otn', 'بيت القطن')}</span></header>
<main><nav>${item(T('Home', 'الرئيسية'))}${item(T('Orders', 'الطلبات'))}${item(T('Products', 'المنتجات'))}<br>${item('Trik', at === '/')}${item(T('Confirmation', 'التأكيد'), at !== '/', true)}</nav>
<div class="page"><div class="title" id="titlebar"></div><iframe title="Trik" src="${at}?state=${state}&locale=${locale}&theme=${theme}"></iframe></div></main>
<script>
// the page's heading and its main button belong to Shopify's title bar, as App Bridge puts them there
setInterval(()=>{const p=document.querySelector('iframe').contentDocument?.querySelector('s-page');if(!p)return;const b=p.querySelector('[slot=primary-action]');const h='<div>'+p.heading+'</div>'+(b?'<span>'+b.textContent+'</span>':'');if(titlebar.innerHTML!==h)titlebar.innerHTML=h},100)
addEventListener('message',e=>{if(e.data.toast)bar.textContent=e.data.toast;if('saveBar' in e.data)document.body.dataset.saveBar=e.data.saveBar})</script>`
}

export const server = createServer(async (req, res) => {
  const url = new URL(req.url, 'http://x')
  const state = url.searchParams.get('state') ?? 'SH4'
  const locale = url.searchParams.get('locale') ?? 'en-US'
  const theme = url.searchParams.get('theme') === 'admin' ? 'admin' : 'admin-next' // Shopify's look of today, or the new one
  const send = (type, body, status = 200) => res.writeHead(status, { 'Content-Type': type, 'Cache-Control': 'no-store' }).end(body)
  const json = (data) => (data === undefined ? send('application/problem+json', '{"code":"unknown"}', 500) : send('application/json', JSON.stringify({ data })))
  try {
    const answers = states[url.searchParams.get('state') ?? state] ?? states.SH4
    // the pages send no cookie: the state comes with the referring page
    const from = states[new URL(req.headers.referer ?? 'http://x').searchParams.get('state')] ?? answers
    const arabic = ar(new URL(req.headers.referer ?? 'http://x').searchParams.get('locale') ?? 'en')
    const named = from.summary && { ...from.summary, needs_call: from.summary.needs_call.map((o) => ({ ...o, customer_name: arabic ? o.customer_name.ar : o.customer_name.en })) }
    if (url.pathname === '/admin') return send('text/html', admin(state, locale, theme))
    if (url.pathname === '/' || url.pathname === '/confirmation') return send('text/html', inside(state, locale, theme))
    if (url.pathname === '/polaris-2.js') return send('text/javascript', await readFile(process.env.POLARIS))
    if (url.pathname.startsWith('/assets/')) return send(url.pathname.endsWith('.css') ? 'text/css' : 'text/javascript', await readFile(`${root}dist${url.pathname}`))
    if (url.pathname === '/v1/shopify-page/session') return json(from.session ?? (from.summary && { state: 'linked', shop: arabic ? 'بيت القطن' : 'Beit El Otn' }))
    if (url.pathname === '/v1/shopify-page/link') return json(from.link)
    if (url.pathname === '/v1/shopify-page/link/finish') return send('application/problem+json', '{"code":"wrong-digits"}', 422)
    if (url.pathname === '/v1/store-pages/summary') return json(named)
    if (url.pathname === '/v1/store-pages/settings') return json(from.settings)
    send('text/plain', 'not found', 404)
  } catch (e) {
    send('text/plain', String(e), 500)
  }
})
if (process.argv[1] === new URL(import.meta.url).pathname) server.listen(3900, '127.0.0.1')
