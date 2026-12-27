# Inbox

Conversations, assignment, internal notes, quick replies, the 24-hour window, snooze and search.

**Phase:** Launch  ·  **Table prefix:** `inbox_`  ·  **Feature flag:** `FEATURE_INBOX` (`all`, `none`, or workspace ids)

## One conversation per customer (#56)

`inbox_conversations` holds one row per customer per workspace, whatever number (or, later, channel) they
write to. Messages are not copied: they stay in the channel's log (`whatsapp_messages`), and the
conversation is the summary the inbox lists: last message, unread count, assignee, status, window.

The row is kept up to date by `RecordConversationActivity`, which listens to WhatsApp's `MessagesLogged`
**inside the transaction that writes the messages**, so the inbox can never miss a message or show one that
was rolled back. It is set-based: a batch of 500 webhook deliveries costs 2 contact queries and 1 upsert,
whatever the number of customers.

- A customer message opens (or reopens) the conversation and counts as unread.
- A reply from the business marks it read.
- Replies go out from the number the customer last wrote to (`number_id`).
- Order within a conversation: `created_at, id` (UUIDv7, assigned oldest first within a batch;
  batches of a workspace are drained one at a time).

## The messaging window (#60)

`window` on every conversation, computed by `Domain\MessagingWindow`:

| Field | Meaning |
|---|---|
| `open`, `closes_at` | free-form messages (text, media, buttons) are allowed until 24 hours after the customer's last message; after that, templates only. A free-form reply after that answers `409 window-closed`. |
| `entry: "ad"` | the customer came from a Click-to-WhatsApp ad or a Facebook Page button (`referral` in the webhook) |
| `free_until` | Meta's free entry point: answering such a customer within 24 hours makes everything free, for up to 7 days from the answer. It starts as 72 hours; then Meta's own end is written over it (`conversation.expiration_timestamp` in the `sent` status of a message inside the window: `RecordFreeWindows`, one statement per batch that has one; `free_until_at` is that message's time, so a late status of an older one changes nothing). It does **not** extend the 24-hour window. |
| `free_reply`, `free_reason`, `free_tier_remaining` | whether a reply now costs nothing (#135): `entry_point` (above), or `free_tier` while the window is open and the number has free service messages left this month (`MessageCosts\Application\FreeAllowance`, one query per page). Null reason: the reply is paid |

## Badges for the switcher (#368)

`GET /v1/auth/me` gives every workspace (and every organization's workspaces) a `badges` object:
`unread` (open conversations with unread customer messages, snoozed ones left out until they wake: decided
2026-12-14) and `assigned_to_me` (snoozed ones included: still yours).

- Counters live in `inbox_badge_counts` and are maintained by **statement-level triggers** on
  `inbox_conversations` (transition tables): every write path moves them in the same transaction, and a
  batch upsert of 500 conversations costs one counter statement, not 500.
- `/me` reads them with one index lookup across the user's workspaces (read-only context, RLS applies):
  p95 under 100 ms for someone in 20 workspaces (test).
- After each change, members get `badges.updated` (workspace id, unread, assigned to me) on their own
  channel `user:{id}`, so the switcher updates in every workspace, not only the open one.
- `inbox:recount-badges` (daily 03:40) rebuilds the counters from the conversations; a test checks that
  the maintained counters equal a full recount after random assignments, closes, reads and deletes.

## Notes and mentions (#62)

`inbox_notes`: internal notes on a conversation, the team's only (never sent to WhatsApp, no outbound row, no job).
`mentions` are team members who can see conversations (`mention-not-member` otherwise; yourself is dropped; up to 10).
Each mentioned person gets a row in `inbox_mentions` (their feed, `GET /mentions`, and `GET /mentions/unread-count`)
and `mention.created` on `user:{id}`. In the timeline, each page of `GET /conversations/{id}/messages` carries `notes`:
the notes of that page's time span (newer than its oldest message unless it is the last page, not newer than the
cursor), so each note shows once, between the messages by `created_at`. Only the author edits a note
(`not-note-author`); the author deletes it, and so do owners and admins (`inbox.notes.delete_any`, decided
2026-12-14) for anyone's note. Both go to the workspace audit log (a deletion with the note's `author_id`). Permission
`inbox.notes.create` (agents, supervisors, confirmation agents; read-only members read notes but don't write them).
Each note has `author_kind`: `user`, or `ai_agent` for the AI agent's hand-off summary (`InboxNotes::createAsAgent`,
`ConversationActions::agentNote`; author id `Note::AI_AGENT_AUTHOR`, which no user has: nobody edits it, only owners and
admins delete it, it mentions nobody; the contact timeline shows it with `actor_id: null`).

Mention items carry `contact_id` and `customer_name`; `mention.created` carries `author_name` and `customer_name`,
and `conversation.snooze_ended` the `customer_name`, so a notification needs no extra request (#548).

## Collision detection (#63)

- **Presence:** `POST /conversations/{id}/presence {state: viewing|typing|left}` every 10 seconds while open. A Redis
  sorted set per conversation on the cache instance (score = expiry, 20 s), so losing it costs nothing; with Redis down
  the list is empty and nothing fails. `presence.updated` (the viewers) goes to `inbox:{workspace}` only when who or
  their state changes. 120 heartbeats a minute per person.
- **Reply guard:** a reply may carry `last_seen_message_id`. If a newer outbound message to that customer was sent by
  anyone else (a teammate or an automation), the reply answers `409 conversation-changed` with that `message`; `force:
  true` sends anyway. An id that isn't a message of this customer is 422. Without the field nothing changes.

## Quick replies (#64)

`inbox_quick_replies`: shared (`owner_id` null; `inbox.quick_replies.manage`, supervisors and up, audited) or personal
(only their owner sees them: someone else's is 404). Shortcut without the slash, lower case, letters, digits, `_`, `-`
(Arabic too), unique among the shared ones and among each person's own (`shortcut-taken`). Arabic and/or English body;
up to 500 per workspace. `POST /conversations/{id}/quick-replies/{id}/render {language}` fills {{customer_name}},
{{order_number}}, {{order_total}} (`900 ج.م` / `900 EGP`), {{tracking_link}} (tracking URL, else number) from the contact
and their latest order, reports `missing` variables, counts a use (`usage_count`, `last_used_at`), and answers
`409 window-closed` outside the 24-hour window (a template is needed then).

## Tags, priority and snooze (#68, #67)

- `inbox_tags` (name unique per workspace case aside, colour from a fixed palette without lime; up to 200;
  `inbox.tags.manage`, audited, `tags.updated` on the inbox channel) and `inbox_conversation_tags` (up to 10 per
  conversation). `PATCH /conversations/{id}` takes `tag_ids` (replaces; `unknown-tag` for another workspace's) and
  `priority` (`none`, `low`, `high`, `urgent`).
- Snooze: `POST /conversations/{id}/snooze {until | preset: tomorrow | next_week}`; `until` without an offset is the
  workspace's local time (`workspaces.timezone`), presets are 09:00 local; 1 minute to 90 days. A snoozed conversation
  leaves the default list (`snoozed=exclude`), comes back when the customer writes (the same upsert that reopens it) or
  when `inbox:wake-snoozed` (every minute, `onOneServer`, ids from each shard's owner connection through
  `inbox_conversations_snoozed_idx`) finds it due: the team gets `conversation.updated`, whoever snoozed it
  `conversation.snooze_ended` on `user:{id}`. Closing ends a snooze; a closed conversation can't be snoozed (409).
  A snoozed conversation doesn't count in the `unread` badge until it wakes (the badge triggers' rule).

## Search and views (#69, #57)

`GET /conversations?q=` (2–100 characters, 30 searches a minute per person) finds customers by name (contains), phone
(the start, typed any way: #91's `PhoneNumber::searchPrefix` and the leakproof prefix range) and message text
(contains, 3+ characters, the last 180 days), at most 200 customers per side. Text is normalised in SQL by
`trik_search_normalize` (NFKC, lower case, diacritics U+064B–U+065F, U+0670 and tatweel removed, أ إ آ ٱ → ا, ى → ي,
ة → ه, Arabic-Indic and Persian digits → Western; until 2026_12_31_001202 the diacritics range ran to U+0670 and swallowed
the Arabic-Indic digits, and 001203 rebuilt the indexes on it concurrently) and matched with `like` on GIN trigram indexes that also hold the workspace (btree_gin):
`contacts_contacts_name_search_idx`, `whatsapp_messages_search_idx` (every monthly partition). Row-level security
keeps non-leakproof operators like `like` out of index conditions, so each side runs in a narrow `SECURITY DEFINER`
function (`contacts_search_names`, `whatsapp_search_message_phones`) that takes the workspace from the session's
`app.workspace_id` (which must also be readable), never from a parameter, and returns ids or phones only.
`SearchTest` checks the plans and the isolation. Messenger, Instagram and website chat conversations (WP26) are found by
their person's name or username, and through the customer the person is linked to (`Channels\Application\Identities::
search`, at most 200 people, under row-level security on a small table).

With `q`, each result carries `match` (#548): `{in: contact}` (the name or phone), or `{in: message, message_id, at,
snippet}` for the newest matching message (`whatsapp_search_message_matches`, the same definer pattern: one query for
the page's phones). `snippet` is plain text in three parts (`before`, `text` as written, `after`; 40 and 80 characters
around, `…` where cut), found by `Domain\SearchSnippet`, which folds the text like `trik_search_normalize` and maps the
match back to the original characters. No HTML: the client shows it as text.

Other list filters: `tag`, `priority` (comma list), `snoozed=exclude|only|include`, `mentioned=1` (a note mentions me),
`team` and `overdue` (Team), with `status`, `assignee`, `unread`.

**The filters add up.** Different filters all hold; `assignee`, `team`, `tag`, `number`, `channel`, `priority` and `order` each take several values, comma-separated (up to 20),
and any of them matches: `channel=whatsapp&order=awaiting_confirmation,no_reply&assignee=me,unassigned`. `me`, `unassigned` and `none` are values like the others (`team=none,{id}`: no team, or that
one; `order=none,awaiting_deposit`: no open order, or one that waits for a deposit). `number` and `channel` are one filter to a person:
a number chooses among the WhatsApp conversations and leaves the other channels asked for alone (`number={id}&channel=instagram`: that number's, and Instagram's). One value means what it always did, so old links and views stay as they were. Every value of `order` is checked
for permission: `any,high_risk` is refused where `risk` is off. An id of another workspace is a value that matches nothing (row-level security), not an error.

Saved views (`inbox_saved_views`): a person's named filter sets, up to 20, checked like the list's filters; theirs alone, or `shared` with the workspace. The rules for sharing are
the Workspaces module's `TeamViews` (its README), the same for the orders. A view holds the question, never the answer: whoever opens it asks the list under their own permissions, `me` and mentions are
theirs, and `usable: false` marks one they may not ask (an `order` filter without permission to see orders). A view with a search is never shared.

A saved view also keeps the list's order (`sort`: `newest` or `oldest_waiting`).

## Bulk actions (#71)

`POST /conversations/bulk` (Idempotency-Key): `assign`, `close`, `reopen`, `tag`, `untag`, `snooze`, `unsnooze`,
`priority`, `team` (`team_id`, null for none; an unknown team is 422 once, #553) on up to 100 conversations. Each one runs on its own transaction with the one-at-a-time rules (an agent
can't take a colleague's conversation: `error` + `cannot-assign`), reported as `ok`, `unchanged`, `not_found` (another
workspace's id is just not found) or `error` + `code`. One audit entry per request (`inbox.bulk_<action>`, with the
conversations that changed).

## Teams, assignment and response times (#84 #58 #231, rules in the Team module)

- `team_id` (a team's queue, `?team={id}|none`; `PATCH team_id`, which is assigning when the conversation is someone
  else's), `assignment_source` (`person` or `auto`).
- The response clock, kept by `RecordConversationActivity` in the same upsert: `awaiting_since` (oldest customer message
  no person answered; automatic messages and confirmations don't stop it), `first_reply_at`, `last_reply_at`,
  `response_due_at`, `response_breached_at`. The API shows `response` (`awaiting_since`, `due_at`, `overdue`,
  `breached_at`) and filters `?overdue=1`. Closing a conversation clears it.
- `last_message_automatic`: the last message was a welcome or away message; it doesn't mark the conversation read.
- After commit, a batch of customer messages emits `CustomersWrote` (each with `opened`: `new`, `reopened` or null);
  every change of assignee or team emits `ConversationAssigned` (in the transaction: the Team module's timeline).
- `ConversationRouting` is what the Team module uses: lock and assign an open, unassigned conversation (`source auto`),
  release an agent's conversations, open load per agent (the badge counters), set a due time, mark overdue waits
  (`conversation.response_overdue`), response stats.

`expected_user_id` (optional, null for nobody; also on the supervisor's reassign in Team) is who the caller saw the chat
with: 409 `assignee-changed` (`current.assignee_id`) when someone else has it by now, checked under the row's lock.

## Merged customers (#236, flag `crm`)

`POST /v1/inbox/conversations/{id}/merge` (`contacts.contacts.merge`) merges the other conversation's customer into this
one's (Contacts `ContactMerges`). `ConversationMerge` folds the two rows into one: notes and mentions move, tags are
unioned, unread counts add up, the newer last message wins, an open conversation stays open, the number the customer
last wrote to becomes the conversation's number. The source row is kept as a snapshot in the merge record and deleted;
`conversation.merged` (with `merged_conversation_id`) and `conversation.updated` go to `inbox:{workspace}`. The message
list reads every phone of the customer (`ContactDirectory::phonesOf`), and a reply goes to the phone the customer last
wrote from. Undo re-inserts the row and moves notes, mentions and tags back. `ConversationSegmentConditions` gives
dynamic segments their tag and last-message conditions.

## Data masking (#85)

Without `contacts.pii.view`, the contact's phone is masked (`+2010••••5678`) in the conversation, the messages and the
order draft (`App\Support\Privacy\PersonalDataMask`). Phone search still works; creating an order from chat uses the
real number.

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `ConversationPresenter` | API shape of conversations (with contacts) |
| `ManageConversation` | assign, move to a team, close/reopen, mark read, priority, tags, snooze (with real-time notification) |
| `InboxNotes` | notes and mentions |
| `ConversationFilters`, `ConversationSearch` | the list's filters and the search |
| `Presence` | viewing / typing heartbeats |
| `QuickReplies` | fill a quick reply in |
| `WakeSnoozed` | the snooze tick |
| `ConversationRouting` | automatic assignment, release, load, response due times and overdue marks (Team module) |
| `Channels::inbox($workspaceId)`, `Channels::user($userId)` | real-time channel names |
| `BadgeCounts` (implements `App\Support\Inbox\WorkspaceBadges`) | badges per workspace, push to members, rebuild |
| `ConversationActions` | what an automation step does to the customer's latest conversation: tag or untag, assign (`source` auto, reason `automation`), note (Automations, WP21); `ConversationTags::add()` takes an `origin` and fires `ConversationTagged` after commit (tags an automation adds carry `automation` and start no other automation) |

## Events

| Emits | Listens to |
|---|---|
| real time on `inbox:{workspace}` (every channel): `conversation.updated` (id, status, assignee_id, unread_count, last_message_at, priority, snoozed_until, team_id; `late_message_at` when an earlier message came late: it belongs at that time in the thread), `conversation.response_overdue` (id, assignee_id, team_id, due_at), `note.created` / `note.updated` / `note.deleted` (id, conversation_id, author_id), `presence.updated` (conversation_id, viewers: user_id, state, expires_at), `tags.updated`; on `user:{id}`: `badges.updated`, `mention.created` (workspace_id, id, note_id, conversation_id, author_id), `conversation.snooze_ended` (workspace_id, conversation_id); all after commit. Application events `CustomersWrote` (after commit), `ConversationAssigned` (in transaction), `ConversationTagged` (after commit: tag ids added and their `origin`) | `WhatsApp\MessagesLogged` (in transaction) |

## Channels (WP26)

Conversations carry a `channel`: `whatsapp` (one per customer, `contact_id`, unchanged), or `messenger`, `instagram`,
`webchat` (one per person on an account, `identity_id`, `contact_id` null: the Channels module's people have no phone).
`RecordChannelActivity` keeps those conversations up to date with the same rules as WhatsApp's (one upsert per batch,
on `(workspace_id, identity_id)`), called by the Channels module inside the transaction that writes their messages. The
list filters by `channel` (comma list); the blocked-contact filter keeps conversations without a contact. A conversation
shows `channel`, `identity` (the person: name, username, account, linked and suggested customer) and its `contact` is
the linked customer, or only the person's name. `ConversationCustomer` gives the customer of any conversation (WhatsApp's
contact or the linked one): the customer panel, order card, order draft and quick-reply variables use it (409
`conversation-not-linked` until someone links the person). Messages and replies on these channels go through the
Channels module (`ChannelMessages`, `ChannelReplies`): text only, their own windows. The public API lists WhatsApp
conversations only. Details: the Channels README.

## Files, reactions and interactive replies (#65, #66)

`POST /conversations/{id}/messages` takes every type of the WhatsApp module (`media` with a `file_id` from
`POST /v1/media`, `reaction`, `list`, `cta_url`, `product`, `products`, and `reply_to_message_id` to quote one of the
customer's messages), with the same flags (`media`, `interactive_messages`) and limits. The message list shows each
message's `attachment` and `quoted` message (two queries per page, whatever its size), and the customer's locations,
contact cards, reactions and button or list choices (see the WhatsApp README). Files are read through Media's
short-lived links (`GET /v1/media/{id}/url`), with the inbox's own permissions.

## HTTP API (`/v1/inbox`, signed in, `X-Workspace-Id`)

| Method | Path | Permission |
|---|---|---|
| GET | `/conversations?status=open\|closed\|all&assignee=me\|unassigned\|{id}&unread=1&tag=&priority=&snoozed=&mentioned=1&q=&team={id}\|none&overdue=1&contact_id=&blocked=1&channel=whatsapp,messenger,instagram,webchat&order=any\|none\|{group}&sort=newest\|oldest_waiting` (blocked contacts, #72, are left out unless `blocked=1` or `contact_id`) | `inbox.conversations.view` |
| GET | `/conversations/{id}` | `inbox.conversations.view` |
| PATCH | `/conversations/{id}` (`status`, `assignee_id`, `team_id`, `priority`, `tag_ids`) | `inbox.conversations.reply`; assigning others also `inbox.conversations.assign` |
| POST | `/conversations/bulk` (Idempotency-Key) | `inbox.conversations.reply` (assigning others per conversation: `inbox.conversations.assign`) |
| GET, POST | `/conversations/{id}/notes` (POST: Idempotency-Key) | view; `inbox.notes.create` |
| PATCH, DELETE | `/notes/{id}` (the author; DELETE also `inbox.notes.delete_any`: owners, admins) | `inbox.notes.create` |
| GET | `/mentions?unread=1`, `/mentions/unread-count`; POST `/mentions/read` (`ids` or `all`) | `inbox.conversations.view` |
| GET, POST | `/conversations/{id}/presence` | `inbox.conversations.view` |
| GET, POST | `/quick-replies`; PATCH, DELETE `/quick-replies/{id}` | `inbox.conversations.reply` (shared: `inbox.quick_replies.manage`) |
| POST | `/conversations/{id}/quick-replies/{id}/render` | `inbox.conversations.reply` |
| GET | `/tags`; POST `/tags`, PATCH / DELETE `/tags/{id}` | view; `inbox.tags.manage` |
| POST, DELETE | `/conversations/{id}/snooze` | `inbox.conversations.reply` |
| GET, POST | `/views` (own and shared); PATCH `/views/{id}` (its author), DELETE (its author; a shared one also owners and admins) | `inbox.conversations.view` |
| POST | `/conversations/{id}/read` | `inbox.conversations.view` |
| GET | `/conversations/{id}/messages` | `inbox.conversations.view` |
| POST | `/conversations/{id}/messages` (Idempotency-Key required; `last_seen_message_id`, `force`) | `inbox.conversations.reply` |
| GET | `/conversations/{id}/orders` (the order card, Orders) | `orders.orders.view` |
| GET | `/conversations/{id}/customer` (#61: the customer panel, Contacts' profile with value, flags, consent, and the 5 newest orders) | `inbox.conversations.view` + `contacts.contacts.view` |
| GET | `/conversations/{id}/order-draft` (#112: name, phone, last good address) | `orders.orders.create` |
| POST | `/conversations/{id}/orders` (#112: create an order for this customer, Idempotency-Key) | `orders.orders.create` |
| GET | `/conversations/{id}/assignments` (the assignment timeline, Team module) | `inbox.conversations.view` |

Agents get view and reply; they can take an unassigned conversation or let go of their own.

## Orders in the inbox (W1)

- **Each row's `order`** (`Orders\ConversationOrders`): the customer's most relevant open order: one that needs someone
  first (to confirm, a deposit, a failed delivery), then the newest. One query for the page. The key is absent without
  `orders.orders.view`; `risk` is null where `risk` is off. The band is relative to the seller's own limit.
- **`order=`**: `any`, `none`, `awaiting_confirmation`, `awaiting_deposit`, `high_risk`, `no_reply`, `delivery_issue`
  (`Orders\OrderGroups`), also through the customer a Messenger, Instagram or website chat person is linked to. Correlated
  `exists`: hashed once while the group is small, one index probe per customer when a shop has hundreds of thousands of open
  orders. Several groups are one `exists`. 403 `orders-not-visible` without the permission. Saved views keep it.
- **`sort=oldest_waiting`**: only the conversations a customer waits in (`awaiting_since`), the longest first
  (`inbox_conversations_oldest_waiting_idx`).
- **`GET /v1/inbox/counts`** (`InboxCounts`): queues, channels, numbers, teammates, order groups and open comments, each
  counted with the list's own filters. One entry per workspace for 5 seconds, computed by one request while the others wait. No event of its own: clients ask again on
  `conversation.updated`, `order.updated` and `badges.updated`, and once more `meta.refresh_after` seconds after the last.
- **The counts follow the filters** when the list's query is sent to it: `total` is the list's length, and channels and numbers (one group), teammates and order groups are each counted under the
  others' filters but not their own. The queues and the comments don't follow: they are other lists. Kept 10 seconds per set of filters (per person when it says `me`, mentions or a search).
  Tags and teams have no numbers.
  - One read whatever is ticked (`rows()`): the conversations, grouped by person, channel, number and order groups; the ticked values are applied to the groups in PHP
    (`ConversationFilters::missed`, which must say what `apply()` says: a test compares every number with the list). At most 50,000 conversations; beyond that `partial` says the numbers are "at least".
  - The open orders are put beside the conversations and sorted by customer. **Don't turn it into a join**: under row-level security (`coalesce` isn't leakproof) a probe per customer read
    every open order each time, 39 seconds instead of 40 ms, and a plain join did the same as soon as the planner expected one conversation and got 3,000 (3 seconds).
- **`GET …/messages`** also carries `order_events` (the orders' timeline, an allow-list of kinds and fields: no address, no
  free text) and `payments` (payment links and deposits with today's state, never the link) for the page's time span.
- **Measured** (50,000 conversations, 100,000 orders in the workspace, three such workspaces, PostgreSQL 19 in Docker):
  the plain list 3 ms, any `order=` filter 7–22 ms (at 400,000 open orders 12–76 ms), `oldest_waiting` 4 ms.
  The counts (42,000 conversations, 11,000 open, 100,000 orders, 8,300 open): the whole panel 55 ms uncached (150 ms before it was one read), with any filters 32–46 ms, 30,000 closed
  conversations 94 ms; with all 100,000 orders open 170–240 ms.

## Not yet

- The mobile screens.
- The "pending" status of #68 (open / pending / closed).
- Searching orders by number from the inbox search (#69); message search older than 180 days.
- Bulk "message many conversations" (#71: needs templates and the campaign limits).
- Centrifugo's own presence (the heartbeat is in Redis); mentions by email or push notification (the app's own
  notifications are the Notifications module).
- Read receipts back to the customer (blue ticks) on `read`.
- Signed Centrifugo subscription tokens (#98): set `CENTRIFUGO_API_URL` / `CENTRIFUGO_API_KEY` to publish.

## For the notifications feed and the customers list (UI refresh)

- `Application\Events\MentionsCreated` (workspace, conversation, note, author, the new mentions) is dispatched inside
  the note's transaction; Notifications writes its rows there (one set-based insert: a documented in-transaction
  listener, like `ConversationAssigned` for Team).
- `ConversationReader::contactsOf` (conversation → customer, a batch) and `tagIdsForContacts` (customer → tags, a batch).
