# Support: the help desk

Trik's own help desk (plan 2 in `docs/plan/hq`, phases D1–D2). Sellers contact Trik support from the app, and staff
answer in **Trik HQ → Desk**. The seller's customers stay private: the desk shows the seller's own messages and their
account's metadata, never their customers' data (that needs a support access grant, `Platform`, #428).

**Phase:** Launch · **Table prefix:** `support_`

## Sellers (`/v1/support/tickets`, any signed-in user)

| | |
|---|---|
| `GET /` | Their own requests, newest first |
| `POST /` | Opens one: subject, body, and `context` (`route`, `app_version`, `problem_code`, `request_id`). The browser is added; unknown keys are refused, and **customer data is never accepted**. With `X-Workspace-Id`, the request is about that workspace, only if the seller belongs to it. Idempotency key required; 10 messages an hour per user (`support-requests`) |
| `GET /{id}` | One request with its conversation: messages only (never internal notes). Staff are named by first name ("Mona from Trik support"), never by email |
| `POST /{id}/messages` | A reply. It reopens a waiting or solved request; a closed one answers 409 `ticket-closed` |

Another seller's request is a 404.

## Staff (`/v1/admin/desk`, behind `platform`)

| Route | Permission | |
|---|---|---|
| `GET tickets?view=mine\|unassigned\|open\|all&status=&priority=&q=` | `platform.desk.view` | The queue, newest activity first; `meta.counts` for the navigation. `q` matches subject, seller email, workspace name or `#number` |
| `GET tickets/{id}` | `platform.desk.view` | The conversation with internal notes and triage history, the app's context, and the **seller panel**: user (verified, 2FA, suspended), workspace (role, lab, suspended, support access), how many tickets |
| `POST tickets/{id}/messages` | `platform.desk.reply` | A reply (`internal: false`): the ticket waits on the seller, whoever answers first takes it, and the seller gets an email (`TicketReplied`, queued, with no text, just a link). Or an internal note (`internal: true`), never sent |
| `PATCH tickets/{id}` | `platform.desk.reply` | Status, priority, reason tag, assignee. Taking a ticket yourself needs `reply`; assigning someone else needs `platform.desk.assign`, to staff who answer tickets. Audited |
| `GET agents` | `platform.desk.view` | Who can be assigned |

**Roles:**
- **Support:** view and reply.
- **Admins:** view, reply and assign.
- **Engineers:** view only.
- **The owner:** everything.

## Tables

`support_tickets` and `support_ticket_events` are registry tables, like `platform_*`, not tenant data. A ticket is a
seller's correspondence with Trik, keyed by their user, and it outlives a deleted workspace (`workspace_id` is set to
null). They are on the tenancy tests' documented exemptions. Events are append-only.

## Next

- **The WhatsApp channel:** Trik's support number connected to an internal Trik HQ workspace, whose inbound messages
  open or continue tickets, matched to a seller by verified phone.
- Real-time updates (`desk:queue`).
- Macros, SLAs, collision warnings and reports (D3, D5).
- "Request access" and "Reproduce in the Lab" from a ticket (D4).
