# Contacts

Customer profiles, consent ledger, segments, activity timeline, deals.

**Phase:** Launch  ·  **Table prefix:** `contacts_`

Today: one contact per WhatsApp number (`contacts_contacts`, unique per workspace and phone, digits in wa_id
format), created as customers write in or as the business writes to them. A WhatsApp profile name fills an
empty name and never overwrites one the team set. Other channels (#81, #82) will add an identities table
that points to the same contact, so one customer keeps one conversation.

## Contacts list and phone search (#91)

`GET /v1/contacts` (`contacts.contacts.view`, no feature flag): newest first, cursor, `{id, name, phone, created_at}`.
`?phone=` takes a number or its start as people type it (`010…`, `+20…`, `0020…`, Arabic-Indic or Persian digits,
spaces, dashes): `PhoneNumber::searchPrefix()` makes it international digits (a leading 0 takes
`whatsapp.default_country_code`) and the list matches the start of the stored digits (a whole number matches itself),
with `contacts_contacts_phone_prefix_idx` (`varchar_pattern_ops`), as a byte-wise range (`~>=~`, `~<~`) and not `like`:
under row-level security only leakproof operators reach an index, and `like` isn't one. Fewer than 4 digits: 422. The orders list has the
same filter.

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
logs the messages: no query for a batch without a stop word, one statement per purpose (two) for a batch with any
number of them
(contacts created when new). Lab workspaces behave the same.

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `ContactDirectory::resolve(phones)` | find or create contacts in 2 queries, whatever the count |
| `ContactDirectory::find(ids)` | id, name and phone of contacts |
| `ContactConsents::current(contactId)` | the state per purpose (`ConsentState`, status `none` when nothing is recorded), one query |
| `ContactConsents::mayReceive(contactId, purpose)` | `ConsentRules` for one contact |
| `ContactConsents::grant(contactId, purpose, source, actorId, attested)` / `revoke(contactId, purpose, source, actorId)` | one entry when the state changes; returns whether it did |
| `ContactConsents::grantPhones(phones, purpose, source, actorId, attested)` | bulk grant (imports), contacts created, revoked numbers skipped: one statement per 1,000 phones, `ConsentImportResult` |
| `ContactConsents::revokePhones(phones, purpose, source)` | bulk revoke (stop words), contacts created: one statement per 1,000 phones |
| `ContactConsents::audience(purpose, chunk = 1000)` | generator of chunks `list<array{contact_id, phone}>` allowed by `ConsentRules`: one query per chunk, flat memory (tested with 100,000 contacts); iterate it inside the workspace |
| `ContactConsents::audienceCount(purpose)` | its size, one query |

## Data masking (#85)

`contacts.pii.view` (registered here) shows customers' phone numbers in full. Without it, every API response that carries
one masks it through `App\Support\Privacy\PersonalDataMask` (`+2010••••5678`; email `m•••@example.com`): contacts,
consent, conversations and messages, orders and the board, the order draft, the message log. Only signed-in people are
masked: jobs, webhooks and connectors work with the real number. Searching by phone needs the permission too (the
search matches the start of the number, so it would unmask the hidden digits one request at a time): `?phone=` on
contacts and orders answers 403 `pii-required`, and the inbox search matches only names and message text. `DataMaskingTest`
checks every endpoint.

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
| — | `WhatsApp\MessagesLogged` (stop words, in the transaction) |
