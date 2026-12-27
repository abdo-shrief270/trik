# Contacts

Customer profiles, consent ledger, segments, activity timeline, deals.

**Phase:** Launch  ·  **Table prefix:** `contacts_`

Today: one contact per WhatsApp number (`contacts_contacts`, unique per workspace and phone, digits in wa_id
format), created as customers write in or as the business writes to them. A WhatsApp profile name fills an
empty name and never overwrites one the team set. Other channels (#81, #82) will add an identities table
that points to the same contact, so one customer keeps one conversation.

## Contacts list and phone search (#91)

`GET /v1/contacts` (`contacts.contacts.view`, no feature flag): newest first, cursor, `{id, name, phone, email, blocked,
conversation_id, value, flags, created_at}`. `value` is compact (`orders`, `delivery_success_rate`, `refusal_rate`,
`tier`) and `flags` as on the profile, both for the whole page in a fixed number of queries (`CustomerValues`,
`ContactFlags::forRows`, #555). Filters (`ContactListFilters`, shared with the export): `tier`, `flag` (`manual`,
`refusals`, `high_risk_order`, `any`), `consent[marketing|utility]` (`granted`, `revoked`, `none`: the latest entry),
`q` (`ContactDirectory::search`: names, and phone starts for people who see phones; the 200 newest matches) and
`blocked`. The order and consent filters are `in` a set computed once per query (orders grouped by customer, or the
latest consent per contact), kept a hashed subplan (`coalesce(… in …, false)`, `CustomerValueFilters::once()`): as a
semi or anti join Postgres re-ran the aggregate per contact on stale statistics. 20–220 ms a page on 50,000 contacts
and 60,000 orders.
`?phone=` takes a number or its start as people type it (`010…`, `+20…`, `0020…`, Arabic-Indic or Persian digits,
spaces, dashes): `PhoneNumber::searchPrefix()` makes it international digits (a leading 0 takes
`whatsapp.default_country_code`) and the list matches the start of the stored digits (a whole number matches itself),
with `contacts_contacts_phone_prefix_idx` (`varchar_pattern_ops`), as a byte-wise range (`~>=~`, `~<~`) and not `like`:
under row-level security only leakproof operators reach an index, and `like` isn't one. Fewer than 4 digits: 422. The orders list has the
same filter.

## Contacts core (#73, #74, #79, #72, #77, #55, #78, #61)

Behind the feature flag `contacts` (`FEATURE_CONTACTS`, default `all`: the inbox customer panel reads it; `none` hides
the endpoints, the block list keeps working). Thresholds are in `config/contacts.php`.

**Unified profile (#73).** `GET /v1/contacts/{id}`: name, phone, email, language (`ar`/`en`), custom attributes, first
seen (created) and last seen (the customer's last message), the block, risk flags, conversations, customer value (with
`orders.orders.view`) and consent (with `contacts.consent.view`). Five queries whatever the history. `PATCH` changes
name, email, language and attributes (merged; a null removes a key); the phone never changes. Each edit writes a
`contacts_events` entry (timeline) and an audit entry (`contacts.contact_updated`, field names only, never values).

**Custom attributes.** A small schema per workspace (`contacts_attributes`, at most 50): `text` (500 characters),
`number` (Western or Arabic-Indic digits), `date` (YYYY-MM-DD), `select` (one of its options, any case). `PUT
/v1/contacts/attributes` replaces the list (owners and admins); values of a removed key stay stored but hidden.

**Customer value (#74).** `Orders\Application\CustomerValues`: one aggregate query for any number of contacts
(`orders_orders_contact_idx`). Counts and values (piastres): orders (all but cancelled for the value), open, delivered,
returned (after delivery), refused (returned without ever being delivered), cancelled; average order value
(delivered value / delivered), delivery success and refusal rates over orders that reached the door, first and last
order, and a tier: `vip` from 5 delivered orders or 5,000 EGP delivered, `regular` from 2, else `new`.

**Risk flags (#79).** `contact.flags`, on the profile and on every inbox conversation (two queries per page):
`manual` (the team, with a reason: `PUT/DELETE /contacts/{id}/flag`), `refusals` (`Risk\Application\CustomerRisk`:
refused at least 2 times, or a 50% refusal rate over at least 2 finished orders; always on, it is the seller's own
history) and `high_risk_order` (an open order at or above the seller's risk threshold, where the `risk` feature is on).

**Block list (#72).** `PUT /contacts/{id}/block` (reason) and `DELETE` (`contacts.contacts.block`: owners, admins,
supervisors, agents). The customer's messages are still received and logged. Nothing automatic goes to them:
`WhatsApp\SendMessage` logs an automatic message (no `sent_by`) to a blocked number as failed (`contact-blocked`) and
never queues it, through `App\Support\Contacts\BlockedNumbers`; the confirmation engine doesn't start a run
(`confirmation_skipped` on the order's timeline); campaign audiences and their counts leave them out, and a campaign already queued skips them at send time
(`DrainBroadcast`, failed `contact-blocked`). A team member's own action still goes out (an inbox reply, an address
ask or order change they send, `POST /whatsapp/numbers/{id}/messages`): blocking stops automation, not people. The inbox list leaves their conversation out unless `?blocked=1` or `?contact_id=`;
`GET /contacts?blocked=1` is the list. WhatsApp itself is not told: provider-level blocking (Cloud API
`block_users`, also behind 360dialog) is not in the provider contract yet. The unread badges still count a blocked
customer's open conversation.

**Timeline (#77).** `GET /contacts/{id}/timeline`, newest first, cursor on `(at, id)`: conversation opened/closed,
order created/confirmed/shipped/delivered/returned/cancelled (from `orders_events`), consent changes, campaign messages
(`whatsapp_broadcast_sends_contact_idx`), inbox notes (for those with `inbox.conversations.view`) and the contact's own
events (updated, blocked, unblocked, flagged, unflagged, imported). Each source answers its own next page (one indexed
query each) and the pages are merged: six queries per page whatever the history (a test counts them). Each query names
the workspace (`workspace_id = ?`) as well as row-level security filtering it (#547).

**Import (#55).** `POST /contacts/imports` (`contacts.contacts.import`: owners, admins, marketers; multipart, 5 MB,
50,000 rows, Idempotency-Key). Headers in English or Arabic (phone/موبايل/رقم, name/الاسم, email/البريد, language/اللغة,
attributes by key or label); without a header, phone then name. Phones normalised (`PhoneNumber`), one contact per
phone (the first row wins), empty cells never clear a value, existing values kept unless `overwrite` (which also needs `contacts.contacts.update`: a marketer may add contacts and fill blanks, not rewrite what the team typed). UTF-8, UTF-16 (with its mark) or Windows-1256 (Excel's Arabic CSV), read by a real CSV reader (`ContactImportCsv::records`, `fgetcsv`): a quoted cell can hold the delimiter, quotes and line breaks and is still one cell of one row (#547; the consent import too). A queued import shows `progress` (`processed`, `total`, per 1,000 rows). `dry_run` answers
the report (row errors by line, mapped and ignored columns, a 20-row preview) and saves nothing. Up to 2,000 contacts
are saved in the request, bigger files on the queue (`ApplyContactImport`, file deleted after); one statement per
1,000 contacts creates or updates them and writes their `imported` timeline entries. `marketing_consent` also grants
marketing consent through `ContactConsents::grantPhones` (needs `contacts.consent.manage`, the `campaigns` feature and
`attested`; numbers that opted out are never granted again). `GET /contacts/imports`: the last 20.

**Duplicates page (W63).** `GET /crm/duplicates` answers `meta.totals` (open, merged, dismissed) and `meta.last_scan` (when, and
how many customers it looked at: `contacts_duplicate_scans`, one row per workspace, written by the scan).

**Export (#78).** `POST /contacts/exports` (`contacts.contacts.export`: owners and admins; filters `blocked`, `phone`):
built in the queue (`BuildContactExport`, id order, chunks of 1,000), UTF-8 with a byte-order mark, one column per
attribute; the requester is emailed a link to the contacts page and downloads it signed in
(`GET /contacts/exports/{id}/download`, 410 when expired). Kept 72 hours (`contacts:expire-exports`, hourly), 5 a day.
A file with phones and emails in clear (`with_pii`) is downloaded only by people with `contacts.pii.view`, else 403
`export-not-visible`. No file is left behind: the temporary file has no name on the disk, a failed or lost build deletes
what it wrote, a privacy request deletes the workspace's files (they can be made again), and the hourly command also
sweeps files older than an export may be (their workspace was deleted).
Cells that would run as a formula (= + - @, tab, CR, also after leading blanks) get a leading quote
(`App\Support\Csv\SpreadsheetCell`, also used by the billing export now). Requests and downloads are audited.

**Inbox customer panel (#61).** `GET /v1/inbox/conversations/{id}/customer` (`inbox.conversations.view` and
`contacts.contacts.view`): the profile above and the 5 newest orders, in one call.

Permissions: `contacts.contacts.update` and `contacts.contacts.block` (owners, admins, supervisors, agents),
`contacts.contacts.import` (owners, admins, marketers), `contacts.contacts.export` and `contacts.attributes.manage`
(owners and admins). Privacy requests export the new fields and redaction clears name, email, attributes and the
team's reasons (kept only on the contact, never in the append-only `contacts_events`).

## Consent (#76, #127)

`contacts_consents` is an append-only ledger (the app role can't update or delete it): every grant and revocation
of a contact's consent per channel (`whatsapp`) and purpose (`marketing`, `utility`), with its source (`manual`,
`csv_import`, `stop_word`, `api`), the team member (`actor_id`) and the seller's attestation (`attested`: "I have
opt-in proof"; every grant needs it, a database check enforces it). The newest entry (UUIDv7 ids) is the current
state; a change is written only when it changes that state, so repeats are free and idempotent.

Rules (`Domain\ConsentRules`, defaults chosen for Campaigns v1, Abdo may change them):

- consent is seller-attested (a manual grant or a CSV import with the attestation);
- **marketing** goes only to contacts whose marketing consent is granted;
- **utility** goes to existing customers without an opt-in, except those who opted out (an explicit utility choice
  wins; otherwise a marketing opt-out keeps them out too);
- a **stop word** revokes marketing AND utility consent at once, with no reply (#127, decided 2026-12-14: a STOP ends
  every broadcast). Messages about the customer's own orders are not broadcasts and still go out: the order
  confirmation, an address request, shipping updates (the review request after delivery is skipped). Contacts who
  wrote a stop word before this change have only marketing revoked; with no utility choice ConsentRules already keeps
  them out of utility, while an explicit utility grant from before still stands (no backfill). An import never grants a
  revoked number again
  (a utility import also skips a marketing opt-out with no utility choice: ConsentRules keeps it out of utility), only
  a team member can (one contact at a time, with the attestation: the customer opted in again);
- no cost estimate in v1; the audience is every contact allowed by these rules (tags later, #124).

**Stop words** (`Domain\StopWords`): `stop`, `unsubscribe`, `إلغاء الاشتراك`, `الغاء الاشتراك`, `ايقاف`, `إيقاف`,
`توقف`. The whole message must match once normalised (NFKC, invisible marks dropped, punctuation and spaces trimmed,
lower case; Arabic diacritics and tatweel removed, أ إ آ ٱ → ا, ة → ه, ى → ي), in typed text and quick-reply
buttons (not captions). `RevokeConsentOnStopWords` listens to WhatsApp's `MessagesLogged` inside the transaction that
logs the messages: no query for a batch without a stop word, two statements for a batch with any number of them
(contacts created when new). Lab workspaces behave the same.

**A stop word and a grant of the same moment.** Each change locks its contacts in a statement of its own and only then reads the ledger, so it
sees what was committed while it waited; whichever comes first, the stop word is the last word. An import that waited for a stop word counts the
number as opted out; a team member's grant that waited for one writes nothing (they hadn't seen it). One lock order for everybody who takes several
contacts: numbers from small to large as numbers (`ContactDirectory`, `ContactImports`, `ContactConsents`), and where rows are found by id
`ContactConsents::LOCK_ORDER`, merged-away contacts first (`ContactMerges`, the erasure). The stop word's listener runs after the inbox's, which has
locked the whole batch. One case is left to the database: both numbers of a merged customer in one file, and that customer's message at the same
time, can deadlock; everybody with several contacts tries three times (`ConsentRaceTest` runs it all with real processes). The webhook drain then
takes its deliveries one by one and again later, so a stop word waits but isn't lost. Undoing a merge gives both customers what the merged one
refused: a stop word in between came from one of the two numbers, and the ledger doesn't say which.

**"Do not message" tombstones (owner decision 2026-12-18).** Erasing a customer (#293, Compliance) deletes their contact
and ledger. Before that, `ContactsPersonalData` calls `OptOutTombstones::bury()`: each opt-out the contact had (the
newest entry per channel and purpose is a revocation; a merged contact's are its customer's) becomes a row of
`contacts_optout_tombstones` (shard table, RLS, append-only for the app role): the workspace and the number sealed
with the tombstone key (below), the channel, purpose, source and day. Nothing readable, and two workspaces' tokens of
one number differ. Every path that creates a contact gives the opt-out back
(`ContactConsents::reapplyTombstones`: a revocation with the original source and no actor): `ContactDirectory::resolve`
(chats, orders, the public API) and the contacts CSV import for the contacts they create, and the consent bulk writes
(`grantPhones`, `revokePhones`) for the contacts they create. One indexed lookup, only for new contacts. In
`resolve()` and the consent writes the lookup is part of the insert's statement (the webhook drain's statement count stays the same) through
`contacts_tombstone_hits()`: a volatile function given the insert's row count, so it runs after the insert on a fresh
snapshot. A new chat arriving while an erasure of that number commits (the insert waits for the erasure's lock, then
creates the contact again) therefore sees the tombstone the erasure just wrote (#588 follow-up; a plain `select` in the
statement would read its first snapshot and miss it). So campaign
audiences, automations, back-in-stock alerts, welcome and away messages and the public API, which all read the ledger,
skip the number again; the public API also refuses a utility send to a tombstoned number that has no contact
(`OptOutTombstones::blocks`). An existing contact keeps its ledger (a team member may grant again, one contact at a
time, with the attestation). Tombstones are never purged by retention; only the workspace's deletion removes them. A
customer who never opted out leaves none.

**The tombstone key.** Tombstones have their own secret, `TOMBSTONE_KEY` (`config/contacts.php` → `tombstones`), never
APP_KEY, never stored or logged (`TombstoneKeys`). A tombstone is `Domain\TombstoneToken`: the first 24 bytes of
SHA-256 of the workspace and the number plus 8 check bytes of the workspace, AES-256 sealed (deterministic, so a lookup
is one indexed `in`) under a key derived from the secret. Without the key it is unreadable; with it, as with a keyed
hash, a number can only be found by trying numbers. Unlike a keyed hash, it can be opened and sealed again with another
key without the number:
- **Rotation:** the old secret goes in `TOMBSTONE_PREVIOUS_KEYS` (newest first). A lookup (`find`, `hashesOf`,
  `blocks`) tries the current key and every previous one; a match by a previous key is copied under the current key.
  `php artisan trik:tombstones:rekey [--dry-run] [--batch=1000]` re-seals every tombstone of a previous key on each
  shard's owner connection (one transaction per batch of two set-based statements: the new rows inserted, the old ones
  deleted; idempotent; counts only).
- **Production requires the key:** `bury()` throws `TombstoneKeyMissing` before reading anything (the erasure fails,
  deletes nothing and is retried) and `platform:watch` alerts (`secrets.tombstone_key`). Lookups keep working with
  what the other keys sealed. Outside production an empty key means one derived from APP_KEY. A key under 32 bytes is
  refused everywhere, and so is `base64:` followed by something that isn't base64 (said as such: "not valid base64",
  `TombstoneKeys::status()['key_error']` `not-base64` or `too-short`, also in the ops alert).
- **Legacy fallback (one time):** tombstones written before the dedicated key (#588) are an HMAC-SHA256 under a secret
  derived from APP_KEY and `APP_PREVIOUS_KEYS`. They keep matching (and are copied under the current key when met) while
  `TOMBSTONE_LEGACY_APP_KEY` is on (default outside production; off in production, which never had them); the re-key
  command can't move them (no number) and counts them under "No configured key". Never silent: each lookup that matches
  through it logs a warning (`tombstone_legacy_matches`), and in production `platform:watch` alerts
  (`secrets.tombstone_key`) while it is on. Turn it off when that count is 0 (`docs/runbooks/app-key-rotation.md`,
  "Tombstone key").

## CRM depth (WP27, feature flag `crm`, `none` in production)

All under `/v1/crm/…` (and `/v1/contacts/{contact}/duplicates|merge`), behind `feature:crm`. Permissions:
`contacts.segments.view|manage`, `contacts.deals.view|manage`, `contacts.pipeline.manage`,
`contacts.tasks.view|manage|assign`, `contacts.contacts.merge`. Agents see and work their own deals and tasks;
supervisors also give tasks to others and merge duplicates; marketers build segments; read-only roles view.

### Dynamic segments (#75, #124)

A saved filter (`contacts_segments.definition`): a group `{match: all|any, rules: [...]}` of conditions
`{field, op, value}` or nested groups (3 levels, 30 conditions). `Domain\SegmentDefinition` checks the shape against a
fixed list of fields and operators (attributes, custom fields typed by the workspace schema, tags, value tier and risk
flags, consent per purpose, order count and value, last order, products bought or not, governorate, abandoned cart,
last message). `Application\SegmentCompiler` builds one SQL condition on `contacts_contacts c` from fixed fragments:
every value is a bound parameter, the only identifiers are the allow-listed fields. Order, inbox and cart conditions come
from their modules' Application classes (`Orders\CustomerSegmentConditions`, `Inbox\ConversationSegmentConditions`,
`Commerce\AbandonedCarts::segmentCondition`).

Two compile forms: the **set** form (whole-workspace counts and member pages: each order or inbox condition is an
uncorrelated `in (…)` computed once, a hashed subplan) and the **per-row** form (a chunk of ids or one contact: correlated
lookups on the contact indexes). Campaign audience pages and automation checks use the per-row form
(`Segments::among`, `Segments::contains`), so a 1,000-recipient page never aggregates the whole workspace again.
Counts and pages, a campaign's audience counts over a segment included, run with a `statement_timeout`
(`CONTACTS_SEGMENTS_TIMEOUT_MS`, 15 s; 503 `segment-timeout`) and `work_mem` = `CONTACTS_SEGMENTS_WORK_MEM_MB` (64,
so their id sets stay hashed lookups at 1M contacts); counting (a preview, saving a segment or its new definition) is
limited to 30 a minute per person. At most `CONTACTS_SEGMENTS_MAX` (100) segments per workspace.

Audiences: a campaign may name a segment (`segment_id`; only its opted-in customers get the campaign, frozen at start);
an automation condition `contact.segment` (member / not_member). A deleted segment matches nobody.

### Pipeline and lost reasons (#270, #271)

Stages per workspace (`contacts_pipeline_stages`: open, won or lost; at most 20); the default six (new lead, contacted,
interested, customer, repeat customer, lost) and five lost reasons are created on first use. Deals
(`contacts_deals`) belong to a customer and may link a conversation and an order (the same customer's), an owner, a
value in piastres and an expected close day. Moving to a lost stage needs a reason while the workspace keeps any. The
report counts won and lost deals closed in a period, and lost ones by reason with their share. Deals and moves are on
the customer's timeline and audited.

### Tasks and follow-ups (#272)

`contacts_tasks`: a title, notes, a due time, a reminder time (default: the due time), an owner, and optional links to a
customer, a conversation (fills in its customer) and a deal. The list puts open tasks oldest due first, so overdue ones
are on top. `contacts:tick` (every minute, one server) finds due reminders on each shard's owner connection (ids only)
and queues `SendTaskReminders` inside the workspace; the job claims each task once (`reminded_at`) and pushes
`task.reminder` to `user:{owner}` after commit (a toast that opens the task) and `TaskReminded`, which the Notifications module turns
into a `task_due` notification. Changing the due or reminder time reminds again.

### Duplicates and merge (#273, #236)

`Duplicates::scan()` (queued `ScanDuplicates`, one per workspace at a time, at most every 10 minutes; and nightly at 02:10 by
`contacts:scan-duplicates` for workspaces with `crm` whose customers changed since their last scan) groups contacts by
national number (`Domain\PhoneKey`: `+20`, `0020`, `0` and bare forms of the workspace's default country code), by email
(case aside) and by folded name (two words or more, shared by at most 5 contacts), and writes pairs with a score (60,
50, 30, summed, at most 100) to `contacts_duplicates`. Dismissed pairs are never suggested again.
`Duplicates::forContact()` finds one customer's candidates live.

`ContactMerges::merge(target, source)` runs in one transaction on the workspace's shard:
- the target keeps its phone and what the team typed, and fills blanks (name, email, language, custom fields, block,
  manual flag) from the source;
- opt-outs carry over as new ledger entries (grants don't: the opt-in was for the other number);
- the conversations fold into one (`Inbox\ConversationMerge`: notes, mentions and tags move; the summary columns
  combine; the source row is kept as a snapshot), then every module moves its own rows through
  `App\Support\Contacts\ContactMergeStep` (Orders: orders; Contacts: deals, tasks, pairs; Automations: runs, a duplicate
  live run ends as `merged`; Channels: clicks, touches, attributions; Team: auto-message cooldowns, the assignment
  timeline and missed targets of the folded conversation; Couriers: return and exchange requests).

The source stays as a hidden row (`merged_into_id`; the `Contact` model's `unmerged` global scope hides it,
`Contact::withMerged()` reads it). Its phone resolves to the target from then on (`ContactDirectory`, the block list,
stop words), the conversation reads both numbers' messages and replies go to the number the customer last wrote from.
`contacts_merges` records what moved: `undo()` puts it back within `CONTACTS_MERGE_UNDO_HOURS` (24) unless the target
was merged again since. A message that read the merged-away number's customer just before the merge committed can start
a conversation for them after it; the undo then can't bring their conversation back beside it and is refused with 409
`merge-undo-new-conversation` (the whole undo rolls back; never a 500; follow-up 2026-12-22). Ledgers are append-only: an opt-out the merge wrote stays after an undo. A privacy request for
any phone of a merged customer covers all of them, and clears what the merge records kept (which ends the undo window).

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `ContactDirectory::resolve(phones)` | find or create contacts in 2 queries, whatever the count |
| `ContactDirectory::find(ids)` | id, name and phone of contacts |
| `ContactDirectory::details(id)` | one contact's name, phone, language, custom attributes and block state (Automations) |
| `ContactDirectory::blockedIds()` | the blocked contacts' ids as a subquery (the inbox list) |
| `ContactProfile::forId(id, withValue, withConsent)` | the unified profile (the inbox panel) |
| `ContactFlags::forContacts(ids)` | `blocked` and `flags` per contact, two queries (the inbox list) |
| `App\Support\Contacts\BlockedNumbers` (`ContactBlockList`) | is this phone blocked (automatic senders) |
| `ContactConsents::current(contactId)` | the state per purpose (`ConsentState`, status `none` when nothing is recorded), one query |
| `ContactConsents::mayReceive(contactId, purpose)` | `ConsentRules` for one contact |
| `ContactConsents::grant(contactId, purpose, source, actorId, attested)` / `revoke(contactId, purpose, source, actorId)` | one entry when the state changes; returns whether it did |
| `ContactConsents::grantPhones(phones, purpose, source, actorId, attested)` | bulk grant (imports), contacts created, revoked numbers skipped: two statements per 1,000 phones, `ConsentImportResult` |
| `ContactConsents::stop(phones)` | stop words: every purpose revoked, contacts created: two statements per 1,000 phones |
| `ContactConsents::revokePhones(phones, purpose, source)` | bulk revoke of one purpose, contacts created: two statements per 1,000 phones |
| `ContactConsents::reapplyTombstones(phones)` | gives erased customers' opt-outs back to contacts just created for their numbers |
| `OptOutTombstones::bury(phones)` / `find(phones)` / `blocks(digits, purpose)` | "do not message" tombstones: kept at erasure (refused in production without `TOMBSTONE_KEY`), looked up by their sealed token under every tombstone key |
| `ContactConsents::audience(purpose, chunk = 1000)` | generator of chunks `list<array{contact_id, phone}>` allowed by `ConsentRules`: one query per chunk, flat memory (tested with 100,000 contacts); iterate it inside the workspace |
| `ContactConsents::audienceCount(purpose)` | its size, one query |
| `Segments::check(definition)` / `count(definition)` / `page(definition, after, limit)` | validate, count and page a segment definition (set form) |
| `Segments::among(segmentId, ids)` / `contains(segmentId, contactId)` / `condition(segmentId)` | segment membership for audiences (per-row form) and its set condition for counts |
| `ContactDirectory::phonesOf(contactId)` | the customer's phone first, then those of contacts merged into them |
| `ContactMerges::merge(target, source, actor)` / `undo(mergeId, actor)` | merge two customers and undo it |

## Data masking (#85)

`contacts.pii.view` (registered here) shows customers' phone numbers in full. Without it, every API response that carries
one masks it through `App\Support\Privacy\PersonalDataMask` (`+2010••••5678`; email `m•••@example.com`): contacts,
consent, conversations and messages, orders and the board, the order draft, the message log. Only signed-in people are
masked: jobs, webhooks and connectors work with the real number. Searching by phone needs the permission too (the
search matches the start of the number, so it would unmask the hidden digits one request at a time): `?phone=` on
contacts and orders answers 403 `pii-required`, and the inbox search matches only names and message text. `DataMaskingTest`
checks every endpoint.

Contacts core goes through the same rule: the profile (`ContactProfile::present()`: show, edits, block, flag and the
inbox side panel) and the list mask phone and email; an import's dry-run preview and its row errors mask the phone or
email they quote (`ContactImports::masked()`, when answering: the stored report keeps them); an export's `phone` filter
answers 403 `pii-required`, and the file has phones and emails in clear only if the requester still holds
`contacts.pii.view` when the job builds it (masked otherwise). The timeline carries no phone or email.

## HTTP API (`/v1`, signed in, `X-Workspace-Id`, feature flag `campaigns`)

| Method | Path | Permission | |
|---|---|---|---|
| GET | `/contacts/{contact}/consent` | `contacts.consent.view` | current state per purpose and `may_receive` |
| PUT | `/contacts/{contact}/consent` | `contacts.consent.manage` | grant (`attested: true`) or revoke, source `manual` |
| GET | `/contacts/{contact}/consent/history` | `contacts.consent.view` | the ledger, newest first (cursor) |
| POST | `/contacts/consent/imports` | `contacts.consent.manage` | multipart `file` (CSV/text, 1 MB, 50,000 rows), `attested`, `purpose`; `Idempotency-Key` required |

Owners and admins manage consent; agents can view it. The import reads the first column or the one a header names
(phone, mobile, whatsapp, رقم, موبايل…), normalises numbers like the rest of Trik (`PhoneNumber`, default country
code, Arabic-Indic digits), counts duplicates once and reports refused rows by line (the first 100). 50,000 numbers
take about 50 statements.

## Events

| Emits | Listens to |
|---|---|
| — (timeline entries in `contacts_events`, audit entries `contacts.*`) | `WhatsApp\MessagesLogged` (stop words, in the transaction) |

## The customers screens (UI refresh: W10, W11, W33)

- `POST /v1/contacts` (`contacts.contacts.update`, an `Idempotency-Key`): add a customer by phone (with name, email,
  language). It needs `contacts.pii.view` too (403 `pii-required`), like a phone search: the answer tells whether the
  number is a customer (409 `contact-exists` with `contact_id`).
- `GET /v1/contacts?tag=` filters by an inbox tag on the customer's conversation, and every row has `tag_ids` (one query
  per page, `Inbox\Application\ConversationReader::tagIdsForContacts`).
- `POST /v1/crm/segments` takes `filters` (the list's `blocked`, `tier`, `flag`, `tag`, `consent`) instead of
  `definition`: `Domain\SegmentDefinition::fromListFilters` turns them into the same rules.
- `GET /v1/contacts/consent/summary` (`contacts.consent.view`, flag `campaigns`): per purpose granted, revoked and never
  answered (the newest record per customer, on `contacts_consents_current_idx`), and the 20 latest changes (on
  `contacts_consents_recent_idx`) with the
  customer's name and phone (masked without `contacts.pii.view`) (`Application\ConsentSummary`).
