# Couriers

Courier connectors and the seller's courier accounts, shipment booking (one or many), labels, tracking (webhooks and
polling), settlements, delivery updates to customers, the review request after delivery, delivery rescue, the courier
scorecard by area and the courier suggestion, returns and exchanges.

**Phase:** Growth  ·  **Table prefix:** `couriers_`

**The returns queue (W9).** `GET /v1/returns` rows name the order, the customer and the courier (never the phone); filters
`status` (one, or `open`), `kind`, `reason`, `courier` (the one on the order), and `counts` per filter value under the other
filters (`ReturnQueue`). Pickups load in one query for the page. `GET /v1/couriers/rescues` rows carry the parcel's `courier`.

## The courier contract (#113, #202)

`Application\Contracts\CourierProvider`: `key`, `name`, `capabilities()` (`CourierCapability`: `labels`, `bulk_labels`,
`polling`, `reschedule`, `address_update`, `return_pickup`, `settlements`), `credentialRules()`, `verifyAccount`,
`book`/`bookReturn(ShipmentRequest, ?CourierAccount): BookedShipment`, `label`/`labels` (PDF bytes, or null when the
courier prints none), `track` (polling), `reschedule`, `updateAddress`, `settlements(from, to): list<SettlementReport>`,
`verifyWebhook(body, headers, ?secret)` and `parseWebhook(payload): list<TrackingUpdate>`. A call a courier can't do throws
`UnsupportedByCourier` (409 `courier-unsupported`); a refusal or no answer `CourierRequestFailed` (`unreachable` for a
timeout or a 5xx: 502 `courier-unavailable`). Each courier's statuses are normalised to Orders' `DeliveryStatus`:
`picked_up`, `in_transit`, `out_for_delivery`, `failed_attempt`, `delivered`, `returned` (a status that means nothing for
the parcel, e.g. "label created", comes back with a null status: kept on the history, changes nothing). Providers are
stateless (Octane); `CourierProviders` lists the enabled ones.

**The fake courier** (`Infrastructure\Providers\FakeCourier`, key `fake`) books instantly (`FAKE…` tracking numbers,
`https://courier.example/track/<n>`) and takes webhooks shaped like a real courier's:

```
POST /webhooks/couriers/fake
X-Fake-Courier-Signature: sha256=<hex HMAC-SHA256 of the raw body with COURIERS_FAKE_SECRET>
{"events": [{"id": "evt-1", "tracking_number": "FAKE…", "status": "OUT_FOR_DELIVERY", "at": "2026-12-17T10:00:00Z"}]}
```

Statuses: `PICKED_UP`, `IN_TRANSIT`, `AT_HUB`, `OUT_FOR_DELIVERY`, `DELIVERY_FAILED`, `CUSTOMER_UNREACHABLE`, `DELIVERED`,
`REFUSED` and `RETURNED_TO_SENDER` (both returned). On with `COURIERS_FAKE_ENABLED` (default: everywhere but production);
the installation-wide webhook above needs `COURIERS_FAKE_SECRET`, an account's own webhook (below) its own secret. As an
account it has every capability but `labels` (Trik prints its own): `api_key` `invalid-key` fails the account check, a key
starting with `fail` makes every call fail like a courier that is down; return pickups are `FAKR…`. Tests script it with
`FakeCourier::script()` (what polling answers), `scriptSettlement()` and read `calls()` (reschedules, addresses). For
tests, local work and the System Lab.

**Bosta** (`Infrastructure\Providers\BostaCourier`, key `bosta`), **untested against the live API**: written against
Bosta's public API documentation (v2) and exercised only with HTTP fakes. Off unless `COURIERS_BOSTA_ENABLED` (and never in
a System Lab workspace). Credentials `api_key` (+ optional `business_location_id`), sent as `Authorization`. Booking
`POST /deliveries?apiVersion=1` (type 10, COD in pounds; return pickups type 25), labels `GET /deliveries/mass-awb`
(base64 PDF), polling `GET /deliveries/business/{tn}`, reschedule and address `PATCH /deliveries/business/{tn}`; webhooks
carry the `Authorization` value the seller sets in Bosta's dashboard (the account's webhook secret, constant-time compare);
states 21 picked up, 24/30 in transit, 41 out for delivery, 45 delivered, 46/60 returned, 47 failed attempt. No settlement
API: the seller imports Bosta's sheet. Before a pilot uses it, test it with a Bosta sandbox account.

Shopify needs no connector here: its fulfilment status (`shipment_status` / `displayStatus`) becomes the order's delivery
status in the Commerce mapper, and the same updates follow.

## Courier accounts (#202)

Behind the `couriers` flag (`none` in production). `GET/POST /v1/couriers/accounts`, `PATCH/DELETE …/{account}`
(`couriers.accounts.view` / `.manage`): the seller's own account with each courier (`couriers_accounts`, one active per
courier, one default). Credentials and the webhook secret are encrypted at rest (`EncryptedColumns`); the credentials are
checked with the courier when entered (422 `invalid-credentials`, 502 `courier-unavailable`), never shown again; the
webhook secret (40 random characters) is shown once, when connecting or rotating. Disconnecting wipes both, stops polling
and the account's webhook URL. A credential no key reads: 409 `secret-unreadable` in the API, 401 on its webhook, the job
fails once. Audited `couriers.account_connected` / `_updated` / `_disconnected`.

## Shipments and tracking

- `POST /v1/orders/{id}/shipment {provider?, account_id?, override_reason?}` (Idempotency-Key,
  `couriers.shipments.create`: owners and admins) books the shipment of a confirmed (or ready-to-ship) order; one per
  order (200 with the existing one). Without the `couriers` flag, `provider` is required (the installation's fake
  courier). With it: the account asked for, or the account of the courier asked for, or the suggested courier (#204),
  else the default account. The courier's name, tracking number and link go on the order; the governorate, area and cash
  to collect are kept on the shipment (the scorecard reads them), and a courier label is stored when the courier returns
  one (`COURIERS_DISK`).
- **Booking never holds a transaction open on the courier:** the shipment is claimed first (`booking_state: booking`, a
  placeholder tracking number `pending-<id>`, committed), the courier is called (Bosta: a 10 s timeout), and its answer is
  recorded in a second transaction (`booked` with the tracking number; or `failed` with `booking_error`, the account's
  `last_error`). The claim's `booking_key` goes with the booking (`ShipmentRequest::$idempotencyKey`; Bosta gets an
  `Idempotency-Key` header, the fake courier gives the same tracking number for the same key) and is kept across retries
  on the same account: booking a failed shipment again, or taking over a claim whose process died (older than two
  minutes), can't book the parcel twice. A claim in flight answers 409 `shipment-booking`. Only `booked` shipments have
  labels, tracking, polling, reschedules, settlements and a place in the scorecard; the API shows `tracking_number: null`
  until then. If two bookings on different accounts both succeed (only possible after a stale takeover), the first one
  recorded stands and the timeline gets `shipment_booked_twice` so the seller can cancel the other with the courier.
- **Bulk handoff** (#195): `POST /v1/couriers/handoffs {order_ids (≤ 100), account_id?}` → 202; one `BookHandoffOrder` job
  per order books it like the single endpoint (its own suggestion when no account is given), and the handoff keeps each
  result (`booked`, `existing`, `failed` with the problem code); `GET /v1/couriers/handoffs/{id}`.
- **Labels** (#195): `GET /v1/orders/{id}/shipment/label` and `POST /v1/couriers/labels {order_ids}` (one PDF). The
  courier's own label when it prints them (stored once fetched), else Trik's (`Infrastructure\Labels\LabelPdf`: a
  hand-written PDF, 100 × 150 mm, Code 128 barcode of the tracking number, order number, cash to collect, pieces, phone,
  governorate; Latin text only, as PDF base fonts carry no Arabic). `?format=html` / `format: html`: a printable page with
  the full Arabic address (`LabelPage`, a strict CSP). A courier's label is checked by its bytes: anything that doesn't
  start with `%PDF-` (an HTML error page, a script) is never served nor stored: 502 `label-invalid` (a stored label that
  isn't a PDF is fetched again; one returned at booking is simply not kept).
- **Account webhooks:** `/webhooks/couriers/{provider}/{account}` is checked with that account's own secret; the account
  is found with `couriers_account_route(uuid)` (a `SECURITY DEFINER` function returning ids only, active accounts only,
  through the `ShardRouter`). Events are matched to shipments of that workspace only: another seller's valid signature
  can't move this seller's parcels. The installation-wide `/webhooks/couriers/{provider}` stays for the fake courier.
- The webhook (`/webhooks/couriers/{provider}`, 600 a minute) checks the signature on the raw body, finds each event's
  shipment with `couriers_shipment_by_tracking()` (a narrow `SECURITY DEFINER` function on each shard, through the
  `ShardRouter`) and queues `ApplyTrackingUpdate` in its workspace. Unknown tracking numbers are counted and dropped.
- `Shipments::track` keeps each event once (`(shipment, provider event id)`), moves the shipment's status forward, and
  hands it to `ManageOrder::recordDelivery`: the order's delivery status moves forward and the order follows (shipped,
  delivered, returned; through shipped when a confirmed order is reported delivered).
- **Polling fallback:** a booked shipment on an account whose courier can be polled gets `next_poll_at`
  (`COURIERS_POLL_MINUTES`, 120); `couriers:tick` queues `PollShipment` for up to `COURIERS_POLL_LIMIT` (2,000) due
  shipments per shard and run; the answer goes through the same `Shipments::track` (events kept once), and polling stops
  when the parcel is delivered or returned or the account is disconnected.
- `GET /v1/orders/{id}/shipment`: the delivery status, the shipment (with attempts, delivered/returned times and its
  settlement), its tracking events (newest first), the messages the customer was sent and the delivery rescues.
- `POST /v1/orders/{id}/shipment/reschedule {date}` and `…/shipment/address` (an agent or a person after fixing the
  address): through the courier interface (#196); timeline `delivery_rescheduled` / `delivery_address_sent`.

## Settlements (#202)

`couriers_settlements`, one per (courier, report reference). `POST /v1/couriers/settlements` imports the courier's sheet
(multipart `account_id`, `file`: UTF-8 CSV up to 2 MB and 5,000 lines; columns `tracking_number`, `cod_collected`,
optional `fees`, `settled_on`; Arabic and common header names are recognised; amounts like `1,250.50` are read without
floats). `POST /v1/couriers/accounts/{id}/settlements/sync {from, to}` reads them from couriers with a settlements API.
Each line is matched to the account courier's shipment (`cod_collected`, `fees`, `settled_at`, `settlement_id`, set-based
`UPDATE … FROM (VALUES …)`); the rest are listed as `unmatched`. The report keeps the sheet's totals. Once per reference
(default: the file's SHA-256): a second import answers 200 with the first. `couriers.settlements.view` (owners, admins,
read-only) / `.manage` (owners, admins). Audited `couriers.settlement_imported`.

## Delivery rescue (#196)

Off by default (`rescue.enabled`, `couriers` flag). A failed attempt (`Shipments::track` → `StartRescue` after commit) makes
one rescue per (shipment, attempt) (`couriers_rescues`); an earlier unanswered one is closed. Inside quiet hours
(`campaigns.quiet_hours` in the workspace's time zone) it waits for their end (`couriers:tick` sends it). It needs utility
consent (`opted_out`); inside the window it is a session message with three buttons (tomorrow, another day, fix the
address; payloads `trik:dr1:<choice>:<rescue id>`), outside it the seller's utility `rescue.template_name` ({{1}} name,
{{2}} order number, three quick-reply buttons in that order), else `window_closed`. Only the order's own customer's
answers count:
- a day (tomorrow, or one of the next `rescue.days` (1–3) days after "another day", Western digits) → the courier's
  `reschedule`; the customer is told the day; `rescheduled`;
- "fix the address" → `awaiting_address` (the request's message id is kept, `address_prompt_id`); the customer's next text
  or location (found by the `MessagesLogged` listener below) is normalised (`AddressNormaliser`); good enough →
  `ManageOrder::captureAddress` and the courier's `updateAddress`; `address_updated`. With two rescues waiting for the
  same customer's address (two parcels), a reply that quotes one's message (the rescue's question or its request for the
  address; WhatsApp's `context`, read with `MessageHistory::quotedMessageId`) goes to that one, any other reply to the
  newest;
- an unclear address or a courier that refuses or is down → `needs_agent`: timeline `delivery_rescue_needs_agent` and
  `delivery_rescue.needs_agent` on `inbox:{workspace}`.
Unanswered after `COURIERS_RESCUE_ANSWER_HOURS` (12): `expired`. Delivered or returned closes it.
A failed attempt counts once: the same attempt reported again under another event id (a webhook and a poll, a
redelivery) neither raises `attempts` nor sends a second rescue; a new attempt follows another status, or comes six hours
or more after the last failed one. Privacy requests (`CouriersPersonalData`, export key `couriers`: `rescues` and
`returns`, found by the customer's phone): a rescue's phone and the address the customer typed are exported, and erased on
redaction (an open rescue is closed); a return's reason (the customer's words), the team's decision note and its photos
are exported (the photos as a count) and erased on redaction: the photo files are deleted from `COURIERS_DISK`
(`Returns::deletePhotos`, after the row is cleared), the return itself stays without the phone (kind, status, items,
refund: the seller's books). Returns keep the order's phone (`customer_phone`, filled from the order for older rows) so
they are found after the order was anonymised. Return photos are still on `COURIERS_DISK`; moving them to the Media
module's storage (#578) is separate.

**In-transaction listener (documented exception):** `WhatsApp\MessagesLogged` → `Rescues::routeAddressReplies` runs in
the webhook batch's transaction, set-based: one Generational flag read per workspace (`couriers.rescue-awaiting`, no
query on a hit; bumped after commit when a rescue starts or stops waiting), and one indexed query only when the workspace
has a rescue waiting for an address; matching messages queue `HandleRescueAddress` after commit. Stop words are skipped.

## Scorecard and suggestion (#203, #204)

`CourierScorecard` (an Application reader, for Analytics too): per courier × governorate (or area, or courier only) over
the deliveries booked in a period: shipments, delivered, refused (returned without delivery), delivery and refusal rates,
average days to deliver and attempts, average settlement delay (delivery → settlement), cash collected and fees; one
query on the shipments (`couriers_shipments_scorecard` index) and one for the money. Days are the shop's (its time zone);
`cod_collected` and `fees` are what was settled in the shop's currency, and `other_currencies` lists the rest, each apart. `GET /v1/couriers/scorecard?from&to&governorate&group&provider`
(`couriers.scorecard.view`: owners, admins, supervisors, read-only; at most a year).

`Suggestions::forOrder`: among the seller's connected couriers, the one that did best for the order's area, else its
governorate, else overall, with at least `COURIERS_SUGGEST_MIN_SHIPMENTS` (20) finished deliveries in
`COURIERS_SUGGEST_WINDOW_DAYS` (180), ranked by `ScoreCard::score` (delivery rate, less a little per day to deliver and per
day of settlement delay); else the default account (`basis: default`). It is kept (`couriers_suggestions`) until the
seller books: booking on another courier is an override, with its reason (`override_reason`), on the timeline
(`courier_suggestion_overridden`) and in the audit log; `meta.suggestions` on the scorecard gives the override rate.
`GET /v1/orders/{id}/courier-suggestion`.

**Gulf zones (#296):** a Gulf order address keeps its region code under `governorate` (`KW-HA`, `SA-01`…), so shipments,
the scorecard (`?governorate=KW-HA`, validated: an Egyptian governorate or, with `gulf`, a Gulf region) and the
suggestion (area, then region, then overall) route Gulf parcels by region and area like Egyptian ones. Labels print the
region's name (English on the PDF, Arabic on the page) and the cash to collect with the currency's own decimals (three
for KWD, BHD, OMR). The delivery rescue reads the customer's new address in their country (`CustomerAddressReader`).

## Returns and exchanges (#197)

`couriers_returns` (one open per order): `POST /v1/orders/{id}/returns` (`couriers.returns.request`: agents too; a
delivered order only) with the kind, reason code, note, items (default the whole order; each one of the order's, at most
its quantity) and up to five photos (JPEG, PNG or WebP by their bytes, `COURIERS_RETURN_PHOTO_MAX_KB`, on the private
`COURIERS_DISK`; `GET /v1/returns/{id}/photos/{n}`). Then (`couriers.returns.manage`: owners, admins, supervisors):
`approve`, `reject` (with a reason), `cancel`, `pickup` (a `return` shipment through the courier's `bookReturn`, tracked
like any other: picked up, then received when the courier brings it back), `receive`, `resolve` (`refunded` with the
amount up to the order's total, the method and a reference; `exchanged` with the new order; `closed`). Any other move is
409 `return-transition`. The order's status is not changed. Timeline `return_<status>`, `return.updated` on
`inbox:{workspace}`, decisions audited. `GET /v1/returns?status`, `/v1/returns/{id}`, `/v1/orders/{id}/returns`.

## Delivery updates to customers (#113)

On `OrderDeliveryChanged` (any source: a courier, Shopify, a person moving the order), for each status the seller turned
on, `SendShippingUpdate` sends one message per (order, status) (`couriers_order_messages`, unique):
- inside the 24-hour window, from the number the customer wrote to: a session message (`lang/{ar,en}/updates.php`, with
  the tracking link while the parcel is on its way);
- outside it: the seller's template for that status, which must be approved as **utility** on the number
  (`NumberTemplates::ensureSendable`); `picked_up`, `in_transit`, `out_for_delivery`, `failed_attempt` take {{1}} name,
  {{2}} order number, {{3}} tracking link (or number); `delivered` and `returned` take {{1}} and {{2}};
- otherwise skipped, and recorded with the reason: `window_closed` (no template), `no_number`, `template-not-approved`…; the timeline shows `shipping_update_sent` / `_skipped`.
  A customer who wrote STOP still gets these: they are about their own order, not a broadcast (#127). Only the review
  request checks consent (`opted_out` when utility consent is revoked).

**A cancelled order gets nothing:** a courier (or a store) reporting a delivery status on a cancelled order (e.g. delivered
after the customer cancelled) sends no update and schedules no review request; the update is recorded as skipped
(`order_cancelled`) and the timeline gets `delivery_on_cancelled_order` (`status`, `by`) for the seller to sort out. The
queued job checks again when it runs (an order cancelled after the update was queued).

Defaults: **out for delivery and delivered on**, the others off; language `ar`. Orders placed more than
`COURIERS_MAX_ORDER_AGE_DAYS` (30) ago get nothing (a store backfill must not message old customers). Sends go through
`SendMessage`, so System Lab workspaces stay behind the lab fence.

## Review request (#114)

Off by default. When on, delivery schedules one request per order `review.delay_hours` later (24 by default; 1–168);
`couriers:tick` (every five minutes, ids only per shard, then a job in each workspace) sends it if the order is still
delivered: three buttons (good, okay, bad; payloads `trik:r1:<rating>:<id>`) as a session message inside the window, or
the seller's `review.template_name` outside it ({{1}} name, {{2}} order number, then three quick-reply buttons in that
order). Utility consent is required; if Meta approved the template as marketing, marketing consent is. The first answer
from the order's own customer counts (`review_answered` on the timeline). Every answer gets the same thanks and, when set,
the `review.link` (https): no "review gating", unhappy customers are not kept from the public review page. A **bad**
answer goes to the team: `review.unhappy` on `inbox:{workspace}` (the conversation is open and unread already).

## Settings

`GET / PUT /v1/couriers/settings` (`couriers.settings.view` for agents too / `couriers.settings.manage`): `updates`
(per status `enabled`, `template_name`), `language`, `number_id`, `tracking_link` (`courier`, or `trik`: the updates link
to Trik's own `/track/<token>` while `customer_pages` is on), `review` (`enabled`, `delay_hours`, `template_name`,
`link`), `rescue` (`enabled`, `template_name`, `days`), and the read-only `providers`. Partial updates.

`GET /v1/couriers/providers` (`couriers.shipments.create`: whoever books, without needing the settings): the couriers to
book with, `[{key, name, enabled, connected}]`: `enabled` when this workspace may use it (a System Lab workspace: the fake
courier only), `connected` when the seller has an active account with it. Nothing about the accounts themselves (no
credentials, secrets or ids). Needs the `orders` flag only, like booking by courier key.

Configuration (`config/trik.php` › `couriers`): `COURIERS_BOSTA_ENABLED` (false), `COURIERS_BOSTA_BASE_URL`,
`COURIERS_POLL_MINUTES` (120), `COURIERS_POLL_LIMIT` (2,000), `COURIERS_RESCUE_ANSWER_HOURS` (12),
`COURIERS_SUGGEST_MIN_SHIPMENTS` (20), `COURIERS_SUGGEST_WINDOW_DAYS` (180), `COURIERS_DISK` (`local`),
`COURIERS_RETURN_PHOTO_MAX_KB` (5,120). `couriers:tick` (every five minutes) queues review requests, due rescues, rescue
expiries and tracking polls, ids only per shard, each job in its workspace.

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `Contracts\CourierProvider` (+ `ShipmentRequest`, `BookedShipment`, `TrackingUpdate`, `CourierAccount`, `SettlementReport`) | what every courier connector implements |
| `CourierProviders` | the enabled connectors (the lab gets the fake one only) |
| `CourierAccounts` | the seller's courier accounts |
| `Shipments` | book, labels, apply tracking, poll, reschedule, send the address, the order's shipment |
| `Handoffs`, `Settlements`, `Rescues`, `Returns` | bulk booking, settlement import, delivery rescue, returns |
| `CourierScorecard`, `Suggestions` | scorecard rows (for Analytics), the per-order suggestion |
| `CustomerUpdates` | delivery updates and review requests |

## Events

`SettledCourierFees` implements `App\Support\Profit\CourierFees`: each settled shipment's fee, in the settlement's
currency, for the true profit of its order (#220).

| Emits | Listens to |
|---|---|
| via Orders: `OrderChanged`, `OrderDeliveryChanged` (Automations' `order_out_for_delivery` and `order_delivery_failed` triggers follow) | `Orders\OrderDeliveryChanged` (updates, review scheduling) |
| real time: `review.unhappy`, `delivery_rescue.needs_agent`, `return.updated` on `inbox:{workspace}` | `WhatsApp\MessageReceived` (review and rescue answers, queued) |
| | `WhatsApp\MessagesLogged` (rescue address replies; in-transaction, set-based, see above) |
| `SettlementImported` (after an import: the matched orders; Profit recomputes their profit, #220) | |

## Not yet

- Bosta checked against its live API (a sandbox account), and more couriers (Mylerz, Aramex, J&T).
- Screens in the web app for accounts, handoff, labels, settlements, scorecard, rescue and returns (API only so far).
- Refunds through a payment gateway for returns (recorded only).

## Delivery rescues in one list (W9)

`GET /v1/couriers/rescues` (`orders.orders.view`, flag `couriers`): the open rescues by default (scheduled, sent,
waiting for the address, needing a person), or one `status`, newest first, with the order's number and customer name;
never the phone or the address words. On `couriers_rescues_queue` (partial, open statuses).

A person who gives the courier a new day or the address by hand (`POST /orders/{id}/shipment/reschedule`, `/address`) ends
the shipment's `needs_agent` rescues (`Rescues::doneByHand`: `rescheduled` or `address_updated`, reason `by_hand`); one
still waiting for the customer stays.
