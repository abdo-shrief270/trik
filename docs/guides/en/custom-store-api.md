---
title: The store API for developers
description: Connect a store you built yourself: send orders, products, customers and abandoned carts to Trik with an API key, and receive signed webhooks when orders change.
order: 4.5
updated: 2026-12-24
---

# The store API for developers

## What it's for

If your store isn't on Shopify, EasyOrders or WooCommerce, your own server can send its orders to Trik. Trik confirms
them on WhatsApp like any other order, and tells your server what happened through webhooks.

First, someone with access to **Settings** › **Stores** creates the store and a key (see
[Connect your store](./connect-store.md)):

1. **Settings** › **Stores** › **Your own store**: type a **Store name** and choose **Create**.
2. The store's **API keys and webhooks** page opens (later: choose the store in the list, then
   **API keys and webhooks**). Choose **New key**, name it, choose what the key can do, then **Create**:

| Scope | What it allows |
|---|---|
| orders:write | Send new and updated orders |
| orders:read | Read an order's status in Trik |
| products:write | Send products |
| customers:write | Send customers |
| carts:write | Send abandoned carts |
| pages:read | Show orders and numbers on Trik's page inside your store |
| pages:write | Change settings and send from Trik's page inside your store |

3. Copy the key (it starts with trk_live_). It is shown once: Trik keeps only a fingerprint of it. Keep it on your
   server, never in a web page or an app.

The store API is opened to sellers separately. Until it is on for your workspace, **Your own store** doesn't appear
and the API answers 404.

## Send an order

Every request carries the key: `Authorization: Bearer trk_live_…`. Amounts are whole numbers in the smallest unit
(piastres: 475.00 EGP is 47500). Phone numbers can be written the way the customer typed them.

```bash
curl https://api.trik.chat/v1/store-api/orders \
  -H "Authorization: Bearer $TRIK_KEY" \
  -H "Idempotency-Key: order-1001-v1" \
  -H "Content-Type: application/json" \
  -d '{
    "external_id": "1001",
    "number": "1001",
    "customer": { "phone": "01012345678", "name": "Mona Adel" },
    "address": { "line": "12 Tahrir St, Dokki", "governorate": "GZ" },
    "items": [ { "title": "Linen dress", "quantity": 2, "unit_price": 47500, "sku": "LD-01" } ],
    "shipping": 6000,
    "payment_method": "cod",
    "updated_at": "2026-12-15T10:00:00Z"
  }'
```

Trik answers 201 with the order (its Trik `id`, `status` and `result: recorded`). The rules:

- **external_id** is your order id (up to 50 letters, digits and `. _ : -`). Sending the same id again updates the
  order, but only if its `updated_at` is newer than the last one Trik applied; an older one answers 200 with
  `result: stale` and changes nothing.
- **Idempotency-Key** is required. A retry with the same key and the same body gets the same answer back (with the
  header `Idempotent-Replayed: true`) and records nothing twice. The same key with a different body is refused (422
  `idempotency-key-reused`). Keys are remembered for 24 hours.
- **status** is optional and only for what happened in your store: `cancelled`, `shipped`, `delivered` or `returned`.
  Trik confirms orders itself.
- **governorate** is the code (C for Cairo, GZ for Giza, ALX for Alexandria…) or the name in Arabic or English.
- Fields Trik doesn't know are refused (422), so a typo never goes unnoticed.

## Read an order

```bash
curl https://api.trik.chat/v1/store-api/orders/1001 -H "Authorization: Bearer $TRIK_KEY"
```

The answer has the order's `status` in Trik (new, confirming, confirmed, ready_to_ship, shipped, delivered, returned,
cancelled…), the delivery status, the tracking number and the address as Trik has it (fixed if the customer corrected
it). Use it if you can't receive webhooks; webhooks are better.

## Send products, customers and abandoned carts

Up to 100 a request. Each one has your `external_id`; sending it again updates it when its `updated_at` is newer.

```bash
curl https://api.trik.chat/v1/store-api/products \
  -H "Authorization: Bearer $TRIK_KEY" -H "Content-Type: application/json" \
  -d '{ "products": [ { "external_id": "P1", "title": "Linen dress", "price": 47500, "stock": 4, "updated_at": "2026-12-15T10:00:00Z" } ] }'

curl https://api.trik.chat/v1/store-api/carts \
  -H "Authorization: Bearer $TRIK_KEY" -H "Content-Type: application/json" \
  -d '{ "carts": [ { "external_id": "cart-77", "phone": "01012345678", "total": 47500,
        "items": [ { "title": "Linen dress", "quantity": 1 } ],
        "recovery_url": "https://example.com/cart/77", "updated_at": "2026-12-15T10:00:00Z" } ] }'
```

`POST /v1/store-api/customers` takes `{ "customers": [ … ] }` the same way. When a cart becomes an order, send it again
with `"completed": true`. The answer counts what was received, applied and ignored as older (`stale`).

<a id="webhooks"></a>

## Receive webhooks

On the store's **API keys and webhooks** page choose **Add an endpoint**, paste an https address on your server, choose
the events, then **Create**. A store can have up to 5 endpoints.

| Event | When |
|---|---|
| order.created | An order arrived in Trik (also the ones you sent: it carries Trik's id) |
| order.status_changed | Trik confirmed, cancelled or moved an order (with `previous_status`) |
| order.address_fixed | The address was fixed in Trik |
| order.items_changed | Items, quantities, the delivery fee or the discount changed in Trik with the customer |
| order.payment_changed | The customer paid a deposit or online through Trik: less to collect |
| order.delivery_changed | Where the parcel is |

`data.order` is the order as it is now, the same as `GET /v1/store-api/orders/{external_id}`: with its `items`, the
`total`, `amount_paid`, and `amount_to_collect`, which is what your courier asks for on delivery. If no endpoint takes the
two events about items and payments, the order's timeline in Trik says that your store wasn't told.

Trik keeps the changed items until your store sends the order with the same items and total: an update with the old ones
doesn't put them back.

Copy the signing secret (whsec_…): it is shown once. Each delivery is a POST with a JSON body and three headers:

- `Trik-Webhook-Id`: the event id. A retry or a replay carries the same id: ignore an id you already handled.
- `Trik-Webhook-Timestamp`: seconds since 1970.
- `Trik-Signature`: `v1=` and the hex HMAC-SHA256 of `<timestamp>.<raw body>` with your secret.

Check every delivery before trusting it, and refuse timestamps older than 5 minutes:

```js
import crypto from 'node:crypto'

function verify(rawBody, headers, secret) {
  const ts = headers['trik-webhook-timestamp']
  if (Math.abs(Date.now() / 1000 - Number(ts)) > 300) return false
  const expected = 'v1=' + crypto.createHmac('sha256', secret).update(`${ts}.${rawBody}`).digest('hex')
  const given = headers['trik-signature'] ?? ''
  return given.length === expected.length && crypto.timingSafeEqual(Buffer.from(given), Buffer.from(expected))
}
```

```php
$ts = $_SERVER['HTTP_TRIK_WEBHOOK_TIMESTAMP'] ?? '';
$expected = 'v1='.hash_hmac('sha256', $ts.'.'.file_get_contents('php://input'), $secret);
$ok = abs(time() - (int) $ts) <= 300 && hash_equals($expected, $_SERVER['HTTP_TRIK_SIGNATURE'] ?? '');
```

Answer with any 2xx within 10 seconds. Anything else (an error, a timeout, a redirect: Trik never follows redirects) is
retried after 1 minute, 5 minutes, 30 minutes, 2 hours, 6 hours and 12 hours, then marked failed. **Delivery log**
shows every attempt with your server's answer; **Send again** sends a delivery again, and **Send a test** sends a
`ping` event. **New secret** replaces the secret at once. Events come within seconds, in the order they happened. While your
server doesn't answer, or says "not now" (429, 502, 503, 504), Trik waits a minute before it tries again, and the others wait with
it. An event that failed twice may come after newer ones: `created_at` says when each happened.

## Limits and errors

Errors are JSON (`application/problem+json`) with a stable `code`:

| Answer | Code | What it means |
|---|---|---|
| 401 | invalid-api-key | The key is missing, mistyped, revoked or expired. |
| 403 | insufficient-scope | The key can't do this: create one with the scope. |
| 404 | | The store API isn't on for this workspace, or the order isn't from this store. |
| 409 | orders-through-platform | Only custom stores send orders here (a WooCommerce key sends carts only). |
| 422 | validation-failed | The body is wrong: `errors` says which field. |
| 422 | invalid-order | Trik can't take the order, for example a phone it can't message: `reason` and `detail` say why. |
| 422 | idempotency-key-reused | The same **Idempotency-Key** came with a different body. |
| 429 | rate-limited | More than 300 requests a minute for the key (600 for the workspace), or too many wrong keys from your address. Wait `Retry-After` seconds. |
| 429 | idempotency-budget-exceeded | The workspace pushed more orders this hour than Trik keeps answers for retries; the order was not recorded. Send it again after `Retry-After` seconds. |

**Replace** on a key gives a new key and keeps the old one working for 24 hours, so you can deploy without downtime.
**Revoke** stops a key at once.

## Common problems

### Every request answers 401

Check the header is exactly `Authorization: Bearer trk_live_…`, with no quotes or spaces in the key. A revoked key,
or an old key more than 24 hours after **Replace**, no longer works.

### The webhook log says "Your server answered with a redirect; Trik doesn't follow redirects."

Use the final address (with or without www, with https) as the endpoint.

### Orders arrive twice

Send the same `external_id` for the same order: Trik updates it instead of adding a new one.

## Related guides

- [Connect your store](./connect-store.md)
- [The Trik developer API](./developer-api.md)
- [Orders](./orders.md)
- [Confirmation rules](./confirmation-rules.md)
