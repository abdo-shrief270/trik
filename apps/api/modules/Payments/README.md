# Payments

Deposits on cash-on-delivery orders (WP19: #191, #192), paid into the seller's own account. Gateways (Paymob, Kashier,
Fawry) plug in later behind `Application\Contracts\DepositGateway`; today only the **fake** gateway exists, outside
production.

**Phase:** Growth  ·  **Table prefix:** `payments_`  ·  **Flags:** `deposits` (everything), `deposit_links` (payment links)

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

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `Deposits` | `request`, `latest`, `markReceived`, `waive`, `gatewayEvent`, `byToken`, `cancelForOrder`, `expire`, `remind`, `proof` |
| `DepositGateways` | The gateway by name, and the one for links in a workspace (null when links are off or unavailable) |
| `Contracts\DepositGateway` | What a gateway implements: create a link, read a signed webhook into a `DepositEvent` |
| `DepositsPersonalData` | Export and erase a customer's deposits (privacy requests) |

## Events

| Emits | Listens to |
|---|---|
| `DepositExpired` (after commit; Confirmation queues a call) | Order cancelled (cancels the open deposit) |

## Permissions

`payments.deposits.record` (agent, confirmation agent, supervisor; owner and admin through `*`): ask for a deposit and
record it. `payments.deposits.waive` (supervisor, owner, admin). Audited: `orders.deposit_received`,
`orders.deposit_waived`.

## Tables

`payments_deposits` (shard, row-level security) and the definer function `payments_deposit_route` (the gateway webhook
finds the workspace from the deposit id; ids only).
