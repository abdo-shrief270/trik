# Confirmation

Confirmation engine, ladder (WhatsApp, reminder, call, SMS), call queue, auto-cancel.

**Phase:** Launch → Growth  ·  **Table prefix:** `confirmation_`

## How a COD order gets confirmed (#106)

1. **New order.** Every new **COD** order in a workspace with confirmation on starts a run in
   `confirmation_runs` (one per order). The template goes out on the queue within seconds, and the
   order moves to `confirming`.
   Not started (a `confirmation_skipped` timeline entry, the order waits for a person): a blocked customer
   (`contact_blocked`), or the plan's bundle used up where the owner capped or blocked extra orders (`plan_limit`,
   Billing's `BillingGate::confirmationBlocked`, #147; never during the trial).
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
   - The last message is still on its way (the send job tries again for up to 45 minutes): the step waits for it, for an
     hour at most.
5. **Can't be sent** (with or without the ladder's flag). A person gets the order once, with the reason:
   - The customer's number is the trouble (`not_on_whatsapp`, opted out, blocked…): at once.
   - The shop's own number, account or template, or Meta, is (every order at the same moment): nobody is flooded. The
     ladder keeps its times, its reminder is the next try, and an order none of the messages reached escalates with
     `send_failed` instead of `no_reply` (which also counts against the customer in the refusal risk).
   - No connected number: tried again every 30 minutes, and `no_number` once an unanswered order would have been
     escalated. A number back before that sends the message by itself.
   - Runs of v1.7.0 and before that ended as `failed` stay as they are; "Remind" on the board sends them.
6. **Settled elsewhere.** If the team or the store settles the order first, the run stops.

7. **From the shop's thank-you page** (`store_pages`). `ShopperCodes::link()` makes a wa.me link with a code tied to one order of
   one store (`confirmation_order_codes`: the store's order id, a hash of the exact message, 2 hours, once). The message that comes
   back counts as Confirm only when it is word for word ours and from the order's own phone; it doesn't stop the ladder as
   "the customer wrote". The order may arrive after it (`HandleOrderCode` tries again for about 25 minutes). It works before
   the first message went out, and where confirmations are off. On the timeline: `confirmation_reply` with `via: thank_you_page`.

## The one place an order is confirmed

`ConfirmOrder` takes every yes of a customer: a button, the address sent after Confirm, the AI agent, a call
(`byCall`), a paid deposit (`afterDeposit`). On the locked run and order, in this order: the address and a hold (409, a
person; nothing is asked of the customer), the risk line (hold or call: a person), the deposit (asked for), then
confirmed. Between the risk line and the deposit comes the stock (`StockCheck`, below). Two answers at once wait for each other; the second changes nothing. An order the risk line sent to a call stays
with a person until the call, or until the team sends a reminder instead. After an address, the order is scored
again first, so the old address no longer counts.

A person confirming on purpose (the order page, the bulk action, the status in their Google Sheet) goes straight to
`ManageOrder`, which still refuses a flagged address, a hold and an unpaid deposit; the risk line doesn't stop them.
The store's own "confirmed" is taken as it is. `ConfirmOrderTest` (architecture) keeps other code out.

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
and `address_capture` is on (off until the seller turns it on), the run waits (`awaiting_address`) and `AddressCapture` asks for the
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
- **One request per order, never a 500 on a race:** an agent's ask and the customer's Confirm or Change take the
  same per-order lock (`address-request:<order>`), with `pg_try_advisory_xact_lock` and short back-offs (5 tries:
  50, 100, 200, 400 ms, about 0.75 s in all, `AddressCapture::LOCK_ATTEMPTS`), never an unbounded wait. Still taken
  after that, or a serialization failure, deadlock or lock timeout in the agent's transaction: 409
  `address-request-busy` (nothing sent; 4xx answers are not kept by Idempotency-Key, so the same key can retry). From
  the engine (inside its transaction) the same Problem hands the run to a person (`needs_call`, reason
  `address-request-busy`). The insert runs in a savepoint: a request created at the same moment by anything else is
  returned instead, and the engine's transaction carries on.
- **Gulf customers (#296, `gulf`):** the reply is read in the order's country, or, when the order names none, the
  country of the customer's phone (a Saudi, Emirati, Kuwaiti, Qatari, Bahraini or Omani number): its regions and places
  (Addresses' `CustomerAddressReader`), with the store's region as the fallback. Egyptian customers: unchanged.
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

## Power-ups (WP19: #188, #190, #193, #194, #198)

Each part has its own feature flag (`none` in production, `all` elsewhere) and its own section of the settings
(`ladder`, `risk_actions`, `deposits`, `checks`, `upsell`, `calls`, jsonb on `confirmation_settings`; what a workspace
never set comes from `ConfirmationSettings::DEFAULTS`, all off or empty).

- **Risk actions (`risk_actions`, #190):** `RiskActions::apply()` reads the refusal-risk score (Risk's reader, scored now
  on the first send) against three lines. Hold and call act when the first message goes out (`escalate('risk_hold'|
  'risk_call')`; a hold also sets `held_at` through Orders); the deposit line acts on the customer's Confirm.
- **Deposits (`deposits`, #192 / #191):** `DepositFlow` decides whether a Confirm needs a deposit (a risk line, or the
  seller's rule), closes the run with `deposit_requested` and asks Payments for it; an expired deposit
  (`Payments\DepositExpired`) becomes a call with reason `deposit_expired`.
- **Call queue (`call_queue`, #193):** `confirmation_calls`, one row per order. `CallQueue` enqueues (from `escalate()`,
  so every "needs a person" reason lands there), orders by priority in SQL (`CallPriority` is the same rule in PHP, and a
  test keeps them equal: due call-backs, risk, value, age), claims with `select … for update skip locked` for
  `CLAIM_MINUTES` (10), and records outcomes (`CallOutcome`): confirmed and cancelled go through Orders; no answer
  retries after `calls.retry_minutes` up to `calls.max_attempts`, then closes as unreachable; call-backs wait for their
  time; everything is pushed into the workspace's working hours (Team's calendar). `dial` reveals the number only to
  the claim holder, rate-limited (30 per 10 minutes per agent) and audited (`orders.call_dialled`) when their view is
  masked. An optional `calls.team_id` limits the queue to that team's members.
- **Ladder (`confirmation_ladder`, #194):** reminders wait for the end of `ladder.quiet_hours` (workspace time zone);
  with `stop_on_reply`, a typed message from a customer with an open run stops the reminders and escalates with
  `customer_replied` (`Jobs\CustomerAnswered`, after the inbox's own routing: address capture and change requests
  keep their replies); a failed send is handled with or without this flag (step 5 above; `Jobs\HandleFailedSend`; a number not on
  WhatsApp, Meta 131026, is marked on the order); with `checks.sms_fallback`, an SMS
  through `App\Support\Messaging\SmsSender` (only `FakeSmsSender` is bound, which production doesn't use: nothing is sent). `Attempts` records every step (first,
  reminder, re-ask, upsell, call, SMS) with its estimated cost (MessageCosts' rate card, USD micros with an EGP estimate):
  `GET /v1/orders/{id}/attempts`.
- **Checks (`order_checks`, #198):** `OrderChecks::atStart` on the first send: the same phone with another open order
  within `checks.duplicate_window_hours` (Orders' `DuplicateOrders`), an impossible number (`PhoneRules`), then
  `duplicate_action` flag / call / hold. The checks are kept on the order (`orders_orders.checks`) and the timeline.
- **Stock when the customer says yes (`order_checks`, `checks.stock`, on; #199):** `StockCheck` asks `App\Support\Commerce\OrderStock`
  (Commerce's `OrderStockCheck`) whether the order's goods are there. If not, the order goes to a person (`out_of_stock`), before
  any deposit is asked for, also when a deposit was just paid; the customer hears once that it is being checked
  (`lang/*/stock.php`; the AI agent says it itself). Every yes passes here: the button, the thank-you page, an address sent
  after Confirm, the AI agent, a paid deposit. A person who confirms on purpose (a call, the order page, the board, their
  sheet) is never stopped: the timeline keeps `confirmed_short`. `orders_orders.stock_accepted_at` marks an order sold
  knowingly without stock (the order form: `OrderInput::$stockAccepted`, `stock_accepted` in `ChatOrders::create`; or a
  reminder the team sends after the check stopped it, `ManageOrder::acceptStock`): it is never held for stock again.
- **Add-on (`upsell`, #188):** after a WhatsApp Confirm, `Upsell::offer` sends one offer (the first configured one not
  already in the order) with Add / No buttons (`trik:c1:upsell_add|upsell_no:<run>`); Add puts the item on the order
  through `ManageOrder::addItem` and is written to the store with the order's items (`store_synced = false` until the store
  has it, `OrderItemsSynced`). `UpsellStats` counts
  offered, accepted, declined and added value per currency.

Permissions: `confirmation.calls.work` (agent, confirmation agent; owners and admins through `*`) works the queue;
`confirmation.settings.manage` (owner, admin, supervisor) configures; `confirmation.holds.release` (supervisor, owner,
admin) releases a held order (audited as `orders.hold_released`).

## The setup checklist

`SetupSteps` says what a workspace still has to do before it confirms orders, and where each step (`Domain\SetupStep`) stands. It is
the one source of the seller's home page and guided setup (`GET /v1/workspace/setup`, `forMember`) and of "Start a shop" in Trik HQ
(`forStaff`, Platform module): the same steps in the same states. Everything is read from what the shop has; nothing is ticked.

- A member is told each step's state only. `no_access` and `needs_email` stand for what the step's own endpoint would refuse; `off`
  is a step whose feature is off, which the seller's app leaves out. Staff also get dates and counts, and `waits_for`: the step (or
  the features) that comes first. Never a customer or an order. Orders are counted up to 1,000 (`more`), each part one range of an index, so a
  shop with millions of them opens as quickly as a new one (`Orders\OrderMilestones`).
- **The message step** is done when a template that can ask for a confirmation is approved (`WhatsApp\ConfirmationTemplate`): three
  quick-reply buttons and a category that may be sent, or the one the settings send. Not any approved template: Meta gives every
  account an approved `hello_world`. Templates tracked in Trik answer first (with their date), then the list read in the last five
  minutes, then the provider, 5 seconds at most; no answer is `unknown`, never "not approved", and a provider that didn't answer is
  left alone for a minute. The question carries the shop's credentials, so only the shop's own page asks by itself: Trik HQ asks when
  somebody presses for it (`forStaff(…, askWhatsApp: true)`), and until then knows what Trik tracks and the approved ones of the last
  list the shop read (30 days), else `unknown` with `not_asked`.
- **Since when** the confirmation is on is `confirmation_settings.enabled_at` (set by the model when `enabled` changes; null for a
  shop that turned it on before the column).

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `ConfirmOrder` | the checks of a yes, then confirmed (above) |
| `SettingsWriter` | the settings' rules and the one place they are saved (the app's page, a store's page) |
| `ShopperCodes` | the thank-you page's "Confirm on WhatsApp" link and what its message does |
| `ConfirmationOutlook` | whether a customer's order will be asked about, and when what follows (the order form in a chat, #112) |
| `ConfirmationEngine` | start, advance (send / remind / escalate), reply, settled |
| `AddressCapture` | ask for the address (from a run, a change or an agent), read replies, expire |
| `ChangeFlow` | the change menu, the customer's choice and words, telling them after approval (#111) |
| `CallQueue` | enqueue, list (due / all / mine), next, claim, release, dial, outcome, close (#193) |
| `Attempts` | every step of an order's confirmation with its estimated cost (#194) |
| `RiskActions`, `OrderChecks`, `DepositFlow`, `Upsell`, `UpsellStats` | the power-ups above |
| `ActiveConfirmations` | which customers (by phone) are in the middle of a confirmation: a run pending, sent, awaiting their address or change, escalated by their reply in the last day, or an open address request; one query a webhook batch. Automations (WP21) never answer them |

`BoardLadders` gives the board each order's step (`Domain\LadderStep`: whatsapp, reminder, call, sms, address, change,
deposit, done…) in one query for the page.

## Events

| Emits | Listens to |
|---|---|
| via Orders: `OrderChanged`, `order.confirmed.v1` (channel `whatsapp`) | `Orders\OrderChanged` (start a run / stop it) |
| real time: `confirmation.escalated`, `address_request.updated` on `inbox:{workspace}` | `WhatsApp\MessageReceived` (button replies) |
| | `WhatsApp\MessagesLogged` (address replies and change requests' words, in-transaction, set-based) |
| | `Orders\OrderChangeDecided` (tell the customer, queued) |
| real time: `call.updated` on `inbox:{workspace}` | `WhatsApp\MessageStatusChanged` (failed sends) |
| | `Payments\DepositExpired` (a call with `deposit_expired`) |
| | `Payments\DepositConfirmedOrder` (a paid deposit confirmed the order: the shop's `confirmed_reply`, inside the 24-hour window only) |

## HTTP API

| Method | Path | Permission |
|---|---|---|
| GET / PUT | `/v1/confirmation/settings` | `confirmation.settings.view` / `confirmation.settings.manage` |
| GET | `/v1/workspace/setup`: the setup checklist of the seller's home page | any member; before their email is confirmed too |
| GET | `/v1/orders/{id}/confirmation` | `orders.orders.view` |
| GET / POST | `/v1/orders/{id}/address-request` | `orders.orders.view` / `orders.orders.update` |
| GET | `/v1/confirmation/summary` (open orders by risk band and city, deposits collected today; cached 10 s, W3) | `orders.orders.view` |
| POST | `/v1/confirmation/bulk` (`confirm`, `cancel`, `remind`, `call`: into the call queue with the reason `team_request`, reminders stop, W3; up to 100; per-order results; audit log) | `orders.orders.confirm` |
| GET | `/v1/orders/{id}/attempts` | `orders.orders.view` |
| POST | `/v1/orders/{id}/hold/release` | `confirmation.holds.release` |
| POST | `/v1/orders/{id}/deposit` (`deposits` flag; idempotent) | `payments.deposits.record` |
| GET | `/v1/calls?scope=due\|all\|mine&reason=` (`meta.reasons`: the scope's calls per reason; `call_queue` flag, as the rest) | `confirmation.calls.work` |
| POST | `/v1/calls/next`, `/v1/calls/{id}/claim`, `…/release`, `…/dial`, `…/outcome` | `confirmation.calls.work` |

## Not yet

- A real SMS provider for the ladder's SMS step (only the fake sender exists).
