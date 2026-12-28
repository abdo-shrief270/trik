# Team

Teams (departments), agents' status and capacity, working hours, smart assignment, welcome and away messages, and
response-time targets: how conversations find a person and how fast they get an answer.

**Phase:** Launch  ·  **Table prefix:** `team_`  ·  **Feature flag:** the inbox's (`FEATURE_INBOX`)

Everything automatic is **off by default**: no working hours (always open), assignment `off`, no welcome or away
message, no response targets. Auto-away after 10 minutes is on (it only matters for agents who set themselves online).

## Tables (the workspace's shard, row-level security)

| Table | What |
|---|---|
| `team_settings` | one row per workspace (defaults when absent): hours and closures, the assignment rule, auto-away, the two messages, response targets |
| `team_teams`, `team_team_members` | teams (unique name per workspace, up to 50) and their members; a team may have its own assignment rule |
| `team_agents` | each member's status (`online`, `away`, `offline`, manual or auto), last heartbeat, capacity, shift, round-robin position. No row = offline, no limit, the workspace's hours |
| `team_auto_messages` | welcome and away messages sent: unique per customer message (idempotency), and the per-contact cooldown; pruned after 30 days |
| `team_assignment_events` | the conversation's assignment timeline (who, by whom, why) |
| `team_response_breaches` | each wait that passed its response target, for reports |
| `team_coaching_notes` | private coaching notes from a supervisor to an agent, optionally about a conversation (WP27, #277) |
| `team_quality_checklists`, `team_quality_reviews` | quality checklists (weighted items) and reviews of an agent's conversations with their score 0–100 (#278) |
| `team_targets` | an agent's monthly targets (confirmed orders, delivered orders, delivered value) and commission terms (#279); everyone's are for `team.commission.view_all` only |
| `team_activity_days` | per agent and day: first and last heartbeat and minutes the app was open (#280); pruned after 180 days |

Conversations carry `team_id`, `assignment_source` (`person` or `auto`), the response clock (`awaiting_since`,
`first_reply_at`, `last_reply_at`, `response_due_at`, `response_breached_at`) and `last_message_automatic` (Inbox's
migration `2026_12_19_000200`).

## Working hours (#59)

`hours.days`: ranges per weekday (`mon`…`sun`), `HH:MM` to `HH:MM` in the workspace's time zone (Settings → local
formats), end excluded (`24:00` = midnight), at most 4 a day, sorted, no overlaps; a shift past midnight is two ranges.
`hours.closures`: whole local days (`from`–`to`, a name), up to 100. Hours off = always open (closures ignored).
`Domain\BusinessCalendar` answers `isOpen(at)` and adds opening minutes (for targets); `Application\WorkingHours` builds
it for the workspace, or for an agent's own `shift` (the workspace's closures apply to shifts too).

## Agents (#86)

- Status by hand: `PUT /v1/team/agents/me/status`. **Everyone starts offline**: only online agents get conversations
  automatically.
- `POST /v1/team/agents/me/heartbeat` (about once a minute while the app is open): an agent who went away on their own
  comes back online; nobody offline or away by choice is changed.
- `team:tick` (every minute): online and silent for `auto_away_minutes` (default 10, null = never) → away (auto); away
  (auto) and silent an hour more → offline (auto). Each move is re-checked under the row's lock.
- Every change: `agent.status_changed` on `inbox:{workspace}` (`user_id`, `status`, `source`, `at`, `open_count`,
  `capacity`: the effective one), after commit.
- `GET /v1/team/agents/me` (any member, no permission beyond membership): one's own row of the team panel.
- `GET /v1/team/agents`: the team panel, everyone who can reply, with status, open conversations (from the badge
  counters: one index lookup), capacity, shift, `on_shift` and teams. A fixed number of queries.
- Owners and admins set capacity (open conversations, 1–1000, null = no limit), a shift, or someone's status:
  `PATCH /v1/team/agents/{user}` (audited `team.agent_changed`). Without their own capacity the workspace's
  `assignment.default_capacity` applies (null = no limit); the panel shows it as `effective_capacity` (#553).

## Smart assignment (#58)

Rule per workspace (`assignment.strategy`) or per team (overrides): `off`, `round_robin` (the agent who got one
longest ago), `least_busy` (fewest open, ties by turn). Candidates: members who can view and reply, in the
conversation's team when it has one, **online**, **on shift**, **under capacity**. Nobody fits: it stays unassigned (the
queue). Runs for new and reopened conversations (a reopened one keeps its agent), and when a person moves an unassigned
conversation to a team. One assignment at a time per workspace (`pg_advisory_xact_lock`), re-reading the conversation
under it, so concurrent conversations never overfill an agent; the turn uses the database clock (`clock_timestamp()`).

`assignment.reassign_offline`: an agent going offline sends their open conversations back through assignment
(`ReleaseAgent`); conversations a **person** assigned stay unless `assignment.reassign_manual`. Every change (person or
automatic) is on the timeline: `GET /v1/inbox/conversations/{id}/assignments` (`source`, `reason`: `new`, `reopened`,
`team`, `agent_offline`, `backlog`).

**The backlog sweep (#544).** Conversations that arrived while nobody fitted stay unassigned. `team:tick` finds the
workspaces with an online agent, a rule that is not `off` (workspace or a team) and a waiting unassigned conversation
(the owner connection, ids only), then in each one, under the same per-workspace lock as one assignment, takes up to 100
open, unassigned, not snoozed conversations, oldest wait first (`awaiting_since`, else the last message), and gives
each one by its team's rule or the workspace's (`off`: skipped), within capacity, shifts and status, turning the
round-robin as it goes; it stops when nobody has room. Only the queues someone can take from now are read (a team
whose rule is `off` or whose members are all busy never fills the batch and holds up the rest). A conversation a person took meanwhile is re-read and skipped.
Conversations with an assignee (a person's or automatic) are never touched. Reason on the timeline: `backlog`.

**At once, on a change (owner decision 2026-12-18).** Besides the tick, a change that may give someone room queues one
sweep for the workspace right away (`Assigner::sweepSoon` → `Jobs\SweepBacklog`, after commit, inside the workspace,
unique per workspace for 30 seconds, the same bounded batch of 100): an agent comes online (by hand, set by an owner, or
back from auto-away with a heartbeat), an owner changes an agent's capacity or shift, or the rules change (strategy,
default capacity, hours). Only where a rule may act (`TeamSettings::anyRuleActs`, cached); the sweep itself applies the
teams, capacity, shifts and status. What frees up otherwise (a conversation closed, a shift starting) waits for the tick
(at most a minute).

## Welcome and away messages (#132)

Off by default; each needs a text in Arabic or English (or both, 1,000 characters). Outside working hours the away
message answers; otherwise a new or reopened conversation gets the welcome message (away wins when both apply).

- Free-form text (the customer just wrote, so the 24-hour window is open; checked again before sending).
- In the language the customer wrote in (Arabic script → `ar`, Latin letters → `en`, else Arabic), or the other one when
  only one is set.
- Never to a contact who opted out (`ContactConsents::mayReceive(utility)`: a stop word or a revoked consent).
- At most **one automatic message per contact** per `messages.cooldown_hours` (default 12), whatever the kind: the
  welcome and away messages share the cooldown (owner decision 2026-12-18), under a per-contact lock; never twice for
  one customer message (unique key on it), so retries and redeliveries send nothing more.
- Sent as **automatic** (`SendMessage(..., automatic: true)`): it doesn't mark the conversation read nor stop the response
  clock; `last_message.automatic` shows it. A disconnected number skips it.

## Response-time targets (#231)

`response_targets.first_response_minutes` (until a person has ever answered this customer) and
`next_response_minutes` (after), counted in opening time when `business_hours` and working hours are on.

- The clock: `awaiting_since` is the oldest customer message no **person** has answered (automatic messages and
  confirmations don't count); a person's reply stops it; a new wait clears the due time.
- `RouteConversations` sets `response_due_at` for the wait (once; a changed wait is never given a stale due time).
- `team:tick` marks waits past their due time (`response_breached_at`), records them in `team_response_breaches`, and
  sends `conversation.response_overdue` (`id`, `assignee_id`, `team_id`, `due_at`) on `inbox:{workspace}`.
- The inbox list has `response` (`awaiting_since`, `due_at`, `overdue`, `breached_at`) and `?overdue=1`.
- `GET /v1/team/response-times?from&to` (reports): overdue now, waits that missed their target in the period, and the
  average first response of conversations started in it (default 7 days, at most 92).
- A target turned on later applies from the customer's next message.

## How a customer message flows

1. Inbox's `RecordConversationActivity` (in the webhook drain's transaction) updates the conversation and, once the batch is stored,
   emits `Inbox\Application\Events\CustomersWrote` for the batch.
2. `Listeners::customersWrote` queues **one** `RouteConversations` job for the batch (and one for each new or reopened conversation, in the customer's line, so the welcome comes before the answer to their next message), only when the workspace uses a rule
   that acts on it (`TeamSettings::anyRuleActs`: cached per workspace with `Generational`, bumped by every change of the
   rules or the teams; one statement on a miss, nothing queued otherwise).
3. The job, per conversation (each step idempotent, one failure doesn't hold the others): the due time, the assignment
   (new or reopened), then the welcome or away message.

## Supervision (WP27: #277–#280, flag `supervision`)

Behind `feature:supervision` on top of the inbox's flag (`none` in production). Code: `Supervision`, `Coaching`,
`Quality`, `Targets`, `Activity`, `TeamPeople` and `SupervisionController`.

- **Live view (#277).** Every member who answers customers (`inbox.conversations.reply`): status, last heartbeat, shift,
  open conversations and capacity (`AgentRoster`), how many wait for a reply and since when; the queue (open,
  unassigned, not snoozed) in all and per team. One query each (Inbox's `ConversationRouting::awaitingByAssignee`,
  `queueSummary`). Agents waiting longest first.
- **Take over and reassign (#277).** Through `ConversationRouting::reassign` → `ManageConversation::assign` (the
  assignment timeline, badges and `conversation.updated` follow). The previous agent gets `conversation.taken_over` on
  `user:{id}`. Audited `team.conversation_taken_over` / `team.conversation_reassigned`.
- **Coaching notes (#277).** Private between supervisors and the agent: the agent reads their own (`/team/me/coaching-notes`),
  gets `coaching_note.created` on `user:{id}`, other agents never see them. Only the author deletes one. Audited.
- **Quality scorecards (#278).** Checklists of 1–20 weighted items. A review answers each item met / not met / not
  applicable; score = weight met ÷ weight answered × 100, stored with the review (editing a checklist later doesn't
  rescore). No self-reviews. Scores over time: the average per agent per week or month in the workspace's time zone.
- **Targets and commission (#279).** Per agent and month: confirmed orders (the agent's own `status_changed → confirmed`
  events), delivered orders and their value credited to whoever confirmed them last (Orders'
  `OrderReports::deliveriesByConfirmer`; automatic confirmations credit nobody). Targets are optional per measure;
  progress = result ÷ target. Commission (piastres) = delivered orders × `commission_per_delivered` + delivered value ×
  `commission_rate_bp` ÷ 10,000. Only owners and admins set targets (`team.targets.manage`). **Who sees whose** (owner
  decision 2026-12-18, #582): everyone's rows need `team.commission.view_all` (owners, admins, supervisors); anyone else
  with `team.targets.view` (read-only, a custom role without it) gets only their own row from `GET /team/targets`
  (`meta.scope`: `all` or `own`; the query can't widen it); every agent reads their own at `/team/me/targets`. A custom
  role with `team.targets.manage` but not `team.commission.view_all` sets another agent's target and gets back what it
  set only: `results`, `progress` and `commission.amount` are null (`Targets::withoutResults`). The agents report's
  confirmed revenue follows the same rule (Analytics).
- **Activity (#280), privacy first.** From the app's existing heartbeat only (`POST /team/agents/me/heartbeat`, about
  once a minute while the app is open): per day, the first and last heartbeat and active minutes (a gap over 3 minutes
  counts as one minute: the app was closed or the agent was away). No keystrokes, clicks, screenshots, message content
  or location are recorded. Recorded only while `supervision` is on for the workspace; supervisors and the agent
  themselves can read it; kept `TEAM_ACTIVITY_RETENTION_DAYS` (180) days, then `team:tick --prune` deletes it. A
  customer merge moves notes and reviews about a folded conversation.

| Permission | Who has it |
|---|---|
| `team.supervision.view` (live view, activity), `team.supervision.manage` (take over, reassign, coaching) | supervisors, owners, admins; read-only: view |
| `team.quality.view`, `team.quality.review`, `team.quality.manage` | supervisors, owners, admins; read-only: view |
| `team.targets.view` | supervisors, read-only, owners, admins (only their own row without `team.commission.view_all`) |
| `team.commission.view_all` (everyone's targets and commission) | supervisors, owners, admins |
| `team.targets.manage` | owners and admins |

Each agent reads their own notes, reviews, target and activity under `/team/me/*` (`inbox.conversations.reply`).

## Customer merges (#273)

`TeamMergeStep` moves the welcome/away cooldown (`team_auto_messages`) to the merged customer, and the folded
conversation's assignment timeline, missed response targets, coaching notes and quality reviews to the conversation
that stays; undo puts them back.

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `WorkingHours` | `isOpen(at)`, the workspace's or an agent's `BusinessCalendar` (also when the call queue may call, #193) |
| `AgentPresence` | set status, heartbeat, expire (auto-away/offline), capacity and shift |
| `Assigner` | assign one conversation by the rules |
| `AutoReplies` | the welcome or away message for a customer message |
| | a keyword answer from Automations (`App\Support\Automations\KeywordAnswers`, WP21) replaces the welcome message for that message; the away message still goes |
| `ResponseTargets` | the due time of a wait; record and count breaches |
| `Teams`, `AgentRoster`, `InboxRules` | teams, the team panel, the rules as the API shows them |
| `Supervision`, `Coaching`, `Quality`, `Targets`, `Activity` | supervision (WP27, above); `Activity::touch()` from the heartbeat |
| `TeamDirectory` (implements `App\Support\Inbox\TeamDirectory`) | lets the inbox check a team id; `isMember()` for Confirmation's call team (#193) |

## Events

| Emits | Listens to |
|---|---|
| real time on `inbox:{workspace}`: `agent.status_changed`; `conversation.response_overdue` (through Inbox's `ConversationRouting`) | `Inbox\CustomersWrote` (→ `RouteConversations`), `Inbox\ConversationAssigned` (in transaction → the timeline) |

## HTTP API (`/v1`, signed in, `X-Workspace-Id`, flag `inbox`)

| Method | Path | Permission |
|---|---|---|
| GET | `/team/rules` | `workspace.teams.view` |
| PATCH | `/team/rules` (audited `team.settings_changed`) | `workspace.teams.manage` |
| GET | `/team/teams` | `workspace.teams.view` |
| POST, PATCH, DELETE | `/team/teams[/{team}]` (audited) | `workspace.teams.manage` |
| GET | `/team/agents` | `workspace.members.view` |
| GET | `/team/agents/me` | membership |
| PUT | `/team/agents/me/status` (online: sweeps the waiting conversations) | `inbox.conversations.reply` |
| POST | `/team/agents/me/heartbeat` (20 a minute) | `inbox.conversations.reply` |
| PATCH | `/team/agents/{user}` (audited `team.agent_changed`) | `workspace.teams.manage` |
| GET | `/team/response-times` | `analytics.reports.view` |
| GET | `/inbox/conversations/{id}/assignments` | `inbox.conversations.view` |

| GET | `/team/supervision/live` | `team.supervision.view` |
| POST | `/team/supervision/conversations/{id}/take-over`, `/reassign` (audited) | `team.supervision.manage` |
| GET, POST | `/team/supervision/agents/{user}/notes` (POST: `Idempotency-Key`) | `team.supervision.manage` |
| DELETE | `/team/supervision/notes/{note}` (the author only) | `team.supervision.manage` |
| GET | `/team/activity` | `team.supervision.view` |
| GET | `/team/quality/checklists`, `/team/quality/reviews`, `/team/quality/scores` | `team.quality.view` |
| POST, PUT | `/team/quality/checklists[/{id}]` (audited) | `team.quality.manage` |
| POST | `/team/quality/reviews` (`Idempotency-Key`, audited) | `team.quality.review` |
| GET | `/team/targets?month=YYYY-MM` (everyone's with `team.commission.view_all`, else one's own) | `team.targets.view` |
| PUT | `/team/targets/{user}/{month}` (audited) | `team.targets.manage` |
| GET | `/team/me/coaching-notes`, `/team/me/quality-reviews`, `/team/me/targets`, `/team/me/activity` | `inbox.conversations.reply` |

The supervision rows also need the `supervision` flag.

`workspace.teams.manage`: owners and admins. `workspace.teams.view`: also supervisors, agents, confirmation agents
and read-only (#553). `GET /team/agents/me`: any member.

## Scheduler

`team:tick` every minute (auto-away/offline, overdue waits, the backlog sweep; reads each shard's owner connection, ids only, then acts
inside each workspace; suspended workspaces wait). `team:tick --prune` daily at 04:20
(automatic-message records after 30 days, activity days after `TEAM_ACTIVITY_RETENTION_DAYS`).

## Not yet

- Routing new conversations to a team by number or keyword (today a person moves them; reopened ones keep theirs).
- Skills-based routing; a resolution-time target; warnings before a target is missed (only the breach is sent).
- Placeholders in welcome and away texts (`{name}`).

## Branches (#291, flag `branches`)

A workspace's branches (`team_branches`): a name, the team that handles them (optional), the governorates or Gulf
regions (`GZ`, `SA-01`, `AE-DU`) and districts (`GZ.dokki`, `SA-01.olaya`) they serve, and at most one **fallback**.
A place is served by one branch (422 `branch-overlap`); codes are checked against the Addresses data; up to 100.

- **Orders:** when an order's address is captured (new order, or an address fixed), `AddressScore::withBranch` asks
  `Branches::forAddress` (the `App\Support\Routing\BranchRouter` contract): a district match first, then the
  governorate or region (the store's, else the one the address parser suggests), then the fallback. The order keeps
  `branch_id`; a new address that matches no branch takes it out of its old one. Egyptian governorates only for now on orders
  (the order address's governorate is Egypt's list); Gulf codes work in the data and the API.
- **Conversations:** `RouteConversations` first sends a new or reopened, unrouted conversation to the team of the
  branch of the customer's latest order (`ConversationRouting::routeToTeam`, reason `branch`), then the usual rules
  assign an agent in that team.
- **Reports:** `GET /v1/analytics/funnel?by=branch`, and its CSV with the branches' names; `GET /v1/orders?branch_id=`, and
  `branch` in `GET /v1/orders/counts` (the orders of each branch under the other filters).
- **Screens:** Settings › Branches (`apps/web/layers/settings/pages/settings/branches.vue`), live on the `teams` area; the
  branch filter of Orders, the branch on an order's address, and the funnel by branch. The guide: `docs/guides/en/branches.md`.

| | |
|---|---|
| `GET /v1/team/branches` | `workspace.branches.view` (agents, supervisors, read-only included) |
| `POST /v1/team/branches`, `PATCH`/`DELETE /v1/team/branches/{id}` | `workspace.branches.manage` (owners, admins); audited `branch.created` / `updated` / `deleted` |
