# Payments

Deposits on cash-on-delivery orders (WP19: #191, #192), and the seller's own payment gateway accounts with payment
links, the prepaid offer and refunds (WP20: #205, #215, #189), all paid into the seller's own account (ADR 0005).

**Phase:** Growth  ·  **Table prefix:** `payments_`  ·  **Flags:** `deposits` (deposits), `deposit_links` (deposit links on
the installation's fake gateway), `payment_links` (gateway accounts, payment links, prepaid, refunds)

## How a deposit works

1. Asked for by the confirmation engine (a risk line or the "always" rule, after the customer's Confirm) or by an agent
   from the order page (`POST /v1/orders/{id}/deposit`, in Confirmation's routes). The amount is a share or a fixed sum
   of the order total, in piastres. One open deposit per order; the order's `deposit_status` follows it (Orders).
2. **Manual** (InstaPay, wallet, bank): the customer gets the seller's instructions on WhatsApp; an agent records it
   with the proof picture (`POST …/deposit/received`, multipart). The file is checked by its bytes (JPEG, PNG, WebP;
   `PAYMENTS_PROOF_MAX_KB`). With the `media` flag on it is stored by the Media module (private, virus-scanned, counted
   in the workspace's usage; `proof_media_id`), and `GET …/deposit/proof` serves it once its scan is clean (409
   `media-not-ready`, `media-quarantined`, `media-scan-failed` before or instead). Without it, and for every proof
   recorded before, it is kept on `PAYMENTS_PROOF_DISK` and read from there (`proof_disk`, `proof_path`), unchanged.
3. **Link** (`deposit_links`): the gateway makes a payment page; its webhook (`POST /webhooks/payments/{gateway}`, signed)
   marks it paid when the amount matches. The fake gateway's page (`/v1/pay/fake/{token}`) says "test payment" and is
   refused in production.
4. `payments:tick` (every minute) queues a reminder before expiry and expires the overdue ones (`DepositExpired`, which
   Confirmation turns into a call). A deposit received after expiry still counts. A supervisor can waive it.

## Gateway accounts and payment links (#205, #215, #189)

Behind the `payment_links` flag (`none` in production). ADR 0005: every payment goes to the **seller's own** gateway
account; Trik never receives or holds money, it only reads the gateway's signed events.

- **Accounts:** `GET/POST /v1/payments/accounts`, `PATCH/DELETE …/{account}` (`payments.accounts.view` / `.manage`).
  One active account per gateway, one default. Credentials and the webhook secret are encrypted (`EncryptedColumns`),
  checked with the gateway when entered (422 `invalid-credentials`, 502 `gateway-unavailable`), never shown again; the
  secret is shown once. Disconnecting wipes both and cancels open links. System Lab workspaces get the fake gateway only.
- **Gateways** (`Application\Contracts\PaymentGateway`: `verifyAccount`, `createLink`, `parseWebhook`, `refund`,
  capabilities `refunds`, `partial_refunds`):
  - **fake** (`Infrastructure\Gateways\FakeGateway`, never in production): links open `GET /v1/pay/link/{token}` (Pay /
    Fail); webhooks `{"id", "link_id", "type": "paid"|"failed"|"refunded", "transaction_id"?, "amount"?, "currency"?}`
    signed `X-Fake-Signature: hex(hmac_sha256(body, account webhook secret))`; `api_key` `invalid-key` fails the check,
    `fail…` acts down; refunds are recorded for tests (`FakeGateway::refunds()`).
  - **Paymob** (`PaymobGateway`), **untested against the live API**: written against Paymob's public docs (Intention API,
    transaction-processed callback with its HMAC-SHA512 over the documented fields, refunds), exercised with HTTP fakes
    only, off unless `PAYMENTS_PAYMOB_ENABLED`. Credentials `secret_key`, `public_key`, `integration_id`, `hmac_secret`;
    the account's webhook URL is sent as each intention's `notification_url`. The credential check creates a 1 EGP
    intention that is never shown (Paymob has no read-only check for a secret key). Test it with a Paymob test account
    before a pilot uses it.
    - **HMAC:** every callback is refused (401) unless `?hmac=` is the HMAC-SHA512, keyed with the account's
      `hmac_secret`, of the documented `obj` fields concatenated in Paymob's order (`amount_cents`, `created_at`,
      `currency`, `error_occured`, `has_parent_transaction`, `id`, `integration_id`, `is_3d_secure`, `is_auth`,
      `is_capture`, `is_refunded`, `is_standalone_payment`, `is_voided`, `order.id`, `owner`, `pending`,
      `source_data.pan`, `source_data.sub_type`, `source_data.type`, `success`), compared in constant time.
    - **Refunds are cumulative:** on a refunded transaction (`is_refunded`), `refunded_amount_cents` is the running total
      refunded so far, not this refund. The event carries that total and its key includes it (`<id>:refunded:<total>`): a
      repeated callback is a duplicate, a later partial refund (a higher total) is a new event, and the link keeps the
      larger total, never a sum, so an older total arriving late changes nothing. A refunded callback without a readable
      total is refused (422), never guessed. A void (`is_voided`) is a refund of the whole payment. Note that
      `refunded_amount_cents` is not among the HMAC's fields: the total is capped at what was paid.
- **Links** (`payments_links`): `POST /v1/orders/{id}/payment-links {purpose: order|prepaid, account_id?, send?}`
  (Idempotency-Key, `payments.links.create`: agents too) for what a not-yet-shipped COD order still owes, or that less
  the prepaid discount; one open link per order (whole amount or prepaid offer, so the customer can't pay twice); `GET …/payment-links`; `POST /v1/payment-links/{id}/send`
  (in chat, inside the 24-hour window), `/cancel`, `/refund {amount?}` (`payments.links.refund`: owners and admins; Idempotency-Key, and one refund of a link at
  a time: 409 `refund-in-progress`).
  Links live `link_hours` (24); `payments:tick` expires them.
- **Webhooks:** `POST /webhooks/payments/{gateway}/{account}`, found with `payments_account_route(uuid)` (ids only,
  active accounts) and checked with that account's secret. Each event is applied once (`payments_events`, unique per
  workspace, gateway and event key); it reaches only that account's links; a payment counts only with the link's amount
  and currency, which the event must carry (else `amount_mismatch` on the timeline). A payment on a cancelled link is
  not applied but shows on the timeline (`payment_on_closed_link`) for the team to refund. An unknown account and an
  unknown gateway on a known account both answer 404 `unknown-account`. Paid: `ManageOrder::paidOnline` takes the discount off the total
  and the amount off the cash to collect, and an order with nothing left becomes `prepaid` (timeline `paid_online`).
  Refunds are kept as a total (`refunded_amount`): a gateway's refund webhook reports the total refunded so far (no
  amount: all of it) and only a larger total changes anything (outcome `refunded`, timeline `payment_refunded` with the
  `amount` added and the new `total`; otherwise `ignored`). A refund through Trik sets the total to what was refunded
  before it plus its amount, or the gateway's total if its webhook already landed meanwhile: a refund through Trik and
  the gateway's own refund webhook never count twice, in either order.
- **Prepaid offer (#189):** `GET/PUT /v1/payments/settings`: `prepaid.enabled`, `prepaid.discount_type` (`percent` in
  basis points, at most 50%, or `fixed` minor units; either way never more than half the amount, nor more than the
  amount less 1 EGP), `prepaid.on_confirm` (the
  offer goes out on its own right after a confirmation: `OfferPrepaid`, once per order; skipped on the timeline when
  nothing is owed or no gateway is connected), `link_hours`, `language` (`ar`/`en`).
- **Deposits through the account (#191):** with `payment_links` on and a gateway account connected, a `link` deposit is a
  payment link (purpose `deposit`) on that account; its webhook pays the deposit through `Deposits::gatewayEvent` (same
  amount check, same confirmation). Without an account, deposits keep the installation's fake gateway below.

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `Deposits` | `request`, `latest`, `markReceived`, `waive`, `gatewayEvent`, `byToken`, `cancelForOrder`, `expire`, `remind`, `proof` |
| `DepositGateways` | The gateway by name, and the one for links in a workspace (null when links are off or unavailable) |
| `Contracts\DepositGateway` | What a gateway implements: create a link, read a signed webhook into a `DepositEvent` |
| `GatewayAccounts`, `PaymentGateways` | The seller's gateway accounts; the gateways offered (fake outside production, Paymob when enabled) |
| `PaymentLinks` | `create`, `forDeposit`, `send`, `cancel`, `refund`, `event` (a gateway event, once), `forOrder`, `expire`, `cancelForOrder` |
| `Contracts\PaymentGateway` | What a gateway implements: check an account, create a link, read a signed webhook, refund |
| `DepositsPersonalData` | Export and erase a customer's deposits (privacy requests) |

## Events

| Emits | Listens to |
|---|---|
| `DepositExpired` (after commit; Confirmation queues a call) | Order cancelled (cancels the open deposit and open links) |
| via Orders: `OrderChanged` (`paid_online`) | Order confirmed (`OfferPrepaid` when `prepaid.on_confirm`) |

## Permissions

`payments.deposits.record` (agent, confirmation agent, supervisor; owner and admin through `*`): ask for a deposit and
record it. `payments.deposits.waive` (supervisor, owner, admin). Audited: `orders.deposit_received`,
`orders.deposit_waived`. `payments.accounts.view` (owners, admins, supervisors, read-only) / `.manage` (owners,
admins); `payments.links.create` (agents, confirmation agents, supervisors); `payments.links.refund` (owners, admins).
Audited: `payments.account_connected` / `_updated` / `_disconnected`, `payments.link_created`, `payments.link_refunded`.

## Tables

`payments_deposits`, `payments_accounts`, `payments_links`, `payments_events`, `payments_settings` (shard, row-level
security) and the definer functions `payments_deposit_route`, `payments_account_route`, `payments_link_route` (the gateway webhook
finds the workspace from the deposit id; ids only).

## The customer's payment page (A14, C2, C3)

`GET /v1/pay/{token}` (no session; an open page reads it every 15 seconds): a link's state by its 40-character secret token
(`AccountRouter::workspaceOfToken`, then `Application\PaymentPage` in its workspace): status (`expired` also for an
open link past its time), shop, order number, purpose, amount, discount, the order total, what is left to pay at the
door (a deposit; from the order's cash to collect), deadline, paid time and amount, and the gateway's own checkout address while open (card details are
never typed on Trik's pages). Nothing personal. Unknown, malformed, switched off (`payment_links` and `deposit_links`)
or suspended: the same 404; `Cache-Control: no-store`.

Its limits (`App\Http\Middleware\CustomerLink`, the tracking page too): 60 reads a minute of one link, 1,200 of one address, and 300 wrong
links a minute of one address; after those, a link that address hasn't opened in the last hour is refused before it is looked up. So a hundred
customers behind one mobile network's address read their pages, and a guesser learns about 300 tokens a minute
(there are 62^40). Not fewer: above it nobody behind that address opens a new page, and one phone must not reach it by the way.

**In messages (flag `customer_pages`).** `PaymentPage::url($link)` is the page's address (`FRONTEND_URL/pay/<token>`), used by
`LinkMessages` and `DepositMessages` (reminders too). The token is made from the link's id with APP_KEY, so it is never
stored and a reminder can name the page again (previous keys work after a rotation). The gateway's address (`url`,
`link_url`) stays the fallback: the flag or payment links off, a closed link, a link an earlier release made (its token
was random and never kept), or a deposit on the installation's gateway (no payment link). The API's `url` and `link_url`
stay the gateway's, so links and templates already sent keep working.
