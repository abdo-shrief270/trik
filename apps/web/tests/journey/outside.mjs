// Everybody Trik talks to, on this machine, for the journey test: Meta's Graph API with one seller's app and number, and one Shopify shop.
// They answer what the real ones answer to the calls Trik makes (apps/api/modules/WhatsApp/tests/Feature/OwnMetaAppTest.php and
// ShopifyConnectorTest.php name the sources), and remember what they were told: the test reads it as the customer's phone, or as the shop's admin.
//
//   META_GRAPH_URL leads Trik's calls to Meta here. Shopify's address is always https://<shop>.myshopify.com: HTTPS_PROXY leads every https
//   call here (CONNECT), and this answers with the run's own certificate. An address nobody plays is refused and kept in `refused`: the test
//   fails when Trik asked for one.
import crypto from 'node:crypto'
import fs from 'node:fs'
import http from 'node:http'
import tls from 'node:tls'

const SHOPS = /^[a-z0-9-]+\.myshopify\.com:443$/
/** What was said to whom; read with GET /told. */
const told = { messages: [], templates: [], shopify: [], refused: [], callback: null, app: null }
let ids = 0

const read = async (req) => { let s = ''; for await (const c of req) s += c; try { return s ? JSON.parse(s) : {} } catch { return {} } }
const answer = (res, status, body) => { res.writeHead(status, { 'content-type': 'application/json' }); res.end(JSON.stringify(body)) }
const no = (res, what) => { told.refused.push(what); answer(res, 404, { error: { code: 803, message: `Nobody plays ${what}` } }) }

/** Meta: https://developers.facebook.com/documentation/business-messaging/whatsapp */
async function meta(req, res, url) {
  const path = url.pathname.replace(/^\/v\d+\.\d+/, '')
  const [, id, edge] = path.split('/')
  const body = await read(req)
  const token = (req.headers.authorization ?? '').slice(7)
  const at = `${req.method} ${/^\d+$/.test(id) ? `:${'id'}` : id}${edge ? `/${edge}` : ''}`
  if (at === 'GET debug_token') return answer(res, 200, { data: { app_id: token.split('|')[0], is_valid: true, expires_at: 0, scopes: ['whatsapp_business_management', 'whatsapp_business_messaging'] } })
  if (at === 'GET :id/phone_numbers') return answer(res, 200, { data: [{ id: told.app?.number ?? '', display_phone_number: told.app?.phone ?? '' }] })
  if (at === 'GET :id/subscriptions') return answer(res, 200, { data: [] })
  if (at === 'POST :id/subscriptions') { told.callback = { url: body.callback_url, verify: body.verify_token }; return answer(res, 200, { success: true }) }
  if (at === 'POST :id/subscribed_apps') return answer(res, 200, { success: true })
  if (at === 'GET :id/message_templates') return answer(res, 200, { data: told.templates, paging: { cursors: {} } })
  if (at === 'POST :id/message_templates') {
    const t = { id: String(9000000 + ++ids), status: 'PENDING', ...body }
    told.templates.push(t)
    return answer(res, 200, { id: t.id, status: t.status, category: t.category })
  }
  if (at === 'POST :id/messages') {
    if (body.status === 'read') return answer(res, 200, { success: true })
    const wamid = `wamid.JOURNEY${String(++ids).padStart(6, '0')}`
    told.messages.push({ id: wamid, ...body })
    return answer(res, 200, { messaging_product: 'whatsapp', contacts: [{ input: body.to, wa_id: body.to }], messages: [{ id: wamid }] })
  }
  // the app, asked whether its secret is right; or the number, asked how it is
  if (at === 'GET :id') return answer(res, 200, { id, platform_type: 'CLOUD_API', display_phone_number: told.app?.phone ?? '', verified_name: 'Journey', quality_rating: 'GREEN', messaging_limit_tier: 'TIER_1K', throughput: { level: 'STANDARD' }, name_status: 'APPROVED', status: 'CONNECTED' })
  no(res, `Meta's ${at}`)
}

/** Shopify's Admin API: https://shopify.dev/docs/api/admin-graphql. What Trik sends is in ShopifyQueries. */
const GRAPHQL = {
  myshopifyDomain: (shop) => ({ shop: { name: 'Journey', myshopifyDomain: shop } }),
  bulkOperationRunQuery: () => ({ bulkOperationRunQuery: { bulkOperation: { id: 'gid://shopify/BulkOperation/1', status: 'CREATED' }, userErrors: [] } }),
  BulkOperation: () => ({ node: { id: 'gid://shopify/BulkOperation/1', status: 'COMPLETED', errorCode: null, objectCount: '0', url: null, partialDataUrl: null } }),
  products: () => ({ products: { pageInfo: { hasNextPage: false, endCursor: null }, nodes: [] } }),
  tagsAdd: () => ({ tagsAdd: { userErrors: [] } }),
  tagsRemove: () => ({ tagsRemove: { userErrors: [] } }),
  currentAppInstallation: () => ({ currentAppInstallation: { id: 'gid://shopify/AppInstallation/1' } }),
  metafieldsSet: () => ({ metafieldsSet: { userErrors: [] } }),
}
async function shopify(req, res) {
  const body = await read(req)
  if (req.url === '/admin/oauth/access_token') return answer(res, 200, { access_token: `journey-${crypto.randomUUID()}`, scope: 'read_orders,write_orders,write_order_edits,read_fulfillments,read_customers,read_products', expires_in: 3600, refresh_token: `journey-${crypto.randomUUID()}`, refresh_token_expires_in: 7_776_000 })
  const what = req.url.endsWith('/graphql.json') ? Object.keys(GRAPHQL).find((k) => new RegExp(`\\b${k}\\b`).test(body.query ?? '')) : null
  if (!what) return no(res, `Shopify's ${req.url} ${(body.query ?? '').slice(0, 120)}`)
  told.shopify.push({ what, variables: body.variables ?? {} })
  answer(res, 200, { data: GRAPHQL[what](req.headers.host), extensions: { cost: { throttleStatus: { maximumAvailable: 2000, currentlyAvailable: 1900, restoreRate: 100 } } } })
}

const run = process.env.JOURNEY_DIR
const shops = http.createServer((q, s) => void shopify(q, s))
const context = tls.createSecureContext({ key: fs.readFileSync(`${run}/outside.key`), cert: fs.readFileSync(`${run}/outside.pem`) })

http.createServer(async (req, res) => {
  const url = new URL(req.url, 'http://outside')
  if (url.pathname === '/up') return answer(res, 200, {})
  if (url.pathname === '/told') {
    if (req.method === 'PATCH') Object.assign(told, await read(req)) // the test says which number the seller has, and what Meta decided
    return answer(res, 200, told)
  }
  await meta(req, res, url)
}).on('connect', (req, socket) => {
  socket.on('error', () => {})
  if (!SHOPS.test(req.url)) { told.refused.push(req.url); return socket.end('HTTP/1.1 403 Forbidden\r\n\r\n') }
  socket.write('HTTP/1.1 200 OK\r\n\r\n')
  shops.emit('connection', new tls.TLSSocket(socket, { isServer: true, secureContext: context }).on('error', () => {}))
}).listen(Number(process.env.OUTSIDE_PORT), '127.0.0.1')
