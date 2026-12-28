# Orders

The order card, lifecycle states, order edits from chat, returns and exchanges.

**Phase:** Launch  ·  **Table prefix:** `orders_`  ·  **Feature flag:** `FEATURE_ORDERS`

## One way in

Every order enters through `RecordOrder::handle(OrderInput)`, whatever the source: Shopify (#332),
EasyOrders (#117) or created in chat. It is **idempotent per (source, external id)**: a redelivered or
updated store webhook updates the order instead of duplicating it.

On an update from a store:
- items, totals, courier and tracking follow the store;
- the status only moves forward, so a late webhook never moves a shipped order back;
- an address an agent fixed is kept, and so are items a person changed, until the store has them;
- what the customer paid through Trik (`amount_paid`) and the discount they got for it (`paid_discount`) stay off the cash to
  collect, whatever the store says it is.

Money is in minor units (piastres). `cod_amount` is what the courier collects: the total of a cash-on-delivery order less
what was paid. Items added to a prepaid order are collected on delivery.
The customer is resolved to a contact by phone, so the order shows on that customer's conversation.

## Lifecycle

`new → confirming → awaiting_deposit → confirmed → ready_to_ship → shipped → delivered → returned`, and
`cancelled` from anything before shipping (`Domain\OrderStatus`). Confirming is idempotent. Confirming
an order whose address is flagged answers `409 address-needs-fix`.

## The order card in chat (#105)

`GET /v1/inbox/conversations/{id}/orders` returns the customer's latest orders, each with:
- items, totals, the address (raw + structured + one Arabic line), courier and tracking;
- `next_action`, for the order bar: `fix_address`, `confirm` or `resend_deposit_link`.

Changes are pushed as `order.updated` on `inbox:{workspace}`.

## Address fix (#344)

`PATCH /v1/orders/{id}` with `address_needs_fix: true` flags an order (and `?needs_address_fix=1` filters
the list). `address: {governorate, area, street, building, floor, apartment, landmark}` sets the structured
address; governorate, area and street are required. The store's original text stays in `raw`.
Governorates: `GET /v1/addresses/governorates` (the 27, ISO 3166-2:EG codes).

**Gulf addresses (#296, `gulf`):** the same `governorate` (or `region`, its country-neutral name) takes a Gulf region
code (`SA-01`, `AE-DU`, `KW-HA`, `QA-DA`, `BH-13`, `OM-MA`; `GET /v1/addresses/regions`), with an optional `country`
that must match it. A Gulf address is shown and stored with `country`, `region` and the code under `governorate` too
(the board's `?governorate=`, reports and segments take Gulf codes); an Egyptian one is unchanged (no `country`: EG).
When an order is recorded or its address fixed without a country, the customer's phone decides: a Gulf number (with
`gulf`) stores the address in that country and scores it against its places (`AddressCountries`, in `AddressScore`).
Stored addresses from before need no backfill: no `country` reads as Egypt.
The workspace's country (a typed local number's calling code, the store's country for the address) is read once per
workspace for the request or job (Addresses' `WorkspaceCountries`), not once per recorded order: a bulk drain of N
orders reads the `workspaces` row once instead of N to 2N times (`RecordOrderSettingsReadsTest`).

Every new order's address is read and scored (#110, `AddressScore`, the Addresses normaliser): `address.confidence`
(0–100) and `address.check` (reasons in Arabic and English, the matched district, a `suggestion` with the parsed
fields). The parse is only a suggestion: the order keeps what the store sent until a person (or the customer in
chat, #108) fixes it. Scored again when the store changes the address, and when an agent fixes it. Under the
threshold (`ADDRESS_LOW_CONFIDENCE`, 60), `next_action` is `fix_address`; an address a person fixed is trusted.
Redaction clears the check.

**Branches (#291, `branches`):** an order goes to the branch serving its address (`branch_id`: a district match, then the
governorate or region, then the workspace's fallback branch) when it is recorded, and again whenever its address
changes (the store's update, an agent's fix, the customer's reply in chat). An address no branch serves and no fallback
catches **clears** the branch: the order never stays with the branch of its old address. Each move is on the timeline
entry of the change (`address_fixed`, `address_captured`, or the store's `updated` / `status_changed`) as
`data.branch: {from, to}`. With `branches` off, an address change leaves `branch_id` as it is.

## Create an order from chat (#112)

`GET /v1/inbox/conversations/{id}/order-draft` gives the form's starting point: the customer's name and phone from the
contact, and their last address worth reusing (`address_source`: `fixed` when it was captured in chat or fixed by a
person, `previous_order` when the normaliser was confident in it). `POST /v1/inbox/conversations/{id}/orders`
(Idempotency-Key) creates the order through `RecordOrder` (`ChatOrders`): name and address default to the draft
(`meta.prefilled`), the order carries `conversation_id` (also on the `created` timeline entry), shows on the order card and
is pushed as `order.updated`. A COD order's customer is asked to confirm it, with the summary, when the confirmation
engine is on. Without an address the order asks for a fix and "ask for the address" (#108) works on it.

The app's form uses Selling's `OrderForm` (`…/order-form`: real products, server prices, stock, a deposit) and enters here through
`ChatOrders::create()` with `ChatOrderTerms`: created in `awaiting_deposit` when a deposit is asked for with it, the `checks` it starts
with (`sold_without_stock`), and what the agent decided (`discount_typed`, `shipping_typed`, `sold_without_stock`) on the timeline after
`created`. `stock_accepted_at`: a person sold it knowing that its stock is short, so the customer's yes is enough (#199).

## Edit an order in chat (#111)

The customer taps Change on the confirmation template and picks what to change (Confirmation module):
- **the address** → the address capture (#108); once read, the customer is asked to confirm with it. No approval.
- **items or something else** → `orders_change_requests` (`OrderChangeRequests`): `collecting` until the customer writes
  what they want, then `pending` for a person (needs a call, `change_requested`). One open request per order.

`GET /v1/orders/{id}/change-requests` lists them; the open one is on the order (`change_request`). A person decides:
- `POST …/change-requests/{request}/approve` (Idempotency-Key): `items` (or the request's `proposed` items), optional
  `shipping` and `discount`, `notify` (default true, then `inbox.conversations.reply` is needed too). The items are replaced
  and the totals computed again (`ManageOrder::editItems`, timeline `items_changed` with before and after), only before the
  order ships (409 `order-not-editable`). `OrderChangeDecided` then tells the customer (Confirmation).
- `POST …/reject` with an optional `reason`: nothing is sent, the agent explains in the chat.

Items a person changed (`items_edited_at`) are kept, with their totals, when the store updates the order later: they win
until the store has them (`items_synced_at`), written there by Commerce (`itemsEdit()`, `itemsSynced()`) or by hand. What
the store had meanwhile is kept in `items_base`. `Domain\OrderLines` says when two lists are the same goods. A request left open is cancelled when the
order ships or closes. The customer's words are in privacy exports and cleared on redaction.

## Delivery status (#113)

`delivery_status` (`Domain\DeliveryStatus`): `picked_up`, `in_transit`, `out_for_delivery`, `failed_attempt`,
`delivered`, `returned`, on the order as `delivery.status` / `delivery.status_at`. It only moves forward (out for delivery
and a failed attempt may alternate). Set by a courier's tracking (`ManageOrder::recordDelivery`, which moves the order to
shipped / delivered / returned too), by the store's fulfilment (`OrderInput::$deliveryStatus`, Shopify), or derived when a
person or a store moves the order to shipped (picked up), delivered or returned. Each change publishes
`OrderDeliveryChanged` (not for an order that arrives already delivered: a backfill), which sends the customer's updates
(Couriers module).

## Cancellation reasons (#142)

Cancelling (`POST /orders/{id}/cancel`, or the board's bulk cancel) takes an optional `reason_code`
(`Domain\CancelReason`): `unreachable`, `wrong_address`, `changed_mind`, `duplicate`, `fake`, `out_of_stock`, `price`
or `other`, next to the free-text `reason`. The confirmation engine records `customer_cancelled` when the customer taps
Cancel on WhatsApp. The code is kept in the timeline's `status_changed` event, and the confirmation report groups by it.

## The confirmation board (#107)

`GET /v1/orders/board?stage=` returns one column, paged, plus the counts of all five columns under the same
filters (one grouped query).
- Columns: `new`, `awaiting_customer`, `needs_call`, `confirmed`, `cancelled`. The `stage` column is
  **generated by PostgreSQL** from status + `needs_call_at`, so it can't drift. It's indexed per workspace,
  and `BoardStage::of()` mirrors it in PHP (a test checks both for every combination).
- Each order carries `waiting_seconds` (the ageing timer: since placed, or since it needed a call) and
  `owner_id` (`PATCH /orders/{id}` with `owner_id`).
- Filters: `owner=me|unassigned|{id}`, `governorate` and `risk` (both several, comma-separated), `min_total`/`max_total`, `min_risk` (risk score, #115),
  `placed_from`/`placed_to`.
- Open columns show the longest-waiting first.
- `needs_call` is set by the confirmation engine when nobody replies or the customer asks for a change, and
  cleared when the order is confirmed or cancelled.
- Bulk confirm / cancel / remind: `POST /v1/confirmation/bulk` (Confirmation module), audited.

## Holds, deposits and checks (WP19)

Set by Confirmation's power-ups, through `ManageOrder` (each on the timeline): `hold` / `releaseHold` (`held_at`,
`hold_reason`; a held order can't be confirmed: 409 `order-on-hold`), `requireDeposit` / `depositPaid` /
`depositWaived` (`deposit_status`, `deposit_due`, `deposit_paid` in piastres; confirming with a deposit still requested
is 409 `deposit-required`), `addChecks` (`checks`: `duplicate`, `invalid_number`, `not_on_whatsapp`), `setRiskAction`
(`risk_action`) and `addItem` (an accepted add-on). `acceptStock` / `stock_accepted_at`: a person
sold it knowing its stock is short (#199). `DuplicateOrders::find` lists the same phone's other open orders
within a window. The order's API shape carries `hold`, `deposit`, `checks` and `risk_action` for the board's chips.

## Segments and merges (WP27)

`CustomerSegmentConditions` gives Contacts' dynamic segments their order-history conditions (count and value with
cancelled orders left out, last order, a product bought or not by SKU or title, governorate), each in a set form and a
per-row form. `OrdersMergeStep` moves a merged customer's orders (and the folded conversation's) and back on undo.

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `RecordOrder` + `OrderInput` / `OrderItemInput` | the intake for every source (idempotent) |
| `ManageOrder` | confirm / cancel / move status, fix or flag the address, note, owner, needs-a-call, change items, record delivery, set tracking (all on the timeline) |
| `ChatOrders` | the draft and the creation of an order from a conversation (#112); a line may carry an `external_id` (the chat checkout's catalogue reference, #214, never taken from the inbox form) |
| `OrderReader::receipt()`, `recentIdsForContact()` | an order's money and priced lines for receipts and re-order (Selling, #217, #218) |
| `OrderChangeRequests` | customers' change requests: open, collect their words, approve (apply) or reject (#111) |
| `OrderPresenter` | API shape; `forContact()` for the order card; `byId()` |
| `DuplicateOrders` | the same phone's other open orders within a window (#198) |
| `OrderReader::contactsLastOrderedBetween()` | customers whose last order falls in a range (Automations' "no order for N days", on `orders_orders_contact_idx`); `OrderSnapshot` now carries `deliveredAt` (a return without delivery is a refusal) |

## Events

| Emits | Listens to |
|---|---|
| `OrderChanged` (created, updated, status_changed, address_fixed), after commit | `OrderChanged` (cancels an open change request when the order ships or closes) |
| `OrderChanged` carries `part` (`items`, `payment`) when a store or a courier must hear of an `updated` | — |
| `OrderItemsSynced` (the store has the changed items) | — |
| `OrderDeliveryChanged` (#113) | — |
| `OrderChangeDecided` (#111: approved or rejected, notify) | — |
| real time: `change_request.updated` on `inbox:{workspace}` | — |
| `OrderConfirmed` → `order.confirmed.v1` (through the outbox once #29 lands) | — |
| real time: `order.updated` on `inbox:{workspace}` | — |

## HTTP API (`/v1/orders`, signed in, `X-Workspace-Id`)

| Method | Path | Permission |
|---|---|---|
| GET | `/orders?status=&contact_id=&needs_address_fix=1&phone=&governorate=&payment=&courier=&source=&placed=&placed_from=&placed_to=&profit=&q=` | `orders.orders.view` (`profit`: also `profit.finance.read`) |
| GET | `/orders/counts` (the same filters) | `orders.orders.view` |
| GET / POST | `/order-views?kind=orders\|board` (own and shared), PATCH `/order-views/{id}` (its author), DELETE (its author; a shared one also owners and admins) | `orders.orders.view` |
| GET / POST | `/orders/exports` (Idempotency-Key), GET `/orders/exports/{id}/download` (flag `order_exports`) | `orders.orders.export` |
| POST | `/orders` (create from chat, Idempotency-Key required) | `orders.orders.create` |
| GET / PATCH | `/orders/{id}` | `orders.orders.view` / `orders.orders.update` |
| POST | `/orders/{id}/confirm`, `/orders/{id}/cancel` | `orders.orders.confirm` |
| GET | `/orders/{id}/timeline` | `orders.orders.view` |
| GET / POST | `/orders/{id}/address-request` (ask the customer for the address in chat, Confirmation module) | `orders.orders.view` / `orders.orders.update` |
| GET | `/orders/{id}/change-requests` | `orders.orders.view` |
| POST | `/orders/{id}/change-requests/{request}/approve` (Idempotency-Key), `/reject` | `orders.orders.update` (+ `inbox.conversations.reply` to notify) |
| GET / POST | `/orders/{id}/shipment` (Couriers module) | `orders.orders.view` / `couriers.shipments.create` |
| GET / POST | `/inbox/conversations/{id}/order-draft`, `/inbox/conversations/{id}/orders` (Idempotency-Key) | `orders.orders.create` |

Agents have all but the export (owners and admins).

## The list, its counts and exports (W3, W5)

- **Filters** (`OrderListFilters`): payment (`deposit`: asked or paid; a waived one is plain `cod`), courier (any script), source, governorate, whole
  days in the workspace's time zone, profit sign, and `q`: number, tracking number, customer name, or phone prefix for
  people who see phones. Keyset pages on `(placed_at, id)`.
- **Governorate** (`OrderRegions`, the list, its counts, the board and both exports alike): the codes on the address (`C`, `GZ`; `SA-01` where `gulf` is on), up to 30, comma-separated, and `none` for the
  orders whose address names no region Trik knows (a store's free text nobody has read yet): they are in no city, so they have a value of their own. `orders_orders_governorate_idx` can't
  serve it under row-level security (`->>` is not leakproof); the list walks the newest orders until the page is full: 5 ms for a common city, about 50 ms at 100,000 orders for one nobody ordered from.
- **`placed=today|yesterday|last_7_days`** (`PlacedWithin`; the list, the counts, the board and both exports) instead of two dates: a saved view asks for "today", not for the day it was saved on.
- **Saved views** (`orders_saved_views`, `/order-views`): the list's (`kind=orders`) or the board's (`kind=board`), own or shared with the team by the rules of Workspaces' `TeamViews`. Their filters are
  the query itself, checked by the same rules; no search, phone or customer. `usable: false`: a profit or risk filter this person may not use.
- **Bulk actions take order ids, never filters** (`confirmation/bulk`, `couriers/handoffs`, `couriers/labels`): what is ticked is what is touched.
- **Net profit** comes from the Profit module through `App\Support\Profit\OrderProfits` (Profit depends on Orders, so
  Orders asks through the contract); absent for people who may not see it, null until computed.
- **Counts** (`OrderCounts`): every facet under all the other filters, from one grouped query, cached 10 seconds.
- **Exports** (`OrderExports`, table `orders_exports`): the contacts export's rules: built in the queue in id order, 5 a day
  (429 `export-limit`), kept 72 hours (`orders:expire-exports`, hourly), formulas quoted, audited, a sign-in link by email.
  The requester's permissions are checked again when the file is built, and whoever downloads it must be allowed to see what
  it holds (phones in clear, profit): 403 `export-not-visible`. The filters (they may hold a name or a phone) are emptied
  once the file is built, and an erasure or redaction deletes every export of the workspace at once. A failed, killed or
  lost build leaves no file (`BuildOrderExport::failed`), and the hourly command also deletes the files of deleted workspaces.
- **Board**: `risk=high|medium|low` (several, comma-separated; an order without a score is in none) relative to the seller's limit (`App\Support\Risk\RiskThreshold`; `medium` is the 20
  points under it), and each row's `ladder` (Confirmation, through `App\Support\Orders\ConfirmationLadders`).
- **Measured** at 100,000 orders in the workspace: the list and most filters 3–7 ms, `profit=loss` 45 ms, a name search
  14 ms, the counts about 135 ms uncached (one request computes, the others wait: `App\Support\Cache\BriefAnswer`).
- **No undo of a confirmation.** Confirming at once queues the store's write-back, writes `order.confirmed.v1` to the outbox,
  sends the seller's webhooks and the customer's thanks, may send a prepaid offer or an upsell, starts automations, and
  counts the order in the plan's usage. Within 60 seconds nothing guarantees that none of these has left, so there is no
  undo; it would need every one of them held back for the minute first.

Events: `OrderNeedsCall` and `OrderDepositPaid` (after commit; Notifications listens).

## Not yet

- Agents proposing a change on the customer's behalf (today the customer starts it; the agent can edit through approve).

**Phone search (#91):** `?phone=` on the orders list takes a number or its start as typed (local, `+20`, `0020`,
Arabic-Indic or Persian digits) and matches the start of `customer_phone` (`orders_orders_phone_idx`,
`varchar_pattern_ops`; the customer history's `customer_phone = ?` uses it too). Fewer than 4 digits: 422.

## Tracking steps and the shop's chat (C1), the command bar's orders (M5)

- The tracking page (`GET /v1/track/{token}`; limits as the payment page's, see Payments) adds `steps` (placed, confirmed, shipped, out for delivery, delivered,
  each with its time or null; the courier's steps are the first time each delivery status was recorded on the order's
  timeline; a cancelled or returned order ends with that step, after the ones it reached) and `whatsapp_url` (wa.me to the workspace's first
  connected number, never a test number, the order number as the message).
- `Application\OrderSearch` finds orders for the command bar: number (exact, `orders_orders_number_idx`, built
  concurrently), phone prefix for people who see phones, or the customers found.

Tracking answers where `couriers` or `developer_api` is on (`OrderTracking::available`), and says `remaining_on_delivery`:
what is left to pay the courier (0 once delivered, returned or cancelled). `OrderTracking::pageUrl($orderId)` is the page's
address for a message (`FRONTEND_URL/track/<token>`), null while `customer_pages` is off: Couriers (`tracking_link`) and
Automations (`{{order.tracking_page}}`) then use the courier's.

`GET /v1/orders/by-ids?ids=a,b` (`orders.orders.view`): up to 100 orders in one request (courier labels), in the order asked
for; ids that aren't this workspace's are in `meta.missing`. The board's bare `placed_from` / `placed_to` dates are whole
days of the shop's time zone, as in the list; a date with a time is that moment (`BoardFilters`, also in its export).
