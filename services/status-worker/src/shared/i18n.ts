/** The page's words, Arabic first (like trik.chat). Plain words for sellers: never internal names. */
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
  uptime: '{n}٪ وقت تشغيل',
  daysAgo: 'من ٩٠ يوم',
  today: 'النهارده',
  noData: 'مفيش بيانات',
  dayTip: '{day}: {uptime}',
  stale: 'آخر فحص من {when}: الفحص بيتأخر، الحالة ممكن تكون قديمة.',
  checked: 'آخر فحص {when}',
  active: 'دلوقتي',
  maintenanceTitle: 'صيانة متخطط لها',
  past: 'اللي حصل قبل كده',
  history: 'كل الأعطال',
  noIncidents: 'مفيش أعطال مسجلة.',
  affects: 'بيأثر على: {list}',
  back: '← الحالة',
  updated: 'آخر تحديث {when}',
  window: '{from} – {to} بتوقيت القاهرة',
  status: {
    investigating: 'بندوّر', identified: 'عرفنا السبب', monitoring: 'بنراقب', resolved: 'اتحل',
    scheduled: 'متجدولة', in_progress: 'شغالة', completed: 'خلصت',
  },
  noscript: 'الصفحة دي بتشتغل أحسن بالجافاسكريبت، بس الحالة فوق دايماً مظبوطة.',
  footer: 'الصفحة دي شغالة على Cloudflare، بعيد عن سيرفرات تريك، عشان تفضل شغالة حتى لو تريك واقف.',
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
  uptime: '{n}% uptime',
  daysAgo: '90 days ago',
  today: 'Today',
  noData: 'No data',
  dayTip: '{day}: {uptime}',
  stale: 'Last check {when}: checks are late, so this may be out of date.',
  checked: 'Checked {when}',
  active: 'Now',
  maintenanceTitle: 'Planned maintenance',
  past: 'Past incidents',
  history: 'All incidents',
  noIncidents: 'No incidents recorded.',
  affects: 'Affects: {list}',
  back: '← Status',
  updated: 'Updated {when}',
  window: '{from} – {to} Cairo time',
  status: {
    investigating: 'Investigating', identified: 'Identified', monitoring: 'Monitoring', resolved: 'Resolved',
    scheduled: 'Scheduled', in_progress: 'In progress', completed: 'Completed',
  },
  noscript: 'This page works best with JavaScript, but the status above is always current.',
  footer: 'This page runs on Cloudflare, away from Trik’s servers, so it keeps working even when Trik doesn’t.',
  notFound: 'There’s no such page.',
}

export const messages = { ar, en }
export type Messages = typeof ar

/** `t('overall.operational')`, with `{name}` replaced. */
export function translate(lang: Lang, key: string, params: Record<string, string | number> = {}): string {
  const value = key.split('.').reduce<unknown>((o, k) => (o && typeof o === 'object' ? (o as Record<string, unknown>)[k] : undefined), messages[lang])
  const text = typeof value === 'string' ? value : key
  return text.replace(/\{(\w+)\}/g, (_, k: string) => String(params[k] ?? `{${k}}`))
}

/** Cairo time, with the date: "4 Dec, 03:00". */
export function cairoTime(iso: string, lang: Lang): string {
  return new Intl.DateTimeFormat(lang === 'ar' ? 'ar-EG' : 'en-GB', { timeZone: 'Africa/Cairo', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }).format(new Date(iso))
}

/** "8 min ago". */
export function ago(iso: string, lang: Lang, now = Date.now()): string {
  const s = Math.round((Date.parse(iso) - now) / 1000)
  const rtf = new Intl.RelativeTimeFormat(lang === 'ar' ? 'ar-EG' : 'en', { numeric: 'auto' })
  const abs = Math.abs(s)
  if (abs < 60) return rtf.format(s, 'second')
  if (abs < 3600) return rtf.format(Math.round(s / 60), 'minute')
  if (abs < 86_400) return rtf.format(Math.round(s / 3600), 'hour')
  return rtf.format(Math.round(s / 86_400), 'day')
}
