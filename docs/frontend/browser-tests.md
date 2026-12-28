# Browser tests

`apps/web/tests/e2e` opens the seller app in Chromium and uses it: types, presses, reloads, loses an answer. The API is played by
the tests themselves (or by the visual checks' mock, made from the contract), so there is no backend, no database and no real data.
They check what a unit test can't see: what is really sent, how often, under which key, and what stays on the screen.

```bash
cd apps/web
pnpm exec playwright install --only-shell chromium   # once, and after an update of @playwright/test
pnpm generate && E2E_BUILD=1 pnpm test:e2e           # as in CI: against the built app
pnpm test:e2e inbox-order                            # one file, against `pnpm dev` (started if it isn't running)
PORT=13000 E2E_BUILD=1 pnpm test:e2e                 # when 3000 is taken
SCREENSHOTS=/tmp/shots E2E_BUILD=1 pnpm test:e2e     # keeps the pictures some tests take
```

CI (`.github/workflows/web.yml`, the job `browser`) runs all of them on every pull request that changes `apps/web`, the contract or the design
tokens, four at a time. A failed test leaves its trace as the artifact `browser-traces`: `pnpm exec playwright show-trace trace.zip` shows
every step. There is no second try on purpose: a test that passes only sometimes is a bug, in the test or in the app.

The built app is served with the edge's own Content-Security-Policy, read from `infra/edge/Caddyfile`: a script or an address that production would
refuse is refused here too. (`pnpm dev` has no policy, so run the built app before you trust a new script, frame or address.)

## Rules for a new test

- Wait for what the person sees (`expect(locator)…`, `expect.poll`), never for a time (`waitForTimeout`).
- Nothing may leave the machine: every request to the API is answered by the test, and a script from elsewhere too (`page.route`).
- The whole job stays under about five minutes. What needs the real API belongs in the journey below, not here.
- Invented data only.

## The journey: every night, against the real API

`apps/web/tests/journey` is one seller, from sign-up to a delivered order, on a copy of Trik made for the occasion: this checkout's API under
Octane, two queue workers, the scheduler, PostgreSQL, Redis and Centrifugo, and the built app with the edge's Content-Security-Policy. The test answers
no request of the app. `.github/workflows/journey.yml` runs it every night at 03:23 in Cairo (04:23 in summer), by hand (Actions › Journey › Run workflow), and on a
pull request that changes the journey itself. A pull request that changes something else doesn't run it: start it by hand on the branch when in doubt.

**When a night fails,** GitHub sends an email to whoever changed the schedule last. The run's summary has a table of the steps with the one
that broke and why. The artifact `journey` (kept five days) has the trace (`pnpm exec playwright show-trace trace.zip`) and the logs of the API, the workers and the
scheduler. There is no second try here either. GitHub turns the schedule of a public repository off after 60 days without a commit.

| Step | What is checked on the screen |
|---|---|
| 1 to 5 | Sign-up, the link in the email, WhatsApp through the seller's own Meta app and its first message, the confirmation template sent and approved, the rules turned on, the Shopify store, the courier |
| 6 | A customer buys: the order shows in Orders by itself, told by the live connection |
| 7, 8 | The confirmation message with the right name, number and amount; sent, delivered, read; the customer presses Confirm, the open order turns Trik'd, and the shop gets its tag |
| 9 | The customer writes, the seller answers from the inbox, the answer is sent and delivered |
| 10, 11 | Booked, picked up, out for delivery, delivered, on the open order; the numbers of Orders and of Results › Funnel agree |
| 12 | A branch is added, gets the order of its governorate, is found by the filter and in the funnel, and is deleted; its order stays |
| 13, 14 | On a phone (390 px): sign in, an order arrives and is confirmed. In English: the same shop, left to right, the same numbers |
| 15 | No error in the log of the API, the workers and the scheduler, and no call to an address nobody here plays. After every step: no script error, no answer of 500 or above |

"By itself" means on a page that was open before and is not loaded again: the test marks the page and looks for its mark afterwards.

**Everything is done through the screens;** nothing is put into the database, and no artisan command helps. What a seller doesn't do is played by the
test, and reaches Trik by the webhook the real one would send, with its signature:

| Who | How |
|---|---|
| Meta | `outside.mjs` answers the Graph API (`META_GRAPH_URL`) for one app and one number. The test approves the template, and is the customers' phones: their messages, taps and receipts |
| Shopify | `outside.mjs` too: `HTTPS_PROXY` leads every https call of the API there, and it answers for the shop with a certificate of this run. The page where the seller agrees to the app is the test's |
| The courier | Trik's fake courier, connected in Settings › Shipping. Its reports are signed with the secret the screen showed |
| The mailbox | Mailpit |

They answer what our tests say the real ones answer: a change at Meta or Shopify isn't seen here. Every feature is on, as always outside production.

**Nothing leaves the machine.** The API, its workers and the browser run in one systemd unit that may only talk to this machine (`IPAddressDeny`), and
`stack.sh` refuses to start when that fence doesn't hold. Centrifugo and Mailpit are containers beside it, open on this machine only, that are told of no other address. Every secret is made for the run, and the workflow is given none.

```bash
cd apps/web && pnpm install && pnpm generate      # and `composer install` in apps/api
DB_PORT=5432 DB_USERNAME=trik DB_PASSWORD=… tests/journey/stack.sh pnpm --dir apps/web test:journey
```

Without PHP's Swoole extension the API runs without Octane, and it says so. `DB_PORT` is never guessed: the PostgreSQL at the usual port may be somebody's real data. It makes its own database, `trik_journey`, again at every start (`JOURNEY_DATABASE`, a name that begins with it), and prefixes its keys in Redis (`JOURNEY_PREFIX`); it stops when a setting in `apps/api/.env` leads to another database. Where a port is taken: `API_PORT`,
`APP_PORT`, `LIVE_PORT`, `OUTSIDE_PORT`, `SMTP_PORT` and `MAILBOX_PORT`; the app is then built with `NUXT_PUBLIC_API_BASE` and `NUXT_PUBLIC_CENTRIFUGO_URL` for them. To look
around yourself, give it another command: `tests/journey/stack.sh sleep 1h` leaves an empty copy of Trik open. The logs are in `/tmp/trik-journey` (`JOURNEY_DIR`).

A new step: words by their key (`t('orders.all')`), so a better wording doesn't break the night; what comes by itself is waited for, never reloaded; a
number people compare is read on both pages.

## What is not covered (#183)

| Left out | Why, and what there is instead |
|---|---|
| WhatsApp through 360dialog or Trik's own Meta app, and the other stores (EasyOrders, WooCommerce, Google Sheets, a store of one's own) | The journey connects the seller's own Meta app and Shopify only. The others are in Pest |
| Meta, Shopify and couriers as they really are | They are played. The first real app, number and shop are checked by hand (`docs/integrations`) |
| Every page's look in both languages | `pnpm visual` (about 500 pictures, 6 to 8 minutes): run it before a pull request that changes a screen ([visual-checks.md](visual-checks.md)) |
| The other pages' behaviour: orders and the confirmation board (but for their filters, saved views and live lists), campaigns, automations, settings, billing | Component tests in `tests/nuxt`; the journey passes through orders, the rules, shipping and branches once |
| Safari and Firefox | Chromium only |
| Trik HQ and the landing site | The landing has its own browser test of the visit counter (`apps/landing/tests/browser`); HQ has none |
| The mobile app | A skeleton so far |
