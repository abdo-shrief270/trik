# Notifications

The per-person notifications feed (W64) and what each person wants to hear about (S1), inside a workspace.

**Table prefix:** `notifications_` (shard tables, row-level security) · **Flag:** `notifications` (`none` in production)

## HTTP API (`/v1/notifications`, any member, always the caller's own)

| Route | What |
|---|---|
| `GET /notifications` | Newest first, cursor pages; `kind` (`mention`, `assignment`, `order`, `system`), `unread=1` |
| `GET /notifications/unread-count` | `unread` and `by_kind` (on the partial unread index) |
| `POST /notifications/read` | `ids` (up to 100; anyone else's are ignored) or `all: true`; `notification.read` on the person's channel |
| `GET /notifications/preferences`, `PUT …` | Every event × channel (`in_app`, `sound`, `email`, `push`), defaults filled in; only what differs is stored |

There is no route permission: every query is on the caller's user id, inside the workspace's row-level security.

## How it works

- **Rows hold ids only** (`target_type`/`target_id`, `actor_id`, small non-personal `data`). Names (the customer, the
  actor, the order number, the campaign) are looked up for the whole page when the feed is read, so a privacy erasure or
  a deleted record leaves nothing behind here (nothing to register with `PersonalDataRegistry`). They are shown only while
  the reader may see the target (`NotificationFeed::TARGET_PERMISSIONS`): a role change hides names on older items.
- `Application\Notifier::notify($event, $userIds, $target, $actorId, $data)`: the person who did the thing is never told;
  each recipient's choice (`in_app` off = no row) is read in one query; one insert; `notification.created` on
  `user:{id}` after commit (with `sound` per the person's choice). Nothing is written while the flag is off. At most 50
  recipients per call.
- Kept `NOTIFICATIONS_KEEP_DAYS` (30): `notifications:prune` daily at 04:50 on every shard's owner connection.
- Delivered today: `in_app` and `sound` (`delivered_channels`). Email and the phone app are stored choices for later.

**One thing, told once.** A customer's reply is often what asks for the call: whoever was told about one of
`customer_replied` and `order_needs_call` isn't told about the other for the same customer within
`NOTIFICATIONS_SAME_CUSTOMER_MINUTES` (5; 0: always both). `SameCustomer` checks under the customer's lock, in the
transaction that writes, so two workers can't both tell.

## Events

| Emits | Listens to |
|---|---|
| `notification.created`, `notification.read` (real time, `user:{id}`) | Inbox `MentionsCreated` → `mentioned` (**in the note's transaction**, one set-based insert) |
| | Inbox `ConversationAssigned` → `assigned` to the new assignee (**in its transaction**) |
| | Orders `OrderDeliveryChanged` (`failed_attempt`) → `delivery_failed` to the order's owner (after commit, best effort) |
| | Orders `OrderDeliveryChanged` (`returned`) → `order_refused`, `OrderDepositPaid` → `deposit_paid`, `OrderNeedsCall` → `order_needs_call`: to the order's owner, or without one to whoever has the customer's open conversation (after commit, best effort) |
| | Inbox `CustomersWrote` (WhatsApp) and `AssignedCustomersWrote` (the other channels) → `customer_replied` to the conversation's assignee: one until it is read; a job per webhook batch, and none when nobody has the conversations (`CustomerReplies`) |
| | Contacts `TaskReminded` → `task_due` to the task's owner when its reminder time comes (`contacts:tick`; after commit, best effort) |
| | WhatsApp `TemplatesApproved` → `template_approved` to whoever made the template, on its first approval (after commit, best effort) |
| | `IntegrationEvent` `campaign.completed`/`campaign.failed` → `campaign_finished` to its creator (after commit, best effort) |

Events with choices but no producer yet: `daily_summary`.
