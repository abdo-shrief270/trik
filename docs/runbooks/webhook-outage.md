# Webhook outage

Two different failures look alike to a seller ("messages stopped"):

- **Nothing arrives:** WhatsApp (360dialog, Meta) or a store (Shopify, EasyOrders, WooCommerce) stops calling us, or
  calls fail before they are stored.
- **Arrives but isn't processed:** deliveries are stored (`whatsapp_webhook_events`, `commerce_webhook_events`) but pile
  up unprocessed: the `webhooks.backlog` alert ([`ops-alerts.md`](ops-alerts.md#webhooksbacklog-deliveries-piling-up)).

Inbound webhooks are stored first and processed by queue jobs (`ProcessWebhookEvents` per workspace, in batches), so a
stored delivery is never lost: it waits.

## How you notice

- `webhooks.backlog` alert, or HQ → Health → Webhook backlog (by source and workspace).
- No new inbound messages for numbers that usually get them (HQ → the workspace → diagnostics: last inbound message).
- The edge logs show 4xx/5xx on `/webhooks/*`: `docker compose logs --since 15m edge | grep /webhooks/`.

## Nothing arrives

1. **Is it us?** `/healthz` and `/readyz` on the API, Cloudflare's dashboard (WAF events on `/webhooks/*`), the edge
   logs. A 401 on every delivery: a signature check fails (a rotated app secret: `META_APP_SECRET`, a store's webhook
   secret, or an APP_KEY rotation that missed rows: `secret-unreadable`, [`app-key-rotation.md`](app-key-rotation.md)).
   A 413: the body is over `MAX_BODY_BYTES_*`.
2. **Is it the provider?** 360dialog's and Meta's status pages; Shopify's status page. Nothing to do on our side but
   wait; tell affected sellers if it lasts (S2, [`incident-response.md`](incident-response.md)).
3. **One number or store only?** Its subscription may be gone (the seller changed something in their provider account).
   HQ → the workspace → the number's health, or **Connect again** in the seller's settings re-subscribes the webhooks.
   A number on the seller's own Meta app (`own_meta_app`) has an address and a secret of its own, so its trouble is its own: the secret
   was reset at Meta (then sending fails too), the app isn't Live, or its `messages` field is off (guide "Use your own Meta app").
4. After an outage, providers retry failed deliveries on their own schedule (each documents how long), so most of
   them arrive late rather than never. For stores, check the last sync in the seller's Settings › Stores: WooCommerce
   disables its webhooks after repeated failures and then needs **Connect again** (see the v1.7.0 notes).

## Arrives but isn't processed

1. **Queues first:** a lagging `default` queue explains a backlog ([`queue-backlog.md`](queue-backlog.md)).
2. **Errors on every delivery** (attempts climbing, `last_error` set): read the failed jobs; usually a provider payload
   change or a bad release. Fix or roll back ([`rollback.md`](rollback.md)). The sweeps (`whatsapp:sweep`,
   `commerce:sweep`, every minute from the scheduler) pick unprocessed deliveries up again by themselves.
3. **Parked deliveries** (after 5 attempts) are not retried automatically and are not in the backlog count: replay them
   from HQ → Health once the cause is fixed.
4. **One workspace with most of it:** a store or number in a loop. HQ → the workspace → diagnostics; suspend the store
   or the workspace while you look.

## Confirm it's fixed

The backlog back to zero in HQ → Health, the alert closed, and a message sent to a Lab number shows in its inbox within
seconds (System Lab, ADR 0014).
