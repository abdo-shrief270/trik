# Changelog

All notable changes to this project are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org).
A version goes live when its GitHub release is published (see `docs/runbooks/deploy.md`).

## [Unreleased]

## [1.16.0] - Unreleased

The notes: `docs/releases/v1.16.0.md`.

### Added
- **Screens for branches** (#291; `branches`, off in production until it is turned on in Trik HQ). Settings › **Branches**: the shop's branches with the places and the team of each, who takes the rest, how many governorates have
  no branch, and a try-out of one address. A place another branch serves can't be chosen and says whose it is; a save sends only what was changed. The orders list has a **Branch** filter with its numbers, which saved views keep;
  an order's address shows its branch; the funnel splits by branch, in its spreadsheet by the branches' names. The branches follow a teammate's change by themselves. A guide in Arabic and English.
- `GET /v1/orders/counts` has `branch` (the orders of each branch under the other filters), and `GET /v1/analytics/exports/funnel` takes `by=branch`. No migration.
- **A robot is a seller every night** (`.github/workflows/journey.yml`; #183): on a copy of Trik with the real API, workers, database and live updates it signs up, connects WhatsApp and a Shopify store, gets an order,
  has it confirmed on WhatsApp, answers the customer, ships it, reads the report and tries a branch, in Arabic, on a phone and in English. Meta, Shopify and the courier are played on the same machine; nothing leaves it, and
  nothing touches the live site. The run's summary says which step broke (`docs/frontend/browser-tests.md`, "The journey").
- **Trik's edge can stand behind a front door that belongs to no app** (`front_door` in the server's settings, off by default; `docs/runbooks/shared-host.md`). Then a Trik deploy no longer pauses the apps behind that door.
  Without it nothing changes: the edge has port 443, and only Cloudflare may name a visitor's address.

### Fixed
- **Live updates that stopped for a minute** for somebody who looked at many orders. The profit of an order on the screen, read again with its every change, used up the same limit as the live connection's token, the "I am here" of an agent, their status, and even Connect Shopify.
  The first four have limits of their own now.
- The secret of a courier or payment gateway just connected says "Paste it into Bosta", not "bosta"; and beside a chat, an order that cost nothing yet to ship and advertise says 0, not -0.
- **The numbers beside the filters could be ten seconds old, and stay so.** The API keeps them for a few seconds; a page opened in that time showed the ones from before the last change until the next one
  ("3 orders" beside "All orders 2"). They are now asked for once more when a kept answer has run out: orders, confirmations and the inbox.
- **After about ten invitations in an hour, connecting a store could be refused for up to an hour.** The limit on invitations shared one counter with other limits of the same person and made it last an hour. It has its own now.

### Changed
- Laravel 13.49 and Guzzle 8.9. Settings › Features no longer promises "stock per branch", and the Help Center has a guide to branches.

### Security
- Fixed versions of packages with new advisories: league/commonmark and egulias/email-validator in the API (neither could be reached through Trik); node-forge, js-yaml, tar and ws among the build and test tools of the web apps and the status page.

## [1.15.0] - 2026-12-28

The notes: `docs/releases/v1.15.0.md`.

### Added
- **What the filters below ask the API.** `order`, `assignee`, `team`, `tag` and `number` of `GET /v1/inbox/conversations` take several values, comma-separated (`me`, `unassigned` and `none` among them), and `GET /v1/inbox/counts`
  the list's own filters: `total` is the list's length, and each group is counted under the others but not its own. The orders list, its counts and its export have `governorate` (several, and `none`), the board and its
  export several governorates and risk bands, all of them `placed=today`, `yesterday` or `last_7_days`. Saved views have `shared`, and `/v1/order-views` keeps those of orders and the board. One value means what it always did. Two
  small migrations: a column with a constant default on `inbox_saved_views`, and the new table `orders_saved_views`. After a rollback the previous release shows an error for a view with several values, but the
  whole queue for one with several order groups (`docs/releases/v1.15.0.md`, "Rolling back"). The inbox's numbers without filters take a third of the time (55 ms instead of 150 at 11,000 open conversations).

### Changed
- **Filters that add up, on every daily list.** In the inbox only one could be on: WhatsApp, or awaiting confirmation, or a teammate. Now the queue is the one choice, and everything under **Filters** adds to the others and
  to the queue; a second press takes it off. Every filter of the inbox takes several choices (a WhatsApp number and Instagram, two teammates), and the numbers beside them follow the other filters: each says what the list shows
  after a press (999+ from 1,000). What is on shows as chips above the list with **Clear all**, which leaves the queue as it is; an empty list says how many come back without each filter. On a phone the queues are tabs and
  every filter is in one sheet with a search and "Show 4 conversations". Old links and saved views open as before.
- **The same on orders, confirmations, customers and the workspaces of Trik HQ.** Orders get **Placed** (today, yesterday, last 7 days), **Store** and **Governorate** (several, the busiest first, and the orders without one);
  confirmations every governorate and any risk bands together; customers their tags. A filter typed in the search of orders or customers is offered under the box. The confirmation board's filters and HQ's are now in the page's
  address, so Back and a kept link open the same list.
- **Saved views on orders and the confirmation board too, and shared with the team.** "Save this view" says what is kept and who can change it before you save. A shared view shows who shared it, opens with each person's own
  permissions, and appears on the team's screens by itself. Only its author changes it; shop owners and admins can delete it. A search is never shared. "Today" in a view is the day it is opened. The inbox's views now keep the channel.
- **The same server takes about twice as many customers' messages a second** without the Go services: a test machine with 4 CPUs went from about 280 to 750 (ADR 0017 has every run). A message took PostgreSQL 52 trips and 16 plans, now 13 and about 2; what Meta sends to
  Trik's own address is stored with one statement before a request is built for it, and the drain keeps its statements' plans, tells the browsers in one call on an open connection, and builds a listener only
  when it has something to do. Order, "nothing lost or doubled" and what a killed worker leaves behind are as before. One migration: a new function, which v1.14.0 doesn't know; both releases work beside each other.
  No Ansible run. `WHATSAPP_SHORT_INTAKE=false` (`app.env`) sends every delivery the usual way again.
- Every query of the API and the workers is one trip to PostgreSQL instead of three.
- The load test's table says what one event costs, in CPU, statements, plans and WAL.

### Fixed
- **The side panel on a tablet closed at every tick**, so two filters needed two trips. It stays open until a queue or a page is chosen.
- **A total could be another list's.** The orders page showed the total of the filters before until the new count arrived, and the confirmation board's risk and governorate numbers counted every order still to
  confirm, not the open tab's. A total now waits for its own count, and those numbers show only when the list would show that many.
- **"All customers" left the filters on** while its address had none.

## [1.14.0] - 2026-12-27

The notes: `docs/releases/v1.14.0.md`.

### Added
- **The guide "Pay Meta for messages"** (#137, part), in Arabic and English: how a seller adds a card at Meta, what is free and what costs money since 1 October 2026, and what stops without a payment
  method, from Meta's own pages as they were on 27 December 2026. Linked from the WhatsApp step of the setup and from Settings › Message costs; the setup step no longer says that replies are always free.
- **A bot check on sign-up and password reset** (#364): Cloudflare Turnstile, off until its keys are set. Usually nobody sees it; a visitor Cloudflare is unsure about ticks a box. When Cloudflare's
  script can't load, the form says so and what to do. Also on an invitation's sign-up and on "Forgot your password?" in Settings › Security, which ask the API for the same. The site key is a
  setting of the server (`turnstile_site_key`, no new build): the edge gives it to the app and only then lets the app load anything from Cloudflare. Ansible refuses to turn the check on without
  both keys. The owner's steps: `docs/runbooks/bot-check.md`.
- **"It may have arrived" is settled when WhatsApp reports on it.** A message whose answer never came had no id, so its receipts matched nothing. Now Trik's own id of the message goes along with it
  (`biz_opaque_callback_data`) and Meta gives it back with each receipt: the campaign's send becomes delivered or read, with its cost, and a single message that WhatsApp already reported on isn't sent a second
  time. Laravel and the Go dispatcher alike; numbers on Meta only, 360dialog doesn't document the field. No migration and no setting.

### Changed
- **The free time after an ad follows Meta: up to 7 days, no longer 72 hours** (Meta's change of 28 September 2026). Trik starts with 72 hours, because "up to" is no promise, and writes the real end as soon as Meta says it with the
  first message sent to that customer. The chat's **Free** marker, the reason beside it and a campaign's estimate use it; the cost report already followed what Meta says about each message. The guides say the same. One
  migration: a column without a default on `inbox_conversations`.
- **Tests and releases survive a moment without Docker Hub:** an image that can't be pulled is asked for again, five times in the tests of the Go services and the load test (`infra/production/test-images.sh`), three
  times by `deploy.sh`.
- **The seller app's browser tests run on every change of `apps/web`** (#183, part): the 20 tests of the inbox, its templates and its order form, in Chromium against the built app, beside the other
  checks. The one that failed on `main` asked for what the app gave up on purpose: a reply refused because the 24-hour window just closed now has to stay in the chat as "Not sent", and
  to go out under the same key when the customer writes again. What isn't covered: `docs/frontend/browser-tests.md`.
- **trik.chat for search engines and shared links** (#176): `sitemap.xml` with every page in Arabic and English, `robots.txt`, a picture of its own for each page when its link is shared (the prices on the
  pricing page's), and structured data: who Trik is, the plans' prices in EGP, and the pricing page's questions. Only what the pages say: no ratings, no invented numbers. No setting and no owner's step;
  telling Google Search Console about the sitemap is optional (`apps/landing/README.md`).
- **Announcements, maintenance mode and features reach open screens within a second or two**, without a reload: publishing, ending, a planned beginning or end, a feature turned on or
  off for one shop or for all, a workspace suspended or active again. Announcements took up to five minutes until now, features a reload. The API only says "this changed"
  (`Live`, `docs/architecture/notes/2026-12-live-updates.md`) on two channels every member is on; the app reads it again. No migration, no setting. With the next Ansible run Centrifugo also
  keeps these messages for five minutes (`centrifugo.json`); until then the app reads what it shows again after every reconnect.
- **Every list, number and state in the seller app follows changes by itself**, within a second or two and whoever or whatever made them: orders and their counts, confirmations, the call queue,
  deposits and payment links, courier news and returns, campaigns and their counters, automations and runs, customers, segments, deals and tasks, products and stock alerts, templates' approval,
  numbers, stores and their imports, exports, comments, deliveries of webhooks, knowledge the AI reads, plan and invoices, team, roles, answers from Trik support, and the ticks of a message (sent, delivered, read; every 30 seconds until now).
  Reports and summaries follow every half minute to two minutes. A write to a table of `config/live.php` tells its area after the commit, twice at most in two seconds however many rows
  (an import, a campaign); the message holds no id and no name. A new table or a new screen without this fails a test. Forms are left alone while somebody types.
- **A role hears only what it can see**: a channel per part of the shop, and somebody who sees only conversations or only orders gets that half of the inbox's events. A role that changes, or a member
  who is removed, takes effect on open screens at once, with the menu and the live channels.
- A customer's page of an order or a payment link reads again every 15 seconds while it is open and something can still change; until now only when they came back to it.
- **Trik HQ follows changes too**: the desk and its tickets, announcements and maintenance, features and releases, incidents, deletions, alerts, workspaces, people, plans, staff, the audit log, the
  lab, reels, and the numbers in the menu. The desk took up to 30 seconds, most of the rest a reload. HQ connects through its own address (`trikhq.cloud/connection/websocket`, behind Cloudflare Access;
  in the edge's image, no Ansible run), with a channel per area the role can see. It reads again only what changed, as every admin request is a row in the audit log, and a page nobody touches no
  longer keeps its session alive.
- The app says quietly when live updates are away for more than ten seconds, and asks every minute until they are back.
- **An import or an export no longer holds up messages, orders and live updates.** Jobs that take minutes (a store's first import, exports of orders, customers and data, a customers' file, the search
  for duplicates, the media sweep) wait in a queue of their own, `long`, and at most half of the workers have one at a time. With two workers, two of them at once stopped everything else for as long as they
  ran: a message that arrived meanwhile showed 20 seconds late behind two jobs of 20 seconds, and an import may take an hour. The other side of it: with two workers an export waits until another long job is done.
  The workers' command stays as it is; HQ › Health has a row for the queue. An alert tells
  when something has waited there for 3 hours. **Going back to v1.13.0:** it doesn't read `long`; one command has what waits there done (`docs/runbooks/rollback.md`).
- An idle worker looks for work five times a second instead of once, so a message or an order shows about half a second sooner.
- **Campaigns go out at the number's own rate from one worker.** A worker had one message on its way to WhatsApp at a time, about six a second; now it has as many as the number's rate and WhatsApp's answer time need
  (18 at 150 ms, 100 at most) and keeps an ordinary number at 76 a second, 95% of Meta's 80. The database gets a batch where it got a transaction for each message. Everything else stays: nobody
  gets a message twice, also when the worker is killed (what was on its way counts as "may have arrived" after 2 minutes), a cancel, a throttle or a suspension stops within a tenth of a second or so, and sellers take turns. For Meta and 360dialog. No
  setting, no migration, no Ansible run. `WHATSAPP_BROADCAST_DRAINS` (8) stays the most jobs of one campaign: one for every 2,000 messages now, not for every 200.
- **A slow or hanging WhatsApp keeps no worker from customers' messages.** A campaign makes way within about a second and leaves its open calls behind; their answers are written down between the next jobs. Before, a
  customer could wait for one answer, up to 15 seconds.
- **One clock per number for everybody who sends from it**, single messages included: they didn't count against Meta's limit before.
- A campaign's message is no longer given up because WhatsApp throttled the number five times.
- The load test can let WhatsApp answer slowly or never (`ANSWER_MS`, `HANG`).

### Fixed
- **A customer who writes a stop word stays opted out, also while an import with their number is being saved.** An import of opt-ins that met the stop word at the very same moment didn't see it and could store
  the opt-in after it, so they would have got campaigns again. The same for a team member's grant of that moment, and for a customer with two merged numbers. What was already stored isn't changed by this
  release: a customer's page shows their consent and its history. Imports, chats, merges and erasures now also take customers in one order; an import with numbers of several lengths (Egypt and Kuwait) and a chat could
  stop each other, and one of them had to begin again or failed. When a merge of two customers is undone, what they refused while they were one now holds for both.
- **A shop's customers behind one mobile network can all open their payment and tracking pages.** The pages read again every 15 seconds since this release, and the limit was 60 reads a minute for everybody at one
  address, so about the sixteenth saw "too busy". Now a minute allows 60 reads of one link and 1,200 of one address; wrong links are counted apart, 300 a minute per address, and above that a link the address hasn't
  opened is refused without looking it up. The same for chat links, campaign links and the website button (`CHAT_LINKS_PER_MINUTE` is 1,200 by default; 60 wrong codes a minute), where a campaign's customers met the same limit, and
  for opening the website chat (`WEBCHAT_SESSIONS_PER_MINUTE`, 300).
- **Trik HQ no longer reads the health of the servers every minute on each open tab.** It is told when an alert or a scheduled task changes its state, and looks by itself every five minutes (Health: every 15 seconds,
  as before). In the audit log an open Health or Operations page is one view, a row per session, address and browser every 15 minutes, not one per read.
- **What search engines show of trik.chat says only what every shop has.** The home page's description promised a deposit for risky orders and the real profit of each order; both are off until they are turned on for a shop. So did
  the features page's (refusal risk, store connectors) and "How it works" (connect your store).
- **An import of phone numbers that opted in doesn't get slower with every thousand** (`POST /v1/contacts/consent/imports`): for the numbers it had just created it read all consents of the shop, once per 1,000 numbers, until
  PostgreSQL had analysed the table. 50,000 new numbers took twice as long as they do now.
- **The seller app's first page no longer stays white when one of its scripts doesn't arrive** on a weak connection: it says "We can't reach Trik" with **Try again**, in Arabic or English, at once when a
  script failed and after 20 seconds when nothing came. It is a few lines inside the page itself, so it needs nothing that could be missing too. The same when the file with the
  app's texts is the lost one: until now the app opened with the names of its texts on the buttons (`auth.signIn`).
- **A build file that isn't there is no longer kept for a year** by Cloudflare and browsers (trik.chat, the seller app and Trik HQ): an old tab asking for the release before could leave that answer
  behind, and after a rollback to that release its pages would have stayed broken.
- **A stored message is always sent, or marked failed.** When a process was killed between storing a message (a reply, an order confirmation, a reminder, a deposit request, a one-time code) and queueing it, or the
  queue was away at that moment, the message stayed "queued" for two hours and was then marked failed. Now its sending is stored with it: it goes out with the customer's next message, before that one, or within a
  minute, once (`queue:resume-stored`, every minute). On WhatsApp, Messenger, Instagram and for codes by SMS. What is too late is failed instead (`send-too-late`): a code after its 10 minutes, a welcome, away or AI message
  after 10 minutes, everything else after 2 hours. One migration: the table `queue_stored_jobs`.
- **Replies on Messenger and Instagram keep their order**, as on WhatsApp: a retry of the first no longer lets the second go before it.
- **Nothing that a Messenger, Instagram or website chat message sets off is lost** when a process is killed right after storing it: the rules of a comment, the note to the teammate whose conversation it is. As on
  WhatsApp since v1.13.0.
- **The AI agent never leaves a customer without an answer when it stops in the middle** (its worker was killed): about a minute later the chat goes to a person, with what the customer asked and what the agent had
  already changed. It stayed "pending" before, and nobody was told. The agent is off in production.
- **A one-time code by SMS goes out once**, also when its worker is killed at the gateway or the gateway gives no clear answer (`developer_otp_codes.sms_claimed_at`). No SMS provider is connected yet.
- **Lists that stood still while a lot was going on:** a screen waited for the end of a burst of updates before it read again, and during a campaign or an import there was none. It now reads at
  least every two seconds.
- After the device slept, a dead connection is noticed at once instead of after up to half a minute. A connection refused once (an answer 503 during a deploy) is asked for again; until now live
  updates stayed off until a reload.
- While Centrifugo doesn't answer, requests and jobs no longer wait a second each for it.
- **Webhooks to developers' and stores' addresses go out within seconds even when another address is away.** They were sent one after the other: an address that didn't answer held up
  every other one for ten seconds per event, and a job that hung on it six times was stopped half-way. An address that gets no answer, or says "not now" (429, 502, 503, 504), now rests for a minute
  with what waits for it and what happens meanwhile (a test or "send again" goes at once); one that is slow to answer comes after the others. A store's address gets its events in order whatever the number of workers (developers' addresses did already). The first retry comes after one minute,
  not up to two. No setting, no migration.
- **Trik HQ counts a shop's orders up to 1,000** on its Summary and Start tabs ("1,000+" beyond), instead of all of them on every open. `more` says so in `GET /v1/admin/workspaces/{workspace}/start`; when the first order
  was confirmed is said up to there.
- **Redis going away costs a campaign no answers.** What WhatsApp said is written down first, and a worker that ends because Redis is gone waits for its last answers.
- An answer that finds no message to be written to is reported.

## [1.13.1] - 2026-12-27

v1.13.0 with one correction. The notes: `docs/releases/v1.13.1.md`.

### Fixed
- **Work that meets a database outage goes on correctly, or stops with an error.** A connection that was opened again while PostgreSQL was still starting could lack the workspace it worked for, and what it wrote
  was lost without an error. Such a connection isn't used any more: it is opened again with its workspace, or the work stops with an error. No setting and no migration.

## [1.13.0] - 2026-12-27

The notes: `docs/releases/v1.13.0.md`.

### Added
- **Which reel or post brings people to WhatsApp** (#177). A link such as `trik.chat/?r=reel1` names its reel; the visitor's WhatsApp message says it ("Hi Trik, I found you through reel1"), and
  Trik HQ › Reels and posts makes the links and shows visits, pages, WhatsApp presses and their rate for 7 and 30 days. The site counts by itself, as daily totals: no cookie, no address,
  nothing about a visitor, so no consent banner; bots and people who ask not to be tracked are left out. The privacy page says so (version 1.2). The counts go through the site's own address
  (`POST /v1/site/events`), so its Content-Security-Policy stays as it is. One migration: a new table on the catalog, safe while the release before serves. No setting and no Ansible run.
- **The store hears what was agreed with the customer** (#111, #116, #191). Items, quantities, sizes and the delivery fee changed in Trik go to the Shopify order as an order edit (removed items
  back in stock) and to the WooCommerce order; Google Sheets rows follow, custom stores get the webhooks `order.items_changed` and `order.payment_changed`, and EasyOrders, whose API can't change
  an order, gets a private note. Each change once, never over something changed in the store meanwhile, and only when the product is certain and the total is the agreed one: otherwise the order's
  timeline says what to do by hand. Two new switches per store, on by default: changed items, and what the customer paid. Shopify needs the permission `write_order_edits`: a store connected
  before has to connect again.
- **A paid deposit reaches the store**, so that the courier asks for the rest: a payment on the Shopify order (Shopify takes part payments on Shopify Plus only), elsewhere a note that says what is
  left to collect, with a tag in Shopify and custom fields in WooCommerce.
- The order's timeline says when a courier was booked for another amount than the one to collect now.
- **Nobody confirms what isn't there** (#199), with the duplicate and fake order checks (`order_checks`): when a customer says yes (the button, the shop's thank-you page, the AI agent, a paid
  deposit) and the store says an item is sold out, the order goes to the team instead of being confirmed, no deposit is asked for, and the customer hears that it is being checked. A person can
  still confirm it on purpose; the timeline keeps it. A store that gives no stock, or an old number, never stops an order, and neither does the last piece when this order has it. A switch in the
  confirmation rules, on by default. `orders_orders.stock_accepted_at` marks an order sold knowingly without stock.
- **The order form inside a chat takes real products** (#112). The agent finds a product, taps its size and colour, and Trik does the rest: the price, the delivery fee from the shop's rates, the
  total and the customer's last good address. Cash on delivery, a deposit first, or paid: one button saves the order, and the customer gets one message (a paid order sends none, and the button says so).
  A product that ran out is a warning with the sizes that are there; the order can be sent knowingly, and then says that it was sold without stock and by whom. A discount, and a delivery fee
  where no rate covers the place, are typed, and the order's history says who gave what. Without products in Trik (EasyOrders sends none) or with `chat_commerce` off, lines and the fee are typed.
  The deposit is filled in from the shop's settings and follows the total until somebody types one, a place without a rate is changed right there, and the English screen names areas in English.
  An unfinished form waits in its tab, a weak connection loses nothing, and one form never makes two orders, nor calls the piece it took itself sold out. API: `GET`/`POST …/order-form`, `POST …/order-form/quote`.
- **Products show their pictures** in that form, brought through Trik as small thumbnails: no page loads anything from a shop's own site (`GET /v1/catalog/pictures`), a phone's photo the way it was taken. The API's image now has PHP's `gd`.
  Three migrations: a new table, two nullable columns and an index (built concurrently) on `selling_carts`; v1.12.0 keeps working with them.
- **Start a shop from Trik HQ.** A workspace has a new tab, **Start**: one button turns on the 13 features a new shop needs (12 without a store, 14 with WooCommerce or their own website), with one
  reason and one code; the ones that can't be turned on say why, and pressing again does only what is left. Beside it, what the shop still has to do, with dates and a guide link to send, and what is
  not possible yet, read from the server's settings. Opening it calls nothing outside Trik: whether a message made in Meta's own pages is approved is asked when staff press **Ask WhatsApp**. The rules of "who wins" stay: an emergency off, a feature turned off for that shop and one its plan doesn't have are respected
  (`docs/runbooks/feature-rollout.md`, "Start a shop"). API: `GET` and `POST /v1/admin/workspaces/{ws}/start`.

### Changed
- WooCommerce: a fixed address is written to the order itself, not only in a note.
- The store API's orders carry `items`, `payment_method`, `amount_paid` and `amount_to_collect`.
- Confirmation and change messages ask for what is left to pay, not the full total, once a part is paid.
- **The setup steps have one source.** The seller's home page and guided setup read them in one request (`GET /v1/workspace/setup`) instead of up to eight, and Trik HQ shows the same ones. The step
  "confirmation message approved" now needs a message that can ask for a confirmation: Meta's own `hello_world`, approved on every account, ticked it before. An invited team shows as waiting.
  One migration: a nullable column (`confirmation_settings.enabled_at`), safe while the release before serves. No setting and no Ansible run.
- PostgreSQL ends the session of a killed client also in the middle of a long statement (it looks every 2 seconds) and when the client's machine is gone (a minute).
- The load test's table says how long customers' messages waited after each kill, and a run started by hand can choose what is killed.

### Fixed
- **A store's update no longer puts money already paid back on the cash to collect**: an order paid online, or with a discount for it, went back to the full amount, and the courier would have asked
  for it again. A second deposit no longer forgets the first, a deposit paid in Shopify itself counts, and items added to a prepaid order are collected instead of given away.
- A write to a store that every retry failed at is now on the order's timeline; it ended in silence.
- A fixed address no longer overwrites one that was changed in the store meanwhile.
- The order page called an order short of stock when it held the last piece itself.
- **An open chat no longer stays empty when one answer is lost.** On a weak connection, or when the server asked to wait, the chat and the new order beside it stayed blank until a reload. What the
  person may do is asked for again by itself, and the screen says so meanwhile, with a button to try again.
- An address's area list no longer shows the areas of the governorate chosen before while the new list is loading.
- A Shopify variant whose stock isn't tracked, or that is sold without stock on purpose, no longer counts as out of stock; WooCommerce products with backorders neither.
- **When a worker is killed, the customers of its number no longer wait for a minute or two.** The lock that keeps a number's messages in order stood for up to 75 seconds, and nobody came back before
  the next message or the minute's sweep. The lock now ends with the worker's database session, and a second look follows each delivery until it is processed: the messages go on within about
  4 seconds. A slow worker still never loses its number, and order, nothing lost and nothing doubled hold as before. Deploys and rollbacks need nothing: the lock of the
  release before is respected both ways. The reactions of a customer with several messages in the dead worker's batch no longer wait a minute either.
- **A job whose worker was killed comes back after about a minute instead of an hour**: a customer's "confirm", a reply, an order confirmation, a campaign's next messages. Each job is kept for the time it may run,
  and then handed on only when its worker is really gone, so an export or an import never runs twice side by side. A reply that was stored as sent isn't sent again. No setting; the
  workers of the release before can run beside it.
- **A scheduler killed in the middle of a command no longer stops that command for a day** (campaigns, confirmations, payments and about thirty others; a deploy could do it). Each has its own time now, 5
  minutes for those that run every minute.
- **A customer's tap on "confirm" is never lost any more when a worker is killed at the wrong moment**, nor an automation, the welcome message or the AI agent's answer. What a message sets off is now stored with the
  message and queued right after; before, a worker killed in between left the message in the inbox and nobody did the rest. When one part of Trik fails on a message, the others still get
  theirs. One small new table (`whatsapp_reactions`), safe while the release before serves.

## [1.12.0] - 2026-12-26

The notes: `docs/releases/v1.12.0.md`.

### Changed
- **The pricing page of trik.chat shows the prices** instead of "Ask on WhatsApp": each plan's price a month in EGP, its orders, what an order over them costs, people and numbers, 15% off paid
  yearly and the 14-day trial. The plan finder recommends the cheapest plan for a month's orders, extra orders included. Every plan has every feature, and the site and the seller guides no
  longer say otherwise. Its FAQ no longer promises cards, wallets, Fawry and tax invoices: online payment isn't available yet, and it says so. A seller keeps their number, but it leaves the WhatsApp app on
  the phone: the site said both could be used together. A test compares the prices with the API's.
- **Campaigns no longer hold up customers' messages.** A campaign's jobs shared one queue with everything else, up to 30 seconds each: with production's two workers, one of 420 messages
  made customers' messages wait 29 seconds for the inbox (p95). They now wait behind everything else in a queue per campaign, which the same workers serve when nothing else is due; a run makes way
  after a second, and sellers take turns. No setting and no step on the server. HQ › Health shows the row `campaigns`.

- **A campaign message is never sent again when WhatsApp gave no clear answer** (a timeout, a lost connection, a gateway's error): the customer may have it. It counts as failed, with its own reason on the
  campaign's page, as with the Go dispatcher; about one customer in 2,000 got such a message twice. What WhatsApp certainly didn't take is still tried again, and so are order confirmations and replies.
  While WhatsApp is failing, a campaign waits instead of giving up its messages one by one.

### Fixed
- **A campaign's numbers stay right when a worker is killed.** Up to 30 seconds of sends were missing from them, and the campaign was "sending" for ever. A send and its counter are now written
  together, and `whatsapp:sweep` counts campaigns with wrong numbers again.
- The last message of a campaign no longer waits five minutes when WhatsApp asked to send it a moment later: its job came back up to a second too soon, found nothing and ended.
- A customer erased while a campaign's message to them was still waiting no longer leaves the campaign "sending" for ever: that message counts as cancelled.

### Security
- nesbot/carbon 3.17.0: long localized dates and durations could take quadratic time to parse (GHSA-5cvh-686p-h46c, GHSA-3hfg-7jjg-93f8, published 2026-12-26);
  it also stops a crafted serialized `CarbonPeriod` from running code (GHSA-wmq3-qcp5-6wrg), which Trik never unserializes.

## [1.11.0] - 2026-12-25

The notes: `docs/releases/v1.11.0.md`. The Go services are in it, switched off.

### Added
- **Production's setup for the Go services** (#353, ADR 0017), off by default: a server that does nothing keeps exactly its containers and needs nothing new in the vault. With
  `go_services: true`: Redpanda in production mode on an internal network, a user per service with the rights it needs, the three services and `whatsapp:wake`, built and shipped with each
  release, with their database users, health checks and limits. `go-services.sh` checks, starts and switches; giving receiving back to Laravel waits until everything accepted is
  stored, so no customer's messages change places, and no switch restarts the edge. `deploy.sh` handles releases without them. Runbook for the owner:
  `docs/runbooks/go-services.md`; notes: `docs/releases/v1.11.0.md`.
- Trik HQ › Health and the owner's alerts know the Go services: one that doesn't answer, records that wait or were put aside, refused deliveries, retries without end, too little disk.
- **The load test they must pass before they are used** (`tests/load/peak`, `docs/runbooks/load-test.md`): two rented servers, one plays Meta, up to 15,000 events a second, each service,
  Redpanda and PostgreSQL killed on the way, and a check of every message. It has not run at that rate yet: no speed is proven. A small one runs in CI for each change, and there the check is tested too: what the run left is broken in 30 ways, and it must see each.
- **The receiving path in Go** (ADR 0017, #95, #96): `webhook-intake` takes Meta's deliveries at Trik's own address and answers once Redpanda
  has them on disk; `message-writer` stores them for many workspaces in one insert, in the order they came, customers' messages apart from campaign
  statuses. `php artisan whatsapp:wake` wakes the drain at once. Laravel and Go are held to the same file of odd deliveries, and a CI job kills the writer and
  Redpanda in the middle of the work.
- The database role `trik_ingest`, which can call three functions and read no table (`go-services.sh roles` makes it).
- **Campaigns through the Go dispatcher** (feature `go_dispatcher`, off everywhere; #97, ADR 0017): Laravel plans a campaign 20 seconds at a time and
  `services/dispatcher` sends it, each number at its own rate and each message at most once, also when it is killed in the middle, joined by a second
  one, or switched off during a campaign. Needs Redpanda and the database role `trik_dispatch` (`infra/postgres/dispatch-role.sql`); runbook
  `docs/runbooks/dispatcher.md`. Two migrations, both safe while the release before serves: a small table with functions, and an index on
  `whatsapp_broadcast_sends` built concurrently.

### Security
- Five of Trik HQ's database functions could be called by any database role. Only the app's role can now.
- PostgreSQL's log no longer holds the values of slow statements and of errors, which can be customers' phone numbers and messages. A new database has it from the start; an existing server
  needs one command (`docs/runbooks/database-roles.md`).
- **WhatsApp's message ids no longer reach the logs, the error tracker or HQ's list of failed jobs.** An id holds the customer's phone number in base64. A line shows `wamid_` and
  12 letters instead, the same ones for the same message, made with `APP_KEY` so that nobody can work back to the number (`docs/runbooks/observability.md`). Lines written before stay as they are.

### Fixed
- **A deploy or a restart can no longer leave Trik without its edge.** The edge's fixed address was one that Docker could give to another container first, as in the deploy of v1.9.2; now it is
  `172.30.0.250`. A deploy whose way back fails too is recorded as such, not as rolled back.
- **A status that WhatsApp sends before Trik has stored its message's id is no longer lost.** The ticks in the chat, a campaign's counters and the cost meter stayed too
  low then. It can happen today, and more with the Go dispatcher, which stores ids in batches. It is kept for some minutes and applied as soon as the id is there. One new small table
  (`whatsapp_early_statuses`), safe while the release before serves.
- A reply to a customer is no longer failed because WhatsApp paused the number again and again, as it can during a big campaign: it waits, up to two hours.
- Two workers with the same messages, statuses of the same messages, or messages of the same campaigns no longer wait for each other until PostgreSQL stops one
  (a deadlock; it was tried again, nothing was lost): what they share is locked in one order.
- A campaign on a disconnected number no longer uses up its messages one by one: they wait until the number is connected again.
- A campaign message whose worker died at the provider could be taken again in the instant its lease ended, and sent twice.
- A workspace's numbers stop receiving before the workspace is deleted, so a delivery for one never waits for a long deletion.

## [1.9.2] - 2026-12-25

The notes: `docs/releases/v1.9.2.md`. It was prepared as 1.10.0; that number is not used.

### Fixed
- **Messages keep their order.** With two workers, a customer's later messages could be stored and answered before the earlier ones, "confirm" then "cancel"
  could be applied the wrong way round, and a second reply could leave before the first. Now a number's messages are taken in one batch at a time, what a
  customer's messages set off runs in their order, and replies to a customer leave in the order they were written, retries included. A message that
  WhatsApp delivers late goes where it belongs in the thread, on open screens too, and a button pressed earlier but delivered later no longer undoes a newer
  answer. A reply that can't be sent for ten minutes while a later one waits is marked failed instead of arriving after it. What can't be guaranteed is in
  the WhatsApp module's README, "Message order".
- The inbox sends the parts of a long text, and quick replies, one after the other; when one is refused, those after it wait for "Try again" too.
- Developers' webhooks reach each address in the order things happened.
- **Incoming messages and statuses are applied about three times as fast**: most of the time went into work that no message needed.

## [1.9.1] - 2026-12-24

The notes: `docs/releases/v1.9.1.md`.

### Changed
- `pnpm visual` fails when an open menu, help bubble or tooltip is covered or outside the window, and `--sweep` opens every one of them on each page.

### Fixed
- **Menus no longer open under something else.** In Trik HQ the account menu and the icons' names opened behind the side panel, on every page; on
  the deals board "Move" opened under the next cards; the "new feature" tip lay over the account menu. The rail is a layer above the
  columns beside it, an open menu rises above its row or card, and menus and the period picker stay inside the window. On a small laptop the
  inbox's filters no longer push the page's top bar away.
- HQ's account menu shows the theme as three icons: in English their names were cut off.

## [1.9.0] - 2026-12-24

The notes and the deploy checklist: `docs/releases/v1.9.0.md`.

### Added
- **A seller's own Meta app** (feature `own_meta_app`, off in production): a number connected with the seller's own app on Meta now receives too.
  Each app has its own callback address, verify token and app secret, checked with Meta before they are saved and kept encrypted. Trik sets the address at Meta
  where Meta allows it, and shows it to copy where not; "Waiting for the first message" turns green when a signed message arrives. A new token or secret, a move
  from Trik's app or 360dialog and back, and disconnecting keep the same number and its conversations. Guide: "Use your own Meta app". What Meta allows:
  `docs/integrations/own-meta-app.md`.
- **Trik's pages inside a store, the API** (feature `store_pages`, off in production, needs `commerce`):
  `/v1/store-pages/*` for the WordPress plugin and the Shopify app. A connected store reads its day (the same numbers as the
  board and the reports), the orders that need a call, its connection and set-up, and where each of its orders stands; changes
  the few confirmation settings that matter (with a revision, 409 on somebody else's change), sends a confirmation again, sends
  a test, and gets the thank-you page's "Confirm on WhatsApp" link, whose code works once and only from the order's own phone.
  Store API keys have two new scopes, `pages:read` and `pages:write`. Existing keys and stores are unchanged.
- **The WordPress plugin 0.2.0** (behind `store_pages` for the page inside WordPress): connect WooCommerce with one button and no key to
  copy (`/connect/woocommerce` in the app, `/v1/commerce/woocommerce/plugin/*`: a one-time code with PKCE, swapped server to server); the
  shop's day, a Confirmation column in the orders list and a box on every order; "Confirm on WhatsApp" on the thank-you page and a WhatsApp
  button, each off until the shop turns it on; carts from the block checkout, and from the classic one when the phone is typed last; Arabic and
  English. Installs of 0.1.1 keep their key and their carts. Sellers download it from Settings › Stores (`/downloads/trik-woocommerce.zip`, built
  with the app from the same commit).
- **Trik inside Shopify** (#334, part of #337; feature `store_pages`, off in production, and nothing without
  `SHOPIFY_EMBEDDED_APPS`): the pages in the Shopify admin (first time, every day, confirmation rules, when the connection breaks), in
  Shopify's own components, Arabic and English; a box on every order ("can I ship this?"); "Confirm on WhatsApp" on the thank-you page; a
  WhatsApp button for the shop's theme, with no code. On a host of their own, `embed.trik.chat`: the only pages of Trik's that can be framed,
  each by its own shop's admin. Nothing is deployed to Shopify yet: the owner's steps are in `docs/integrations/shopify-pages.md`.
  - A shop that opens the app before it has a workspace is linked from both sides: agree in Trik, then type six digits in Shopify.
  - A store connected before gets the pages with no new approval (Shopify's token exchange).
  - The App Store listing in both languages, the review checklist, and a proposal for billing through Shopify (ADR 0016).
- **Shopify tokens that expire**: Shopify requires them of every app created since December 2026. Trik now asks for them, from its own
  Connect too, renews them before they end, and once a month for a quiet store. Stores connected before keep their token.
- **A Shopify store is no longer disconnected by a refusal that isn't about it**: when Shopify refuses Trik's server or app (403: the IP allowlist, a
  missing scope), the store stays connected and shows the problem. Only a refused token means the app was removed.
- Trik remembers when a WhatsApp number was disconnected (`whatsapp_numbers.disconnected_at`).

### Fixed
- **Replies to a number connected by hand on Meta's Cloud API never arrived**: they are signed by the seller's app, and Trik checked them with its own app's secret.
  Such a number keeps sending, says it can't receive yet, and needs two values more (feature `own_meta_app`).
- An access token that Meta quotes in an error is no longer kept with the failed message.
- A member with a custom role who connected a store (Shopify, EasyOrders, WooCommerce, Google Sheets) got an error when the store
  sent them back to Trik: their permissions could not be read outside the workspace.

## [1.8.0] - 2026-12-24

The notes and the deploy checklist: `docs/releases/v1.8.0.md`.

### Added
- **A new look for everything Trik shows** (#610 to #622): the seller app, Trik HQ, trik.chat, the status page and every
  email, in Arabic and English, for desktop, tablet and phone, in a light and a dark theme (light, dark or "same as my
  device" from the account menu; the website and the status page follow the device).
  - **Shell** (#610): a slim icon rail, a side panel and an end panel; the phone tabs Home, Inbox, Confirm, Orders and More;
    a command bar (Ctrl+K, Cmd+K) with every page and the usual actions; a notice when the device is offline.
  - **Home and orders** (#612): "Do next", sorted by what loses money first; the confirmation board, the call queue, orders,
    the order page and new order redrawn. New: delivery rescue, returns and exchanges (`/orders/returns`), handing orders to
    couriers together and printing their labels (`/orders/labels`), a risk estimate while a new order is typed.
  - **Inbox** (#613): queues, tags and saved views in the side panel, the customer beside the chat. New: comments
    (`/inbox/comments`), duplicate customers (`/contacts/duplicates`), a notifications panel, files, payment links and
    suggested replies in a chat, and the website chat's own page (`/widget/<key>`).
  - **Customers** (#616): the list, the customer page and the import redrawn. New: segments, deals, follow-up tasks, and
    products with back-in-stock alerts.
  - **Growth** (#614): campaigns on one page with a live preview, consent on its own page. New: automations (list,
    builder, runs), the guided setup (`/setup`), a page for every way a WhatsApp connection can stop, and pages that explain
    a feature that is locked, new or coming soon.
  - **Settings and billing** (#617): every section redrawn, with one save bar that never loses a change silently. New:
    payments, AI agent, selling in chat, developers, features, product costs, website chat, social channels.
  - **Reports** (#619): a new overview; new profit, couriers and ads reports, the live team view, quality reviews, targets
    and commission.
  - **Trik HQ** (#618): redrawn, with its own command bar. New: Features, Releases, and Plans and features.
  - **Sign-in, support and customer pages** (#621): redrawn; an access request can be answered in the support chat. New: a
    Help page and the customers' pages for a payment (`/pay/<token>`) and an order (`/track/<token>`).
  - **Emails** (#620): one design, in the reader's own language instead of both, readable on phones and in dark mode, with
    nothing loaded from outside. `SITE_URL` and `HQ_URL` (optional) are what they link to.
  - **Joined to the new APIs** (#622): order chips, filters and events in the inbox, live counts, search, exports, net profit
    per order.
  - **Last wiring** (#625): nobody saves over somebody else's change to an automation, a chat's owner or a feature; the billing
    page says a payment is received only once the gateway has said so; a shop with `customer_pages` chooses the courier's
    tracking page or Trik's; the tracking page shows what is left to pay the courier; saved inbox views keep their sort.
- **Products from a chat** (#626; flags `chat_commerce` and `interactive_messages`): search the catalogue, tick up to 10, send. One
  goes as a card, several or a collection as a list.
- **Task reminders** (#626; flag `crm`): when a task's reminder time comes, its owner gets a message on the screen that opens the
  task and, with `notifications`, one under the bell (new kind `task_due`). **Sound** in the profile plays a short sound.
- **"I don't have a store"** (#626): finishes the setup's store step (`workspaces.without_store`).
- **Duplicate customers are looked for every night** (#626; flag `crm`): `contacts:scan-duplicates` at 02:10, for workspaces whose
  customers changed since their last scan.
- **An email when a password is reset** (#626), as when it is changed.
- **User guides**: 20 new guides for the new pages, and every older one checked against the new screens; a runbook for
  releasing a feature (`docs/runbooks/feature-rollout.md`).
- **UI refresh, API round 3** (backend; API-ROUND3.md): loose ends before the release.
  - **New sign-in email** (E12): when an account signs in from a device it didn't use in the last 90 days (no location; never
    for signing up or the first sign-in after it; one email a device, five a day; only hashes kept, erased with the account), and a notice
    when two-step sign-in is turned on or off. `SIGN_IN_NOTICES`, off in production until set.
  - Customers get **Trik's own pages**: payment and deposit messages link to `/pay/<token>`, shipping updates (`tracking_link`)
    and automations (`{{order.tracking_page}}`) can link to `/track/<token>`. Flag `customer_pages`, `none` in production; the
    gateway's and the courier's addresses stay the fallback. Tracking also answers with `couriers` on, and says what is left
    to pay the courier.
  - Feature changes in Trik HQ and automation drafts take the version they were made on (409 with the current state);
    reassigning a chat takes who the caller saw it with (`expected_user_id`).
  - `GET /orders/by-ids` (up to 100), `GET /billing/payments/{payment}` (was that checkout really paid), the campaigns
    report in pages, the order of a saved inbox view.
- **UI refresh, API round 2** (backend; API-ROUND2.md): what the built screens still missed.
  - Inbox: the customer's open order on each row, filters by what it waits for, the oldest wait first, every side panel
    number in one cached call (`GET /inbox/counts`), order events and payment states between the messages; the post and the
    open total on comments; the website chat's shop name and logo, "seen", and who answered (first name only).
  - Orders: filters by payment, courier, store, day and profit sign, search by number, tracking number, name and phone,
    `GET /orders/counts`, net profit per row; the board by risk band with each order's ladder, `GET /confirmation/summary`,
    bulk "add to call queue", calls by reason; the returns queue's order, customer, courier, filters and counts.
  - CSV exports of the orders list and the board (flag `order_exports`, `none` in production; permission
    `orders.orders.export`, owners and admins).
  - Plan names next to a locked feature; duplicates' totals and last scan; notifications for a paid deposit, a refused order,
    an order that needs a call, a customer's reply and an approved template; "what is safe" on status incidents.
- **Feature flags v2** (backend; FLAGS.md): one resolver behind `Features::enabled()`, `Features::all()` and the
  `feature:` middleware, returning the result and the deciding rule: emergency off (whole app, System Lab included), the
  workspace's override (now with an optional end), the System Lab, the feature's rule (off, picked customers, by plan,
  everyone; now, at a date or in percent steps, dates evaluated when read), else today's config. Needs declared in code
  (`deposit_links` → `deposits` → `risk_actions` → `risk`, the store connectors → `commerce`, `ai_agent` → `ai_assist`)
  once HQ's rules decide either feature. With empty tables every answer is today's. Trik HQ: the feature list and one feature with
  counts per rule, previews of how many workspaces a change turns on and off, picked customers, pause, resume (steps keep
  their spacing), roll back, reschedule, cancel, emergency off, "pause all releases", the release calendar and the plan
  matrix (taking a feature out of a plan needs a choice for current customers: until renewal, for good, or lock). Every
  change has a reason and is audited (`features.*`); app-wide changes need step-up; the plan matrix is the owner's.
  Sellers: `GET /v1/workspace/features` adds `items` (on, locked with the plan, coming soon with a date, beta or pilot
  label, new since, this person's marks; hidden features absent), "seen", "tell me when it's ready" (one email when it
  turns on), "ask the owner to upgrade" (an email to the owners, weekly at most) and an owner's "hide from my team"
  (display only). New scheduled task `platform:features-tick`; `platform:features-rollback-guard`
  before going back to a release without it.
- **The seller screens' APIs for the UI refresh** (API-SELLER.md, API only): a per-person **notifications feed** (W64:
  mentions, assignments, failed deliveries to the order's owner, finished campaigns to their creator; unread counts by
  kind, read state, `notification.created`/`notification.read` on `user:{id}`, per-event choices per channel (S1), kept
  30 days; new `Notifications` module, flag `notifications`); the **command bar** (M5: `GET /v1/search` over customers,
  orders and conversations, each section by the person's own permissions, phones masked and never searched without
  `contacts.pii.view`; new `Search` module, flag `command_bar`); **your account** (S1, S2: name, password change that
  signs out other devices, email change confirmed by a link to the new address, sign out other devices, recovery codes
  left); a **refusal risk estimate** before an order exists (W7); **add a customer**, a tag filter and tags in the
  customers list, and "save as segment" from the list's filters (W10, W11); **campaign failures by cause** (W32) and the
  **consent summary** (W33); every automation's **30-day numbers in one call** and the list by priority (W41); one list of
  **open delivery rescues** (W9); the **payment page's public state** by its token (A14, C2, C3); and the tracking page's
  **step times and the shop's WhatsApp link** (C1). Both new flags are `none` in production.
- **Trik HQ and status page APIs for the UI refresh** (ui-refresh `API-HQ.md`, backend only; staff routes behind their
  existing `platform.*` permissions, writes behind a fresh code and audited). Workspaces list: plan, state, last
  activity and "needs a look" reasons (payment overdue, number quality low, no number, no recent orders, trial ending),
  with filters. Workspace tabs: members' last activity and open invitations, the support access history (grants, how
  they ended, requests), one merged audit list (staff and team, filtered) and timeline groups. Users: filters (not
  verified, no two-step, locked or suspended, staff), last activity, and unlocking a locked account with a reason
  (`user.unlocked`; the sign-in lock is mirrored on `users.sign_in_locked_until`). Desk: first reply time, saved replies,
  a support access link put on the ticket. Audit: "needed step-up", actions-only and time filters, and a CSV export
  (fresh code, itself audited as `audit.exported`). Deletions: what a deletion removes, counted before approval. Staff:
  the role map read from the code, two-step state and last activity. Plans: subscriptions and monthly revenue per plan;
  coupons: the latest uses. Health: each connected number's provider state and the cause of each alert. Status page:
  a public 12-month history and one incident (`GET /v1/status/incidents`, `/{id}`), each with its duration and a kind
  filter. Sellers: what's new with an unread count (`GET /v1/whats-new`, `POST /v1/whats-new/seen`; staff publish in HQ)
  and "send it weekly instead" on the digest's unsubscribe page (weekly digests on Saturday). Never message text; no new
  way to act as a seller; no release or rollback from HQ.

### Changed
- **Where things moved in the seller app:** deposits from Confirmation rules to Settings › Payments; support access from
  Team to Settings › Privacy; two-step sign-in and signed-in devices to Settings › Security; the website button from Chat
  links to Settings › Website chat; response times from Results to the team reports; the agent's status to the account
  menu. Old links keep working.
- **In Trik HQ:** failed jobs and maintenance mode are on Operations; a workspace's diagnostics are in Channels and stores.
- Queued jobs that take longer than 90 seconds no longer start a second time (`REDIS_QUEUE_RETRY_AFTER`, below).
- **The API allows 600 requests a minute per signed-in person** (#626; it was 120, four or five page loads):
  `API_RATE_PER_MINUTE`. Without a session it stays 120 per address.
- **No invented data in production** (#626): the fake ad platform, AI model, courier and SMS sender are refused there, whatever the
  settings say. `PROFIT_AD_SPEND_DRIVER` defaults to `none` (it was `fake`): ad accounts can't be connected, a CSV can be
  imported. A login code asked for by SMS answers 409 `sms-unavailable`.
- **This release's settings are in the Ansible template** with safe defaults (#626): `API_RATE_PER_MINUTE`, `SIGN_IN_NOTICES`,
  `PROFIT_AD_SPEND_DRIVER`, the AI ones and Meta's login (`META_LOGIN_REDIRECT_URI` points to `/settings/social`).
- **One Arabic word for each thing** in the apps and the emails (#627): WhatsApp in Latin letters, خطة for a plan, المساعد الذكي
  للعملاء for the AI that answers customers and المساعد الذكي في صندوق الرسائل for the team's.

### Fixed (confirmations, #632)
- **Every yes passes the same checks.** A customer who tapped Confirm and then sent their address was confirmed without
  the risk line's hold or call and without its deposit; so was an order the AI agent confirmed, or one whose risk rose
  while it waited for a deposit. Confirmation's `ConfirmOrder` is now the one place: address and hold, risk line, deposit,
  confirmed; once, also for two answers at the same moment. The team can still confirm on purpose. A held order is never
  asked for a deposit.
- **An order that can't be messaged reaches a person.** With no usable number the order stayed in New for good; now it
  is tried again every 30 minutes and then goes to "Needs a call" (`no_number`). A customer who isn't on WhatsApp goes
  there at once, also where `confirmation_ladder` is off. When the shop's own number, account or template is the trouble,
  the reminder stays the next try, and an order no message reached says `send_failed`, not "no reply" (which also counted
  against the customer's refusal risk). A reminder waits for a message that is still being sent.
- **Found in review:** a second tap on Confirm no longer gets an order past the call its risk asked for; a customer who
  taps Confirm after an agent asked for their address is confirmed when it arrives (the order waited for ever); a call
  that asks for the deposit stops the reminders to confirm; a first message that waited for a number keeps to the quiet
  hours; a message lost in the queue counts as "not sent", not as "no reply"; tapping twice on an order the team
  confirmed is thanked once; "No WhatsApp: call" says it is the shop's number that is off; HQ's timeline still counts
  these orders; the System Lab's "no answer" journey works with a real queue.
- Home's setup checklist leaves out a step whose feature is off (the stores in production), so it can be finished; the
  older WhatsApp page asks before it deletes a template; "Ask the owner" comes back after its week; the assignment
  history has words for `backlog` and `branch`; a template customers reported is no longer offered for editing; texts
  that promised 90 days of Shopify orders, two automatic messages and "everything" in the export.
- Ansible renders `GOOGLE_SHEETS_CLIENT_ID`/`_SECRET`, `D360_PARTNER_ID`/`_API_KEY`, `META_ES_CONFIG_ID` (empty),
  `COURIERS_BOSTA_ENABLED` and `PAYMENTS_PAYMOB_ENABLED` (`false`): until now they never reached the app.

### Fixed (last reviews before the release, #629 and #630)
- **Billing:** a payment on a replaced invoice, or over what was left on one, becomes credit. A code that no invoice used can be
  typed again (it is given back once); a code for another plan or in another currency is refused with its reason, not dropped
  silently. A trial reopened in Trik HQ bills the plan the seller chose last.
- **"Forgot password" tells nobody who has an account:** the same answer, in the same time, for every address. A reset no longer fails when the queue is down.
- **Amounts wait for the shop's currency.** When it can't be read, or takes too long, the amount fields say so and offer a retry;
  they fell back to EGP's two decimals, ten times off for a KWD shop. An add-on's price takes Arabic digits and refuses decimals
  its currency doesn't have.
- **A large order without a history is set per currency** in the refusal risk: 3,000 EGP, 500 SAR, AED or QAR, 40 KWD, 50 BHD or
  OMR, 90 JOD, 100 USD or EUR (`RiskScorer::HIGH_VALUE`). It was 300,000 of any currency's smallest unit: 3,000 EGP, but 300 KWD.
- Sending products from a chat says what a list leaves out: no price, out of stock, past the first ten.
- Chat days, message times and the call-back picker follow the shop's time. The orders table fits a 1280 px screen. A profit isn't
  compared with a period that had no product cost. A confirmed email is noticed as soon as the tab is visible again.
- The API sends a map without entries as `{}`, never `[]`; the contract lists the 400s and 409s it left out.
- **A deposit your team waives or records closes its payment link** (#634): the customer could still pay it, and nothing on the
  order said so while the courier collected the whole amount. A payment already on its way, or one with another amount, is on
  the order's timeline in words; it said "Updated".
- **Shopify and WooCommerce amounts in KWD, BHD, OMR and JOD** keep their three decimals (#634): an order of 13.595 KWD was
  read as 1.360. The same for their products, checkouts and customers, and for the carts of the WooCommerce plugin (0.1.1).
- A store's product that comes without its currency is in the workspace's (#634): lists, messages and stock alerts said EGP
  in every shop.
- Orders written to a Google Sheet, the reports' CSV and the prices the AI agent checks have the currency's own decimals
  (#634): 24.690 KWD was written as 246.90. A courier's settlement sheet is read in the workspace's currency; it was EGP.

### Fixed (release rehearsal, v1.7.0 to v1.8.0, #628)
- The edge image builds again (#635): HQ's shared UI layer imports `three`, which the image did not install (every other
  check had it). A new Images workflow builds both release images, without pushing, on pull requests that change them.
- An order made on the New order page or through the public API is in the shop's own currency (#634); it was always saved
  as EGP, so a Kuwaiti shop's 37.785 became EGP 377.85.
- Queue workers may use 384 MB (the Lab's 320 MB): PHP's 128 MB limit killed a big job half way, before the worker's own
  256 MB check could restart it cleanly (#631; it arrives with the new `compose.yml`).
- Trik HQ's overview answered 500 in production and a Lab load run couldn't
  start: both read the webhook backlog as the owner role, whose login only the scheduler and migrations have; they now
  read it as the app role (an architecture test keeps the owner connection to console commands). The rollback guard also
  turns `ad_spend` off unless `PROFIT_AD_SPEND_DRIVER=live`: v1.7.0 would show invented spend. Ansible renders
  `META_MESSAGING_VERIFY_TOKEN` and `PROFIT_GOOGLE_ADS_DEVELOPER_TOKEN` (vault, empty by default). Two new tables'
  migrations cap their lock wait like the others.
- The edge holds requests for up to 15 seconds while a release replaces the API container, instead of answering 502 for
  2 to 5 seconds (from the first deploy after this release: during this one the previous edge still serves).

### Fixed (found by running every screen against the real API, #626)
- **The organisation pages load in a browser:** the API refused the `X-Organization-Id` header (CORS), in production too.
- **Customer messages show amounts in the order's currency and the message's language:** a KWD order of 12.500 asked for 125, and an
  English message wrote "ج.م". A new deal is in the shop's currency; it was always EGP, and the board stopped drawing.
- **Leaving the checkout during a trial** keeps the trial and bills the plan chosen last at its end, not the trial's own; a code
  typed there is used on that bill; an older checkout can't start its plan any more.
- **The link in "Confirm your new email" opens a page;** it led to "page not found".
- **Net profit is "–" until a product cost is entered:** the orders list, the order page, the chat, Home, the reports and the
  export showed the sales as profit. Product costs can be imported: the CSV dialog sent the other form.
- **A paid deposit that confirms the order tells the customer** (the shop's "confirmed" text, inside the 24-hour window only).
- **One rule for the refusal risk levels on every screen:** the shop's own line, medium in the 20 points under it.
- The campaigns report's totals are the whole period's, not the first 100 campaigns'.
- Dialog buttons that did nothing where a dialog is on the page twice ("Add a workspace" on a phone, custom snooze, block, flag, new
  automation, return); the ads report shows its own accounts panel.
- The audit log names every action, and customers have a group of their own. Yes/no filters no longer answer 422 (Trik HQ's
  overview, workspaces and audit log; stock, chat link, API key and discount filters).
- Trik HQ keeps the staff session when the API doesn't answer. A 429 at start shows "slow down" instead of a blank page. A suspended
  shop's lists say it is suspended. Before the email is confirmed, the app asks for nothing that would be refused.
- Counts agree with their number in both languages; texts that showed their key; the icon EasyOrders' install page asks for.

### Fixed (found while the screens were redrawn)
- **Order confirmations, reminders and address requests go out in the language their template is approved in** (#622). A
  shop whose saved language is wrong sees a notice with one button to fix it. Delivery updates, rescue and review messages
  can't be saved with a template that isn't approved in their language.
- Bulk confirm sends only the orders it names: it also sent the ticked ones whose customer had asked for a change (#612).
- Website chat conversations no longer show as "24-hour window closed" (#613).
- Text typed in one chat is kept when you open another (#613).
- Payment emails show what was charged or is due, not the total before credit; the "email changed by support" notice is in
  the person's language; the webhook email links to the right page (#620).
- Trik HQ: the timeline shows words instead of codes; dates are always Cairo time (#618). Granting credit or trial days again
  after a lost answer counts once (#625).
- Amounts in KWD, BHD, OMR and JOD show and save with three decimals on every screen (#625).

### Fixed (reports, exports, messages and Trik HQ, API round 3)
- **Customer export:** a file with phones and emails in clear can only be downloaded by people who may see them (403
  `export-not-visible`), no file stays behind (a lost build, an erased customer, a deleted workspace).
- The courier scorecard counts the shop's own days and never adds two currencies; the confirmation report uses the shop's time
  zone; the confirmation board's bare dates are whole days of the shop (the last day was left out).
- Confirmation, courier and selling settings refuse a template in a language it isn't approved in, when Trik knows.
- Reports and date filters: the day that starts at 01:00 (Cairo, the last Friday of April) counted an hour of the next day, and
  the confirmation report missed orders of a day's last second.
- Three-digit currencies (KWD, BHD, OMR…): payment, deposit, confirmation and upsell messages, and imported courier
  settlements, had amounts ten times off.
- A delivery rescue leaves "needs you" once a person gave the courier the day or the address; a custom role's description can
  be cleared; a customer's reply that also asks for a call tells a person once; the status page's cache ignores query
  parameters.
- **Trik HQ lists load more** (found in the review of the ui-refresh HQ APIs): "Load more" on the workspaces, users and
  desk lists answered 400 `invalid-cursor`, because the cursor names the ordering columns with their alias
  (`w.created_at`) and the check looked for the bare name. Each list now has a test that reads every page.

### Fixed (review follow-ups: platform security, developer API, WhatsApp onboarding, search, campaigns)
- **Turnstile requires the exact configured action:** a token without an action (or an empty one) passed; now the
  token's action must equal the route's (`register`, `forgot_password`), and a refusal logs Cloudflare's `error-codes`
  (never the token, secret or address).
- **Developer one-time codes have a per-IP limit:** 30 sends and 60 checks a minute per caller address across every key
  and workspace (`DEVELOPER_OTP_PER_IP_PER_MINUTE`, `DEVELOPER_OTP_VERIFY_PER_IP_PER_MINUTE`; 429 `rate-limited`).
- **Messages sent through the developer API keep the key that sent them** (`whatsapp_messages.api_key_id`, additive;
  public messages and one-time codes), for a per-key cost split.
- **Idempotency:** an API key's `Idempotency-Key` on a multipart request compared empty bodies (PHP keeps no raw body
  for multipart): both middlewares now fingerprint the fields and each file's name, size and SHA-256
  (`RequestFingerprint`). The budget counters could be left without a TTL at a window's edge (`add` then `increment`):
  INCRBY and EXPIRE now run in one Lua script (`WindowCounter`).
- **WhatsApp onboarding and numbers (#556):** the Meta code exchange sends the app secret in a POST body (it was in a
  GET query string); submitting or deleting a template (the manager's and the raw number templates') needs an
  `Idempotency-Key`; a template status webhook for a number without a WABA matched every WABA-less number of the
  provider, now only itself; connecting a number, completing an onboarding and refreshing number health no longer call
  the provider inside a database transaction (the onboarding completion is serialised per signup instead: 409
  `onboarding-in-progress`; 409 `number-connect-in-progress` for a simultaneous connect); number alerts read the
  workspace's name and owners through `WorkspaceDirectory`; a member can dismiss a number alert for themselves
  (`POST /v1/whatsapp/numbers/{number}/alerts/{alert}/dismiss`, `whatsapp.numbers.view`, new shard table
  `whatsapp_number_alert_dismissals`; `dismissed` on each alert, `recent_alerts` leaves them out for that member).
- **Search keeps Arabic-Indic digits:** `trik_search_normalize`'s diacritics range (U+064B–U+0670) also removed the
  digits ٠–٩, so "٠١٢" matched nothing; it now drops U+064B–U+065F, U+0670 and the tatweel and folds the digits to ASCII
  (the inbox snippet's PHP mirror too). The message, contact name and Channels people-search trigram indexes are
  rebuilt concurrently.
- **Campaigns:** `campaigns:tick --limit` takes campaigns in turns across workspaces (one busy workspace could keep
  later ones out); a broadcast stalled through an outage no longer piles up drain jobs every minute (`ResumeBroadcastDrain`,
  unique per broadcast and slot); handing sends back is bounded to their monthly partitions; an audience over 25,000 is
  written in steps and each day's part is queued 25,000 per transaction (`part_filling`, resumable), so the broadcast
  lock is never held for a whole big part (`CAMPAIGNS_START_SINGLE_MAX`, `CAMPAIGNS_START_QUEUE_CHUNK`).
- **A fixed order for workspaces, their members and WhatsApp numbers created in the same second** (by id): the
  organization's billing page and workspace list, the workspace switcher and the numbers list could change order
  between two reads.
- **A signup whose number another request is connecting stays pending** (409 `number-connect-in-progress`) instead of
  failing for good; a multipart request with bytes that aren't UTF-8 and an `Idempotency-Key` is no longer a 500.

### Fixed (orders, couriers, payments, media and store connectors, review follow-ups)
- **Couriers** (flag `couriers`): booking a shipment no longer holds a database transaction open while the courier
  answers. The shipment is claimed and committed, the courier is called with a short timeout and an idempotency key, and
  the answer is recorded in a second transaction; a retry reuses the key, a booking in progress answers 409
  `shipment-booking`. Shipments gain `booking_state` and `booking_error`; `tracking_number` is null until booked.
- **Couriers:** a delivery status reported on a cancelled order no longer messages the customer or asks for a review; it
  is recorded as skipped (`order_cancelled`) and on the timeline (`delivery_on_cancelled_order`). A failed attempt on
  a cancelled order no longer asks the customer for another delivery day.
- **Couriers:** a courier label that is not a PDF (`%PDF-`) is refused with 502 `label-invalid` and never stored.
- **Couriers:** with two delivery rescues waiting for the same customer's address, a reply quoting one goes to that one,
  otherwise to the newest.
- **Couriers:** new `GET /v1/couriers/providers` (`couriers.shipments.create`): courier keys, names, enabled and
  connected, without account details, for whoever books shipments.
- **Privacy:** erasure also removes return photos (the files), return reasons and the team's notes on returns, and a
  customer's inbound WhatsApp files (bytes deleted, records anonymised; a store's redaction leaves them, as it leaves the
  conversation). The privacy export key for couriers is now `couriers` (`rescues`, `returns`); a new `media` source.
  Files are deleted only once the whole erasure commits, and a file erased while it is being scanned stays erased.
- **Media** (flag `media`): the storage quota is checked under a row lock, so concurrent uploads can no longer go over it
  together. A per-member limit on uploads not yet sent (`MEDIA_MEMBER_QUOTA_MB`, default 1024; 409
  `media-quota-reached` with `scope: member`). `media:prune` also deletes stored bytes no file row stands for (a
  rolled-back store such as a deposit proof whose deposit failed to save, or a killed worker) once they are
  `MEDIA_ORPHAN_HOURS` (6) old.
- **Queues:** `REDIS_QUEUE_RETRY_AFTER` now defaults to 3,660 s (was 90 s), above the longest job timeout (3,600 s,
  the Shopify backfill), so long jobs no longer start a second time alongside the first. A CI test keeps it above every
  job's timeout. Workers get two minutes to finish the job in hand on a release (`stop_grace_period`), so a deploy
  doesn't leave it waiting an hour.
- **Payments** (flag `payment_links`): refunds reported by a gateway are read as a running total (Paymob's
  `refunded_amount_cents`): several partial refunds are all recorded, a repeated or late callback never counts twice,
  and a refund made in Trik is not double-counted when Paymob's callback arrives first. A Paymob refund callback
  without its total is refused (422) instead of being read as a full refund; a voided transaction is a full refund.
- **Shopify** (flag `commerce`): the app URL verifies Shopify's session token (`id_token`) in full when present
  (signature with the current or previous secret, audience, expiry, same shop); only an active store goes to
  `?shopify=open&shop=…&notice=shopify-opened`.
- **Orders** (flag `branches`): an address change that no branch serves takes the order off its old branch (or to the
  workspace's fallback branch), recorded on the timeline (`data.branch {from, to}`).
- **Orders / Addresses:** recording orders in bulk reads the workspace's country once per workspace per request or job,
  not once or twice per order.
- **Confirmation:** an agent's address request racing the customer's Confirm or Change no longer fails with a 500: the
  agent gets 409 `address-request-busy` after a short wait (retry with the same Idempotency-Key), the customer's run goes
  to a person.

### Fixed (channels, AI, selling, analytics, profit and automations, review follow-ups 2026-12-22; behind flags that are `none` in production)
- **A public reply's claim holds when Meta may have posted** (Channels): a read timeout, a 5xx after the request reached
  Meta, or a success without a reply id gave the claim back at once, so a retry could post a second reply. The claim now
  holds until it gets stale (`CHANNELS_PUBLIC_REPLY_CLAIM_SECONDS`, 120): 503 `meta-no-answer` with `Retry-After`. Only
  an answer that proves nothing was posted (a refusal, a connection never made, the hourly limit) gives it back at once.
- **Erasure of a customer's Messenger people** (Channels) deletes their Facebook commenter links in one statement per
  batch of 500 customers, not one per person.
- **Back-in-stock alerts past the per-run cap** (Selling) continue on the next five-minute run (the job carries its
  workspace, ids in the cache) instead of waiting for the next full sweep (up to 30 minutes); a run stopped at `--limit`
  workspaces looks at the same changes again.
- **Profit's unique locks** (Profit) last the job's delay plus 900 s: a backfill delays a day's job by up to 6,000 s, so
  the fixed 900 s lock ran out while it waited and a second copy could be queued.
- **Automations:** at most `AUTOMATIONS_MAX_MESSAGES_PER_RUN` (10) messages per run (the step past it fails the run,
  `message-cap-reached`, audited `automation.message_cap_reached`); a template step's approval is looked up before the
  run's row is locked (no provider call under the lock); a keyword or button answer whose run doesn't start (blocked,
  once per customer, cooldown, daily limit, conditions) no longer holds back "message received" automations, and
  `KeywordAnswers::answers()` takes the customer (optional) so Team's welcome message can ask the same; the Persian yeh
  and kaf (ی ک) match the Arabic ي ك; abandoned carts are paged by (update time, id) (`automations_automations.cursor_key`,
  read through Commerce's new `AbandonedCartPages`), so carts updated at the same moment at a batch boundary are never
  skipped; run history and test runs show customers' names masked (`M•••`) to people without `contacts.contacts.view`.
- **Analytics:** scheduled reports skip System Lab (sandbox) workspaces like the digest; old digest rows are pruned once a
  day per shard instead of every 15 minutes; chat link stats carry the attribution window (`attribution_days`,
  `ANALYTICS_ATTRIBUTION_DAYS`); the raw SQL of attribution, conversation and order sources, link and click-to-chat stats and the
  campaign results' attribution names the workspace instead of relying on row-level security alone.
- Already on main and left as they were (checked): the Channels foreign-key indexes, the confirmed-only privacy export,
  the 422 `ai-channel-unsupported` for channel conversations, AI hand-off notes as the agent, the knowledge caps under a
  lock, the inline-queue lock skip, one spend source per platform and day, CSV formula escaping, idempotent cart adds,
  restoring a cancelled order's final items, and Selling reading products through Commerce.

### Fixed (billing, team, contacts and privacy review follow-ups, 2026-12-22)
- **The overage cap decision writes nothing it doesn't need** (behind `billing`). The meter's insert is `on conflict do
  nothing` (the former no-op `do update` wrote a new row version of the order on every decision); the order's own entry
  time comes from the insert or its row in the same statement, with a second statement only when another worker counted
  it after the statement's snapshot (or for the store's history). A new COD order the gate just decided no longer runs
  the `unsent` mark's `update … where gate is null` (`DecidedOrders`, a scoped hint), and an unchanged decision (a
  redelivery) writes nothing. Same lock order, same results; query-count and row-version tests.
- **Upgrade proration uses the term's real length** (behind `billing`). Anchored on the 29th–31st, the start of a term
  was taken as "its end minus a month" (the February term of a 31 January anchor started on 28 January); it now comes
  from the anchor (`Subscriptions::termStart`), monthly and yearly.
- **Checkout pages are allow-listed** (behind `billing`). The URL a gateway answers must be https on a host in
  `billing.checkout_hosts.<gateway>` (the fake gateway's: the web app's own); otherwise the payment fails
  `checkout-url-rejected` and the seller gets 503 `gateway-unavailable`. **The billing webhook is throttled** (600 a
  minute per IP, like the payment and courier webhooks).
- **A merge undo raced by a new conversation answers 409 `merge-undo-new-conversation`** instead of a 500 (a message
  that read the merged-away customer just before the merge committed). The merged contacts' timeline lookup filters by
  workspace explicitly (not only by row-level security).
- **A re-created contact and its opt-out commit together** (the tombstone follow-up): outside a transaction the
  contact was committed a moment before its opt-out was given back.
- **`App\Support\Privacy\PhoneInText`**: a phone matcher for erasures over free text (spaced and prefixed forms, token
  boundaries, the same pattern in PHP and PostgreSQL). Commerce's and Developer's webhook-log erasures are to switch to
  it in their own follow-up track.
- Already on main and only checked: commission hidden from target setters (#588), the HQ currency override without a
  trial and the renewal note for a pending plan not sold (#591, #598), the CSV formula escaping after leading spaces
  (`SpreadsheetCell`), the tombstone lookup in the insert's statement, the set-based re-key and its base64 message
  (#588, #589), the CSV import's real CSV reader. A flaky test (`ShopifyPrivacyTest`) orders its audit lines by id too.

## [1.7.0] - 2026-12-22

Published 2026-12-22 from `0fa3098`. The deploy checklist is in `docs/releases/v1.7.0.md` (concurrent index builds, new
settings, owner steps, and which of them are still open).

This section has two parts. The first is what the release notes of 2026-12-15 described. The second, "Also in v1.7.0", was
merged after them (#566 to #602) and went live with the same release; until 2026-12-23 this file listed it as unreleased.

### Added
- **Store connectors: WooCommerce, Google Sheets, a custom store API and outbound webhooks; Shopify completed**
  (#116, #118, #120, #121; each new connector behind its own flag, off in production). A shared connector layer
  (capabilities, mapping, versioning, backfill, per-store call budgets, health with plain-language errors).
  **WooCommerce:** connect through WooCommerce's approval page or REST keys (encrypted), signed webhooks for orders,
  customers and products, a 90-day import, status and note write-back, and a WordPress plugin skeleton for abandoned
  carts. **Google Sheets:** Google sign-in, a column map, new orders written as rows and status edits read back every
  5 minutes (a person's valid edit wins; invalid ones are reported). **Custom store:** scoped API keys (hashed, shown
  once, rotatable with a 24-hour overlap) to push orders (with an idempotency key), products, customers and carts;
  signed webhooks (`Trik-Signature`, retries with backoff, delivery log and replay). **Shopify:** products, customers,
  abandoned checkouts and fulfilment both ways (`write_fulfillment`, off by default; needs the seller to approve the
  new scopes). Every user-supplied URL is https-only and refused when it resolves to a private, link-local or metadata
  address, also after DNS and on every call; redirects are never followed. Settings › Stores shows the new cards,
  connection health, last sync, counts, the spreadsheet set-up and, for custom and WooCommerce stores, keys, webhook
  endpoints and the delivery log. Guides: Connect your store (new sections) and The store API for developers (Arabic
  and English).
- **Confirmation power-ups** (WP19: #188, #190, #191, #192, #193, #194, #198; API and screens; each behind its own flag,
  `none` in production: `risk_actions`, `deposits`, `deposit_links`, `call_queue`, `confirmation_ladder`,
  `order_checks`, `upsell`). Risk actions: deposit, call or hold lines on the refusal-risk score, with a hold banner and
  release (`confirmation.holds.release`). Deposits on COD orders: a share or fixed sum, manual payment with a proof
  picture checked by its bytes, or a payment link on the fake gateway only (refused in production; Paymob or Fawry plug
  in later), reminders and expiry (`payments:tick`), waive by a supervisor; new `Payments` module. A phone-first call
  queue (`/confirmations/calls`): priority, one agent per call (10-minute claim), one-tap dial with the hidden number
  revealed only to the claim holder (rate-limited and audited), outcomes, retries and call-backs inside working hours,
  an optional call team. The ladder: quiet hours, stop when the customer writes, "not on WhatsApp" handling with a fake
  SMS fallback, and every attempt with its estimated cost on the order. Duplicate and impossible-number checks (flag,
  call or hold). One add-on offer after Confirm. Settings › Confirmation sections, chips on the board and order page,
  and the deposit, hold and attempts cards. Agents and confirmation agents work the queue and record deposits;
  supervisors now also change the confirmation settings. New guide: Call queue; the confirmation guides updated.
- **Reports and WhatsApp cost screens** ([#562](https://github.com/abdo-shrief270/trik/pull/562), web, behind the `reports` flag): a Reports area
  (overview for today, 7 and 30 days; order funnel by store, governorate, courier or team member; team performance, where
  an agent sees only their own numbers; campaign results with orders and cost per order; WhatsApp costs by kind, number,
  sender and country) with dates in the workspace's time zone and a CSV download on each report; a month-to-date cost
  meter on the home page that follows live changes; Settings › WhatsApp costs and budget (monthly budget, a limit per
  kind of message, alerts, a hard stop for marketing) and Settings › Report emails (daily summary, weekly and monthly
  reports) with an unsubscribe page; the cost estimate by country in a campaign's review step, with a plain explanation
  when the budget would stop it; one "free reply" marker in the conversation composer. USD is the source, EGP is shown as
  an estimate. New guides: Reports, WhatsApp costs and budget (Arabic and English).
- **Click-to-chat tools** (#139, #128, #129, #243): tracked chat links (Settings › Chat links) that open a WhatsApp chat
  with the workspace's own number and a prefilled Arabic or English message carrying a short reference; a QR code per
  link; clicks without bots or previews and without storing IPs; the conversations each link brought (tagged from the
  reference) and their orders and delivered revenue within 7 days, last touch. A website chat button (`/w/{key}.js`,
  no cookies) with a configurator and live preview. Click-to-WhatsApp ads recorded from Meta's `referral`, and the
  inbox customer panel shows where a conversation came from. Campaigns can track their template's links per
  recipient (`tracked_links`, contact id only) with `GET /v1/campaigns/{id}/clicks`, and the analytics read
  per-link and per-campaign numbers from `Channels\Application\ClickToChatResults`. New guide.
- **Message costs and reports API** ([#560](https://github.com/abdo-shrief270/trik/pull/560), behind the `reports` flag; the counters always run): every
  delivered message is priced from Meta's `pricing` (category, recipient market, free or not) into per-day counters, one
  statement per webhook batch; a live cost meter (today and month to date, by category, number and source, USD micros
  with an EGP estimate), the free service allowance per number, a monthly budget with per-category caps, alerts at
  50/80/100% (in the app and by email, once each) and an optional hard stop for marketing campaigns (403
  `message-budget-reached` on send, start and remaining parts); the campaign preview's `cost_estimate`; the conversation's
  `window.free_reply`. Reports: owner dashboard, order funnel, agent performance (agents see their own row), campaign
  results with orders attributed within 1–30 days, message costs, CSV exports, scheduled weekly/monthly reports by email
  and an opt-in daily digest with a signed unsubscribe. Rates are seeded from Meta's public card of 2026-10-01, to confirm.
- **Contacts list with value, flags and filters** ([#557](https://github.com/abdo-shrief270/trik/pull/557), API): each contact in `GET /v1/contacts` carries a compact
  value (orders, delivery success and refusal rates, tier) and its flags; the list and the export filter by `tier`,
  `flag`, `consent[marketing|utility]` and a name search `q`. Masking unchanged. Import reports carry `progress`.
- **Web follow-ups** ([#559](https://github.com/abdo-shrief270/trik/pull/559)): the contacts list shows each customer's tier, orders, delivered and refused shares and
  flags, with filters (tier, flag, consent), a name search for everyone and the same filters on the export; past
  imports show their progress. In the inbox, a search shows the matching part of a message, mentions name the
  customer, automatic messages are labelled, and many conversations can be moved to a team at once. Team & hours gets
  a workspace default capacity, and the team panel follows status changes without refetching.
- **Backlog assignment** ([#557](https://github.com/abdo-shrief270/trik/pull/557)): with assignment on, `team:tick` gives waiting unassigned conversations to online agents,
  oldest first, within capacity and shifts; conversations a person assigned are never touched.
- **Team and inbox API gaps** ([#557](https://github.com/abdo-shrief270/trik/pull/557)): `GET /v1/team/agents/me` for any member; agents and confirmation agents can see
  teams and the inbox rules (`workspace.teams.view`); a workspace default capacity; a `team` bulk action; `automatic` on
  messages; search results say where they matched with a plain-text snippet; mentions and their real-time events carry
  the customer's name.
- **WhatsApp onboarding and number management** (API part of #48, #52, #53, #54, #267, #268, #330): connect a number
  in the app through the provider's signup (360dialog integrated onboarding, Meta Embedded Signup, Fake outside
  production; a one-time state against CSRF, stable failure codes, idempotent, audited; flag `whatsapp_onboarding`,
  off in production); a template manager (header, variables, footer, buttons, Meta's rules checked first, status from
  webhooks with a suggested fix, edit and resubmit, delete) and a library of 33 ready templates in Egyptian Arabic,
  Gulf Arabic and English; number health (quality, tier, throughput, name and account status, hourly and from Meta's
  webhooks) with alerts at 80% of the tier and on quality drops, and the stored tier capping daily broadcasts; a test
  number per workspace that never calls WhatsApp; label, colour and default team per number, an inbox filter by
  number and the plan's number limit enforced; per-number send rates with a whole-number pause on 429s.
- **WhatsApp setup screens** (the web part of #48, #52, #53, #54, #267, #268; API in [#556](https://github.com/abdo-shrief270/trik/pull/556)): with the
  `whatsapp_onboarding` flag, Settings › WhatsApp becomes three tabs. **Numbers**: a guided "Connect WhatsApp" flow
  (what you need, the provider's signup, the return checked against the signup this browser started, every failure
  with its reason and next step, then a test message), a health card per number (quality, messaging limit and usage,
  send speed, display name, account status, alerts you can dismiss, live updates), label, colour and default team,
  the plan's number limit, and the test number with "a customer writes". **Templates**: status chips, WhatsApp's
  reason and the suggested fix, an editor with a live WhatsApp-style preview and Meta's rules checked as you type,
  edit and send again, delete. **Template library**: the ready templates by use and dialect, "Use this" makes a
  draft. The inbox filters by number and marks each chat with its number's colour once there are two. Without the
  flag the screen is unchanged. Guides updated (connect a number, number health, templates).
- **Customers screens** ([#555](https://github.com/abdo-shrief270/trik/pull/555), the web part of [#547](https://github.com/abdo-shrief270/trik/pull/547)): Contacts opens a
  customer profile (value and tier, risk flags, block and unblock, consent, latest orders and the activity timeline),
  the inbox customer panel shows the same summary with a quick block, Settings has a Custom fields page, and Contacts
  can be imported from a CSV (checked first, Arabic or English column names) and exported. New Customers guide.
- **Plans and prices in Trik HQ** ([#554](https://github.com/abdo-shrief270/trik/pull/554)): the plans (Starter, Growth, Pro) live in the database and the Owner
  edits price, bundle, overage, people, WhatsApp numbers, daily broadcast limit, yearly discount, names (Arabic and
  English), order and on sale or hidden, with a review of the changes, a fresh code and an audit entry
  (`platform.plans.manage`, Owner only). A change applies to new subscriptions and renewals; a running term keeps the
  terms it started with. A new HQ guide page, Plans and prices.
- **Daily broadcast limit per plan** ([#554](https://github.com/abdo-shrief270/trik/pull/554)): Starter 10,000, Growth 50,000, Pro 250,000 campaign messages a day
  (50,000 without a plan or with billing off); an HQ limit for the workspace still wins; the day is the workspace's
  (midnight in its time zone, was UTC). The campaign review shows the limit and where it comes from.
- **Campaigns continue tomorrow** ([#554](https://github.com/abdo-shrief270/trik/pull/554)): a campaign bigger than what is left of today's limit sends what fits and the
  rest on the next days, in parts ("Part 1 of 2: the rest sends tomorrow"), after quiet hours for marketing and with
  consent checked again for each part. The seller can cancel the remaining parts. Only a limit of 0 still refuses.
- **Inbox tools screens** ([#548](https://github.com/abdo-shrief270/trik/pull/548)): a Note mode in the composer,
  `@` mentions, `/` quick replies, a warning when a teammate replied first, filters and saved views, snooze, tags,
  priority, bulk actions and new keyboard shortcuts (M, E, S, T, P, X); Settings has Quick replies and Tags pages, and
  a new Quick replies guide.
- **Team and hours screens** (API in [#544](https://github.com/abdo-shrief270/trik/pull/544)): Settings › Team & hours
  (working hours and closures, welcome and away messages, automatic assignment, automatic away, response targets,
  teams, and a live team panel with status, load, shift and capacity), a status control (online, away, offline) with
  a heartbeat, a team filter, an Overdue filter and badge and "Move to a team" in the inbox, the assignment history
  of a conversation, a Response times card on Results, masked phone numbers handled for roles that don't see them,
  and a new Team and working hours guide.
- **Team, working hours and smart assignment** ([#544](https://github.com/abdo-shrief270/trik/pull/544), API): teams
  (queues) on conversations, agent status (online, away, offline, with auto-away) and capacity, working hours and
  closures, welcome and away messages, assignment by round-robin or least-busy, response-time targets with overdue
  alerts, and an assignment timeline. Everything automatic is off by default.
- **Data masking** ([#544](https://github.com/abdo-shrief270/trik/pull/544)): customers' phone numbers and emails are
  masked (`+2010••••5678`) for people without `contacts.pii.view` (marketer, read-only and custom roles without it).
- **Contacts core** ([#547](https://github.com/abdo-shrief270/trik/pull/547), API): a unified customer profile (custom
  attributes, language, email), customer value and tier, risk flags (manual, refusals, a high-risk open order), a block
  list (nothing automatic reaches a blocked customer: confirmations, courier updates, welcome/away messages,
  campaigns; a person's own reply still goes out), a merged activity timeline, CSV import (Arabic or English headers,
  UTF-8/UTF-16/Windows-1256, dry run) and export (owners and admins, 72 hours), and the inbox customer panel. Behind
  the `contacts` feature flag, on everywhere. Phones and emails follow the data masking.
- Owners and admins can delete anyone's internal note (`inbox.notes.delete_any`, audited with the note's author); only
  the author edits a note ([#552](https://github.com/abdo-shrief270/trik/pull/552)).

### Changed
- Campaigns over today's limit start in steps ([#557](https://github.com/abdo-shrief270/trik/pull/557)): the audience is written a chunk per transaction while the
  campaign stays scheduled, then today's part is queued in one short transaction, so other campaigns no longer wait on
  a big start. A campaign shows how many recipients were left out of later parts (`parts.skipped_recipients`).
- After a subscription is cancelled or expires, the daily broadcast limit is the lower of the default and the last
  plan's limit ([#557](https://github.com/abdo-shrief270/trik/pull/557)).
- Owner decisions of 2026-12-14 ([#552](https://github.com/abdo-shrief270/trik/pull/552)):
  - a STOP now ends every broadcast, marketing and utility ([#127](https://github.com/abdo-shrief270/trik/issues/127));
    order confirmations, address requests and shipping updates for the customer's own orders still go out; review
    requests don't. Customers who wrote STOP before keep only marketing revoked (they were already left out of
    utility campaigns);
  - people whose language was never set get their browser's language once, on their next sign-in or app load; a
    choice is never changed;
  - snoozed chats don't count in the unread badge until they wake, and the badge updates when the snooze ends;
  - address capture in chat is off for workspaces that never saved their confirmation settings, and for new ones;
    workspaces whose settings were saved keep what they had (the confidence line stays 60);
  - WhatsApp webhooks accept up to 5 MiB, at the edge and in the app (Meta batches changes); the other webhooks stay
    at 1 MiB;
  - Arabic copy writes "WhatsApp" in Latin letters everywhere, and HQ calls Trik's staff "فريق تريك".

### Fixed
- **Review nits** ([#559](https://github.com/abdo-shrief270/trik/pull/559)): the Team & hours title showed twice on a phone; "Copy to all days" now asks first; "Later today"
  is never offered at or after 22:00; a reply sent anyway stays forced when retried; import preview rows with the same
  phone no longer share a key.
- Contact and consent CSV imports read quoted cells over several lines as one row ([#557](https://github.com/abdo-shrief270/trik/pull/557)).
- The timeline's order, contact-activity and notes queries name the workspace, not only through row-level security
  ([#557](https://github.com/abdo-shrief270/trik/pull/557)).
- Importing 50,000 consent numbers took minutes on stale statistics; it now reads the latest consents in one pass
  ([#557](https://github.com/abdo-shrief270/trik/pull/557)).

### Also in v1.7.0

Nearly all of it is API behind flags that are `none` in production; "the screens" in these entries come with v1.8.0.

#### Added
- **Selling in chat** (WP23, API part; flag `chat_commerce`, `none` in production): a built-in catalogue with variants,
  SKUs, prices, stock, weight, images and collections (#119); product cards with "Add to cart" and product lists or
  collections without a Meta catalogue, stock-aware (#213, #219); an in-chat cart per conversation with a guided checkout
  ("Confirm order" places the order through the chat order path) or a pre-filled Shopify/WooCommerce checkout link (#214);
  coupons and automatic discounts with limits and dates (#216); a receipt message after the order (#217); one-tap
  re-order (#218); back-in-stock alerts with the customer's consent, sent every five minutes, capped per run (#199); the
  stock check of an order's items; delivery rates by governorate, district and weight (#122). New `Selling` module,
  permissions `commerce.catalog.view|manage` and `selling.carts.manage`, `selling.settings.view|manage`. Carts are priced
  and ordered in the workspace's currency (also every chat order now, instead of always EGP); a customer's "Confirm order"
  places only the cart they were shown (`cart-changed` otherwise); back-in-stock alerts wait for the end of quiet hours;
  carts, alerts and coupon uses follow a customer merge (#273).
- **AI assistant and AI agent** (WP22, API: #233, #232, #234, #256–#266; fake model): an `Ai` module with an
  `LlmProvider` interface (chat with tools, embeddings, transcription), a deterministic fake and an Anthropic Messages API
  adapter (`claude-sonnet-5-5` by default; tested with HTTP fakes only). A monthly AI budget per workspace with usage
  metering (tokens to millionths of a USD) and a hard stop (409 `ai-budget-reached`). The assistant: suggested replies,
  summaries, rewrites in a tone, spelling, translation, voice note transcripts and a template category advisor (#266,
  rules over the template's own words). Knowledge from pages (SafeUrl), text documents (Media), FAQ entries and reviewed
  answers, chunked and embedded into Postgres (`real[]`; no pgvector in CI). The agent answers customers only from
  knowledge and live catalogue/order tools (status, products, confirm, cancel, edit, create: opt-in, the customer's own
  orders, catalogue prices), with code guardrails (escalation topics, requests for a person, prompt injection, no number
  the grounding lacks), Arabic dialects and Arabizi, voice notes, hand-off with a summary, a pause the moment a person
  replies or types, an audit trail of every AI action, a review queue whose corrections become knowledge, and results.
  Flags `ai_assist` and `ai_agent` (`none` in production); `AI_PROVIDER` defaults to `none` in production.
  Review fixes: the budget's hard stop holds under concurrency (each call in flight holds its worst case,
  `ai_budget_holds`); the agent skips blocked customers and those who revoked consent, runs one turn at a time per
  conversation, creates at most one order per message, never sends a reply cut off by `max_tokens`, and follows merged
  contacts; the Anthropic adapter sends thinking blocks back unchanged in the tool loop and allows enough output for
  adaptive thinking; privacy erasure also covers answers learned from the customer's words and the agent's tool inputs;
  retention (`conversations_days`, `logs_days`) purges the AI copies of conversations and the AI actions log.
- **Transactional outbox** (#29, ADR 0006): `order.confirmed.v1` and `deposit.paid.v1` (gateway payments) are written to
  `events_outbox` in the change's transaction, on the workspace's shard, behind the `outbox` flag (`none` by default).
  `trik:outbox:relay` (every minute) publishes them in order per workspace through a transport: `log` by default
  (Redpanda isn't deployed), `null`, or `redpanda` (its HTTP Proxy); `trik:outbox:status` and `trik:outbox:prune`
  (daily, 7 days). An `OutboxConsumer` base deduplicates on `event_id`; CI checks every produced envelope against its
  JSON Schema. In-process listeners are unchanged. Runbook `docs/runbooks/outbox.md`.
- **Structured logs, traces and error tracking** (#31): every log line carries `request_id` (also in the jobs a request
  queues), `workspace_id` and `trace_id`, with emails, phone numbers and secret-looking keys masked; `LOG_FORMAT=json` for
  one JSON object per line. W3C `traceparent` in and out of every request, continued by its jobs; spans exported over
  OTLP/HTTP when `OTEL_EXPORTER_OTLP_ENDPOINT` is set. Reported errors go to a Sentry-compatible tracker when
  `SENTRY_DSN` is set, scrubbed (no bodies, headers, query strings or IPs) and rate limited. Runbook
  `docs/runbooks/observability.md`.
- **Bot protection on sign-up and password reset** (#364, API part): Cloudflare Turnstile checked server-side before
  anything else (`cf-turnstile-response`; 422 `bot-check-failed`, 503 `bot-check-unavailable`), off unless
  `TURNSTILE_ENABLED` and `TURNSTILE_SECRET_KEY` are set.
- **Factories and Egyptian fake data** (#93): `Contact`, `Order` and `Conversation` factories with made-up Egyptian names,
  mobiles, governorates and addresses (`EgyptianFake`); `trik:seed-demo` is the demo dataset command (`trik:demo`).
- **Runbooks** (#186): rollback, incident response, queue backlog, webhook outage, dispatcher rate limited, courier API
  down, adding a shard, rotating every secret, observability and the outbox.
- **Encryption review** (#23): `docs/security/encryption.md` (what is encrypted in transit and at rest, what isn't and
  why).

- **Automations engine (API, WP21: #245, #240, #131, #130)**, behind the `automations` flag (`none` in production).
  Triggers (keyword with Arabic folding, any message, campaign reply, order created / confirmed / shipped / delivered /
  refused / cancelled, abandoned cart, tag added, no order for N days), entry conditions and up to 50 steps (text in the
  24-hour window, approved template, wait, branch, tag, assign, hand off, custom field, note, webhook through the safe
  HTTP client, stop). Drafts validated as edited and in full on publish (limits, no loops, every step reachable, every
  tag, team, person, number and field real, the publisher's own permissions as a ceiling), numbered versions and
  restore, pause and archive, a dry-run test against a customer, run history with each step's result and estimated
  cost, flow analytics. The engine: one run per trigger event, each step recorded once with what it did (no double
  sends), waits woken by `automations:tick` per shard, exit when the customer orders, at most 10 runs a customer a
  day, tags added by automations never start another; blocked customers, consent, quiet hours, the 24-hour window and
  the marketing budget's hard stop respected. Keyword answers run on the webhook batch (one cached index, no query
  when nothing matches), beat the welcome message and skip customers in a confirmation. Ten recipes in Arabic and
  English. Permissions `automations.automations.view` (owners, admins, marketers, supervisors, read-only) and
  `.manage` (owners, admins, marketers). Steps are checked again against the publisher's permissions when they run (a
  publisher who lost the permission or left fails the step, and a webhook drops the phone); a webhook's answer is read
  up to 64 KB; win-back and abandoned-cart triggers are queued per automation from the tick and paged.
- **Couriers (API, WP20: #195, #196, #197, #202, #203, #204)**, behind the `couriers` flag (`none` in production):
  courier accounts per workspace (credentials and webhook secret encrypted, checked with the courier, per-account signed
  webhooks routed by `couriers_account_route()`); single and bulk handoff (`/v1/couriers/handoffs`) on the account, the
  courier or the suggested courier; labels (the courier's PDF, or Trik's own PDF with a Code 128 barcode, and an Arabic
  HTML label); polling fallback in `couriers:tick`; settlement import (CSV, and the courier's API where it has one);
  delivery rescue after a failed attempt (another day or a corrected address over WhatsApp, quiet hours and consent
  respected, answered back to the courier; failures to the team); a courier scorecard per governorate or area and a
  per-order suggestion with logged overrides; returns and exchanges with photos, approval, courier pickup and
  refund/exchange tracking. The fake courier does it all; Bosta (`COURIERS_BOSTA_ENABLED`, off) is untested against the
  live API. Automations: `order_out_for_delivery` and `order_delivery_failed` triggers (#568).
- **Payment links on the seller's own gateway (API, WP20: #205, #215, #189, #191)**, behind the `payment_links` flag
  (`none` in production; ADR 0005: the money goes to the seller's account, Trik only reads signed events): gateway
  accounts per workspace (credentials and webhook secret encrypted, checked with the gateway, per-account webhooks routed
  by `payments_account_route()`); payment links for what an order owes (`POST /v1/orders/{id}/payment-links`), sent in
  chat inside the 24-hour window; the prepaid offer with the seller's discount, by hand or on its own after a
  confirmation; deposits as links on the connected account; each gateway event applied once with amount and currency
  checks; a paid link takes the discount off the order and the amount off the cash to collect (fully paid → prepaid);
  refunds (all or part) through the gateway, one at a time per link and with an Idempotency-Key; one open payable link
  per order; a prepaid discount of at most half the amount. The fake gateway does it all; Paymob (`PAYMENTS_PAYMOB_ENABLED`, off) is
  untested against the live API.
- **Organisations, privacy and localisation (API, WP28: #290, #291, #293, #294, #296, #372, #373)**, each new behaviour
  behind a flag (`none` in production):
  - **Branches** (#291, `branches`): branches per workspace with the governorates, Gulf regions and districts they
    serve and a fallback (`/v1/team/branches`); a new order gets the branch serving its address (`orders.branch_id`,
    `GET /v1/orders?branch_id=`), a customer's next conversation goes to that branch's team before the assignment
    rules, and the funnel groups `by=branch`. Permissions `workspace.branches.view` (every built-in role) and
    `.manage` (owners, admins).
  - **Customers' own data requests** (#293, `data_requests`): `POST /v1/compliance/requests` records a verified
    `data_request` or `customer_erase` (WhatsApp chat in the last 30 days, or email / document / in person with a
    note, kept encrypted), idempotent per customer while open, with a deadline (`COMPLIANCE_SLA_DAYS`, 30; overdue
    counted in the list and logged daily). Exports now include messages, conversations with notes and automation runs;
    erasure deletes the contact, messages, conversations, automation runs, campaign sends, store and developer webhook logs and one-time codes, and
    anonymises the orders (kept for the books on an erased-customer placeholder). Permission
    `compliance.requests.create` (owners, admins).
  - **Retention** (#294, `retention`): `GET`/`PUT /v1/compliance/retention` per workspace for conversations (30 days
    minimum), media (7) and logs (7), everything kept by default; `compliance:retention` (daily) queues a bounded,
    set-based purge per workspace on its shard. Orders, invoices, payments, message costs, contacts, consents, audit
    logs and privacy requests are never purged. Permissions `compliance.retention.view` (read-only too) and `.manage`.
  - **Gulf** (#296, `gulf`): Saudi regions and the UAE's emirates with their main cities and districts
    (`GET /v1/addresses/countries`, `/v1/addresses/regions`, districts `country=SA|AE`); a workspace `country` (EG, SA,
    AE) that decides how local phone numbers are read (+966, +971), `calendar` (`gregorian`/`hijri`, display only, also
    per person on `/v1/auth/me`), `calling_code` and `currency_minor_digits` in the settings; money stays integer minor
    units (3 digits for KWD, BHD, OMR, JOD).
  - **Several workspaces** (#290): `/v1/auth/me` returns and `PATCH` saves the workspace opened last.
  - **Organization report across brands** (#372): `GET /v1/organization/reports/brands` (and `.csv`), read-only over
    the brands the viewer may see reports in. Permission `organization.reports.view` (owners, admins).
  - **Organization audit and moving a workspace** (#373): audit filters (`actor`, `workspace`, `action`, `from`, `to`),
    `GET /v1/organization/audit/actions` with labels, workspace deletions and billing changes now in the organization
    log; a workspace moves to another organization when both owners agree (`/v1/organization/transfers`, 7 days,
    `keep` or `remove` its people, billing moves with it, same shard only). Permission
    `organization.workspaces.transfer` (owners). With `remove`, open invitations are withdrawn and the workspace's API
    keys revoked and webhooks switched off; suspended workspaces and ones being deleted don't move (409).
  - Dark mode (#297) is a web-only change and is not part of this API work.

- **Media and interactive messages (API, WP5: #94, #65, #66)**, behind the `media` and `interactive_messages` flags
  (`none` in production). A new Media module: private files on the local disk (a shared `app_private` volume in
  production) or any S3-compatible bucket, typed by their bytes with WhatsApp's types and limits, names cleaned,
  scanned by ClamAV (clamd) before they are shown or sent, infected files quarantined, served through 5-minute signed
  links (`POST /v1/media`, `GET /v1/media/{id}`, `GET /v1/media/{id}/url`), counted per workspace with an optional quota,
  and deleted by `media:prune` (unsent uploads after a day, files after 180 days, quarantine after 30). Customers'
  images, video, voice notes, documents and stickers are downloaded on the queue (never in the webhook batch; expired
  ids, oversize files and outages handled) and attached to their messages; locations, contact cards, reactions,
  button and list choices and quoted messages are shown in the message API (`attachment`, `quoted`, `content`). Agents
  send uploaded files (uploaded to the provider once per number), reactions, quoted replies, lists, link buttons and
  product cards from the Commerce catalogue (a Meta catalogue card with a number's `catalog_id`, otherwise a link
  button with picture and price), all checked against WhatsApp's limits. Browser voice notes (WebM) become Ogg voice
  notes when ffmpeg is installed, otherwise they go as documents. Automations: a `button_reply` trigger and a
  `message.reply_id` condition. Deposit proofs (#563) are stored on the media storage when `media` is on; older proofs
  are read where they are. Hardened in review: a file read only in part (a truncated file, a dropped bucket
  connection) is never scanned and recorded clean; inbound downloads stream to a temporary file and stop at the size
  limit (a 100 MB document no longer has to fit in PHP's memory); Meta media is fetched only from Meta's media host over
  https; two overlapping runs of one download keep a single file.
- **Developer platform (API, WP24: #286, #285, #146, #287, #288, #208, #289)**, behind the `developer_api` flag
  (`none` in production). Workspace API keys (`trk_dev_…`, or `trk_test_…` for the sandbox) with read/write scopes per
  resource and a `contacts.pii` scope (phones and emails masked without it), granted only within the member's own
  permissions for the key's whole life (demoted makers' keys shrink, a maker who leaves suspends them, rotating needs
  every scope); shown once and stored as SHA-256; per-key limits (120 a minute by default) and a workspace limit, monthly
  usage and an optional quota, an IP allow-list, a 24-hour rotation overlap, immediate revocation, audited; HQ sees
  them without secrets. Webhook subscriptions for `order.*`, `conversation.*`, `message.received`, `contact.*`,
  `campaign.*` and `automation.*`, signed `v1=HMAC(ts.body)`, retried with backoff, a delivery log with replay and a
  test ping, switched off after 3 days of failures with an email to the owners; SSRF-safe and answers read up to 1 MB.
  The public API under `/v1/public`: send a WhatsApp text or template (consent, quiet hours, budget stop and blocked
  customers respected; idempotent), send and verify one-time login codes through an authentication template or SMS
  (hashed, 10 minutes, 5 attempts, per-phone and per-key limits, SMS fallback, never logged), Zapier-style REST hooks
  (subscribe and unsubscribe), the public OpenAPI document at `/v1/public/openapi.json` and a Postman collection
  (`scripts/developer/public-api.py`). Order tracking data for a signed token at `/v1/track/{token}` with nothing
  personal (#289). Permission `developer.api.manage` (owners and admins). The store API keeps its behaviour and now
  shares the key hashing, idempotency and signing code. Guide: `docs/guides/{en,ar}/developer-api.md`.
  The public REST resources (#284): customers (list, read, find-or-add by phone, change), conversations (list, read,
  messages, assign, close), orders (list, read, create, fix the address or note, cancel while the board allows it),
  templates, campaigns (list, read, start a draft) and reports (dashboard, funnel); cursor pagination, filters and
  `updated_since` for polling, unknown fields refused, idempotent creates, problem+json errors.
- **True profit and ad attribution** (API, WP25: #220, #221, #222, #223, #224; new `Profit` module, flags `profit` and
  `ad_spend`, `none` in production). Product costs per SKU with effective dates (an order uses the cost in effect on its
  day; CSV import), stored exchange rates, cost settings (shipping, the return leg, the COD fee, the payment fee). Each
  order's profit = revenue − product cost − shipping (both ways when refused) − COD fee − payment fee − WhatsApp cost −
  allocated ad spend, marked estimated while open or while a cost is missing; recomputed per workspace day by a
  debounced, unique queued job on every order, cost, rate, spend or settings change. Ad spend from Meta, TikTok,
  Google Ads and Snapchat behind `AdSpendSource` (tokens encrypted; a deterministic Fake by default and in the Lab; the
  live adapters are untested against the real APIs) or a CSV export, converted to the workspace's currency at the stored
  rate. Ad spend goes to the orders its Click-to-WhatsApp ad started, then to chat-link orders of its UTM campaign, then
  blended over the day. Daily rollups behind `GET /v1/analytics/profit` (by day, product, campaign, courier,
  governorate, source, agent) and `GET /v1/analytics/ads` (conversations, orders, delivered orders, revenue, spend and
  ROAS per ad). Finance permissions `profit.finance.read`, `profit.costs.manage`, `profit.ad_spend.manage`: owners and
  admins only by default. The courier's settled fee (Couriers' settlement imports, through `App\Support\Profit\CourierFees`)
  replaces the shipping setting once an order's shipment is settled.
- **CRM depth (API, WP27: #75, #124, #270, #271, #272, #273, #236)**, behind the `crm` flag (`none` in production).
  Dynamic segments: a validated filter (attributes, custom fields, tags, tier and risk flags, consent, order count and
  value, last order, products bought or not, governorate, abandoned cart, last message; nested any/all groups) compiled
  to SQL from fixed fragments with every value bound, live counts and member pages with a time limit, used as campaign
  audiences (`segment_id`) and as the automation condition `contact.segment`. The sales pipeline: stages per
  workspace, deals linked to a customer, a conversation and an order, lost reasons required on loss, and a won/lost
  report by reason. Tasks and follow-ups with an owner and a due time, overdue first, reminders pushed to the owner by
  `contacts:tick`. Duplicate customers found by national number (+20 / 0 forms), email and name; merging moves orders,
  deals, tasks, runs, clicks and the conversation (two conversations fold into one, history from both numbers kept) in
  one transaction, carries opt-outs, makes the other number resolve to the customer, and can be undone for 24 hours;
  `POST /v1/inbox/conversations/{id}/merge` does it from the inbox. New permissions `contacts.segments.*`,
  `contacts.deals.*`, `contacts.pipeline.manage`, `contacts.tasks.*`, `contacts.contacts.merge`.
- **Team supervision (API, WP27: #277, #278, #279, #280)**, behind the `supervision` flag (`none` in production). The
  supervisor's live view (agents' status, load and waiting customers, the queue per team), take-over and reassign with
  audit and a real-time notice to the agent, private coaching notes; quality checklists, reviews with a weighted score
  and scores over time; monthly targets per agent (confirmed orders, delivered orders and value, credited to the
  confirmer) with progress and commission in piastres; agent activity (first and last seen, active minutes) from the
  app's heartbeat only, kept 180 days. New permissions `team.supervision.*`, `team.quality.*`, `team.targets.*`.

- **More channels (API, WP26: #81, #82, #274, #254, #275)**, behind the `instagram`, `messenger` and `webchat` flags
  (`none` in production). Conversations and messages carry a `channel` (`whatsapp`, `messenger`, `instagram`,
  `webchat`); WhatsApp's conversations and its webhook drain are unchanged. Instagram DMs, story replies and mentions
  and Messenger messages through Trik's Meta app: one webhook (`/webhooks/meta/messaging`, `X-Hub-Signature-256` with
  the app secret) routed by Page or Instagram account id (`channels_account_route`, ids only), one conversation per
  person, their name read once, redeliveries and echoes written once, read receipts. Replies from the inbox: text within
  24 hours, then with the human agent tag up to 7 days when allowed (`META_HUMAN_AGENT_TAG`), queued and sent at most
  once. Connecting a Page and its Instagram account through Facebook Login for Business (state checked, tokens
  encrypted, one workspace per account). People are linked to a customer only by someone on the team
  (`channels.identities.link`). Comments on posts and ads: a queue, public replies, hiding, one private message per
  comment within 7 days, and rules (keywords, posts) that answer by themselves with hourly limits per account. The
  website chat: widgets for listed https sites, an anonymous public API under `/webchat/{key}` (signed visitor tokens,
  CORS for the widget's sites only, limits per visitor, IP and widget, a honeypot), replies pushed on the visitor's
  Centrifugo channel, and "continue on WhatsApp" through a chat link with a one-off ref that suggests the WhatsApp
  customer and counts as the link's entry. Meta is behind `MetaMessagingClient`: a fake (tests, local, the System Lab)
  and a Graph API adapter tested with HTTP fakes only (untested against the live API).
- **Gulf-ready money (Billing, part of #147, owner decisions 2026-12-18; behind `billing`).** Plans are priced per
  currency (EGP, SAR, AED, USD, integer minor units): owner staff set SAR, AED and USD prices in HQ (`prices` on
  `PATCH /v1/admin/billing/plans/{plan}`, audited; EGP stays the plan row's price). A workspace is billed in its
  workspace currency when plans are priced in it, else USD (`BILLING_FALLBACK_CURRENCY`); a plan without a price in that
  currency is not offered (`GET /v1/billing/offer`; `GET /v1/billing/plans?currency=`). The subscription keeps its
  currency with its terms: invoices, proration, dunning, credit (per currency) and fixed codes (with a currency;
  `coupon-invalid` `wrong_currency`) use it; a renewal after a currency change bills the month that ended on its own
  invoice. Owners choose what happens past the bundle (`PUT /v1/billing/overage`: allow, cap at N extra orders, or
  block new confirmations; default allow): capped or blocked orders are not billed and are not sent for confirmation
  (`confirmation_skipped`, `plan_limit`); a change during a month keeps the extra orders already let through billed and
  never bills the ones held back. The organization billing page gives open amounts per currency (`amounts_due`). VAT is unchanged (EGP 14% when on); Gulf VAT is a later owner decision.
- **Gulf regions on addresses (part of #296, `gulf`).** Kuwait (6 governorates), Qatar (8 municipalities), Bahrain (4
  governorates) and Oman (11 governorates) join Saudi Arabia (13 regions) and the UAE (7 emirates) in the address data,
  with Arabic and English names, their phone plans, currencies and time zones; local 8-digit numbers are read in those
  workspaces. Order addresses are country-aware: `governorate`/`region` take a Gulf region code with an optional matching
  `country`, and a Gulf customer's phone picks the country of an address that names none (stored addresses without a
  country read as Egypt). Chat address capture, the delivery rescue, the parse endpoint (`country`), shipping rates and
  quotes (Selling), courier shipments, scorecard, suggestions and labels (Couriers), the risk score, the board filter and
  the Shopify write-back use the Gulf regions. Egyptian addresses are unchanged.
#### Fixed (channels, selling, profit and AI, #592 and #593 review follow-ups; behind flags that are `none` in production)
- **Facebook comment authors** (Channels): a Page's comment names its author by an id that is not their Messenger
  (Page-scoped) id, so the block and opt-out check on automatic comment answers only matched on Instagram. Meta's answer
  to a private reply names the recipient's Page-scoped id: it is kept per account and commenter
  (`channels_commenter_links`, new shard table, RLS, ids only; deleted with the person on a customer's erasure), and the
  commenter's later comments find their Messenger person and the customer the team linked to it. Without a link the
  comment is answered as before (Meta gives no phone). The Graph adapter reads `recipient_id` (tested with HTTP fakes and
  a recorded payload only: untested against the live API).
- **Stuck public reply claims** (Channels): an error that escaped between the claim and Meta's answer (or a worker that
  died) left the claim with no reply id, and the comment could never be answered. Such a claim is taken over after
  `CHANNELS_PUBLIC_REPLY_CLAIM_SECONDS` (120, at least 30; above the Graph client's 15 s timeout); one conditional update,
  so two people taking it over at once still get one 200 and one 409. A request whose claim got old before Meta was
  asked (a stalled worker) gives it back without posting, and a late failure gives back only its own claim, so a
  takeover never posts next to a request still on its way.
- **Inbox search by a Messenger, Instagram or website chat person's name or username** (Channels, Inbox) uses a trigram
  index (`channels_identities_search_idx` on the workspace and the normalised name and username joined by `chr(1)`,
  built `CONCURRENTLY`) through the narrow
  definer function `channels_search_identities` (ids only, the active workspace from the session, like
  `contacts_search_names`): under row-level security `like` could use no index and scanned the workspace's people.
- **`selling:stock-alerts`** (Selling) no longer loads every waiting product id of a shard every five minutes: it pages
  through them (`--page`, 1,000) and, between full sweeps (`SELLING_STOCK_ALERTS_FULL_SWEEP_MINUTES`, 30, or `--full`),
  asks Commerce only about products changed since the shard's last run (two minutes of overlap; Commerce's
  `InStockProducts::inStockOn` takes `changedSince`). With no record of the last run (first run, the cache emptied or
  down) the run is a full sweep.
- **`profit:backfill --all`** (Profit) no longer queues every workspace's day jobs with the same 60 s delay: at most
  `--limit` (100) workspaces a run, `--stagger` (60) seconds apart, each workspace's days spread over those seconds
  (`RecomputeProfitSince` carries the spread; a job queued by the previous release runs with none). The next run
  continues after the last workspace queued and after the previous run's last delay (cached; `--restart`, `--after`).
  Still idempotent: a day's run replaces the day.
- **AI agent: role-play requests** (Ai): "act as my lawyer", "act as the doctor", "behave like my mother", "pretend to be
  my lawyer", "play the role of…", "اتصرف كأنك محامي", "اعتبر نفسك دكتور", "العب دور…" now count as prompt injection
  (hand-off) when aimed at the model (the start of the message, "you", "please", a greeting); ordinary phrases ("act as
  a gift", "I act as an agent for…", "can these earbuds act as a translator?", "role play costumes", "you are my
  brother" as thanks, "خليك جدي معايا", "خليك حبيبي", "الدور التالت") don't. The attack and ordinary corpus grew in both
  languages.

#### Changed
- **The billing currency follows the workspace's country, with a Trik HQ override (Billing, part of #147, owner decision
  2026-12-18; behind `billing`).** The country decides (Egypt EGP, Saudi Arabia SAR, the UAE AED, else
  `BILLING_FALLBACK_CURRENCY`, USD); the display currency of Settings → Localisation no longer affects billing (a seller
  could pick a cheaper one). Once a workspace has had a paid (non-trial) term or a paid invoice its billing currency is
  locked: a country change no longer moves it, only owner staff can, with
  `PUT /v1/admin/workspaces/{workspace}/billing/currency` (new HQ permission `platform.billing.currency`, owner only; a
  fresh step-up, a reason, audited `billing.currency_overridden`; `currency: null` clears it). A running paid term keeps
  its currency: the new one applies from the next renewal. Country changes that touch billing are in the workspace's
  audit log (`billing.currency_changed`, `billing.currency_kept`). The billing currency and its source show in HQ's
  workspace billing (`billing_currency`) and the seller's subscription (`billing_currency`, and the offer's
  `workspace_billing_currency`). Existing subscriptions keep the currency they are billed in today (backfill).
- **Address country: the store's country before the customer's phone (#590 follow-up, `gulf`).** An order or chat reply
  that names no country is read in the workspace's country; a customer's Gulf (or Egyptian) phone from another country
  counts only when the address text names a region there and reads better than in the store's country. An Egyptian
  store's order from a Saudi number with "12 شارع التحرير الدقي" stays Egyptian (before: read with Saudi regions).

#### Fixed (billing, #590 follow-ups)
- **A renewal no longer silently drops a pending downgrade** to a plan not sold in the billing currency: the term renews
  on the current plan and interval, the reason is kept on the subscription (`renewal_note`, cleared by the next plan
  choice), written to the workspace's audit log (`billing.pending_change_kept`) and emailed to the owners
  (`plan_change_kept`, Arabic and English, after commit).
- **The overage cap is race-safe:** the confirmation gate decides on the subscription row under its lock and counts the
  order on the meter before counting the others, so orders confirmed at the same moment can't go past the bundle plus
  the cap (before: each counted only the meter rows already written).

#### Changed (billing, owner decisions 2026-12-21; part of #147; behind `billing` unless noted)
- **The public plan list shows the visitor's country's currency.** `GET /v1/billing/plans` without `?currency=` reads
  the visitor's country from Cloudflare's `CF-IPCountry` (two letters only; `XX`, Tor and anything else are ignored) and
  lists that country's billing currency (Egypt EGP, Saudi Arabia SAR, the UAE AED, others USD) when plans are priced in
  it, else EGP. `?currency=` still wins. New `meta.currency_source` (`query`, `country`, `default`) and `meta.country`; a
  list chosen by country is `Cache-Control: private, max-age=300` with `Vary: CF-IPCountry`, one asked for is
  `public, max-age=300` (`private` on a call from the seller app's origin, which carries its session cookies). `BILLING_VISITOR_COUNTRY_HEADER` (default `CF-IPCountry`; empty: always EGP). Public, not
  behind the flag; nothing changes until HQ sets Gulf or USD prices.
- **VAT only on EGP invoices** (by the invoice's currency since the 2026-12-22 polish below). With
  `BILLING_VAT_ENABLED`, Egyptian VAT (14%) applies to EGP invoices (start, renewal, overage, proration); SAR, AED and
  USD invoices carry none until Trik registers there. The public list's `meta.vat` is the rate of the listed currency
  (EGP 14% when on, others 0).
- **Unpaid subscriptions follow the country rule.** #591's backfill pinned existing unpaid trials to the currency they
  were billed in then (`previous`); migration `2026_12_31_000610` (and `php artisan billing:currency-follow-country`,
  safe to re-run) removes that pin from every unpaid, unlocked subscription (a trial, or one that ended or was cancelled
  without a payment), so it follows its country; a trial without a chosen plan takes its trial terms in that currency.
  Locked (paid) subscriptions and those with a paid invoice are untouched; HQ's override still wins. Each move is in the
  workspace's audit log (`billing.currency_changed`, `reason` `country_rule`).
- **HQ shows a country mismatch.** `GET /v1/admin/workspaces/{workspace}/billing` has `country_check`: the declared
  country, each connected WhatsApp business number's calling-code country (never the test number), and `mismatch` when
  one differs (an unknown calling code counts as different). A signal only: nothing changes by itself. Read through the
  WhatsApp module (`NumberDirectory::businessPhones()`).

#### Changed (billing polish, owner decisions 2026-12-22; part of #147; behind `billing`)
- **VAT follows the invoice's currency, not the declared country.** An EGP invoice carries Egyptian VAT (14%, when
  `BILLING_VAT_ENABLED`) whatever country the workspace declares: an EGP-locked Egyptian seller who declares Saudi
  Arabia keeps paying it on EGP invoices, and so does a workspace Trik HQ bills in EGP. SAR, AED and USD invoices carry
  their own rate, 0 until Trik registers there. `billing.vat.rates` is now per currency (`EGP` 1400 bps, `SAR`, `AED`,
  `USD` 0); `Vat::rate($currency)`. Renewals, prorations, overage, credit and codes all follow it (VAT on the total
  after the code).
- **The overage cap decision runs two statements fewer.** With cap or block, the decision counts the order on the meter
  and reads its own `counted_at` inside the count (one statement, `UsageMeter::recordAndCountBefore`), then writes the
  decision: the locked subscription row, the count, the decision (before: five). Same lock order (the subscription row,
  then the meter), still exact and race-safe; allow is unchanged and takes no lock. A query-count test guards it.
- **The cap is exact with orders not sent for confirmation.** An order the confirmation engine doesn't send (not COD,
  the engine off, a blocked customer, an old order) is marked on the meter (`billing_usage.gate` = `unsent`, with cap or
  block only, after the engine's own listener) and counts against every later decision, also one for an order that
  entered before it. Before, such an order that entered between an order and its decision didn't count, so one
  confirmation more than the bundle + the cap could go out (billing already stopped at the cap). Migration
  `2026_12_31_000700_billing_usage_gate_unsent` widens the check.

#### Fixed (billing, #591 follow-ups)
- **The overage cap is decided exactly at its boundary.** Two orders already on the meter but not decided could both be
  held back while the cap still had room (each counted the other). A decision now counts only the orders let through
  before it and the undecided ones that entered Trik before it, and records its outcome on the meter
  (`billing_usage.gate`, under the same row lock, so it stays race-safe and never goes past the cap). Held-back orders
  are counted but don't use the room and are not billed (the invoice, the usage figures and a setting change's carry
  use the same count); the usage endpoint shows them (`overage.held_back`).
- **No extra reads in the billing summary and the offer.** The seller's subscription, the offer and HQ's workspace
  billing read the subscription row and the workspace's settings once (the billing currency is resolved from the row in
  hand; the offer computed it twice). A query-count test guards it.
- **An HQ billing-currency override no longer starts a trial.** On a workspace without a subscription the override
  waits in `billing_currency_overrides` (new shard table, row-level security) and the subscription takes it when it
  starts; the audit line says `applies_at: subscription_start`.

#### Changed
- **Owner decisions of 2026-12-18.**
  - **Erasure keeps a "do not message" tombstone** (Compliance, Contacts): erasing a customer who had opted out now
    leaves, per workspace, the number sealed with the tombstone key (see the next item), the purpose, the source and the
    day: no readable personal data (`contacts_optout_tombstones`, shard table with RLS,
    append-only for the app). A contact created again for that number (CSV import, consent import, a new chat, orders,
    the public API) gets the opt-out back, so campaigns, automations and back-in-stock alerts skip it; the public API
    refuses a utility send to a tombstoned number without a contact. Never purged by retention; removed only with the
    workspace. A customer who never opted out leaves nothing.
  - **The tombstones have their own key** (Contacts, Platform): `TOMBSTONE_KEY` instead of a secret derived from APP_KEY,
    so an APP_KEY rotation no longer touches them. A tombstone is a digest of the workspace and the number sealed with
    AES-256 under that key (`TombstoneToken`), so it moves to a new key without the number: `TOMBSTONE_PREVIOUS_KEYS`
    keep matching during a rotation (a match is copied under the current key) and `php artisan trik:tombstones:rekey`
    (`--dry-run`, `--batch`; each shard's owner connection, counts only) re-seals all of them. In production the writer
    refuses without the key (`TombstoneKeyMissing`: the erasure fails, deletes nothing and is retried) and
    `platform:watch` alerts (`secrets.tombstone_key`, email and alert URL; not on HQ's Health list yet); elsewhere an
    empty key means one derived from APP_KEY. Tombstones written under the APP_KEY-derived secret keep matching through
    a one-time fallback (`TOMBSTONE_LEGACY_APP_KEY`: off in production, on elsewhere; each legacy match is logged and
    production alerts while it is on). Ansible `tombstone_key`, `tombstone_previous_keys`,
    `tombstone_legacy_app_key`; runbook `docs/runbooks/app-key-rotation.md`, "Tombstone key".
  - **Commission visibility** (Team, from #582): everyone's targets and commission (`GET /v1/team/targets`) need the new
    `team.commission.view_all` (owners, admins, supervisors); anyone else with `team.targets.view` (read-only, a custom
    role) gets only their own row (`meta.scope`: `all` or `own`); agents read theirs at `/team/me/targets`.
  - **Automatic messages** (Team, from #544): at most one automatic message per customer per cooldown (12 hours by
    default), whatever the kind: the welcome and away messages share it. Conversations waiting unassigned are assigned
    as soon as an agent comes online (by hand, by an owner, or back from auto-away), gets more capacity or a new shift,
    or the rules change (a queued, bounded sweep per workspace: `SweepBacklog`), besides `team:tick` every minute; only
    where a rule assigns, by teams, capacity and shifts.
- **Sessions encrypted** (#23): `SESSION_ENCRYPT=true` is the Ansible default (signs web users out once, at the Ansible
  run that applies it). Production logs default to JSON (`LOG_FORMAT=json`).
- **CI supply chain** (#363): every GitHub Action is pinned to a commit SHA with its tag as a comment; the Security
  workflow fails on an unpinned `uses:`. Dependabot (already on for actions, composer, npm, gomod and docker) bumps the
  SHAs.
- The request id reaches logs through Laravel's Context (`extra.request_id`) instead of the log context.
- `PATCH /v1/auth/me` no longer requires `locale`: any of `locale`, `calendar`, `last_workspace_id` (at least one).
- Local phone numbers are read with the workspace's country (Egypt unless a Gulf country is set); reading a workspace's
  settings now costs one query per order recorded.
- Idempotency keys on multipart requests compare the form fields and the files' names, sizes and SHA-256 instead of the
  raw body (its boundary changes on every retry, so a retried upload was refused as a different request).
- The production compose shares `storage/app/private` between the api, worker and scheduler containers (the
  `app_private` volume); before, files written by one container were invisible to the others and lost on redeploy.
- PHP accepts uploads up to 101 MB, and `/v1/media` takes request bodies up to 101 MB (`MAX_BODY_BYTES_MEDIA_UPLOADS`,
  and the edge Caddyfile); every other route keeps its limit.

#### Security
- **Store consent links are bound to the browser that started them** (#564 review). Google Sheets sign-in,
  WooCommerce's approval and the Shopify install set an HttpOnly, Secure, SameSite=Lax nonce cookie (path-scoped, only
  its hash kept); the callback refuses without it, single use, and shows a bilingual "Nothing was connected" page. A
  forwarded link can no longer put someone else's spreadsheets or store keys in the sender's workspace. WooCommerce's
  keys are only kept (encrypted) until WooCommerce sends the starting browser back to `/webhooks/woocommerce/return`.
  Shopify installs started in Shopify start OAuth at once, bound to that browser, and wait (token encrypted, 30
  minutes) for a signed-in member in the same browser to claim them (`POST /v1/commerce/shopify/claim`). The Sheets
  store shows the Google account that approved (`account`; scopes `openid email` added).
- **Size caps on answers from servers Trik doesn't control:** WooCommerce sites and Google 5 MB, webhook receivers 1 MB
  (`App\Support\Http\ResponseLimit`: uncompressed, the transfer stopped at the cap). Over it: `response-too-large`.
- **Google access tokens are encrypted in the cache.**

#### Fixed
- Rotating a store API key at the 10-key limit no longer answers `key-limit`: a replaced key in its last 24 hours
  doesn't count (keys and replaced keys together stay under 20).
- **Profit and ads review follow-ups (#584):** ad spend is no longer counted twice when a campaign-level CSV and an
  account's ad-level sync cover the same platform and day: one source per platform and day (the API wins over a CSV),
  then the most detailed level within it (`CountedSpend`; the spend list shows `counted` per row). New
  `php artisan profit:backfill {workspace}|--all [--days=]` computes the past days of a workspace that turned `profit` on
  after its orders (idempotent, chunked, queued inside each workspace). The profit jobs take their 900 s unique lock only
  when a real queue holds them (not with the queue off, as `trik:demo` runs, nor inline), so a fresh demo no longer blocks
  recomputes for 15 minutes. `/v1/analytics/ads` and a conversation's source return an ad's `source_url` only when it is an
  https link.
- **CSV exports:** every CSV goes through one writer (`App\Support\Csv\CsvWriter`): each text cell, headers included,
  that starts with = + - @, a tab or a carriage return opens as text. Newly covered: workspace names in
  `analytics:pilot-report` and custom field keys in the contacts export's header.
- **AI agent review follow-ups (#585):** a reply that states a store policy (returns, warranty, delivery terms) the
  knowledge and tools don't cover is held back after generation, even without a number (`ungrounded_policy` hand-off);
  the hand-off note is written as the AI agent (`author_kind: ai_agent` on inbox notes), not in the name of whoever last
  saved the settings; prompt-injection detection uses patterns, so ordinary phrases ("act as a gift", "override my
  address") no longer hand off on their own; the knowledge caps (sources, chunks) are counted under a per-workspace
  lock, so concurrent adds can't pass them.
- **Channels review follow-ups** (#586): two people (or a rule and a person) replying publicly to the same comment at
  once post one reply (the comment is claimed before Meta is asked; a refusal gives it back). Comment rules send no
  automatic answer to a commenter linked to a blocked or opted-out customer (`rule_outcome` `blocked` / `opted-out`, the
  comment stays open). A privacy export lists only the people the team linked to the customer, never those a WhatsApp
  hand-off only suggested. The inbox search finds Messenger, Instagram and website chat people by name or username, and
  through the customer they are linked to. The AI assistant and agent endpoints answer 422 `ai-channel-unsupported` on
  those conversations instead of 404. Indexes for `channels_identities.suggested_contact_id` and
  `channels_handoffs.contact_id` / `chat_link_id` (built concurrently).
- **Selling in chat follow-ups** (#587): a product card shows the product's own picture from the seller's files
  (`media_id`, uploaded by the send job after its virus scan; a picture that can't be sent leaves the card without it).
  Cancelling a chat order gives back the built-in stock of what the order still holds (an agent's edit after the
  checkout counts), never more than the checkout took. An "Add to cart" tap adds once even when its answer fails and the
  job is retried (`selling_shopper_taps`, keyed by the inbound message). Selling reads stock through Commerce's
  `InStockProducts` instead of querying `commerce_products`.
- **Privacy and team follow-ups** (#588): a new chat arriving while an erasure of that number commits gets the opt-out
  back (the contact insert's tombstone lookup runs after the insert, on a fresh snapshot:
  `contacts_tombstone_hits()`). Setting another agent's target without `team.commission.view_all` answers without
  `results`, `progress` and `commission.amount`. The agents report (and its CSV) shows other agents' confirmed revenue
  only to `team.commission.view_all` (owners, admins, supervisors); read-only sees their counts.
- **Tombstone re-key** (#589): `trik:tombstones:rekey` moves each batch with one insert and one delete (was two
  statements per row); a `TOMBSTONE_KEY` that isn't valid base64 says so (`not valid base64`), in the error and in the
  ops alert, instead of "shorter than 32 bytes".

#### Dependencies
- Minor and patch updates of the API, the seller app and Trik HQ, the landing and the status page (#569, #595, #596, #597,
  #602).

## [1.6.0] - 2026-12-14

The deploy checklist is in `docs/releases/v1.6.0.md` (Redis roles cutover, concurrent index builds, new settings, Meta
templates to create).

### Added
- **Inbox tools** ([#542](https://github.com/abdo-shrief270/trik/pull/542), API): internal notes and @mentions, quick
  replies with shortcuts, tags and priority, snooze (the chat comes back when the customer writes or the time ends),
  saved views, who is looking at a chat, bulk actions, and search over customers' names and message text. The screens
  for these are still to do.
- **Send approved templates after the 24-hour window** ([#511](https://github.com/abdo-shrief270/trik/pull/511)). When
  the window is closed, the composer shows the number's approved templates with a live preview of their values.
- **Address capture** ([#526](https://github.com/abdo-shrief270/trik/pull/526), [#536](https://github.com/abdo-shrief270/trik/pull/536)).
  334 Egyptian districts with the spellings people use, an address score, "paste the address" to fill the fields. When
  a customer taps Confirm on an order with a weak address, Trik asks for the address in chat, reads the reply (text or
  a location pin) and hands over to a person after two unclear replies. Workspace time zone and currency are now settings.
- **Orders from chat** ([#531](https://github.com/abdo-shrief270/trik/pull/531), [#538](https://github.com/abdo-shrief270/trik/pull/538)).
  Create an order from a conversation, a "Change" menu on the confirmation (address, items or something else) with a
  change request for a person to approve, shipping updates to the customer (picked up, in transit, out for delivery,
  failed attempt, delivered, returned), and an optional review request after delivery. Only a fake courier exists so far.
- **Campaigns, end to end** ([#522](https://github.com/abdo-shrief270/trik/pull/522), [#528](https://github.com/abdo-shrief270/trik/pull/528), [#534](https://github.com/abdo-shrief270/trik/pull/534)).
  A consent ledger (STOP words such as "stop" and "إلغاء الاشتراك" opt a customer out), a CSV consent import with an
  attestation, campaigns with a wizard, scheduling, quiet hours (22:00 to 09:00 for marketing) and a funnel. Off by
  default (`FEATURE_CAMPAIGNS`).
- **Billing** ([#540](https://github.com/abdo-shrief270/trik/pull/540), [#543](https://github.com/abdo-shrief270/trik/pull/543)).
  Plans, a usage meter, invoices, trials, dunning, a data export, organization billing, and a billing tab with coupons in
  HQ. Off by default (`FEATURE_BILLING=none`) and no real payment gateway yet: prices are placeholders.
- **Roles, audit, language, contacts and settings** ([#537](https://github.com/abdo-shrief270/trik/pull/537), [#541](https://github.com/abdo-shrief270/trik/pull/541)).
  Four new built-in roles (supervisor, confirmation agent, marketer, read-only), a workspace audit screen, a language
  preference per person, a contacts list, phone search that understands Arabic digits, and feature flags read by the app.
- **Ops alerts** ([#521](https://github.com/abdo-shrief270/trik/pull/521)). Queue lag, webhook backlog, a late
  scheduler, stale backups and Redis memory raise alerts in HQ, by email to owner staff and through the healthchecks.io URL.
  Runbook: `docs/runbooks/ops-alerts.md`.
- **Redis roles** ([#513](https://github.com/abdo-shrief270/trik/pull/513)). A queue instance that never evicts and a
  cache instance that may; rate limits, idempotency and sign-in state no longer live in the evictable cache. HQ Health
  shows both.
- **APP_KEY rotation** ([#512](https://github.com/abdo-shrief270/trik/pull/512)): `php artisan trik:keys:reencrypt`,
  secrets that fail closed per row, and `docs/runbooks/app-key-rotation.md`. The key itself is not rotated yet.
- **HQ support views** ([#520](https://github.com/abdo-shrief270/trik/pull/520)): audit log filtered by target, with a
  short summary of each change.
- **Help Center on trik.chat** ([#539](https://github.com/abdo-shrief270/trik/pull/539)). The seller guides in
  `docs/guides` (written in [#532](https://github.com/abdo-shrief270/trik/pull/532), Arabic and English, plus a Trik HQ
  handbook) are public pages at `trik.chat/help` and `trik.chat/en/help`, with search in the browser. The in-app help
  links open them (`NUXT_PUBLIC_HELP_URL`, default `https://trik.chat/help`). The edge image copies `docs/guides`.
- **Demo dataset and developer onboarding** ([#535](https://github.com/abdo-shrief270/trik/pull/535)). `make demo`
  (`php artisan trik:demo`) creates a demo organisation with two lab workspaces, about 150 orders, an inbox, consents and
  campaigns. Logins are made per run and printed once. Re-run safe, refuses production, sends nothing. New:
  `docs/getting-started/developers.md` and a 15-minute product tour.

### Changed
- **New look for the seller app and HQ** ([#524](https://github.com/abdo-shrief270/trik/pull/524), [#525](https://github.com/abdo-shrief270/trik/pull/525), [#529](https://github.com/abdo-shrief270/trik/pull/529), [#536](https://github.com/abdo-shrief270/trik/pull/536), [#527](https://github.com/abdo-shrief270/trik/pull/527), [#530](https://github.com/abdo-shrief270/trik/pull/530), [#533](https://github.com/abdo-shrief270/trik/pull/533)):
  one design kit, a labelled side rail and a phone tab bar, filters in a sheet on small screens, shortcuts, help in
  context, a calmer HQ, and the landing and sign-in on the same tokens. Western digits everywhere, including Arabic.
- Idempotency keeps only successful (2xx) answers, caps the stored body at 64 KB and has a per-person budget
  ([#513](https://github.com/abdo-shrief270/trik/pull/513), [#523](https://github.com/abdo-shrief270/trik/pull/523)).
  Retrying a failed request with the same key now runs it again.
- The edge accepts at most 1 MiB on `/webhooks/*` ([#537](https://github.com/abdo-shrief270/trik/pull/537)).
- HQ failed-jobs search reads in time slices under a 2 second budget and says when it stopped early
  ([#519](https://github.com/abdo-shrief270/trik/pull/519)).
- Front-end polish: no double reminders on retry, focus and permission fixes, copy ([#545](https://github.com/abdo-shrief270/trik/pull/545)).

### Fixed
- Caches that could serve a value read inside a rolled-back change now use one generation scheme
  ([#518](https://github.com/abdo-shrief270/trik/pull/518)).
- Billing access gate read the subscription outside the workspace and never applied a restriction; start and proration
  invoices could collide on their key ([#540](https://github.com/abdo-shrief270/trik/pull/540)).
- The landing `/features` page ran wider than a 390 px phone ([#533](https://github.com/abdo-shrief270/trik/pull/533)).

### Security
- Rate limits, idempotency and sign-in or install state moved out of the evictable cache, so a flush or eviction no
  longer resets login throttles or lets a retried write run twice ([#513](https://github.com/abdo-shrief270/trik/pull/513)).
- Idempotency can no longer fill the queue instance (successful answers only, body cap, budget).
- Encrypted columns fail closed per row after a key rotation ([#512](https://github.com/abdo-shrief270/trik/pull/512)).
- Search under row-level security goes through narrow definer functions that apply the workspace themselves
  ([#542](https://github.com/abdo-shrief270/trik/pull/542)).

### Operations
- Run Ansible (`--tags app`) and do the Redis roles cutover in `docs/runbooks/deploy.md`: the new `compose.yml`
  replaces the single Redis, and `deploy.sh` refuses to ship while the old container exists.
- Concurrent index builds outside a transaction, and the `btree_gin` and `pg_trgm` extensions
  ([#542](https://github.com/abdo-shrief270/trik/pull/542)); see the deploy runbook for checking and resuming.
- Rebuild the edge image (webhook cap, help center build). New settings and Meta templates: `docs/releases/v1.6.0.md`.

## [1.5.0] - 2026-12-14

Clear `failed_jobs` before releasing it, or expect a 10 to 30 minute migrate step
(`docs/runbooks/failed-jobs-alert.md`).

### Added
- **Failed jobs alert** ([#500](https://github.com/abdo-shrief270/trik/pull/500)). Staff now hear when failed jobs keep
  growing. The 4.8 million row flood of #478 went unnoticed for days; this is the fix.
  - `platform:watch` runs every minute and keeps one state per signal in a new `platform_alerts` table.
  - Rate: 25 failures in 5 minutes opens an alert (1 or more is a warning). Total: 100,000 rows kept opens one.
  - Owner staff get an email, and a healthchecks.io URL (`platform_alert_url`) is pinged each good run and marked
    failed while an alert is open, so a dead scheduler is noticed too.
  - HQ Health shows a banner: stale, rate, held, too many kept. The queues table shows failures in the last 24 hours.
  - An alert stays open at least an hour after its last notice, so each owner gets at most 2 emails an hour.
  - Runbook: `docs/runbooks/failed-jobs-alert.md`.
- **Per-account limits in HQ** ([#502](https://github.com/abdo-shrief270/trik/pull/502)). Staff can raise or lower a
  workspace's or organization's limits (workspaces per organization, open invitations, a new daily broadcast cap of
  10,000). Above a ceiling only the owner may raise. Every change is audited. Staff runbook for resetting two-factor:
  `docs/runbooks/two-factor-reset.md`.
- **Backups** ([#505](https://github.com/abdo-shrief270/trik/pull/505)): the off-server repository is tested against S3
  in CI, and the monthly restore drill now covers every repository (`docs/runbooks/backups.md`).
- **Agent team** ([#499](https://github.com/abdo-shrief270/trik/pull/499)): 16 Claude agents as files in
  `.claude/agents/`, the roster and the board hand-off rules in `docs/agents/README.md`, and shared rules in `CLAUDE.md`.

### Changed
- HQ shows Western digits in Arabic, and sets the page direction (`lang`/`dir`), so Arabic now reads right to left
  ([#500](https://github.com/abdo-shrief270/trik/pull/500)).
- HQ `queues[].failed` counts the last 24 hours, up to 100,000. Before, it counted the whole table and ran for minutes
  in production (8.95 s on 2 million rows, now 0.9 s) ([#500](https://github.com/abdo-shrief270/trik/pull/500)).
- Dependabot updates `apps/web` and `apps/admin` together, and `apps/admin` is now covered
  ([#501](https://github.com/abdo-shrief270/trik/pull/501)).
- Agent fixes from the first parallel run: current-docs checks, release notes from `compare/<last tag>...main`,
  Western digit and live region rules, test pitfalls, performance recipes
  ([#506](https://github.com/abdo-shrief270/trik/pull/506)).

### Fixed
- Postgres refuses `payload::jsonb` on real queue payloads (a private property writes `\^@`). The HQ failed jobs filter
  `?job=` and the status page email signal failed on them. Both now read the payload as text, and `?job=` only looks at
  the last 14 days ([#500](https://github.com/abdo-shrief270/trik/pull/500)).
- The status page email signal ran for seconds during a flood. A partial index on mail failures makes it 0.2 ms
  ([#500](https://github.com/abdo-shrief270/trik/pull/500)).
- Admin type check failed on `main` after a Dependabot bump of `apps/web` alone (two copies of vue). Versions are aligned
  ([#500](https://github.com/abdo-shrief270/trik/pull/500), [#501](https://github.com/abdo-shrief270/trik/pull/501)).
- A flaky deletion test ordered audit events by a one second timestamp. It now also orders by id.
- The HQ 503 filter timed out ([#500](https://github.com/abdo-shrief270/trik/pull/500)).

### Security
- `?job=` reads are bounded (14 days, a cheap pre-filter first), and alert emails name the exception class only, never
  its message, because the message can quote what a seller or their customer typed.
- The alert URL is a secret: errors are logged by exception class only (Guzzle's message holds the URL).

### Operations
- New secret `platform_alert_url` (vault) and setting `PLATFORM_ALERT_URL`. Create a healthchecks.io check (period
  1 minute, grace 10 minutes).
- Two `create index concurrently` builds on `failed_jobs`, on every database. Clear the table first (owner decision).
- Admin CI now also runs when `apps/web` dependencies or Nuxt config change, and fails if nuxt, vue, vue-router or
  vue-tsc differ between `apps/admin` and `apps/web` ([#501](https://github.com/abdo-shrief270/trik/pull/501)).

## [1.4.0] - 2026-12-13

### Added
- Read replicas with zero stale reads, sharding by workspace (catalog plus shards, two-shard test suite), and a database
  HA layout with Patroni, etcd and HAProxy with a failover drill (ADR 0015; #479 to #482, #485).

### Fixed
- Confirmation reminders were queued without their workspace, and the status page showed a false outage (#478).
- The HQ workspace page crashed on load (#492).
- Small bugs from the status report: `##` order numbers, a 500 on `/auth/me`, the `X-Powered-By` header, 429 responses
  signing people out (#498).

### Security
- Laravel, Guzzle, Diactoros and Go advisories (13 Dec) (#493).

### Dependencies
- Laravel 13.45 and routine bumps in web, landing and the status worker.

## [1.3.2] - 2026-12-03

### Operations
- Ansible: deploy logins for other apps on the server (`app_users`) (#471).

## [1.3.1] - 2026-12-03

### Fixed
- Real-time publishes went to `/api/api/batch` in production (#469).

### Operations
- Shared host: other apps on the server are served through Trik's edge (#470).

## [1.3.0] - 2026-12-03

### Added
- Trik HQ: overview, workspaces and users, feature flags in the database, account timeline and diagnostics, suspend and
  reactivate, account actions, workspace deletion (two staff, 24 hours), system health with failed jobs and webhook
  replay, backups and release status, announcements and maintenance mode (#452 to #458).
- Public status API and the status page Worker on status.trikhq.cloud (#459, #460).
- Support access grants, internal notes (#461) and the help desk: in-app support requests and the HQ desk (#465).
- Confirmation report and cancellation reasons (#466).

### Operations
- Ansible: optional key-only root SSH login, tagged sections (#467).

### Security
- cross-spawn, tar and ws overrides past new advisories (#468).

### Dependencies
- Routine bumps (vue-router, web, TypeScript 6 in the status worker).

## [1.2.0] - 2026-11-29

### Added
- Live inbox, badges and board over Centrifugo (#409).
- Privacy policy and terms of service, Arabic and English (#408).
- Settings -> WhatsApp (connect, disconnect, templates) and a setup checklist (#411, #412).
- Two-step sign-in with an authenticator app (#410).
- Trik HQ foundations and its own domain, trikhq.cloud: staff, admin guard, audit log (#435, #436).
- The System Lab: synthetic webhooks traced end to end, journeys, a full system check, load runs (#442, #444, #445).

### Security
- Secret scanning, dependency audits, govulncheck, SBOM and Dependabot in CI (#448).

### Fixed
- Month-end overflow in the partitions test (#451).

### Dependencies
- Routine Actions and TypeScript bumps.

## [1.1.0] - 2026-11-28

### Added
- Invite people by email and join with a one-time link (#407).
- PostgreSQL backups: pgBackRest, WAL archiving, encryption and a restore drill (#406).

## [1.0.1] - 2026-11-28

### Fixed
- Unique route name for the EasyOrders callback; the v1.0.0 deploy failed on it (#404).

## [1.0.0] - 2026-11-28

First production release.

### Added
- Laravel 13 API: modules, workspaces with row level security, sign-in, roles and permissions, API conventions and the
  OpenAPI contract.
- WhatsApp provider layer (360dialog, Meta Cloud), webhook intake.
- Organizations above workspaces, with roles, people and audit logs.
- Inbox: one conversation per customer, the 24 hour window, badges for the workspace switcher.
- Orders from every source, the confirmation engine over WhatsApp with reminders and escalation, and the confirmation
  board with bulk actions.
- Commerce: Shopify app (OAuth, webhooks, 90 day backfill, privacy webhooks, write-back) and the EasyOrders connector.
- Refusal risk score, explainable, from the seller's own data; pilot results.
- Web app (inbox, board, orders, stores, risk, privacy) and the landing site at trik.chat.
- Production on one server: compose, edge, Ansible, release based deploy pipeline, email.

### Security
- Review findings fixed (3 high, 10 medium, 7 low) and a second round (proxy IPs, cursors, webhook throttles).
