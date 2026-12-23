import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Component as VueComponent } from 'vue'
import { createSSRApp } from 'vue'
import { renderToString } from 'vue/server-renderer'
import type { Lang } from '../src/shared/i18n'
import { COMPONENTS, type DayCounts, type Incident } from '../src/shared/status'
import { page, shell, summaryHtml } from '../src/worker/render'
import type { History, Summary } from '../src/worker/store'

/**
 * The Worker writes the home page as strings and Vue draws it again in the browser. If the two differ, the page
 * jumps when JavaScript takes over: so both are rendered here, from the same data, and compared.
 */
const NOW = Date.parse('2026-12-23T08:42:00Z')
const text = (en: string, ar: string) => ({ en, ar })
const base = { scheduled_start: null, scheduled_end: null }
const incidents: Incident[] = [
  { ...base, id: '0193f000-0000-7000-8000-0000000000a1', kind: 'incident', status: 'identified', impact: 'minor', components: ['whatsapp_sending'], title: text('Slow <sending> & "quotes"', 'إرسال WhatsApp بطيء'), started_at: '2026-12-23T08:05:00Z', resolved_at: null,
    updates: [
      { status: 'identified', body: text('We found the cause.\nMore soon.', 'عرفنا السبب.'), at: '2026-12-23T08:20:00Z' },
      { status: 'investigating', body: text('Looking.', 'بندوّر.'), at: '2026-12-23T08:05:00Z' },
      { status: 'investigating', body: text('A third, older update.', 'تحديث أقدم.'), at: '2026-12-23T08:00:00Z' },
    ] },
  { ...base, id: '0193f000-0000-7000-8000-0000000000a2', kind: 'maintenance', status: 'scheduled', impact: 'none', components: [], title: text('Database upgrade', 'ترقية قاعدة البيانات'), started_at: '2026-12-24T21:00:00Z', resolved_at: null, scheduled_start: '2026-12-24T21:00:00Z', scheduled_end: '2026-12-24T21:25:00Z', updates: [] },
  { ...base, id: '0193f000-0000-7000-8000-0000000000a3', kind: 'incident', status: 'resolved', impact: 'major', components: ['api', 'web_app'], title: text('API down', 'الـ API واقف'), started_at: '2026-12-20T12:10:00Z', resolved_at: '2026-12-20T13:02:00Z',
    updates: [{ status: 'resolved', body: text('Fixed.', 'اتحل.'), at: '2026-12-20T13:02:00Z' }, { status: 'a-status-added-later', body: text('Hm.', 'إمم.'), at: '' }] },
]
const summary = (over: Partial<Summary> = {}): Summary => ({
  checked_at: '2026-12-23T08:41:30Z', stale: false, overall: 'degraded', incidents,
  components: COMPONENTS.map((key) => ({ key, state: key === 'whatsapp_sending' ? 'degraded' : 'operational' })), ...over,
})
const days = Array.from({ length: 90 }, (_, n) => new Date(NOW - (89 - n) * 86_400_000).toISOString().slice(0, 10))
const day = (outage: number): DayCounts => ({ operational: 1440 - outage, maintenance: 0, degraded: 0, outage })
const history: History = { days, components: Object.fromEntries(COMPONENTS.map((c, i) => [c, { uptime: i ? 0.9991 : null, days: days.map((_, n) => (n < 5 ? null : day(n === 40 ? 12 : 0))) }])) as History['components'] }

/** What Vue adds that nobody sees: comments, and the day in words that a bar shows on hover (a title). */
const plain = (html: string) => html.replace(/<noscript>.*?<\/noscript>/g, '').replace(/<!--.*?-->/g, '').replace(/ (?:title|style)="[^"]*"/g, (m) => (m.startsWith(' title') ? '' : m))
  .replace(/&#39;/g, "'").replace(/&quot;/g, '"').replace(/ aria-hidden(?=[ >])/g, ' aria-hidden="true"')

beforeEach(() => {
  vi.useFakeTimers({ now: NOW, toFake: ['Date'] })
  vi.stubGlobal('addEventListener', () => {})
  vi.stubGlobal('document', { documentElement: {}, title: '' })
  vi.resetModules()
})
afterEach(() => { vi.useRealTimers(); vi.unstubAllGlobals() })

async function vue(path: string, s: Summary | null, h: History | null): Promise<string> {
  vi.stubGlobal('location', { pathname: path, origin: 'https://status.test' })
  const { store } = await import('../src/app/state')
  Object.assign(store, { summary: s, history: h, now: NOW })
  return renderToString(createSSRApp((await import('../src/app/App.vue')).default as VueComponent))
}

describe('the prerendered home page is the page Vue draws', () => {
  const cases: [string, Summary, History | null][] = [
    ['with incidents and 90 days', summary(), history],
    ['before the first check, with nothing recorded', summary({ checked_at: null, stale: true, incidents: [] }), null],
    ['when the checks are late', summary({ checked_at: '2026-12-23T08:00:00Z', stale: true, overall: 'outage', incidents: incidents.slice(2) }), history],
  ]
  for (const [name, s, h] of cases) {
    for (const [lang, path] of [['ar', '/'], ['en', '/en']] as [Lang, string][]) {
      it(`${name} (${lang})`, async () => {
        expect(plain(await vue(path, s, h))).toBe(plain(shell(lang, '/', summaryHtml(s, lang, h, NOW))))
      })
    }
  }
})

describe('the prerender is safe', () => {
  const template = '<html lang="ar" dir="rtl"><title>Trik Status</title><div id="app"><!--ssr--></div><!--boot--></html>'
  it('escapes what staff wrote, and needs no inline style (the CSP would drop it)', () => {
    const html = page(template, summary(), 'en', { history, now: NOW })
    expect(html).toContain('Slow &lt;sending&gt; &amp; &quot;quotes&quot;')
    expect(html).not.toContain('<sending>')
    expect(html).not.toMatch(/ style=/)
  })
  it('answers an unknown address with "not found" in the reader\'s language, without the bars', () => {
    const html = page(template, summary(), 'en', { route: null, history, now: NOW })
    expect(html).toContain('<html lang="en" dir="ltr">')
    expect(html).toContain('Page not found · Trik Status')
    expect(html).not.toContain('id="boot-history"')
  })
})
