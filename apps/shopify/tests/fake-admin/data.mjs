// What the API answers in the fake admin: the drawings' own shop and orders (SH3 to SH5, XX1).
const both = (en, ar) => ({ en, ar })
const egp = (n) => ({ amount: n * 100, currency: 'EGP', text: both(`EGP ${n.toLocaleString('en')}`, `${n.toLocaleString('en')} ج.م`) })
const ago = (minutes) => new Date(Date.now() - minutes * 60_000).toISOString()
const link = 'https://app.trik.test/'
const links = { app: link, needs_call: `${link}confirmations`, waiting: `${link}confirmations`, whatsapp: `${link}settings/whatsapp`, confirmation: `${link}confirmations/settings` }

const day = {
  date: '2026-12-24', timezone: 'Africa/Cairo', currency: 'EGP',
  numbers: { cod_orders: 42, confirmed: 34, confirmed_without_agent: 24, needs_call: 5, oldest_needs_call_at: ago(125), cancelled_before_shipping: 3, cancelled_amount: egp(1420) },
  needs_call: [
    ['1041', 'Mona Ahmed', 'منى أحمد', 480, 'No reply', 'مردتش'], ['1047', 'Omar Khaled', 'عمر خالد', 735, 'Not on WhatsApp', 'مش على WhatsApp'], ['1052', 'Nour Samir', 'نور سمير', 1160, 'Wants a change', 'عايزة تغيّر'],
  ].map(([n, en, ar, total, why, whyAr]) => ({ order_id: n, external_id: `9${n}`, number: `#${n}`, customer_name: both(en, ar), total: egp(total), reason: { code: 'no_reply', label: both(why, whyAr) } })),
  connection: {
    store: { status: 'connected', last_event_at: ago(4) }, automatic_confirmation: true, waiting_orders: 0, needs_call_after: 240,
    whatsapp: { status: 'connected', number: '+20 10 1234 5678', quality: 'good', disconnected_at: null },
  },
  setup: { store: true, whatsapp: true, message: true, test: true },
  last_order_at: ago(4), settings_revision: 'r1', app_url: link, links, carts: null,
}
const settings = {
  revision: 'r1', enabled: true, template: 'order_confirmation_ar', language: 'ar', remind_after: 120, needs_call_after: 240, quiet_hours: { from: '22:00', to: '09:00' }, tag_when_confirmed: true, cancel_in_store: false,
  options: { templates: [{ name: 'order_confirmation_ar', language: 'ar', label: both('Order confirmation, Arabic', 'تأكيد الطلب، عربي') }, { name: 'order_confirmation_en', language: 'en', label: both('Order confirmation, English', 'تأكيد الطلب، إنجليزي') }], remind_after: [15, 30, 60, 120, 240, 720, 1440], needs_call_after: [15, 30, 60, 120, 240, 720, 1440], quiet_hours: true },
}

/** state => the API's answers */
export const states = {
  SH3: { summary: { ...day, needs_call: [], setup: { store: true, whatsapp: false, message: false, test: false }, connection: { ...day.connection, automatic_confirmation: false, whatsapp: { status: 'none', number: null, quality: null, disconnected_at: null } } } },
  'SH3-test': { summary: { ...day, needs_call: [], setup: { store: true, whatsapp: true, message: true, test: false } } },
  SH4: { summary: day },
  'SH4-quiet': { summary: { ...day, needs_call: [], numbers: { ...day.numbers, cod_orders: 0, confirmed: 0, confirmed_without_agent: 0, needs_call: 0, oldest_needs_call_at: null, cancelled_before_shipping: 0, cancelled_amount: egp(0) } } },
  SH5: { summary: day, settings, path: '/confirmation' },
  XX1: { summary: { ...day, connection: { ...day.connection, waiting_orders: 6, whatsapp: { ...day.connection.whatsapp, status: 'disconnected', quality: null, disconnected_at: '2026-12-24T08:42:00Z' } } } },
  link: { session: { state: 'unlinked', shop: null }, link: { url: `${link}settings/stores?connect=shopify`, expires_at: new Date(Date.now() + 1_800_000).toISOString() } },
  off: { session: { state: 'off', shop: null } },
  failed: {},
}
