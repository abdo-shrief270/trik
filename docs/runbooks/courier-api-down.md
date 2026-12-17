# Courier API down

**Today:** only the fake courier exists (`COURIERS_FAKE_ENABLED`, off in production); real couriers are #202. Shopify's
fulfilment status reaches orders through the Commerce connector, not through Couriers. This runbook is the plan for
when a real courier is connected; keep it in step with the Couriers module (`apps/api/modules/Couriers/README.md`).

## What can fail

- **Booking** (`POST /v1/orders/{id}/shipment`): the courier's API is down or refuses. The seller sees the error
  (problem+json with a stable code) and can try again: booking is idempotent per order (one shipment per order).
- **Tracking webhooks** (`/webhooks/couriers/{provider}`): the courier stops sending, or our signature check refuses
  them (a rotated secret). Delivery statuses stop moving; customers stop getting "out for delivery" and "delivered"
  messages; the review request after delivery doesn't go out.

## Steps

1. **Is it one courier, for everyone?** The courier's status page; the edge logs for `/webhooks/couriers/` (401 =
   signature, 5xx = ours). Ours: [`rollback.md`](rollback.md).
2. **Signature failures** after the courier rotated its secret: update the secret in the vault and run Ansible
   (`--tags app`), see [`secret-rotation.md`](secret-rotation.md).
3. **The courier is down:** tell sellers who ship with it (an *Incident* announcement if many do), and that bookings
   can be retried later. Statuses resume when the courier delivers its queued webhooks; most couriers also offer a
   tracking lookup: a backfill command is part of each real connector (#202).
4. **Unknown tracking numbers** in the webhook are counted and dropped (not an error): many of them mean the courier is
   sending another account's events to our URL; check the webhook configuration on the courier's side.

## Confirm it's fixed

A Lab order booked with the courier (or the fake courier in the System Lab) gets its tracking updates, and orders that
shipped during the outage show their latest status.
