# API round 3: loose ends before the release (backend)

Found by the reviews of the new screens. First check each one in the code; build the smallest correct version in the module it belongs to. Everything additive.

## 1. Privacy and security (first)
- **Customer export:** the contacts export doesn't check roles that see masked phones and emails, and its files stay on disk after a workspace is deleted. Do what the orders export does since API round 2 (403 `export-not-visible`, no file left behind, the hourly sweep).
- **New sign-in email** (drawing `EmailSecurity`, E12): sent when an account signs in from a device it hasn't used in the last 90 days. No location. Never on the first sign-in after registering; at most one per device a day; store only a hash of what identifies the device; erased with the account. Also a notice when a person turns two-step sign-in on or off. Use the shared mail layout on `next/ui` (`app/Support/Mail`): see "Base" below.
- Idempotency keys on the HQ routes that grant credit and extend a trial, and a version check (409 with the current state) on feature changes and automation drafts.

## 2. Customer pages get used
- Payment and deposit messages carry Trik's own page (`/pay/<token>`), not the gateway's address, when the feature is on and the page can show the link; the gateway's address stays the fallback. Message templates approved with the old link must keep working.
- Order tracking works with `couriers` on, not only `developer_api`; the "shipped" message can carry `/track/<token>` as a variable the seller chooses. `GET` answers what is left to pay the courier, not only the order total.

## 3. Small and wrong
- Rescues: rescheduling or sending an address by hand takes the rescue out of `needs_agent`.
- A custom role's description can be cleared. `/settings/billing?paid=1` proves nothing: give the web a way to ask whether that checkout was really paid, if there isn't one.
- Reading many orders by id in one request (courier labels), at most 100.
- `customer_replied` and `order_needs_call` for the same customer within a few minutes notify a person once.
- Status Worker (`services/status-worker`): the cache key ignores unknown query parameters.

## 4. Numbers in the reports
- The courier scorecard counts UTC days and adds fees and cash without checking the currency: count the shop's own days, never add two currencies.
- The confirmation report counts Cairo days for every shop: use the shop's time zone (Gulf shops).
- The campaigns report stops at 100 campaigns without saying so: page it, or say it is cut.
- Reassigning a chat takes the owner the caller saw (`expected_user_id`, optional) and answers 409 when someone else picked it up meanwhile.

## Base
Branch from `next/ui` (it has everything in `main` plus the new mail layout and the screens) and open the PR to `next/ui`.
