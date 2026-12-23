import { ago, type Lang, percent, shown, translate } from '../shared/i18n'
import { type IconName, ICONS, MARK } from '../shared/icons'
import { type Component, dayState, type Incident } from '../shared/status'
import { affectsLine, edge, isStale, kindLabel, kindTone, split, statusLabel, statusTone, updatesOf, windowLine } from '../shared/view'
import type { History, Summary } from './store'

/** HTML-escapes text that came from anywhere (incident titles are staff-written, but never trusted as HTML). */
export function escapeHtml(s: string): string {
  return s.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]!)
}

/** JSON for a `<script type="application/json">`: it can't close the tag or open a comment. */
export function safeJson(v: unknown): string {
  return JSON.stringify(v).replace(/</g, '\\u003c').replace(/>/g, '\\u003e').replace(/&/g, '\\u0026').replace(/\u2028/g, '\\u2028').replace(/\u2029/g, '\\u2029')
}

/**
 * The prerender writes the same markup, with the same classes, as the Vue page (`src/app`): what shows before
 * JavaScript is what shows after it, so nothing jumps when Vue takes over. `tests/prerender.test.ts` renders both
 * and compares them. No `style` attribute anywhere (the CSP's `style-src 'self'` would drop it).
 */
const TONE = { operational: 'ok', degraded: 'warn', outage: 'bad', maintenance: 'info' } as const
const LEGEND = ['operational', 'degraded', 'outage', 'maintenance', 'none'] as const

function icon(name: IconName, size: number, flip = false): string {
  return `<svg aria-hidden="true" class="${flip ? 'ic flip' : 'ic'}" width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">${ICONS[name].map((d) => `<path d="${d}"></path>`).join('')}</svg>`
}

function mark(): string {
  return `<svg aria-hidden="true" class="mark" width="26" height="26" viewBox="0 0 32 32"><rect width="32" height="32" rx="9" fill="${MARK.fill}"></rect><g transform="${MARK.transform}" fill="none" stroke-width="7" stroke-linecap="round" stroke-linejoin="round">${MARK.ticks.map((k) => `<path d="${k.d}" stroke="${k.stroke}"></path>`).join('')}</g></svg>`
}

function link(route: string, lang: Lang): string {
  return lang === 'en' ? `/en${route === '/' ? '' : route}` : route
}

function backLink(lang: Lang): string {
  return `<p class="backrow"><a href="${link('/', lang)}" class="back">${icon('back', 15, true)}${escapeHtml(translate(lang, 'back'))}</a></p>`
}

function card(i: Incident, lang: Lang, now: number): string {
  const status = statusLabel(i.status, lang)
  const line = windowLine(i, lang, now)
  const affects = affectsLine(i, lang)
  const updates = updatesOf(i, lang, now, 2)
  return [
    `<article class="card inc edge edge-${edge(i)}"><div class="inc-h">`,
    `<h3 class="h2 inc-t"><a href="${link(`/incidents/${encodeURIComponent(i.id)}`, lang)}">${escapeHtml(shown(i.title[lang], lang))}</a></h3>`,
    `<span class="chips"><span class="chip ${kindTone(i)}">${escapeHtml(kindLabel(i, lang))}</span>${status ? `<span class="chip ${statusTone(i.status)}">${escapeHtml(status)}</span>` : ''}</span></div>`,
    line ? `<p class="small muted inc-w">${escapeHtml(line)}</p>` : '',
    updates.length ? `<ol class="tl">${updates.map((u) => [
      `<li><span class="tl-s">${u.label ? `<span class="chip ${u.tone}">${escapeHtml(u.label)}</span>` : ''}</span>`,
      `<span class="tl-b"><span class="pre">${escapeHtml(u.body)}</span>${u.time ? `<time class="small muted" datetime="${escapeHtml(u.at)}">${escapeHtml(u.time)}</time>` : ''}</span></li>`,
    ].join('')).join('')}</ol>` : '',
    affects ? `<p class="small muted inc-a">${escapeHtml(affects)}</p>` : '',
    '</article>',
  ].join('')
}

function bars(h: History, c: Component, name: string, lang: Lang): string {
  const t = (k: string, p?: Record<string, string | number>) => escapeHtml(translate(lang, k, p))
  const one = h.components[c]
  if (!one) return ''
  const total = percent(one.uptime)
  const days = h.days.length
  return [
    `<div class="bars-wrap"><div class="bars" role="img" aria-label="${escapeHtml(name)}: ${t('uptimeOver', { n: total, days })}">`,
    h.days.map((_, n) => `<i class="b b-${dayState(one.days[n] ?? null) ?? 'none'}"></i>`).join(''),
    '</div><div class="small muted bars-l" aria-hidden="true">',
    `<span><span class="d90">${t('daysAgo', { n: days })}</span><span class="d30">${t('daysAgo', { n: Math.min(30, days) })}</span></span>`,
    `<span><span class="d90">${t('uptime', { n: total })}</span><span class="d30">${t('uptimeOver', { n: total, days })}</span></span>`,
    `<span>${t('today')}</span></div></div>`,
  ].join('')
}

function banner(s: Summary, lang: Lang, now: number): string {
  const t = (k: string, p?: Record<string, string | number>) => escapeHtml(translate(lang, k, p))
  const checked = !s.checked_at ? t('staleNever') : t(isStale(s, now) ? 'stale' : 'checked', { when: ago(s.checked_at, lang, now) })
  return [
    `<section class="banner tone-${s.overall}" role="status"><span class="banner-ic">${icon(s.overall, 30)}</span>`,
    `<div class="banner-tx"><h1>${t(`overall.${s.overall}`)}</h1><p class="small" aria-live="off">${checked}</p></div></section>`,
  ].join('')
}

function systems(s: Summary, lang: Lang, h: History | null): string {
  const t = (k: string, p?: Record<string, string | number>) => escapeHtml(translate(lang, k, p))
  return [
    `<section class="stack" aria-labelledby="sys-h"><div class="sec-h"><h2 id="sys-h" class="h2">${t('systems')}</h2>`,
    `<ul class="legend small muted" aria-label="${t('legend')}">${LEGEND.map((k) => `<li><i class="sw b-${k}" aria-hidden="true"></i>${t(`state.${k}`)}</li>`).join('')}</ul></div>`,
    '<ul class="card sys">',
    ...s.components.map((c) => [
      `<li class="sys-r"><div class="sys-h"><span class="sys-n">${t(`component.${c.key}`)}</span><span class="chip ${TONE[c.state]}">${t(`state.${c.state}`)}</span></div>`,
      h ? bars(h, c.key, translate(lang, `component.${c.key}`), lang) : '',
      '</li>',
    ].join('')),
    '</ul></section>',
  ].join('')
}

/**
 * The home page as plain HTML: what shows before (and without) JavaScript, and what search engines read. The
 * banner, what is open now, every system with its 90 days (when `h` is given) and the recent incidents.
 */
export function summaryHtml(s: Summary, lang: Lang, h: History | null = null, now = Date.now()): string {
  const t = (k: string, p?: Record<string, string | number>) => escapeHtml(translate(lang, k, p))
  const { open, past } = split(s.incidents)
  return [
    '<main class="sp main" tabindex="-1">',
    banner(s, lang, now),
    open.length ? `<section class="stack" aria-labelledby="now-h"><div class="sec-h"><h2 id="now-h" class="h2">${t('active')}</h2></div>${open.map((i) => card(i, lang, now)).join('')}</section>` : '',
    systems(s, lang, h),
    `<section class="stack" aria-labelledby="past-h"><div class="sec-h"><h2 id="past-h" class="h2">${t('past')}</h2>`,
    `<a href="${link('/history', lang)}" class="more">${t('history')}${icon('next', 14, true)}</a></div>`,
    past.map((i) => card(i, lang, now)).join(''),
    past.length ? '' : `<p class="card empty muted">${t('noRecent')}</p>`,
    '</section>',
    `<noscript><p class="small muted">${t('noscript')}</p></noscript></main>`,
  ].join('')
}

/** The other pages need JavaScript for their own content: without it they still say how Trik is doing right now. */
function otherHtml(s: Summary, lang: Lang, now: number): string {
  const t = (k: string) => escapeHtml(translate(lang, k))
  return `<main class="sp main" tabindex="-1">${backLink(lang)}<noscript>${banner(s, lang, now)}${systems(s, lang, null)}<p class="small muted">${t('noscript')}</p></noscript></main>`
}

function missingHtml(lang: Lang): string {
  const t = (k: string) => escapeHtml(translate(lang, k))
  return `<main class="sp main" tabindex="-1">${backLink(lang)}<h1 class="h1">${t('notFoundTitle')}</h1><p class="card empty muted">${t('notFound')}</p></main>`
}

/** The frame every page has: the header (the mark, the name, the other language) and the footer. */
export function shell(lang: Lang, route: string | null, main: string): string {
  const t = (k: string) => escapeHtml(translate(lang, k))
  const other: Lang = lang === 'ar' ? 'en' : 'ar'
  return [
    '<div class="app"><header class="top"><div class="sp top-in">',
    `<a href="${link('/', lang)}" class="brand">${mark()}<span>${t('title')}</span></a>`,
    `<a href="${escapeHtml(link(route ?? '/', other))}" class="lang" lang="${other}" hreflang="${other}">${icon('globe', 16)}${t('switch')}</a>`,
    `</div></header>${main}<footer class="sp foot small muted">${t('footer')}</footer></div>`,
  ].join('')
}

export interface PageOptions {
  /** The page inside the language: `/`, `/history`, `/incidents/{id}`; null for an address that isn't a page (404). */
  route?: string | null
  /** The 90 days, for the home page's bars. */
  history?: History | null
  now?: number
}

/** Fills index.html's placeholders: language and direction, the title, the prerendered page and the boot data. */
export function page(template: string, s: Summary, lang: Lang, o: PageOptions = {}): string {
  const route = o.route === undefined ? '/' : o.route
  const now = o.now ?? Date.now()
  const history = route === '/' ? o.history ?? null : null
  const first = route === null ? 'notFoundTitle' : route === '/history' ? 'history' : `overall.${s.overall}`
  const main = route === null ? missingHtml(lang) : route === '/' ? summaryHtml(s, lang, history, now) : otherHtml(s, lang, now)
  return template
    .replace('<html lang="ar" dir="rtl">', `<html lang="${lang}" dir="${lang === 'ar' ? 'rtl' : 'ltr'}">`)
    .replace('<title>Trik Status</title>', () => `<title>${escapeHtml(`${translate(lang, first)} · ${translate(lang, 'title')}`)}</title>`)
    .replace('<!--ssr-->', () => shell(lang, route, main))
    .replace('<!--boot-->', () => `<script id="boot" type="application/json">${safeJson(s)}</script>${history ? `<script id="boot-history" type="application/json">${safeJson(history)}</script>` : ''}`)
}
