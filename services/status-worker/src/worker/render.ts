import { type Lang, translate } from '../shared/i18n'
import type { Summary } from './store'

/** HTML-escapes text that came from anywhere (incident titles are staff-written, but never trusted as HTML). */
export function escapeHtml(s: string): string {
  return s.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]!)
}

/** JSON for a `<script type="application/json">`: it can't close the tag or open a comment. */
export function safeJson(v: unknown): string {
  return JSON.stringify(v).replace(/</g, '\\u003c').replace(/>/g, '\\u003e').replace(/&/g, '\\u0026').replace(/\u2028/g, '\\u2028').replace(/\u2029/g, '\\u2029')
}

/** The summary as plain HTML: what shows before (and without) JavaScript, and what search engines read. */
export function summaryHtml(s: Summary, lang: Lang): string {
  const t = (k: string, p?: Record<string, string | number>) => escapeHtml(translate(lang, k, p))
  const open = s.incidents.filter((i) => !i.resolved_at)
  return [
    `<main class="ssr"><h1 class="ssr-overall state-${s.overall}">${t(`overall.${s.overall}`)}</h1>`,
    ...open.map((i) => `<p class="ssr-incident">${escapeHtml(i.title[lang])}</p>`),
    '<ul class="ssr-list">',
    ...s.components.map((c) => `<li><span>${t(`component.${c.key}`)}</span> <strong class="state-${c.state}">${t(`state.${c.state}`)}</strong></li>`),
    '</ul>',
    s.stale ? `<p class="ssr-stale">${t('stale', { when: s.checked_at ?? '–' })}</p>` : '',
    `<noscript><p>${t('noscript')}</p></noscript></main>`,
  ].join('')
}

/** Fills index.html's placeholders: language and direction, the title, the prerendered summary and the boot data. */
export function page(template: string, s: Summary, lang: Lang): string {
  return template
    .replace('<html lang="ar" dir="rtl">', `<html lang="${lang}" dir="${lang === 'ar' ? 'rtl' : 'ltr'}">`)
    .replace('<title>Trik Status</title>', `<title>${escapeHtml(`${translate(lang, `overall.${s.overall}`)} · ${translate(lang, 'title')}`)}</title>`)
    .replace('<!--ssr-->', summaryHtml(s, lang))
    .replace('<!--boot-->', `<script id="boot" type="application/json">${safeJson(s)}</script>`)
}
