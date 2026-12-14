# Confirmation

Confirmation engine, ladder (WhatsApp, reminder, call, SMS), call queue, auto-cancel.

**Phase:** Launch → Growth  ·  **Table prefix:** `confirmation_`

## How a COD order gets confirmed (#106)

1. **New order.** Every new **COD** order in a workspace with confirmation on starts a run in
   `confirmation_runs` (one per order). The template goes out on the queue within seconds, and the
   order moves to `confirming`.
2. **The template** (approved in the seller's WABA) gets:
   - `{{1}}` the customer name, `{{2}}` the order number, `{{3}}` the amount due on delivery (`950 ج.م`);
   - three **quick-reply buttons in this order: Confirm, Change, Cancel**. Trik sets each button's payload
     to `trik:c1:<action>:<run id>`, so a reply maps to exactly one order.
3. **A button reply.** Handled on the queue, never inside the webhook drain:
   - **Confirm** confirms the order and emits `order.confirmed.v1` with channel `whatsapp`;
   - **Cancel** cancels it;
   - **Change** offers what to change (#111, below), or escalates to a person when `change_options` is off.
   - A short reply (`confirmed_reply`, `cancelled_reply`, `change_reply`, Arabic defaults) goes back.
   - Idempotent: a second tap does nothing.
   - Only the order's own customer counts: a reply from another number is ignored and logged.
   - A flagged address turns Confirm into an escalation.
4. **No reply.**
   - After `reminder_after_minutes`, a reminder (`reminder_template_name`, or the same template), up to
     `max_reminders` times.
   - Then, after `escalate_after_minutes`, the run is **escalated** (`confirmation.escalated` in real time):
     a person calls. A Confirm pressed after that still counts.
5. **Settled elsewhere.** If the team or the store settles the order first, the run stops.

Every step is on the order's timeline: `confirmation_sent`, `confirmation_reminder`,
`confirmation_reply`, `confirmation_escalated`, `confirmation_failed`. Each sent message records its
`message_id`, so its cost follows from the message's pricing webhook (cost import: #330).

`confirmation:tick` runs every minute and queues the due runs (partial index on `next_action_at`, ids
only, then one unique job per run inside its workspace).

Suggested template (category *utility*, Arabic):

> أهلاً {{1}} 👋 طلبك رقم {{2}} وصلنا، والمطلوب عند الاستلام {{3}}. تأكد الطلب؟
> Buttons: «تأكيد» · «تعديل» · «إلغاء»

## Asking for the address in chat (#108)

When the customer taps Confirm on an order whose address needs a fix (flagged, or confidence under the threshold),
and `address_capture` is on (the default), the run waits (`awaiting_address`) and `AddressCapture` asks for the
address: a session message inside the 24-hour window (it always is right after a button tap), in the confirmation
template's language, with the order number and the amount in the workspace's currency.

- The reply (text, or a location pin) is read together with the earlier replies. Good enough → the order's
  address is fixed (`address_captured` on the timeline, the store's text kept), scored again, and the order is
  confirmed. Not good enough → one focused follow-up (the area, the district, the street, or the details). Still
  not → the run escalates (`address_unclear`) to a person, who calls.
- No reply before `escalate_after_minutes` → `address_no_reply` (`ExpireAddressRequest`, queued by
  `confirmation:tick`).
- From the inbox: `POST /v1/orders/{id}/address-request` (Idempotency-Key; one open request per order; 200 with the
  open one). Session message inside the window, the `address_template_name` template outside it (409
  `window-closed` without one); 409 `order-not-pending`, `no-number`. A captured address does not confirm the order:
  the agent does.
- A person fixing the address or settling the order closes the request.
- Replies are routed by a documented in-transaction, set-based listener on `WhatsApp\MessagesLogged` (one query
  per batch for the open requests of the senders; the work is a queued `HandleAddressReply` after commit).
- `confirmation_address_requests` (shard, RLS) keeps the replies' text for the conversation: the privacy export and
  redaction cover it (`AddressRequestsPersonalData`). Lab workspaces send through the lab provider, like every
  other message.

## Changing the order in chat (#111)

After **Change**, a session message (the window is open: the customer just tapped) offers three buttons, payloads
`trik:c1:change_address|change_items|change_other:<run id>`, and the run waits (`awaiting_change`; the minute tick
escalates it after `escalate_after_minutes`, `change_no_reply`). `ChangeFlow`:
- **Address** → `AddressCapture` with trigger `change`; once read, a session message with the new address and the
  amount asks to confirm again (Confirm / Change / Cancel buttons; the run is `sent` again).
- **Items / something else** → an Orders change request collects the customer's next text (routed set-based from
  `MessagesLogged`, read on the queue by `HandleChangeReply`); then the run escalates (`change_requested`) and the customer
  hears that the team is on it.
- **Approved** (`OrderChangeDecided`, queued `NotifyChangeApproved`): while the order waits for confirmation, the new
  summary with Confirm / Change / Cancel inside the window, or the confirmation template again outside it (with the new
  total, not counted as a reminder, timeline `confirmation_reask`); once confirmed, a plain summary inside the window, else
  `change_notice_skipped`.
- Confirm or Cancel while a request still collects drops it; an option from an old menu does nothing.

Texts in `lang/{ar,en}/change.php`.

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `ConfirmationEngine` | start, advance (send / remind / escalate), reply, settled |
| `AddressCapture` | ask for the address (from a run, a change or an agent), read replies, expire |
| `ChangeFlow` | the change menu, the customer's choice and words, telling them after approval (#111) |

## Events

| Emits | Listens to |
|---|---|
| via Orders: `OrderChanged`, `order.confirmed.v1` (channel `whatsapp`) | `Orders\OrderChanged` (start a run / stop it) |
| real time: `confirmation.escalated`, `address_request.updated` on `inbox:{workspace}` | `WhatsApp\MessageReceived` (button replies) |
| | `WhatsApp\MessagesLogged` (address replies and change requests' words, in-transaction, set-based) |
| | `Orders\OrderChangeDecided` (tell the customer, queued) |

## HTTP API

| Method | Path | Permission |
|---|---|---|
| GET / PUT | `/v1/confirmation/settings` | `confirmation.settings.view` / `confirmation.settings.manage` |
| GET | `/v1/orders/{id}/confirmation` | `orders.orders.view` |
| GET / POST | `/v1/orders/{id}/address-request` | `orders.orders.view` / `orders.orders.update` |
| POST | `/v1/confirmation/bulk` (`confirm`, `cancel`, `remind`; up to 100; per-order results; audit log) | `orders.orders.confirm` |

## Not yet

- Writing the confirmed / cancelled status back to the store (with the connectors, #332 #117).
- The call queue and SMS steps of the ladder (M5).
