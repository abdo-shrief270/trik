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
| `free_until` | Meta's free entry point: answering such a customer within 24 hours makes everything free for 72 hours from the answer. It does **not** extend the 24-hour window. |

## Badges for the switcher (#368)

`GET /v1/auth/me` gives every workspace (and every organization's workspaces) a `badges` object:
`unread` (open conversations with unread customer messages) and `assigned_to_me`.

- Counters live in `inbox_badge_counts` and are maintained by **statement-level triggers** on
  `inbox_conversations` (transition tables): every write path moves them in the same transaction, and a
  batch upsert of 500 conversations costs one counter statement, not 500.
- `/me` reads them with one index lookup across the user's workspaces (read-only context, RLS applies):
  p95 under 100 ms for someone in 20 workspaces (test).
- After each change, members get `badges.updated` (workspace id, unread, assigned to me) on their own
  channel `user:{id}`, so the switcher updates in every workspace, not only the open one.
- `inbox:recount-badges` (daily 03:40) rebuilds the counters from the conversations; a test checks that
  the maintained counters equal a full recount after random assignments, closes, reads and deletes.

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

## Data masking (#85)

Without `contacts.pii.view`, the contact's phone is masked (`+2010••••5678`) in the conversation, the messages and the
order draft (`App\Support\Privacy\PersonalDataMask`). Phone search still works; creating an order from chat uses the
real number.

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `ConversationPresenter` | API shape of conversations (with contacts) |
| `ManageConversation` | assign, move to a team, close/reopen, mark read (with real-time notification) |
| `ConversationRouting` | automatic assignment, release, load, response due times and overdue marks (Team module) |
| `Channels::inbox($workspaceId)`, `Channels::user($userId)` | real-time channel names |
| `BadgeCounts` (implements `App\Support\Inbox\WorkspaceBadges`) | badges per workspace, push to members, rebuild |

## Events

| Emits | Listens to |
|---|---|
| real time on `inbox:{workspace}`: `conversation.updated` (id, status, assignee, team, unread, last message time), `conversation.response_overdue`; on `user:{id}`: `badges.updated`; all after commit. Application events `CustomersWrote` (after commit), `ConversationAssigned` (in transaction) | `WhatsApp\MessagesLogged` (in transaction) |

## HTTP API (`/v1/inbox`, signed in, `X-Workspace-Id`)

| Method | Path | Permission |
|---|---|---|
| GET | `/conversations?status=open\|closed\|all&assignee=me\|unassigned\|{id}&unread=1&team={id}\|none&overdue=1` | `inbox.conversations.view` |
| GET | `/conversations/{id}` | `inbox.conversations.view` |
| PATCH | `/conversations/{id}` (`status`, `assignee_id`, `team_id`) | `inbox.conversations.reply`; assigning others also `inbox.conversations.assign` |
| POST | `/conversations/{id}/read` | `inbox.conversations.view` |
| GET | `/conversations/{id}/messages` | `inbox.conversations.view` |
| POST | `/conversations/{id}/messages` (Idempotency-Key required) | `inbox.conversations.reply` |
| GET | `/conversations/{id}/orders` (the order card, Orders) | `orders.orders.view` |
| GET | `/conversations/{id}/order-draft` (#112: name, phone, last good address) | `orders.orders.create` |
| POST | `/conversations/{id}/orders` (#112: create an order for this customer, Idempotency-Key) | `orders.orders.create` |
| GET | `/conversations/{id}/assignments` (the assignment timeline, Team module) | `inbox.conversations.view` |

Agents get view and reply; they can take an unassigned conversation or let go of their own.

## Not yet

- Notes and mentions (#62), collision detection (#63), views (#57).
- Read receipts back to the customer (blue ticks) on `read`.
- Signed Centrifugo subscription tokens (#98): set `CENTRIFUGO_API_URL` / `CENTRIFUGO_API_KEY` to publish.
