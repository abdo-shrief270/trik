import crypto from 'node:crypto'
import fs from 'node:fs'
import { expect } from '@playwright/test'

/**
 * Everybody but the seller: the customers with their phones, Meta, the Shopify shop, the courier and the mailbox. What they do reaches Trik as in
 * production, by a signed webhook to the address Trik gave them. What Trik told them is asked of outside.mjs.
 */
const { API_PORT, OUTSIDE_PORT, MAILBOX_PORT, SHOPIFY_CLIENT_SECRET, JOURNEY_DIR } = process.env as Record<string, string>
if (!JOURNEY_DIR || !SHOPIFY_CLIENT_SECRET) throw new Error('Run it through tests/journey/stack.sh: this test needs its copy of Trik')
const API = `http://localhost:${API_PORT}`
export const RUN = Date.now().toString(36)

const sign = (secret: string, body: string, as: 'hex' | 'base64' = 'hex') => crypto.createHmac('sha256', secret).update(body).digest(as)
const random = () => crypto.randomBytes(8).toString('hex')
async function deliver(url: string, body: string, headers: Record<string, string>) {
  const r = await fetch(url, { method: 'POST', headers: { 'content-type': 'application/json', ...headers }, body })
  expect(r.status, `Trik refused ${new URL(url).pathname}: ${await r.text()}`).toBe(200)
}

/** What a customer's phone, or the shop's admin, received. */
interface Sent { id: string; to: string; type: string; text?: { body: string }; template?: { name: string; components: { type: string; parameters: { payload?: string; text?: string }[] }[] } }
interface Template { id: string; name: string; language: string; status: string }
interface Told { messages: Sent[]; templates: Template[]; shopify: { what: string; variables: Record<string, unknown> }[]; refused: string[]; callback: { url: string } | null }
export const told = async () => await (await fetch(`http://127.0.0.1:${OUTSIDE_PORT}/told`)).json() as Told
const change = (what: object) => fetch(`http://127.0.0.1:${OUTSIDE_PORT}/told`, { method: 'PATCH', body: JSON.stringify(what) })

// ---- Meta, with the seller's app and number

const digits = String(Date.now())
export const meta = {
  app: `4440${digits}`, account: `7770${digits}`, number: `5550${digits}`, phone: `+20 100 ${digits.slice(-7, -4)} ${digits.slice(-4)}`,
  secret: crypto.randomBytes(16).toString('hex'), token: `EAAJourney${random()}`,
  /** Meta knows the number before the seller connects it. */
  hasNumber: () => change({ app: { number: meta.number, phone: meta.phone } }),
  async event(field: string, value: object) {
    const callback = (await told()).callback
    expect(callback, 'Trik told Meta where to send messages').not.toBeNull()
    const body = JSON.stringify({ object: 'whatsapp_business_account', entry: [{ id: meta.account, time: now(), changes: [{ field, value }] }] })
    await deliver(callback!.url, body, { 'x-hub-signature-256': `sha256=${sign(meta.secret, body)}` })
  },
  /** Somebody at Meta reads the template and says yes. */
  async approves(name: string) {
    const { templates } = await told()
    const t = templates.find((x) => x.name === name)!
    await change({ templates: templates.map((x) => (x.id === t.id ? { ...x, status: 'APPROVED' } : x)) })
    await meta.event('message_template_status_update', { event: 'APPROVED', message_template_id: Number(t.id), message_template_name: t.name, message_template_language: t.language, reason: 'NONE' })
  },
}
const now = () => Math.floor(Date.now() / 1000)
const messages = (value: object) => meta.event('messages', { messaging_product: 'whatsapp', metadata: { display_phone_number: meta.phone.replace(/\D/g, ''), phone_number_id: meta.number }, ...value })

// ---- a customer, with a phone

let people = 0
export class Customer {
  /** A number nobody here writes to: nothing leaves this machine. */
  readonly phone = `2010${String(10_000_000 + (Date.now() + 7919 * ++people) % 90_000_000)}`
  constructor(readonly name: string) {}
  private says = (message: object) => messages({ contacts: [{ profile: { name: this.name }, wa_id: this.phone }], messages: [{ from: this.phone, id: `wamid.IN${random()}`, timestamp: String(now()), ...message }] })
  writes = (body: string) => this.says({ type: 'text', text: { body } })
  /** Presses a button under a message; `button` is its place, from the first. */
  async taps(message: Sent, button: number, title: string) {
    const payload = message.template!.components.filter((c) => c.type === 'button')[button]!.parameters[0]!.payload
    await this.says({ type: 'button', button: { payload, text: title }, context: { from: meta.phone.replace(/\D/g, ''), id: message.id } })
  }

  /** The phone got the message, or its owner read it. */
  receipt = (message: Sent, status: 'delivered' | 'read') => messages({ statuses: [{ id: message.id, status, timestamp: String(now()), recipient_id: this.phone, pricing: { billable: true, pricing_model: 'PMP', category: 'utility' } }] })
  received = async () => (await told()).messages.filter((m) => m.to === this.phone)
  /** Waits for a message on this phone. */
  async gets(what: (m: Sent) => boolean, about: string): Promise<Sent> {
    await expect.poll(async () => (await this.received()).some(what), { message: `${this.name} gets ${about}`, timeout: 20_000 }).toBe(true)
    return (await this.received()).findLast(what)!
  }
}

// ---- the seller's shop at Shopify

let orders = Date.now() % 1_000_000
export const shop = {
  domain: `journey-${RUN}.myshopify.com`,
  /** Where Shopify sends the browser after the seller's yes, signed. */
  approval(asked: string) {
    const q = new URL(asked).searchParams
    const back: Record<string, string> = { code: random(), host: Buffer.from(`${shop.domain}/admin`).toString('base64url'), shop: shop.domain, state: q.get('state')!, timestamp: String(now()) }
    const hmac = sign(SHOPIFY_CLIENT_SECRET!, Object.keys(back).sort().map((k) => `${k}=${back[k]}`).join('&'))
    return `${q.get('redirect_uri')}?${new URLSearchParams({ ...back, hmac })}`
  },
  /** A customer buys, cash on delivery: Shopify's orders/create. Answers the order as the shop calls it. */
  async sells(to: Customer, place: { address: string; city: string; province: string; code: string }) {
    const n = ++orders
    const id = 5_000_000_000_000 + Date.now() % 1_000_000_000 * 1000 + n % 1000
    const at = new Date().toISOString()
    const [first, last] = to.name.split(' ')
    const money = (amount: string) => ({ shop_money: { amount, currency_code: 'EGP' }, presentment_money: { amount, currency_code: 'EGP' } })
    const body = JSON.stringify({
      id, admin_graphql_api_id: `gid://shopify/Order/${id}`, name: `#J${n}`, order_number: n, created_at: at, updated_at: at, processed_at: at, cancelled_at: null, closed_at: null, currency: 'EGP',
      financial_status: 'pending', fulfillment_status: null, payment_gateway_names: ['Cash on Delivery (COD)'], test: false, source_name: 'web', tags: '', note: null,
      total_price: '510.00', current_total_price: '510.00', subtotal_price: '450.00', total_discounts: '0.00', current_total_discounts: '0.00', total_tax: '0.00', total_shipping_price_set: money('60.00'),
      customer: { id: n, first_name: first, last_name: last, phone: null }, billing_address: { name: to.name, phone: null },
      shipping_address: { name: to.name, first_name: first, last_name: last, phone: `0${to.phone.slice(2)}`, address1: place.address, address2: null, city: place.city, province: place.province, province_code: place.code, country: 'Egypt', country_code: 'EG', zip: null },
      line_items: [{ id: id + 1, title: 'فستان صيفي', variant_title: null, sku: 'DRS-01', quantity: 1, current_quantity: 1, price: '450.00' }], shipping_lines: [{ title: 'Standard', price: '60.00' }], fulfillments: [], refunds: [],
    })
    await deliver(`${API}/webhooks/shopify`, body, {
      'x-shopify-topic': 'orders/create', 'x-shopify-shop-domain': shop.domain, 'x-shopify-webhook-id': crypto.randomUUID(), 'x-shopify-event-id': crypto.randomUUID(), 'x-shopify-api-version': '2026-10', 'x-shopify-triggered-at': at,
      'x-shopify-hmac-sha256': sign(SHOPIFY_CLIENT_SECRET!, body, 'base64'),
    })
    return { number: `J${n}`, gid: `gid://shopify/Order/${id}` }
  },
}

// ---- the courier: its account's address and secret are what Trik showed the seller

export const courier = {
  key: `journey-${random()}`, url: '', secret: '',
  async reports(parcel: string, status: 'PICKED_UP' | 'OUT_FOR_DELIVERY' | 'DELIVERED') {
    const body = JSON.stringify({ events: [{ id: `evt-${random()}`, tracking_number: parcel, status, at: new Date().toISOString() }] })
    await deliver(courier.url, body, { 'x-fake-courier-signature': `sha256=${sign(courier.secret, body)}` })
  },
}

// ---- the seller's mailbox

/** The link of an email that came for this address. */
export async function linkInMail(to: string, link: RegExp): Promise<string> {
  let found: string | undefined
  await expect.poll(async () => {
    const list = await (await fetch(`http://127.0.0.1:${MAILBOX_PORT}/api/v1/search?query=${encodeURIComponent(`to:${to}`)}`)).json() as { messages: { ID: string }[] }
    for (const { ID } of list.messages) {
      const mail = await (await fetch(`http://127.0.0.1:${MAILBOX_PORT}/api/v1/message/${ID}`)).json() as { Text: string }
      found ??= link.exec(mail.Text)?.[0]
    }
    return !!found
  }, { message: `an email for ${to} with its link`, timeout: 30_000 }).toBe(true)
  return found!
}

// ---- behind the screen

/** The errors the API, the workers and the scheduler wrote, without their stack traces. */
export function errorsInTheLog(): string[] {
  const file = `${JOURNEY_DIR}/storage/logs/laravel.log`
  return fs.existsSync(file) ? fs.readFileSync(file, 'utf8').split('\n').filter((l) => /^\[[^\]]+\] \w+\.(ERROR|CRITICAL|ALERT|EMERGENCY):/.test(l)).map((l) => l.slice(0, 400)) : []
}

// ---- the words on the screen, by their key: a better wording doesn't break the journey

const LOCALES = Object.fromEntries((['ar', 'en'] as const).map((l) => [l, JSON.parse(fs.readFileSync(new URL(`../../i18n/locales/${l}.json`, import.meta.url), 'utf8')) as object]))
export const words = (lang: 'ar' | 'en') => (key: string, values: Record<string, string> = {}): string => {
  const text = key.split('.').reduce<unknown>((o, k) => (o as Record<string, unknown> | undefined)?.[k], LOCALES[lang])
  if (typeof text !== 'string') throw new Error(`No words for ${key} in ${lang}.json`)
  return text.replace(/\{(\w+)\}/g, (all, k: string) => values[k] ?? all)
}
