# Couriers

Courier connectors, shipment tracking, delivery updates to customers, the review request after delivery; later the
scorecard by area, courier suggestion and delivery rescue.

**Phase:** Growth  ·  **Table prefix:** `couriers_`

## The courier contract (#113; real couriers are #202)

`Application\Contracts\CourierProvider`: `book(ShipmentRequest): BookedShipment`, `verifyWebhook(body, headers)` and
`parseWebhook(payload): list<TrackingUpdate>`, with each courier's statuses normalised to Orders' `DeliveryStatus`:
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
`RETURNED_TO_SENDER`. On with `COURIERS_FAKE_ENABLED` (default: everywhere but production) and only with a
`COURIERS_FAKE_SECRET` for webhooks. For tests, local work and the System Lab.

Shopify needs no connector here: its fulfilment status (`shipment_status` / `displayStatus`) becomes the order's delivery
status in the Commerce mapper, and the same updates follow.

## Shipments and tracking

- `POST /v1/orders/{id}/shipment {provider}` (Idempotency-Key, `couriers.shipments.create`: owners and admins) books the
  shipment of a confirmed (or ready-to-ship) order; one per order (200 with the existing one). The courier's name,
  tracking number and link go on the order.
- The webhook (`/webhooks/couriers/{provider}`, 600 a minute) checks the signature on the raw body, finds each event's
  shipment with `couriers_shipment_by_tracking()` (a narrow `SECURITY DEFINER` function on each shard, through the
  `ShardRouter`) and queues `ApplyTrackingUpdate` in its workspace. Unknown tracking numbers are counted and dropped.
- `Shipments::track` keeps each event once (`(shipment, provider event id)`), moves the shipment's status forward, and
  hands it to `ManageOrder::recordDelivery`: the order's delivery status moves forward and the order follows (shipped,
  delivered, returned; through shipped when a confirmed order is reported delivered).
- `GET /v1/orders/{id}/shipment`: the delivery status, the shipment, its tracking events (newest first) and the messages
  the customer was sent: the order's delivery timeline.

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
(per status `enabled`, `template_name`), `language`, `number_id`, `review` (`enabled`, `delay_hours`, `template_name`,
`link`), and the read-only `providers`. Partial updates.

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `Contracts\CourierProvider` (+ `ShipmentRequest`, `BookedShipment`, `TrackingUpdate`) | what every courier connector implements |
| `CourierProviders` | the enabled connectors |
| `Shipments` | book, apply tracking, the order's shipment |
| `CustomerUpdates` | delivery updates and review requests |

## Events

| Emits | Listens to |
|---|---|
| via Orders: `OrderChanged`, `OrderDeliveryChanged` | `Orders\OrderDeliveryChanged` (updates, review scheduling) |
| real time: `review.unhappy` on `inbox:{workspace}` | `WhatsApp\MessageReceived` (review answers, queued) |

## Not yet

- Real couriers: Bosta, Mylerz, Aramex, J&T accounts, waybills, settlement reports (#202).
- The scorecard by area, courier suggestion and delivery rescue.
