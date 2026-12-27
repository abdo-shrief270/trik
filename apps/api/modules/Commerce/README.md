# Commerce

Store connectors: **Shopify** (#332, #116), **EasyOrders** (#117), **WooCommerce** (#118), **Google Sheets** (#120) and a
**custom store** through Trik's store API with signed outbound webhooks (#121). Salla and Zid later, the same shape.
Orders from a store enter Trik through `Orders\Application\RecordOrder` (idempotent per source + external id).

**Phase:** Launch → Growth  ·  **Table prefix:** `commerce_`  ·  **Feature flag:** `commerce` (`FEATURE_COMMERCE`, default `none`),
plus one flag per new connector: `commerce_woocommerce`, `commerce_sheets`, `commerce_custom` (`FEATURE_COMMERCE_*`,
`none` in production and `all` elsewhere). A store whose connector flag is off answers 404 on its developer routes and its
store API keys.

## Tables

| Table | |
|---|---|
| `commerce_stores` | A connected shop: domain, encrypted offline token, granted scopes, status, backfill progress. One **active** connection per shop across all workspaces (partial unique index), so a shop's webhooks route to exactly one place. |
| `commerce_webhook_events` | Raw deliveries, unique per (store, `X-Shopify-Webhook-Id`): a retried delivery is stored once and processed once. Processed ones are pruned after 30 days. |
| `commerce_order_writes` | What Trik last told a store about an order (address, items, payment), as a fingerprint: no note twice, no address changed in the store overwritten. |
| `commerce_order_versions` | The store's last applied `updated_at` per order. A late, replayed or out-of-order payload (or the backfill, reading orders webhooks have since updated) is **stale** and dropped instead of rolling the order back. |

| `commerce_products`, `commerce_customers`, `commerce_carts` | The store's catalogue, customers and abandoned carts (Shopify, WooCommerce, the store API, the WooCommerce plugin), unique per (store, external id) and versioned by `updated_at`. Customers and carts are personal data: exported and erased with the customer (`CommercePersonalData`). |
| `commerce_product_pictures` | A thumbnail per product (#112): what it was made of (a hash), `ready` or `failed` until `retry_at`, at most 64 KB. |
| `commerce_api_keys` | Store API keys: SHA-256 hash only (the key is shown once), scopes, `last_used_at`, an expiry for the replaced key (24 hours after a rotation), `revoked_at`. |
| `commerce_webhook_endpoints`, `commerce_webhook_deliveries` | Outbound webhooks: https endpoint, encrypted `whsec_` secret, events; one row per delivery with attempts, next try, last answer (code and 1 KB of body), kept 30 days. |
| `commerce_sheet_rows` | Google Sheets: which row holds which order, and the status Trik last wrote there (the conflict rule needs it). |

`commerce_stores` also has `config` (per-connector settings: the WooCommerce URL and encrypted keys, the spreadsheet and its
column map), `last_sync_at` and the last error (`last_error`, a stable code the screens explain, with `last_error_at`).

`commerce_store_route(platform, shop)` is a narrow `SECURITY DEFINER` lookup (workspace and store ids, active stores only) for
webhooks and installs, which run before any workspace is active.

## Shopify

**Connecting** (OAuth authorization code grant, offline token, non-embedded app):

1. The web app calls `POST /v1/commerce/shopify/install {shop}` (`commerce.stores.manage`) and sends the browser to the returned
   `authorize_url`. Trik remembers (workspace, user, shop, the hash of the browser's nonce) under a random single-use state for
   10 minutes; the answer sets the consent cookie (see "Consent bound to the browser").
2. Shopify redirects to `GET /webhooks/shopify/oauth/callback`. Refused unless Shopify's HMAC, the shop (`*.myshopify.com` only:
   the client secret is sent to that host), the age, the state (single use, same shop), the browser's cookie and the member's
   permission all check out.
   The code becomes a token (stored with Laravel's `encrypted` cast), the store becomes active, and the backfill is queued.
3. The browser lands on `{FRONTEND_URL}/settings/stores?shopify=connected&store=<id>` or `?shopify_error=<code>`.

A seller arriving from Shopify (install link, App Store, admin) hits the app URL `GET /webhooks/shopify/app`, which checks the
query's HMAC and age (10 minutes) with the app's secrets (current and previous; never the System Lab secret, which signs lab
webhooks only). When Shopify adds a session token (`id_token`, an HS256 JWT signed with the client secret), it is verified in
full (`Domain\Shopify\SessionToken`): the signature (current or previous secret), `aud` = our client id, `exp` / `nbf` with 10
seconds of leeway, and `dest` = `https://<shop>` and `iss` = `https://<shop>/admin` for exactly the shop in the query. Any
mismatch goes back to the web app with `?shopify_error=invalid-signature | expired | shop-mismatch | invalid-shop`. A shop
whose store is **active** (`commerce_store_route` finds only active stores) goes to
`{FRONTEND_URL}/settings/stores?shopify=open&shop=<shop>&notice=shopify-opened`: no token, workspace or session is handed over,
the web app still needs the member's own sign-in (the `notice` is for its banner). An uninstalled or disconnected store goes
through OAuth again, like a new install. Otherwise Shopify
wants OAuth at once, before any Trik screen: the app URL starts it **bound to this browser only and to no workspace**. The
callback then keeps the token as a **pending install** (encrypted with the app key, in the durable cache, 30 minutes,
`commerce.shopify.claim_ttl_seconds`), sets the claim cookie and sends the browser to
`{FRONTEND_URL}/settings/stores?connect=shopify&shop=<shop>&claim=1`. Nothing is connected until a member signs in **in that
browser**, picks the workspace and either claims it (`POST /v1/commerce/shopify/claim {shop}`, `commerce.stores.manage`, single
use) or presses Connect (step 1: Shopify approves the granted scopes at once). Without that browser's cookie there is nothing to
claim (404 `install-not-found`), so an install can never attach itself to a workspace nobody in that browser chose. A pending
install that is never claimed just expires; the app stays installed in Shopify and its webhooks are ignored (`not-connected`).

**Several apps** (`Application\Shopify\ShopifyApps`): the primary one above (`SHOPIFY_CLIENT_ID`), and the embedded ones
(`SHOPIFY_EMBEDDED_APPS`, `client_id:secret[:previous_secret]`): one per pilot shop, because a custom-distribution app installs on one shop, and
later the App Store's. A store remembers whose token it holds (`app_client_id`, null: the primary). Webhooks are accepted from any of them; an
`app/uninstalled` of an app the store no longer uses is ignored (`other-app`).

**Tokens** (`ShopifyTokens`): offline tokens live an hour, with a refresh token (90 days, replaced each time). Every job asks `for($store)`, which
renews one about to end. One token request at a time per shop, connecting included (a lock), and what comes back is written only over the token it
replaces, so an uninstall or a new connection meanwhile wins. Only a refused **refresh token** (`invalid_grant`) means the app was removed: a 401 on
an expiring token renews it first, and a 401 for a token replaced meanwhile is tried again with the new one. A 403 (our address isn't in the app's
network policy, a missing scope, a token without an expiry from a new app) or a wrong secret of ours never disconnects a store: it is
`store-error` in its health until the next call that works. `RenewShopifyToken` (from `commerce:sweep`) keeps a quiet store alive. A store from before has a token without an expiry and keeps it until its page is opened in Shopify.

**Inside the Shopify admin** (flag `store_pages`; the pages: `apps/shopify`; Shopify's rules and the owner's steps:
`docs/integrations/shopify-pages.md`):

| | |
|---|---|
| `GET /shopify-page/{page?}` (`/` and `/confirmation` of `embed.trik.chat`) | The document, only for an address Shopify signed in the last 10 minutes. `frame-ancestors` names that shop and `admin.shopify.com`; every other answer of the API keeps `X-Frame-Options: DENY`. 404 on any other host |
| `GET /v1/shopify-page/session` | `linked`, `unlinked` or `off`; for a store connected before, token exchange instead of a new approval |
| `POST /v1/shopify-page/link`, `POST /v1/commerce/shopify/link` (a member), `POST /v1/shopify-page/link/finish` | Linking a shop no workspace has, from both sides (`ShopifyLink`): an address for a new tab, a member's yes and six digits, the digits typed back by the same Shopify user. The address alone links nothing |
| `/v1/store-pages/*` | The StorePages module, with `Application\StorePages\ShopifyCaller`: a staff ID token reads and writes, a checkout token only gets the thank-you link |

`ShopifyVisitor` checks Shopify's token in full on every request (signature, audience, shop, issuer, time) and looks the store up again, so an
uninstall or a disconnect ends its use at once. Who may press what: every person the shop lets open the app (Shopify's
staff permissions; Trik has no roles for them), and only what the pages have: `pages:read` and `pages:write`. A member who links a shop from inside
Shopify needs the permissions behind those (`PagePermissions`), as for a key with these scopes. A stolen ID token works
for a minute, for that shop, within the store pages' limits. `PublishShopifyButton` writes the theme button's address to a metafield only the
app can write (`trik.chat_url`, from `Channels\Application\ShopChatAddress`).

**Webhooks** (`POST /webhooks/shopify`, topic in `X-Shopify-Topic`): HMAC-verified against the app secret (and the previous one
while rotating), routed by `X-Shopify-Shop-Domain`, stored, answered at once; `ProcessStoreWebhooks` drains them per workspace on
the queue (one transaction per delivery, SKIP LOCKED, retried with backoff, parked after 5 attempts; `commerce:sweep` wakes
stranded ones every minute).

| Topic | What happens |
|---|---|
| `orders/create`, `orders/updated`, `orders/cancelled` | Mapped (`ShopifyOrderMapper`) and imported (`ImportStoreOrder`): `recorded`, `stale`, or `skipped:no-phone` / `skipped:no-items` |
| `fulfillments/create`, `fulfillments/update` | The order is re-read through GraphQL (`RefreshShopifyOrder`, one per order while queued) for status and tracking |
| `app/uninstalled` | Store `uninstalled`, token dropped. So does a 401 from Shopify on a token without an expiry, or on the renewal of one that expires |

**Mapping rules:** phone from the shipping address, then billing, customer, order; paid / authorized / refunded is prepaid, anything
else cash on delivery; cancelled → `cancelled`, fulfilled → `shipped`, otherwise the status is Trik's; the fulfilments' shipment
status (furthest along) is the order's delivery status (#113: in transit, out for delivery, attempted → failed attempt, delivered),
which sends the customer's delivery updates; current quantities (lines
edited to 0 dropped); the province code is the governorate (Shopify's Egyptian codes are the ISO 3166-2:EG suffixes Trik uses),
city → area, address1 → street, the full text in `raw`.

**Backfill:** `BackfillShopifyOrders` starts a GraphQL bulk operation over the last 90 days (60 unless Shopify granted
`read_all_orders`: it serves no older orders), `PollShopifyBackfill` waits for it, `ImportShopifyBackfill` streams the JSONL and
imports order by order (line items are separate lines; an item arriving after its order was flushed sends that order to a
refresh). Old orders never get a confirmation message: the engine skips orders placed more than
`CONFIRMATION_MAX_ORDER_AGE_HOURS` (48) ago.

**GraphQL Admin API only** (`ShopifyAdminClient`), with cost-based limiting (`CostThrottle`): each shop's bucket from the last
`throttleStatus` is kept in the cache; a call that wouldn't fit waits up to 2 s, longer waits (and `THROTTLED` answers) release the
job for the right number of seconds.

### Setting up the app (once)

1. Create the app in the Shopify Dev Dashboard; custom distribution for pilots, the App Store later.
2. Deploy `shopify/shopify.app.toml` with the Shopify CLI (URLs, scopes, webhook subscriptions), after setting `client_id` and the
   API host.
3. Request access to **protected customer data** (name, phone, address) in the Partner Dashboard: without it Shopify returns those
   fields empty and every order is skipped as `no-phone`. Request `read_all_orders` for 90-day backfills.
4. Assign the app to a network policy (IP allowlist) in the Dev Dashboard: Shopify requires one since November 2026.
5. Set `SHOPIFY_CLIENT_ID`, `SHOPIFY_CLIENT_SECRET` (and `SHOPIFY_PREVIOUS_CLIENT_SECRET` while rotating), then turn the
   `commerce` feature on for pilot workspaces.

## Public API (Application layer)

| Class | Purpose |
|---|---|
| `ImportStoreOrder` | Versioned, locked import of a mapped store order into Orders |
| `Shopify\ShopifyOrderMapper` | Webhook (REST JSON) or GraphQL order → `OrderInput` |
| `Shopify\ShopifyInstall` | OAuth start / finish (bound to the browser), installs started in Shopify and their claim, app launch verification |
| `Consent\BrowserBinding` | The consent cookies (issue, read, compare, clear) |
| `Catalog\ProductCatalog` | `search()` the active products, `find(ids)` them in the asked order (WhatsApp product cards, #66), `collection()`, `alternatives()` (in stock, #219), `bySkus()` (re-order and stock checks), `stockOf()` / `priceOf()` / `variant()`. Built-in and store products alike (`source`, `store_id` null for built-in) |
| `Catalog\OrderStockCheck` (`App\Support\Commerce\OrderStock`) | whether an order's goods are there (#199). A store's number counts its own orders: such an order is short only below zero, by a number from after it was placed, and only when no later order that still waits for its yes takes the missing pieces (the last orders go without, not all of them). A chat checkout holds what it took. Any other order needs its quantity, from the built-in stock or a store's number not older than `COMMERCE_STOCK_FRESH_HOURS` (24). Everything unclear (no SKU, two products with it, not tracked, sold without stock on purpose) is not short |
| `Catalog\BuiltInCatalog` | The built-in catalogue (#119): create, update, delete, `changeStock()`, and `take()` / `giveBack()` stock (locked, all or nothing) for chat checkouts, `takeWhatIsThere()` for the order form |
| `Catalog\ProductPictures` | Small pictures of products, fetched by Trik (#112) |
| `Catalog\Collections` | Collections of up to 30 products (#213) |
| `Catalog\CheckoutLinks` | A pre-filled checkout link to the connected store (Shopify cart permalink, WooCommerce add-to-cart) for a chat cart (#214) |
| `StorePages\ConnectedStores`, `StorePages\StoreKeyCaller` | the calling store of the store pages API: its connection, its own orders (`OrderScope`), the switches Trik writes back with, its carts; and who a store key speaks for |
| `AbandonedCarts` | open carts with a phone, by last update (on `commerce_carts_open_idx`), for Automations' abandoned-cart trigger; `isOpen()`, `find()` |

## Permissions

| Permission | |
|---|---|
| `commerce.stores.view` | See connected stores and their import status |
| `commerce.stores.manage` | Connect, disconnect and re-import stores |
| `commerce.catalog.view` | See the catalogue (built-in and synced products, stock, collections) |
| `commerce.catalog.manage` | Add, edit and remove built-in products, their stock, and collections |

Owners and admins have all; agents have `commerce.catalog.view` (to send products) and nothing else here; read-only has the
two `.view` permissions.

## Built-in catalogue (#119, #213; flag `chat_commerce`)

For sellers without an online store, and next to the products synced from stores: `commerce_products` rows with
`source: builtin` and no store (`store_id` null, `external_id` = the product's id); store products keep `source: store`
and their (store, external id) versioning, and stay read-only in Trik (409 `product-synced`: change them in the store).

- **Fields:** title, description, status (`active`, `draft`, `archived`; deleted ones are kept for the orders and carts
  that name them, with their SKU freed), SKU (unique among the live built-in products), price and currency (minor units),
  stock (null: not tracked, never out of stock), weight in grams (the shipping calculator), an https `image_url` and/or a
  `media_id` from the Media library (an image of the workspace, not infected), an https page `url`.
- **Variants** (up to 50, in the same `variants` jsonb as synced products: `external_id`, title, SKU, price (null: the
  product's), stock). A product with variants keeps each variant's stock, and its own `stock` is their sum.
- **Stock** changes with the product's row locked (`SELECT … FOR UPDATE`): `POST /catalog/products/{product}/stock` sets
  or adjusts it (never below zero); a chat checkout takes it all or nothing (products locked in id order) and a cancelled
  order gives it back (Selling).
- **Collections** (`commerce_collections`, `commerce_collection_products`): a unique name and up to 30 products (built-in
  or synced) in order; at most 200 per workspace.
- **Endpoints:** `GET/POST /catalog/products`, `GET/PATCH/DELETE /catalog/products/{product}`,
  `POST /catalog/products/{product}/stock`, `GET/POST /catalog/collections`, `PATCH/DELETE /catalog/collections/{collection}`,
  `GET /catalog/pictures?ids=`.
- **Pictures** (#112, `Catalog\ProductPictures`): the app's pages load nothing from a shop's site (its Content-Security-Policy), so
  Trik fetches a product's picture once, on the queue (`FetchProductPictures`), draws a 168 pixel thumbnail of it and answers with
  data URIs, 20 products a request. **No address is ever taken from a request**: only what a store gave with its product, or a
  built-in product's own clean file (a link typed for a built-in product isn't fetched). `SafeUrl` checks and pins every hop (two
  redirects at most), `ResponseLimit` cuts at 10 MB, the bytes say what it is (JPEG, PNG, WebP, GIF; never SVG), the size in pixels is
  read before decoding (16 million at most), a JPEG's passes are counted (100 at most) and only a PNG's own picture is decoded: decoding
  can't be interrupted, and a small file can be made to take an hour or gigabytes. A phone's photo is turned the way it was taken: its EXIF number is read by hand in the first 20 segments (no `exif` extension), and the
  thumbnail is turned, not the photo. The queue is the one of customers' messages, so one job
  at a time fetches pictures in the whole system, for 15 seconds; a site that doesn't answer isn't asked again for 10 minutes (its pictures
  for an hour), and a picture that took its worker down counts as failed. Kept in `commerce_product_pictures` (RLS, gone with the product), again when
  the store's address changes or after 30 days; a failure is remembered for 6 hours; 120 new ones a minute per workspace
  (`commerce.pictures`). Lab workspaces never fetch. Needs PHP's `gd` (in the image); without it every picture is a parcel.
  Writes refuse fields they don't take (422). Behind `chat_commerce` (404 where off), not `commerce`: a seller with no store
  connected uses it.

## Events

| Emits | Listens to |
|---|---|
| (through `RecordOrder`: `OrderChanged`) | — |

## Privacy webhooks (#333)

`POST /webhooks/shopify/compliance` takes Shopify's mandatory `customers/data_request`, `customers/redact` and `shop/redact`.
Verified like any webhook (401 otherwise), then **every workspace that ever held the shop** (`commerce_store_history()`, any
status: the data outlives an uninstall) gets a privacy request in the Compliance module, which exports or redacts across
modules (see its README). `shop/redact` is skipped where the store is active again (reinstalled within Shopify's 48 hours).
Unknown shops are acknowledged with 200, as Shopify's review tests the endpoint with made-up shops.

## Write-back (#116, #344)

When something happens to a Shopify order **in Trik** (an agent, the confirmation engine), `WriteBackListener` queues
`WriteBackShopifyOrder`, which reads the order's state when it runs (a burst collapses into one write):

| In Trik | In Shopify | Setting (`PATCH /v1/commerce/stores/{store}`) |
|---|---|---|
| Confirmed | tag `trik-confirmed` (and `trik-cancelled` removed) | `tag_orders`, default on |
| Cancelled | tag `trik-cancelled` (and `trik-confirmed` removed) | `tag_orders`, default on |
| Cancelled | `orderCancel`: restocked, no refund, customer not emailed, staff note "Cancelled in Trik"; skipped if Shopify already cancelled it | `cancel_in_store`, **default off** |
| Address fixed | the shipping address, keeping Shopify's name, phone and postcode (`orderUpdate` replaces the whole address), unless it was changed in Shopify since | `write_address`, default on |
| Items, delivery fee or discount changed (#111: an approved change request, an accepted add-on) | one order edit (`orderEditBegin` … `orderEditCommit`), removed items restocked, customer not emailed; needs `write_order_edits` | `write_items`, default on |
| A deposit or an online payment | a payment on the order (`orderCreateManualPayment`), or a line in its note and the tag `trik-deposit-paid` (below) | `write_payment`, default on |

Each write, or Shopify's refusal, lands on the order timeline (`store_updated` with `what`, `store_update_failed` with `reason`). Throttling and outages
retry; a revoked token marks the store uninstalled. **No loops:** `OrderChanged` carries an `origin`; changes Trik applied
from a store (`RecordOrder`) have it set and are never written back, so Shopify's own `orders/updated` echo stops there.

### What was agreed: items, address, money (#111, #116, #191)

The rules are the same for every store (`Application\WriteBack`):

- **Once.** Writes about one order take turns (a lock per order, `TellsStore`), and each reads the store's order first. A
  retry after an answer that got lost finds the change made; a payment the store already counts, whoever entered it, isn't
  recorded again.
- **Never over somebody's change.** Orders keeps the lines the store had when the items were changed (`items_base`); if the
  store's order isn't those any more, nothing is written (`changed-in-store`). An address is compared with the text the
  order came with, or with what Trik wrote before (`StoreAddressGuard`, `commerce_order_writes`: fingerprints only).
- **Exactly the agreed goods.** A new line must be one variant for certain: the SKU **and** the size (or, without an SKU, the
  title and the size). Otherwise `product-not-found`, and a person does it. Something the shop doesn't sell at all goes in
  as a custom item (Shopify only).
- **Exactly the agreed total.** Shopify's calculated order is compared before the commit; what it counts over the agreed
  total comes off as one line discount with its reason, anything else is `total-differs` and is not committed. WooCommerce
  gets each line's share of the total; orders with fees or taxes are left to a person.
- **Visible.** `changed-in-store`, `total-differs`, `not-editable`, `product-not-found`, `missing-scope`, `disconnected`, `no-webhook`, and
  `no-answer` once the queue gave up (`failed()`), each with its own words on the order's timeline.
- **Followed again after.** `ManageOrder::itemsSynced` ends "Trik's items win", and older webhooks still on their way are
  refused (`supersede`). A store order that comes to match the agreed items by hand ends it too (`RecordOrder`).

| Store | Items | Address | What was paid |
|---|---|---|---|
| Shopify | an order edit | the shipping address | a payment: everything still owed on any plan, **a part only on Shopify Plus** (Shopify's rule for `amount`); else the order's note and a tag. The note also says it when a discount for paying online leaves Shopify with an amount to collect |
| WooCommerce | `PUT /orders/{id}` with `line_items` (WooCommerce adjusts the stock) | `shipping` (and `billing`, when that is where the order is delivered), and a private note | no partial payments in its API: a private note and the custom fields `trik_amount_paid`, `trik_amount_to_collect` |
| EasyOrders | its API changes only an order's status: a private note | a private note | a private note |
| Google Sheets | the row's items and total | the row's address | the payment cell: "Collect … (paid …)" |
| Custom store | webhook `order.items_changed` | webhook `order.address_fixed` | webhook `order.payment_changed`, with `amount_to_collect` |

A store whose copy keeps the full amount doesn't put it back in Trik: `RecordOrder` takes what was paid off again on every
update, and a deposit Shopify itself knows of (`partially_paid`) counts too. "Paid" from a store that says no amount means
all of it, except on an order that was paid before something was added in Trik (`store_paid`): the rest is still collected.
An order whose card the seller has yet to capture (`AUTHORIZED`) gets no payment from Trik beside it.
Written from the platforms' public docs and tested against fakes only: not tried on a live shop.

## EasyOrders (#117)

Built from EasyOrders' public API docs (https://public-api-docs.easy-orders.net). What they offer shapes it:

- **Connect:** `POST /v1/commerce/easyorders/install` returns EasyOrders' *authorized app link*
  (`app.easy-orders.net/#/install-app?…`). The seller accepts; EasyOrders creates an API key (`orders:read,orders:update`)
  and the order webhooks, and POSTs `{api_key, store_id}` to `POST /webhooks/easyorders/install/{token}`. EasyOrders signs
  nothing, so the token in that URL is the authentication: random, single use, 30 minutes, tied to the workspace and the
  member (whose permission is checked again). The key is stored encrypted. One active connection per EasyOrders store.
- **Webhooks:** `POST /webhooks/easyorders/{token}` (order created, order status changed), routed by the SHA-256 of the
  store's own token (`commerce_store_by_hook()`, active stores only). A webhook set up by hand sends EasyOrders' `secret`
  header; store it in `webhook_secret` and it is checked. **The body is never trusted:** only the order id is taken, and
  `RefreshEasyOrdersOrder` reads the order back with the store's key (EasyOrders' own integration guide does the same), checks
  it belongs to the store, and imports it (versioned, like Shopify). Deliveries are de-duplicated by body hash (EasyOrders
  sends no delivery id).
- **Mapping:** statuses (`confirmed`, `processing`/`waiting_for_pickup` → ready to ship, `in_delivery` → shipped, `delivered`,
  `canceled`, returns and refunds → returned; `pending` and payment states left to Trik); `cod` vs anything else or `paid` →
  prepaid; the discount from `cost + shipping_cost − total_cost`; the free-text `government` through `Governorate::fromName()`;
  variants as "color: أزرق · size: M".
- **Write-back** (settings `write_status`, `write_address`, `write_items`, `write_payment`, all on): confirmed / canceled
  through `PATCH /orders/:id/status`; a fixed address, changed items and what was paid as a **private order note** (the API
  can't edit orders). A note can't be read back: after a lost answer it may be there twice.
- **Limits:** EasyOrders allows 40 calls a minute per key; the client keeps each store under 35 (`EASYORDERS_CALLS_PER_MINUTE`)
  and releases the job until the next minute. 401/403 mark the store uninstalled.
- **No backfill:** the API has no way to list orders (`backfill-unsupported`). New orders arrive from the moment of install.

## Connectors

Every platform implements `Application\Connectors\Connector` (registered in `Connectors`): capabilities (orders in,
status out, products, customers, carts, backfill), `backfill()`, `writeBack()`, and `health()`. Shared parts: the
mapping into `MappedOrder` and `RecordOrder`, versioning in `commerce_order_versions` (a stale payload is dropped),
`StoreCallBudget` (per-store calls a minute), `StoreCallFailed` → `last_error`, and `StorePresenter` (capabilities, health,
counts). Shopify's behaviour is unchanged apart from what #116 adds:

- **Stock:** a variant Shopify doesn't track, or sells without stock on purpose (`inventory_policy: continue`), has no number in
  Trik (never out of stock). The webhook doesn't say what is tracked: the full sync does (`inventoryItem.tracked`), and so does
  a number that moves. WooCommerce with backorders allowed: the same.
- **Products and customers** (`products/*`, `customers/*` webhooks and `SyncShopifyProducts` after install),
  **abandoned checkouts** (`checkouts/*`) as carts, and **fulfilment**: `fulfillments/*` from Shopify set the order's
  tracking; with `write_fulfillment` (default **off**) an order shipped in Trik with a tracking number is fulfilled in
  Shopify (`fulfillmentCreate`, customer not notified). The extra scopes (`SHOPIFY_SCOPES`, `write_order_edits` among them) need the seller to approve
  Trik again; until then those calls fail as `missing-scope` and nothing else changes.

### WooCommerce (#118)

- **Connect:** `POST /v1/commerce/woocommerce/authorize` returns WooCommerce's `/wc-auth/v1/authorize` link (single-use
  token, 30 minutes, bound to the browser). WooCommerce POSTs the keys to `/webhooks/woocommerce/keys/{token}` (server to
  server: Trik keeps them encrypted, first POST wins, nothing connected yet), then sends the approving browser to
  `GET /webhooks/woocommerce/return?success=1&user_id=<token>`. The store connects there, only with the browser's
  cookie; the first return decides (a return without the cookie, or before the keys, ends the approval and drops the
  keys). Or `POST …/connect` with the URL and REST keys. The URL must be https on port 443 and resolve to public addresses only (`App\Support\Http\SafeUrl`:
  checked after DNS and on every call, redirects never followed). Keys are encrypted (`EncryptedColumns`).
- **Set-up job** (`SetUpWooCommerceStore`): checks the keys can write, saves a webhook token and secret, then registers
  webhooks for orders, customers and products at `/webhooks/woocommerce/{token}` (routed by the token's hash through
  `commerce_store_by_hook()`), and starts the 90-day backfill (`BackfillWooCommerce`, one page per run).
- **Webhooks:** `X-WC-Webhook-Signature` (base64 HMAC-SHA256 of the body with the store's secret) is checked first; the
  ping (`webhook_id=N`) answers 200; topics outside the allow-list are ignored; a delivery is stored once per
  SHA-256(topic | body) and the order is versioned by `date_modified_gmt`. Failed signatures are throttled per IP.
- **Write-back** (`write_status`, `write_address`, `write_items`, `write_payment`; the last three: "What was agreed" above): confirmed → `processing` (`WOOCOMMERCE_CONFIRMED_STATUS`), cancelled →
  `cancelled`, each with a private note. WooCommerce `completed` maps to shipped.
- **Abandoned carts:** WooCommerce's REST API has none. The WordPress plugin sends checkout carts (once a phone is typed) to
  `POST /v1/store-api/carts` with a `carts:write` key of the WooCommerce store, and marks them completed when the order is placed.
- **The WordPress plugin** (`integrations/woocommerce`, flag `store_pages`) connects the store with one button
  (`Application\WooCommerce\PluginConnect`), an authorization code with PKCE whose client is the shop's server:
  1. The plugin sends the seller to `{web}/connect/woocommerce` with its site, its own admin page to come back to, a `state` and a
     `challenge`; the verifier stays on the shop's server.
  2. `POST /v1/commerce/woocommerce/plugin/approve` (`commerce.stores.manage`) answers that page with a one-time code. The address to come back to
     must be exactly the plugin's page on the site that asked (`PluginConnect::returnsTo`).
  3. `POST /v1/commerce/woocommerce/plugin/connect` (no member; the code and its verifier are the proof) takes the code and a REST key the plugin
     made for Trik, connects the store as a pasted key does, and answers the store API key (`carts:write`, `pages:read`, `pages:write`), once.
     The member's permission and the flags are checked again. A code gets one try, 10 minutes, and only its hash is kept.

  No key is ever in an address, a page or a log. Connecting again revokes the plugin's key before. Disconnecting or deleting the plugin calls
  `DELETE /v1/store-pages/connection` (a store key only: never a platform's staff session), which revokes the key and, when the plugin had connected the
  store itself, disconnects the store (`PluginConnect::disconnect`).

### Google Sheets (#120)

- **Connect:** Google OAuth (`POST /v1/commerce/sheets/connect` → Google; `GET /webhooks/google/oauth/callback` with a
  random single-use state, 10 minutes, tied to the workspace, the member and the browser), scopes `spreadsheets` and
  `openid email` (the approving account is kept and shown as `account`), offline refresh token stored encrypted. Access
  tokens are cached per store **encrypted**, until a minute before they expire. Google's answers are capped at 5 MB. Without
  `GOOGLE_SHEETS_CLIENT_ID` / `_SECRET` connecting answers 503 `sheets-not-configured`. `GOOGLE_SHEETS_DRIVER=fake`
  (the default outside production, and in tests) uses `FakeSheetsClient` behind the `SheetsClient` interface.
- **Set-up:** `PUT /v1/commerce/stores/{store}/sheet` (spreadsheet, tab, column letters, language). Order number and
  status columns are required. An empty tab gets a header row.
- **Sync** (`commerce:sheets-sync` every minute; a store is due every `GOOGLE_SHEETS_SYNC_MINUTES`): ids-only on each
  shard's owner connection, then `SyncGoogleSheet` per store in its workspace. It appends orders created since the
  set-up (200 per run), writes changed statuses in one batch, and reads the status column back.
- **Changed later:** the items, total, payment and address cells of a row follow what was changed in Trik; a cell a person
  edited is left alone and the order's timeline says so (`commerce_sheet_rows.written_cells`: fingerprints only).
- **Conflict rule:** Trik remembers the status it last wrote in each row (`commerce_sheet_rows.written`). A cell that
  differs from it was edited by a person: that edit wins if the move is allowed (`OrderReader::statuses` and the order's
  own transitions) and Trik then moves the order; otherwise Trik keeps its status, leaves the cell, and reports
  `sheet-invalid-status` with the order numbers on the store. Cells nobody edited follow Trik.

### Custom store API (#121)

The key hashing, the idempotency store and the webhook signature are shared with the developer platform
(`App\Support\Developer\ApiKeySecret`, `App\Support\Http\KeyIdempotency`, `App\Support\Webhooks\WebhookSignature`;
modules/Developer/README.md): store keys stay `trk_live_` and store-scoped, and their behaviour is unchanged. The store
webhooks' delivery job keeps its own sending for now (`App\Support\Webhooks\WebhookSender` is the shared one).

- **Keys:** `POST /v1/commerce/custom/stores` creates a custom store; `…/stores/{store}/api-keys` creates a key
  (`trk_live_…`, shown once, SHA-256 stored) with scopes `orders:write`, `orders:read`, `products:write`,
  `customers:write`, `carts:write`, `pages:read`, `pages:write` (the last two open Trik's pages inside the store:
  modules/StorePages/README.md, `Application\StorePages`); rotate (the old key works 24 more hours) and revoke; audited. At most 10 keys per
  store; a key replaced by a rotation, in its last 24 hours, doesn't count (so rotating at the limit works), but keys
  and replaced keys together stay under 20.
- **Store API** (`/v1/store-api/*`, `AuthenticateStoreKey`): the key's store is found by its hash through the definer
  function `commerce_store_by_api_key()` (ids only), then everything runs in that workspace. Limits: 300 requests a
  minute per key, 600 per workspace, 30 failed key checks a minute per IP. Orders need `Idempotency-Key`
  (`StoreApiIdempotency`, 24 hours, per store and path; a different body with the same key is 422; the kept answers count
  against the workspace's idempotency budget, `trik.idempotency.budget`, and a push over it is 429 before it runs) and are versioned by
  `updated_at`. Products, customers and carts take batches of 100. Unknown fields are refused.
- **Outbound webhooks** (`OutboundWebhooks`, `OutboundWebhookListener`, `DeliverStoreWebhooks`): up to 5 https endpoints
  per store, events `order.created`, `order.status_changed`, `order.address_fixed`, `order.items_changed`, `order.payment_changed`, `order.delivery_changed` (never the
  echo of a change the store itself sent). Headers `Trik-Webhook-Id` (the same on retries and replays),
  `Trik-Webhook-Timestamp`, `Trik-Signature: v1=<hex HMAC-SHA256 of "<timestamp>.<body>">`. The receiver's answer is read
  up to 1 MB (a 2xx over it still counts as delivered; anything else is `response-too-large` or `http-<status>`). 10-second timeout, retries
  after 1 min, 5 min, 30 min, 2 h, 6 h, 12 h, then failed; redirects never followed; the address is checked again
  (SSRF) on every attempt. A delivery log with replay and a test ping. Deliveries are queued after commit and claimed
  with `SKIP LOCKED`, one worker at a time per endpoint (`App\Support\Webhooks\AddressTurns`); `commerce:sweep` wakes due deliveries and prunes them after 30 days.
- Guide for developers: `docs/guides/{en,ar}/custom-store-api.md`.

## Consent bound to the browser (#564 review)

Every consent flow that ends in a callback (Google Sheets sign-in, WooCommerce's approval, the Shopify install) is bound
to the browser that started it (`Application\Consent\BrowserBinding`):

| Flow | Cookie | Path | Lives | Set by | Checked by |
|---|---|---|---|---|---|
| Shopify (member) | `trik_consent_shopify` | `/webhooks/shopify/oauth` | 10 min | `POST /v1/commerce/shopify/install` | the OAuth callback |
| Shopify (started in Shopify) | `trik_consent_shopify` | `/webhooks/shopify/oauth` | 10 min | `GET /webhooks/shopify/app` | the OAuth callback |
| Shopify pending install | `trik_consent_shopify_claim` | `/v1/commerce/shopify/claim` | 30 min | the OAuth callback | `POST /v1/commerce/shopify/claim` |
| Google Sheets | `trik_consent_sheets` | `/webhooks/google/oauth` | 10 min | `POST /v1/commerce/sheets/connect` | the OAuth callback |
| WooCommerce | `trik_consent_woocommerce` | `/webhooks/woocommerce/return` | 30 min | `POST /v1/commerce/woocommerce/authorize` | WooCommerce's return |

- The cookie holds 32 random bytes (base64url); the server keeps only their SHA-256 with the state. HttpOnly, Secure,
  SameSite=Lax (sent on the provider's top-level redirect back, never on a cross-site POST), host-only on the API's host
  (so `COMMERCE_PUBLIC_URL` must be the API's own host), under the API's base path. Laravel never encrypts them
  (`EncryptCookies::except` in the service provider): the callbacks run without the cookie middleware.
- The connect calls are made by the web app with cookies (`credentials: include`), so the cookie lands in the member's
  browser; a link forwarded to someone else reaches a browser without it.
- The state is pulled (single use) before the cookie is checked: a refused callback ends the attempt. The flow's cookie is
  cleared on every outcome. A browser without the cookie gets `Http\ConsentErrorPage` (403, Arabic and English, nothing
  about the workspace); the other failures go back to the web app as before (`?shopify_error=`, `?sheets_error=`,
  `?woocommerce_error=` with `expired`, `denied`, `not-received`, `forbidden`, `store-connected-elsewhere`).
- WooCommerce delivers the keys server to server, so the binding is on its return redirect. The member who started the
  approval knows the token and has the cookie; the first return decides, and a return before the keys ends the approval,
  so they would have to hit the return in the moment between WooCommerce's POST and the owner's own browser coming back,
  without knowing when the owner clicks Approve (residual risk, accepted).
- Answers from WooCommerce sites, Google and webhook receivers go through `App\Support\Http\ResponseLimit` (5 MB, 5 MB,
  1 MB): asked uncompressed, the transfer stopped at the cap.

## Not yet

An EasyOrders backfill if they add a list endpoint;
stock levels from WooCommerce; the WordPress plugin in WordPress.org's directory (sellers download it from Trik; docs/runbooks/wordpress-plugin.md); Google's
verification of the `spreadsheets` scope (needed before sellers outside the test users can connect).
