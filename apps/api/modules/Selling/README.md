# Selling

Selling in chat (WP23): the conversation's cart and checkout (#214), discounts and coupons (#216), receipts (#217),
one-tap re-order (#218), stock-aware replies (#219), back-in-stock alerts (#199) and the shipping calculator (#122). The
products come from Commerce's catalogue: the built-in catalogue (#119) and the products synced from connected stores.

**Phase:** Growth  ·  **Table prefix:** `selling_`  ·  **Feature flag:** `chat_commerce` (`FEATURE_CHAT_COMMERCE`, `none` in
production, `all` elsewhere). Off: the endpoints answer 404, customers' taps on old buttons do nothing, no alert is sent.

## Tables (all on the workspace's shard, row-level security)

| Table | |
|---|---|
| `selling_settings` | One row per workspace (the defaults until saved): `receipts_enabled`, `language`, `default_weight_grams`, `back_in_stock_template` (+ language), `stock_alert_days`, `checkout_links_enabled`. |
| `selling_shipping_rates` | The seller's delivery rates: everywhere (no governorate), a governorate, or a district of it (unique per place); with `gulf` (#296), a Gulf region (`SA-01`, `KW-HA`…) or one of its places (`SA-01.olaya`) in the same columns. Base fee for `included_grams`, `per_kg_fee` per started kilogram above, free from `free_over`, `min_days`–`max_days`. |
| `selling_discounts` | Coupons (`code`, stored upper case, unique per workspace among live ones) and automatic discounts (no code): `percent` (capped by `max_discount`), `fixed`, `free_shipping`; `min_subtotal`, `usage_limit` / `used_count`, `per_customer_limit`, `starts_at` / `ends_at`, `active`, `archived_at`. |
| `selling_discount_redemptions` | One row per order that used a discount (the per-customer limit counts them; a cancelled order's row is removed and its use given back). |
| `selling_carts` | (`form_id`, `deposit_asked_at`: the order form's own row, #112, whose `items` are what was taken from the stock.) The cart of a conversation: at most one `open` per conversation (partial unique index). `items` keep the product, variant and quantity only; `address` (null: the customer's last good address), `discount_code`, `payment_method`, `note`; after checkout `order_id`, `stock_taken`, `stock_returned_at`. |
| `selling_shopper_taps` | The "Add to cart" taps already applied: workspace and inbound message id (primary key), the action, when. Ids only; a week's worth is kept (older rows are deleted as new taps come). |
| `selling_stock_alerts` | Back-in-stock requests: product (and variant), contact, `consent_source` (`customer_tap` or `agent` with `recorded_by`), `consented_at`, `expires_at`, `status` waiting → notified / cancelled / expired, `outcome`. One waiting alert per customer and product or variant. |

## How it works

- **Cart.** Lines name a product and a variant; names, prices and stock are read from the catalogue each time the cart is
  priced (`Carts::price`), so the customer always sees today's price. Pricing: subtotal of what can be sold, the coupon
  given or the best automatic discount, the delivery fee from the rates (the cart's address, else the customer's last good
  address, as a chat order uses), and `problems` (`cart-empty`, `unavailable`, `out-of-stock`, `needs-address`,
  `shipping-not-covered`, `mixed-currency`, `currency-mismatch`, a discount's reason). Adding more than is in stock is 409
  `out-of-stock` with in-stock alternatives.
- **Currency.** A cart is priced in the workspace's currency (#296: Gulf workspaces sell in SAR, AED…); delivery fees and
  discounts are in it, and so is the order. Built-in products take it by default; a product in another currency (a store
  selling in USD) makes the cart `currency-mismatch` and it can't be checked out. Money is always integer minor units.
- **Checkout** (`Checkout::checkout`, one transaction): the cart locked (`cart-checked-out` on a second try; the route
  takes an `Idempotency-Key`), priced again (409 `cart-not-ready`; for a customer's tap, 409 `cart-changed` when it no
  longer prices as the summary they confirmed), built-in stock taken with the products locked in id
  order (all or nothing, 409 `out-of-stock`), the order recorded through `Orders\Application\ChatOrders` (the chat path:
  order number, contact, board rules, risk score, confirmation engine; each line keeps `<product>[/<variant>]` as its
  `external_id`), the discount locked, checked again and its use counted (409 `discount-unavailable`), the cart closed,
  `chat_checkout` on the order's timeline. The receipt is queued after commit.
- **The order form in a chat** (#112, `OrderForm`, the app's "New order"): lines go straight from the agent to an order, no
  open cart. `GET …/order-form` says what the shop can do, `POST …/order-form/quote` prices (nothing stored, no idempotent
  answer kept: `Idempotency` is off on that route), `POST …/order-form` places. **Behind `inbox` and `orders`, not `chat_commerce`**:
  without it the catalogue and the rates stay out and lines and the fee are typed; `deposits` and `risk` add their parts.
  - *Prices are the server's.* A product's line has no price in the request (422). What was shown has a `version` (lines, prices,
    what is short, fee, discount, total, payment, deposit); placing recomputes it with the products locked and answers 409
    `order-form-changed` with the new `quote` when it differs.
  - *Fee:* the rate where one covers the place, whatever was typed; else the typed fee is required (`needs-fee`; 0 is a fee).
  - *Sold out is a warning* (`short`, with the variants that are there): `sell_without_stock` sends it. `takeWhatIsThere` takes what
    there is, never below zero, and the form's row keeps what was *taken*, so a cancelled order gives back that and no more.
    The order gets `stock_accepted_at` (the stock check at confirmation leaves it alone, #199), the check `sold_without_stock`
    (a chip on the board) and a timeline entry.
  - *One form is one order:* `form_id` is unique per workspace (`selling_carts.form_id`; the form's row is a checked-out cart, so
    cancelling, merges and privacy requests work as for a checkout). Sent again, with any key or content: the same order, `repeated`.
    A quote with the `form_id` counts what its own order took as still there, so after a lost answer the last piece isn't sold out.
  - *One message:* cash on delivery goes to the confirmation engine; with a deposit the order is created in `awaiting_deposit`, so the
    engine never starts, and `DepositFlow` asks after the commit (once per form, `deposit_asked_at`; a gateway that fails falls
    back to a transfer; if that fails too, `deposit_failed`, and the order stays). `AskFormDeposit` is queued before the order is
    committed and looks three minutes later: a server that died in between leaves no order that waits for a deposit nobody asked for.
    Paid: nothing. No receipt is sent by itself.
  - *Who decided what* is on the timeline with the member: `discount_typed`, `shipping_typed`, `sold_without_stock`.
  - Automatic discounts and coupons (`selling_discounts`) are the cart's: the form takes a typed discount only.
- **Cancelled orders** (`OrderChanged` to `cancelled`): the built-in stock of what the order still holds goes back once
  (`stock_returned_at`): the order's current lines, mapped by the checkout's reference or else by SKU (an agent's edit
  keeps the SKU), each capped by what the checkout took (#587 follow-up); the discount's use is released.
- **Checkout links.** Every product from one connected Shopify store → a cart permalink
  (`https://<shop>.myshopify.com/cart/<variant>:<qty>,…`); one WooCommerce product → `?add-to-cart=<id>&quantity=<n>`.
  Built from the platforms' public link formats, untested against live stores (`Commerce\Application\Catalog\CheckoutLinks`).
- **Customer taps** (`Listeners::messageReceived` → `HandleShopperReply` on the queue, inside the workspace). Reply ids
  `trik:s1:add:<product>[:<variant>]`, `trik:s1:notify:<product>[:<variant>]`, `trik:s1:checkout:<cart>:<version>`
  (`Domain\ShopperReply`; an "add" is applied once per inbound message, `selling_shopper_taps` written in the cart
  change's transaction, so a job retried after its answer failed adds nothing more; the version is `Carts::fingerprint()` of the summary the button came with: lines, prices,
  discount, delivery fee, total, currency and payment method). Add: one more in the conversation's cart, then the cart with "Confirm order" (a product with
  several variants first gets the list of variants in stock; out of stock gets the stock answer). Notify: a waiting alert
  with the customer's consent, confirmed in chat. Checkout: only the cart's own contact, only an open cart; without an
  address (or another problem) the cart stays open and the customer is told someone will follow up. A button from an
  older summary (an agent changed a line, a price or the coupon since) places nothing: the customer gets the cart as it
  is now with a new "Confirm order".
- **Product messages** (#213) build on WhatsApp's `MessageComposer`: with `chat_commerce` on, `product` refuses a product
  out of stock (422 `out-of-stock` with alternatives) and sends built-in products (or products without an https page, or
  `product.action: add_to_cart`) as a card with "Add to cart"; `products` takes `collection_id`, leaves out what is out of
  stock, and without a Meta catalogue sends the first 10 as a list whose rows add to the cart.
- **Product cards' pictures**: the product's own image in the seller's files (`media_id`) when it has one, else its https
  `image_url`. A stored image goes as `ButtonsMessage::headerImageFileId`: the send job waits for its virus scan,
  uploads it to the provider once per number and sends its media id; a picture that can't be sent (deleted, infected,
  scan failed) leaves the card without it rather than failing it.
- **Stock-aware replies** (#219): `StockReplies` — in stock, the product card; out of stock, the news with "Notify me" and up
  to three in-stock alternatives (same collection, then a title starting with the same word).
- **Back-in-stock alerts** (#199): `selling:stock-alerts` (every five minutes, on one server) reads each shard as the owner
  (ids only) for workspaces with a waiting alert whose product is in stock or past its date (stock asked through
`App\Support\Commerce\InStockProducts`, Commerce's `ProductStock`: Selling never reads Commerce's tables), and queues one
  `NotifyBackInStock` per workspace (unique per workspace). The waiting products are read a page at a time (`--page`,
  1,000, keyset by product id) and, between full sweeps, only the products changed since the shard's last run (two
  minutes of overlap) are asked about (`InStockProducts::inStockOn(..., changedSince)`); a full sweep runs every
  `SELLING_STOCK_ALERTS_FULL_SWEEP_MINUTES` (30), with `--full`, or when the cache has no record of the last run, and
  picks up alerts that had to wait (quiet hours, a closed window, the per-run cap). The job lapses old alerts; in quiet hours
  (`CAMPAIGNS_QUIET_HOURS`, default 22:00–09:00 in the workspace's time zone) it sends nothing; otherwise at most
  `SELLING_STOCK_ALERTS_PER_RUN` (200) alerts, least recently tried first: inside the 24-hour window the product with "Add to
  cart"; outside it the seller's approved template (`back_in_stock_template`, one body parameter: the product), else the
  alert waits for the customer to write (`outcome: window-closed`) until it lapses. Never to a blocked customer or one who
  revoked utility messages (cancelled, `opted-out`). A variant still out of stock keeps waiting and goes to the back of the
  line.
  A workspace whose job stopped at `selling.stock_alerts_per_run` with more due is carried to the next five-minute
  run (`Application\StockAlertsCarry`, ids in the cache), and a run that stopped at `--limit` workspaces doesn't move its
  shard's "last run" forward: neither waits for the next full sweep (review follow-up 2026-12-22).
- **Receipts** (#217): `Receipts::text` — the lines, discount, delivery, total, cash to collect and address, in the
  settings' language with Western digits. Sent after a chat checkout when `receipts_enabled` (a session message: outside
  the window nothing is sent and the timeline says `receipt_skipped`), or by an agent (`POST /orders/{order}/receipt`).
  A PDF receipt is not built yet.
- **Re-order** (#218): the customer's last order (or one named) mapped back to the catalogue by the checkout's reference,
  else by SKU (`ProductCatalog::bySkus`), at today's prices; what can't be sold is listed in `skipped`. `send` offers the
  cart with "Confirm order": one tap places it.
- **Stock check at confirmation** (#199): `GET /orders/{order}/stock` maps each line the same way and says whether that
  quantity is there: the same answer the customer's yes gets (`App\Support\Commerce\OrderStock`, Confirmation).

### Gulf regions (#296, `gulf`)

A rate's `governorate` may be a Gulf region code and its `district` a place of that region (`GET /v1/addresses/districts
?country=SA&region=SA-01`); a place of another region is 422. The quote (`POST /v1/selling/shipping/quote`, the cart)
takes a cart or order address in a Gulf region the same way: the place's rate, then the region's, then everywhere's;
an area is matched by its place code or any spelling of the place, within the region only. Egyptian rates and quotes are
unchanged. Without `gulf`, Gulf codes are 422.

## Endpoints (`/v1`, behind `chat_commerce`)

| Method | Path | Permission |
|---|---|---|
| GET, POST (idempotency) | `/inbox/conversations/{conversation}/order-form` (`inbox` + `orders`, not `chat_commerce`) | `orders.orders.create` (a deposit: also `payments.deposits.record`) |
| POST | `/inbox/conversations/{conversation}/order-form/quote` (the same flags; 120 a minute) | `orders.orders.create` |
| GET, PATCH, DELETE | `/inbox/conversations/{conversation}/cart` | `selling.carts.manage` |
| POST | `/inbox/conversations/{conversation}/cart/items` (idempotency) | `selling.carts.manage` |
| PATCH | `/inbox/conversations/{conversation}/cart/items/{line}` | `selling.carts.manage` |
| POST | `/inbox/conversations/{conversation}/cart/checkout` (idempotency) | `selling.carts.manage` + `orders.orders.create` |
| POST | `/inbox/conversations/{conversation}/cart/send` (idempotency) | `selling.carts.manage` + `whatsapp.messages.send` |
| POST | `/inbox/conversations/{conversation}/cart/checkout-link` (idempotency) | `selling.carts.manage` |
| GET, POST | `/inbox/conversations/{conversation}/reorder` (POST: idempotency) | `selling.carts.manage` |
| POST | `/inbox/conversations/{conversation}/stock-reply` (idempotency) | `selling.carts.manage` + `whatsapp.messages.send` |
| POST | `/inbox/conversations/{conversation}/stock-alerts` (idempotency) | `selling.carts.manage` |
| GET / PUT | `/selling/settings` | `selling.settings.view` / `.manage` |
| GET, POST / PATCH, DELETE | `/selling/discounts[/{discount}]` | `selling.settings.view` / `.manage` |
| GET, POST / PATCH, DELETE | `/selling/shipping-rates[/{rate}]` | `selling.settings.view` / `.manage` |
| POST | `/selling/shipping/quote` | `selling.carts.manage` |
| GET | `/selling/stock-alerts`, POST `/selling/stock-alerts/{alert}/cancel` | `selling.carts.manage` |
| GET | `/selling/products/{product}/availability` | `commerce.catalog.view` |
| GET / POST | `/orders/{order}/receipt` | `orders.orders.view` / `selling.carts.manage` + `whatsapp.messages.send` |
| GET | `/orders/{order}/stock` | `orders.orders.view` |

Every write refuses fields it doesn't take (422, e.g. a forged `workspace_id`, `status` or `used_count`).

## Permissions

| Permission | Who |
|---|---|
| `selling.carts.manage` | Owners, admins, supervisors, agents |
| `selling.settings.view` | Owners, admins, supervisors, read-only |
| `selling.settings.manage` | Owners, admins |

## Public API (Application layer)

| Class | Purpose |
|---|---|
| `Carts` | Open, fill and price a conversation's cart |
| `Checkout` | The cart into an order; stock and discount given back when that order is cancelled |
| `OrderForm` | The order form in a chat: start, quote, place (#112) |
| `Discounts` | Evaluate, redeem and release discounts |
| `ShippingRates` | Rates and `quote()` (district code from the area's name) |
| `StockReplies` | Availability, the stock answer, product cards and lists with "Add to cart" (used by WhatsApp's `MessageComposer`) |
| `StockAlerts` | Subscribe, cancel, `notifyDue()` |
| `Receipts`, `Reorder`, `CartMessages` | Receipts, re-order and the stock check, the cart told to the customer and checkout links |
| `SellingPersonalData` | Carts and alerts in privacy requests (export; redaction clears addresses and notes and cancels waiting alerts) |
| `SellingMergeStep` | A customer merge (#273): carts (to the target's conversation; its open cart wins, the source's is closed), alerts (a duplicate waiting one is cancelled) and coupon uses follow the customer; the undo puts them back |

## Events

| Emits | Listens to |
|---|---|
| (through `RecordOrder`: `OrderChanged`) | `WhatsApp\MessageReceived` (taps), `Orders\OrderChanged` (cancelled) |

## Not yet

- In the web app: the cart in a chat, one-tap re-order, the stock answer and sending a receipt. The catalogue
  (`/products`), discounts, delivery rates, waiting alerts and the settings have their screens.
- A PDF receipt (#217 asks for one): the message is sent; a PDF needs a renderer with Arabic shaping.
- WhatsApp Flows for a fully self-service checkout form (address entry): today a person completes an address the customer
  types in chat.
- Stock is taken for built-in products only; a store keeps its own stock (Trik reads what the store syncs).
