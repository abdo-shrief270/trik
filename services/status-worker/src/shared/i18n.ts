/**
 * The page's words, Arabic first (like trik.chat). Plain words for sellers: never internal names.
 * Numbers are Western digits in both languages (the brand rule): every formatter here uses `ar-EG-u-nu-latn`.
 */
export type Lang = 'ar' | 'en'

const ar = {
  title: 'حالة تريك',
  tagline: 'هل تريك شغال؟ الإجابة هنا، كل دقيقة.',
  switch: 'English',
  overall: {
    operational: 'كل الأنظمة شغالة',
    maintenance: 'صيانة متخطط لها شغالة دلوقتي',
    degraded: 'فيه أنظمة بطيئة',
    outage: 'فيه أنظمة واقفة',
  },
  state: { operational: 'شغال', maintenance: 'صيانة', degraded: 'بطيء', outage: 'واقف', none: 'مفيش بيانات' },
  component: {
    website: 'الموقع (trik.chat)', web_app: 'التطبيق', api: 'الـ API',
    whatsapp_receiving: 'WhatsApp: استقبال الرسائل', whatsapp_sending: 'WhatsApp: إرسال الرسائل',
    store_sync: 'مزامنة المتاجر (Shopify وEasyOrders)', realtime: 'التحديث اللحظي', email: 'الإيميل',
  },
  /** The short names, for the narrow "Affected" column. */
  short: {
    website: 'الموقع', web_app: 'التطبيق', api: 'الـ API',
    whatsapp_receiving: 'WhatsApp: استقبال', whatsapp_sending: 'WhatsApp: إرسال',
    store_sync: 'مزامنة المتاجر', realtime: 'التحديث اللحظي', email: 'الإيميل',
  },
  systems: 'الأنظمة',
  legend: 'معنى الألوان',
  uptime: '{n}% وقت تشغيل',
  uptimeOver: '{n}% وقت تشغيل في {days}',
  daysAgo: 'من {n} يوم',
  today: 'النهارده',
  noData: 'مفيش بيانات',
  dayTip: '{day} · {state}',
  dayTipUptime: '{day} · {state} · {uptime}',
  stale: 'آخر فحص {when}: الفحص بيتأخر، الحالة ممكن تكون قديمة.',
  staleNever: 'لسه مفيش ولا فحص: الحالة ممكن ما تكونش مظبوطة.',
  checked: 'آخر فحص {when}',
  justNow: 'دلوقتي',
  active: 'دلوقتي',
  maintenanceTitle: 'صيانة متخطط لها',
  past: 'اللي حصل قبل كده',
  history: 'كل الأعطال',
  historyIntro: 'كل عطل وكل صيانة متخطط لها الصفحة دي محتفظة بيهم. كل المواعيد بتوقيت القاهرة.',
  noIncidents: 'مفيش أعطال مسجلة.',
  noRecent: 'مفيش أعطال في آخر 14 يوم.',
  noneOfKind: 'مفيش حاجة من النوع ده.',
  noUpdates: 'لسه مفيش تحديثات.',
  affects: 'بيأثر على: {list}',
  back: 'الحالة',
  updated: 'آخر تحديث {when}',
  updates: 'التحديثات',
  window: '{from} – {to} بتوقيت القاهرة',
  lasted: 'استمر {d}',
  soFar: '{d} لحد دلوقتي',
  planned: 'متوقع: {d}',
  lessThanMinute: 'أقل من دقيقة',
  kind: {
    maintenance: 'صيانة متخطط لها',
    incident: { none: 'عطل', minor: 'عطل بسيط', major: 'عطل كبير', critical: 'عطل خطير' },
  },
  kindLine: {
    maintenance: 'صيانة',
    incident: { none: 'عطل', minor: 'عطل بسيط', major: 'عطل كبير', critical: 'عطل خطير' },
  },
  impact: {
    none: 'مفيش تأثير', minor: 'بسيط: بطيء، مش واقف', major: 'كبير: فيه أنظمة واقفة', critical: 'خطير: فيه أنظمة واقفة',
  },
  status: {
    investigating: 'بندوّر', identified: 'عرفنا السبب', monitoring: 'بنراقب', resolved: 'اتحل',
    scheduled: 'متجدولة', in_progress: 'شغالة', completed: 'خلصت',
  },
  about: { incident: 'عن العطل ده', maintenance: 'عن الصيانة دي' },
  row: {
    started: 'بدأ', starts: 'هتبدأ', ended: 'انتهى', plannedEnd: 'النهاية المتوقعة', lasting: 'مستمر', lasted: 'استمر',
    plannedLength: 'المدة المتوقعة', status: 'الحالة', impact: 'التأثير', affects: 'بيأثر على',
  },
  cairoNote: 'كل المواعيد بتوقيت القاهرة.',
  filter: { label: 'اعرض', all: 'الكل', incident: 'أعطال', maintenance: 'صيانة' },
  col: { day: 'اليوم', what: 'اللي حصل', affected: 'اتأثر', lasted: 'استمر', state: 'الحالة' },
  loading: 'بيحمّل…',
  loadFailed: 'معرفناش نحمّل الصفحة. اتأكد من النت وجرّب تاني.',
  refreshFailed: 'معرفناش نحدّث الصفحة. بنجرّب تاني كل دقيقة.',
  retry: 'جرّب تاني',
  incidentMissing: 'مفيش عطل بالعنوان ده.',
  noscript: 'الصفحة دي بتشتغل أحسن بالجافاسكريبت، بس الحالة فوق دايماً مظبوطة.',
  footer: 'الصفحة دي شغالة على Cloudflare، بعيد عن سيرفرات تريك، عشان تفضل شغالة حتى لو تريك واقف.',
  notFoundTitle: 'الصفحة مش موجودة',
  notFound: 'الصفحة دي مش موجودة.',
}

const en: typeof ar = {
  title: 'Trik Status',
  tagline: 'Is Trik working? The answer, every minute.',
  switch: 'عربي',
  overall: {
    operational: 'All systems operational',
    maintenance: 'Planned maintenance in progress',
    degraded: 'Some systems are slow',
    outage: 'Some systems are down',
  },
  state: { operational: 'Operational', maintenance: 'Maintenance', degraded: 'Degraded', outage: 'Outage', none: 'No data' },
  component: {
    website: 'Website (trik.chat)', web_app: 'Web app', api: 'API',
    whatsapp_receiving: 'WhatsApp: receiving messages', whatsapp_sending: 'WhatsApp: sending messages',
    store_sync: 'Store sync (Shopify, EasyOrders)', realtime: 'Real-time updates', email: 'Email',
  },
  short: {
    website: 'Website', web_app: 'Web app', api: 'API',
    whatsapp_receiving: 'WhatsApp: receiving', whatsapp_sending: 'WhatsApp: sending',
    store_sync: 'Store sync', realtime: 'Real-time updates', email: 'Email',
  },
  systems: 'Systems',
  legend: 'What the colours mean',
  uptime: '{n}% uptime',
  uptimeOver: '{n}% uptime in {days}',
  daysAgo: '{n} days ago',
  today: 'Today',
  noData: 'No data',
  dayTip: '{day} · {state}',
  dayTipUptime: '{day} · {state} · {uptime}',
  stale: 'Last check {when}: checks are late, so this may be out of date.',
  staleNever: 'No check has run yet, so this may not be right.',
  checked: 'Checked {when}',
  justNow: 'just now',
  active: 'Now',
  maintenanceTitle: 'Planned maintenance',
  past: 'Past incidents',
  history: 'All incidents',
  historyIntro: 'Every incident and planned maintenance this page has kept. All times are Cairo time.',
  noIncidents: 'No incidents recorded.',
  noRecent: 'No incidents in the last 14 days.',
  noneOfKind: 'Nothing of this kind.',
  noUpdates: 'No updates yet.',
  affects: 'Affects: {list}',
  back: 'Status',
  updated: 'Updated {when}',
  updates: 'Updates',
  window: '{from} – {to} Cairo time',
  lasted: 'lasted {d}',
  soFar: '{d} so far',
  planned: 'Planned: {d}',
  lessThanMinute: 'less than a minute',
  kind: {
    maintenance: 'Planned maintenance',
    incident: { none: 'Incident', minor: 'Incident · minor', major: 'Incident · major', critical: 'Incident · critical' },
  },
  kindLine: {
    maintenance: 'Maintenance',
    incident: { none: 'Incident', minor: 'Minor incident', major: 'Major incident', critical: 'Critical incident' },
  },
  impact: {
    none: 'No effect', minor: 'Minor: slow, not down', major: 'Major: some systems are down', critical: 'Critical: some systems are down',
  },
  status: {
    investigating: 'Investigating', identified: 'Identified', monitoring: 'Monitoring', resolved: 'Resolved',
    scheduled: 'Scheduled', in_progress: 'In progress', completed: 'Completed',
  },
  about: { incident: 'About this incident', maintenance: 'About this maintenance' },
  row: {
    started: 'Started', starts: 'Starts', ended: 'Ended', plannedEnd: 'Planned end', lasting: 'Lasting', lasted: 'Lasted',
    plannedLength: 'Planned length', status: 'Status', impact: 'Impact', affects: 'Affects',
  },
  cairoNote: 'All times are Cairo time.',
  filter: { label: 'Show', all: 'All', incident: 'Incidents', maintenance: 'Maintenance' },
  col: { day: 'Day', what: 'What happened', affected: 'Affected', lasted: 'Lasted', state: 'State' },
  loading: 'Loading…',
  loadFailed: 'We couldn’t load this page. Check your connection and try again.',
  refreshFailed: 'We couldn’t refresh this page. It tries again every minute.',
  retry: 'Try again',
  incidentMissing: 'There’s no incident at this address.',
  noscript: 'This page works best with JavaScript, but the status above is always current.',
  footer: 'This page runs on Cloudflare, away from Trik’s servers, so it keeps working even when Trik doesn’t.',
  notFoundTitle: 'Page not found',
  notFound: 'There’s no such page.',
}

export const messages = { ar, en }
export type Messages = typeof ar

const LRI = '\u2066'
const PDI = '\u2069'
/** A Latin name, with the words, dots and dashes inside it ("trik.chat", "Meta Cloud API"). */
const LATIN_RUN = /[A-Za-z][A-Za-z0-9]*(?:[ ._\-/]+[A-Za-z0-9]+)*/g

/**
 * Keeps Latin names in their own left-to-right island inside Arabic text ("Shopify وEasyOrders", "الـ API"), the
 * way `<bdi dir="ltr">` does, with Unicode isolates: so it also works in plain text, titles and `aria-label`s, and
 * incident text never has to become HTML. Safe to apply twice.
 */
export function isolate(text: string): string {
  return text.replaceAll(LRI, '').replaceAll(PDI, '').replace(LATIN_RUN, (run) => `${LRI}${run}${PDI}`)
}

/** Text someone wrote (incident titles and updates), ready to show in `lang`. */
export function shown(text: string, lang: Lang): string {
  return lang === 'ar' ? isolate(text) : text
}

/** `t('overall.operational')`, with `{name}` replaced. Arabic comes back with its Latin names isolated. */
export function translate(lang: Lang, key: string, params: Record<string, string | number> = {}): string {
  const value = key.split('.').reduce<unknown>((o, k) => (o && typeof o === 'object' ? (o as Record<string, unknown>)[k] : undefined), messages[lang])
  const text = typeof value === 'string' ? value : key
  return shown(text.replace(/\{(\w+)\}/g, (_, k: string) => String(params[k] ?? `{${k}}`)), lang)
}

/** Whether `key` has words (a status or impact the API added later has none: the page then shows nothing). */
export function has(lang: Lang, key: string): boolean {
  return typeof key.split('.').reduce<unknown>((o, k) => (o && typeof o === 'object' ? (o as Record<string, unknown>)[k] : undefined), messages[lang]) === 'string'
}

/** Western digits in both languages. */
const LOCALE: Record<Lang, string> = { ar: 'ar-EG-u-nu-latn', en: 'en-GB' }
const CAIRO = 'Africa/Cairo'
const COMMA: Record<Lang, string> = { ar: '،', en: ',' }

const formats = new Map<string, Intl.DateTimeFormat>()
function format(lang: Lang, month: 'long' | 'short'): Intl.DateTimeFormat {
  const key = `${lang}/${month}`
  let f = formats.get(key)
  if (!f) {
    f = new Intl.DateTimeFormat(LOCALE[lang], { timeZone: CAIRO, year: 'numeric', month, day: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
    formats.set(key, f)
  }
  return f
}

interface Parts { day: string; month: string; year: string; time: string }
function parts(ms: number, lang: Lang, month: 'long' | 'short'): Parts {
  const p: Record<string, string> = {}
  for (const x of format(lang, month).formatToParts(new Date(ms))) p[x.type] = x.value
  return { day: p.day ?? '', month: p.month ?? '', year: p.year ?? '', time: `${p.hour ?? ''}:${p.minute ?? ''}` }
}

function sameDay(a: Parts, b: Parts): boolean {
  return a.day === b.day && a.month === b.month && a.year === b.year
}

/** "20 December" (and the year when it isn't this one), or "Today". */
function dayText(p: Parts, now: Parts | null, lang: Lang): string {
  if (now && sameDay(p, now)) return messages[lang].today
  return `${p.day} ${p.month}${now && now.year !== p.year ? ` ${p.year}` : ''}`
}

export interface TimeOptions { month?: 'long' | 'short'; now?: number }

/** Cairo time, with the date: "20 December, 23:25"; "Today, 10:20" when `now` is the same Cairo day. Empty for a bad date. */
export function cairoTime(iso: string, lang: Lang, o: TimeOptions = {}): string {
  const ms = Date.parse(iso)
  if (Number.isNaN(ms)) return ''
  const month = o.month ?? 'long'
  const p = parts(ms, lang, month)
  return `${dayText(p, o.now === undefined ? null : parts(o.now, lang, month), lang)}${COMMA[lang]} ${p.time}`
}

/** "20 December, 23:00 – 23:25 Cairo time": the day once when both ends are on it. */
export function cairoWindow(from: string, to: string, lang: Lang, now?: number): string {
  const a = Date.parse(from)
  const b = Date.parse(to)
  if (Number.isNaN(a) || Number.isNaN(b)) return ''
  const end = sameDay(parts(a, lang, 'long'), parts(b, lang, 'long')) ? parts(b, lang, 'long').time : cairoTime(to, lang, { now })
  return translate(lang, 'window', { from: cairoTime(from, lang, { now }), to: end })
}

/** "4 Dec 2026", from a Cairo day (YYYY-MM-DD). */
export function dayLabel(day: string, lang: Lang): string {
  const ms = Date.parse(`${day}T12:00:00Z`)
  if (Number.isNaN(ms)) return day
  const p = parts(ms, lang, 'short')
  return `${p.day} ${p.month} ${p.year}`
}

/** The Cairo month an instant falls in: a key to group by ("2026-12") and its name ("December 2026"). */
export function cairoMonth(iso: string, lang: Lang): { key: string; title: string } | null {
  const ms = Date.parse(iso)
  if (Number.isNaN(ms)) return null
  const key = new Intl.DateTimeFormat('en-CA', { timeZone: CAIRO, year: 'numeric', month: '2-digit' }).format(new Date(ms))
  const p = parts(ms, lang, 'long')
  return { key, title: `${p.month} ${p.year}` }
}

type Unit = 'second' | 'minute' | 'hour' | 'day'
/** Egyptian Arabic counts: one, two (the dual), 3–10 (the plural), then the singular again. */
const AR_UNITS: Record<Unit, [string, string, string]> = {
  second: ['ثانية', 'ثانيتين', 'ثواني'], minute: ['دقيقة', 'دقيقتين', 'دقايق'], hour: ['ساعة', 'ساعتين', 'ساعات'], day: ['يوم', 'يومين', 'أيام'],
}
const EN_SHORT: Record<Unit, string> = { second: 's', minute: 'min', hour: 'h', day: 'd' }

export function arCount(n: number, forms: readonly [string, string, string]): string {
  if (n === 1) return forms[0]
  if (n === 2) return forms[1]
  return n >= 3 && n <= 10 ? `${n} ${forms[2]}` : `${n} ${forms[0]}`
}

function count(n: number, unit: Unit, lang: Lang, long: boolean): string {
  if (lang === 'ar') return arCount(n, AR_UNITS[unit])
  return long ? `${n} ${unit}${n === 1 ? '' : 's'}` : `${n} ${EN_SHORT[unit]}`
}

/** "1 day", "90 days" / "يومين", "9 أيام", "90 يوم". */
export function dayCount(n: number, lang: Lang): string {
  return count(n, 'day', lang, true)
}

/** "8 minutes ago" / "من 8 دقايق". A time that hasn't come yet (a clock a little off) reads "just now". */
export function ago(iso: string, lang: Lang, now = Date.now()): string {
  const ms = Date.parse(iso)
  if (Number.isNaN(ms)) return ''
  const s = Math.floor((now - ms) / 1000)
  if (s < 10) return messages[lang].justNow
  const [n, unit]: [number, Unit] = s < 60 ? [s, 'second'] : s < 3600 ? [Math.floor(s / 60), 'minute'] : s < 86_400 ? [Math.floor(s / 3600), 'hour'] : [Math.floor(s / 86_400), 'day']
  return lang === 'ar' ? `من ${count(n, unit, lang, true)}` : `${count(n, unit, lang, true)} ago`
}

/**
 * How long something took, to the minute: "52 min", "1 h 12 min", "2 d 3 h" (`long`: "52 minutes",
 * "1 hour 12 minutes"); in Arabic "52 دقيقة", "ساعة و12 دقيقة".
 */
export function duration(ms: number, lang: Lang, long = false): string {
  const minutes = Math.round(ms / 60_000)
  if (!(minutes >= 1)) return messages[lang].lessThanMinute
  const d = Math.floor(minutes / 1440)
  const h = Math.floor((minutes % 1440) / 60)
  const m = minutes % 60
  // two units at most: nobody needs the minutes of something that took days
  const shown: [number, Unit][] = (d ? [[d, 'day'], [h, 'hour']] : [[h, 'hour'], [m, 'minute']]) as [number, Unit][]
  return shown.filter(([n]) => n > 0).map(([n, u]) => count(n, u, lang, long)).join(lang === 'ar' ? ' و' : ' ')
}

/** "99.97", cut (never rounded up to 100) and always with a dot. */
export function percent(share: number | null): string {
  return share === null ? '–' : (Math.floor(share * 10000) / 100).toFixed(2)
}

/** "2 incidents, 1 maintenance" / "عطلين وصيانة". */
export function tally(incidents: number, maintenance: number, lang: Lang): string {
  const out: string[] = []
  if (lang === 'ar') {
    if (incidents) out.push(incidents === 1 ? 'عطل واحد' : arCount(incidents, ['عطل', 'عطلين', 'أعطال']))
    if (maintenance) out.push(maintenance === 1 ? (incidents ? 'صيانة' : 'صيانة واحدة') : arCount(maintenance, ['صيانة', 'صيانتين', 'صيانات']))
    return out.join(' و')
  }
  if (incidents) out.push(`${incidents} incident${incidents === 1 ? '' : 's'}`)
  if (maintenance) out.push(`${maintenance} maintenance`)
  return out.join(', ')
}

/** "Web app, API" / "التطبيق، الـ API". */
export function list(items: string[], lang: Lang): string {
  return items.join(lang === 'ar' ? '، ' : ', ')
}
