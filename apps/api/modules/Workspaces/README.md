# Workspaces

Seller workspaces (tenants), multiple brands, agencies and partner console.

**Phase:** Launch → Scale  ·  **Table prefix:** `workspaces_`

## Several workspaces (#290)

A person can belong to many workspaces and organizations; `GET /v1/auth/me` lists them (with badges) and
`last_workspace_id`, the one they last opened (saved with `PATCH /v1/auth/me`), offered only while they still belong to
it. Each request names its workspace (`X-Workspace-Id`), so tabs on different workspaces never mix. Limits: workspaces
per organization (`trik.limits`, or HQ's override per organization).

## Organizations (ADR 0012)

Every workspace belongs to one organization (`workspaces_organizations`). Sign-up creates both.

- Organization roles (`workspaces_organization_members`: owner, admin, billing, member) manage the organization.
- Workspace roles (`workspaces_members`) are the **only** source of access to a workspace's data.
- Organization endpoints live under `/v1/organization/*` with the `X-Organization-Id` header. Their permissions (`organization.*`) come from the organization role and can never be put into a custom workspace role.
- Audit logs:
  - `workspaces_audit_events` is per workspace and under RLS; workspace admins read it at `/v1/workspace/audit`;
  - `workspaces_organization_audit_events` is per organization (`/v1/organization/audit`);
  - both are append-only for the app role.

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `CreateOrganization` | new organization with its owner |
| `CreateWorkspace::forUser()` | new workspace in the right organization (named, the one you manage, or a new one) |
| `WorkspaceDirectory` | a user's workspaces and organizations (only theirs), for the switcher |
| `OrganizationContext` | read-only view across the viewer's workspaces in one organization |
| `OrganizationTeam` | organization roles, leaving or removing, adding people to workspaces (rules + audit) |
| `AuditLog` | append-only workspace and organization audit events |
| `ChangeMemberRole`, `ManageRoles` | team rules and custom roles (grant ceiling) |
| `WorkspaceLocale` | the workspace's time zone and currency (#92; default `Africa/Cairo`, `EGP`), `money()` for messages |
| `Invitations` | team invitations by email (#36): invite, withdraw, preview and accept a link, sign-up with one |

## Built-in roles (#83)

Defined in code (`Domain\WorkspaceRole::grants()`): every workspace has them, and the `role` column is a plain string, so
a new built-in role needs no migration. `GET /v1/workspace/roles` lists them first, each with `label` and
`descriptions` in Arabic and English (custom roles: `null`), then the custom roles. Invitations, role changes and the
organization's "add to workspace" accept every built-in role, within the grant ceiling. Defaults Abdo may change:

| Role | Can | Can't |
|---|---|---|
| `owner` | everything | — |
| `admin` | everything | delete the workspace, billing |
| `supervisor` | everything an agent can, plus assign conversations to anyone (`inbox.conversations.assign`), reports, and view campaigns, stores and the risk settings | change settings, manage the team, the audit log |
| `agent` | inbox (read, reply), orders (view, create, fix, confirm and cancel, also in bulk), send messages, view numbers, templates, contacts (also edit, flag and block them), consent and the confirmation and courier settings | change settings, manage the team, reports |
| `confirmation_agent` | the board: view orders, fix them, confirm and cancel (also in bulk); inbox read and reply; view numbers, templates and contacts | create orders, any settings, reports |
| `marketer` | campaigns (view, create, send, cancel), consent (view, record, import), import contacts, view templates, numbers, contacts and orders, reports | edit or confirm orders, the inbox, settings |
| `read_only` | every `.view` permission (orders, inbox, reports, campaigns, settings, team, audit log…) | any change |

`PermissionsTest` and `BuiltInRolesTest` hold the matrix on representative endpoints; `read_only` is checked against
every registered `.view` permission, so a new one must be added to `WorkspaceRole::READ_ONLY` (the one exception:
`contacts.pii.view`, full phone numbers, #85).

Targets and commission (#279, owner decision 2026-12-18): `team.commission.view_all` (everyone's targets and commission)
is granted to owners, admins and supervisors; read-only, marketers and custom roles without it see only their own row,
and agents read theirs at `/team/me/targets`. It isn't a `.view` permission, so read-only doesn't get it.

Teams and the inbox rules (#84, Team module): `workspace.teams.manage` for owners and admins, `workspace.teams.view` also
for supervisors, agents, confirmation agents and read-only (#553: agents see the teams to move a conversation to one). `contacts.pii.view` (unmasked customer phones) is granted to owners, admins, supervisors,
agents and confirmation agents; marketers, read-only and custom roles without it see `+2010••••5678`.
`Application\WorkspaceMembers::all($ws)` gives every member's access (built-in or custom role) in one query, for
assignment.

## Feature flags for clients (#32)

`GET /v1/workspace/features` (every member, with `X-Workspace-Id`) returns `{"data": {"features": {"inbox": true, …}}}`:
every feature in `trik.features.*` and whether it is on for the workspace, by the same rules as the `feature:` route gate
(`App\Support\Features\Features`: an HQ override, then System Lab workspaces, then config). One cached read per request
(`Features::all()`, the Generational cache that HQ's changes bump). The web app loads it next to
`/v1/workspace/permissions` when it enters a workspace; `/v1/auth/me` has no workspace, so it doesn't carry them.
Pennant isn't used: the existing resolution already gives per-workspace overrides, an HQ toggle with audit, and caching.

## Audit log for the web screen (#87)

`GET /v1/workspace/audit` (`workspace.audit.view`) filters by `actor` (a user id), `action` (one action, or a group as
`member.*`), `from` and `to` (date-times, inclusive), newest first with a cursor (send the same filters with it).
`GET /v1/workspace/audit/actions` lists every action with its group and its label in Arabic and English
(`Domain\AuditActions`); `WorkspaceAuditTest` fails when the code writes an action that has no label. No CSV export yet.

## Team invitations (#36)

- An owner or admin (`workspace.members.manage`, verified email) invites an address with a role. Nobody offers more than
  they have, and only owners invite owners. A queued, bilingual email carries a link (`{FRONTEND_URL}/invite/{token}`),
  which the API also returns once, so it can be shared on WhatsApp.
- The link works **once, for 7 days, only for the invited address**, and only while its sender can still manage the
  team. Inviting the same address again replaces the open invitation. Deleting a custom role withdraws the
  invitations that offered it.
- Accepting joins the workspace with the offered role and its organization as a `member`, and verifies the email (the
  link went to it). Signing up with `invitation` does the same without creating a workspace.
- `workspaces_invitations` has RLS; only the token's SHA-256 is stored, found by `workspaces_invitation_by_token()`
  (SECURITY DEFINER, returns ids only). Limits: 20 invitations per hour per person, 100 open per workspace.

## Events

| Emits | Listens to |
|---|---|
| `WorkspaceTransferred` (after the move commits; Developer), `WorkspaceCountryChanged` (after a settings change of `country` commits; Billing audits whether the billing currency follows, #147) | — |

## Local formats (#92)

`GET /v1/workspace/settings` (every member) and `PATCH` (`workspace.workspace.update`, audited
`workspace.settings_changed`): `timezone` (an IANA zone) and `currency` (EGP, SAR, AED, KWD, QAR, BHD, OMR, JOD, USD,
EUR). Columns on `workspaces` (mirrored to the shard). Used by the address messages in chat and Risk's late-night rule.

Gulf (#296): `country` (EG, SA, AE; default EG) decides how local numbers (0…) are read everywhere a person types one
(orders, contacts, imports, search, sending): `WorkspaceLocale::localCallingCode()`. `calendar` (`gregorian` or `hijri`)
is a display setting only: dates in the API stay ISO 8601; a person's own choice (`users.calendar`, `PATCH /v1/auth/me`)
wins. The answer also carries `calling_code` and `currency_minor_digits`. A country other than EG or the Hijri calendar
needs the `gulf` flag (403 `feature-disabled`). Money is integer minor units in every currency;
`WorkspaceLocale::money()` formats with the currency's digits. The country also decides the address data an order is
read with (Addresses, before the customer's phone) and the currency Trik bills the workspace in until it pays (Billing,
#147); `currency` is a display setting only and never affects billing.

## Organization audit, reports and moving a workspace (#372, #373)

- **Audit:** `GET /v1/organization/audit` filters by `actor`, `workspace`, `action` (one, or a group as `workspace.*`),
  `from`, `to`; `GET /v1/organization/audit/actions` lists every action with Arabic and English labels
  (`OrganizationAuditActions`; a test checks every action the code writes is listed). It now also records workspaces
  deleted, workspace billing changes (`billing.plan_chosen`, `billing.cancelled`, `billing.resumed`, through
  `AuditLog::workspaceOrganization`) and transfers.
- **Reports:** `GET /v1/organization/reports/brands` (and `.csv`), `organization.reports.view` (owners and admins), see
  the Analytics README.
- **Moving a workspace to another organization** (`workspaces_transfers`, catalog, `WorkspaceTransfers`; permission
  `organization.workspaces.transfer`, owners only): the source's owner asks (`POST
  /v1/organization/workspaces/{id}/transfer`, `to_organization_id`, `memberships: keep|remove`); the target's owner
  accepts (`POST /v1/organization/transfers/{id}/accept`) or declines, or the source cancels (`DELETE
  /v1/organization/transfers/{id}`), within 7 days. One pending transfer per workspace. On acceptance, in one catalog
  transaction: the workspace's `organization_id` changes (mirrored to its shard); with `keep` its people stay and join the
  target organization as members; with `remove` they leave, its open invitations are withdrawn and, after the commit
  (`WorkspaceTransferred`, Developer), its API keys are revoked and its webhooks switched off, so the previous owners
  keep no way in; the accepting owner becomes the workspace's owner. Both organization logs and the workspace log
  record it.
  - **Billing:** a workspace is billed on its own (ADR 0012), so its plan, subscription, usage, invoices and payment
    methods move with it unchanged; the target organization's billing contact and invoice view cover it from then on.
    Nothing is prorated or re-invoiced.
  - **Shards:** an organization's workspaces share a shard (its reports read them together), so a transfer to an
    organization whose workspaces are on another shard is refused (409 `transfer-cross-shard`; Trik support moves it).
  - Refused: lab (sandbox) workspaces, suspended ones (409 `workspace-suspended`) and ones with a deletion open in Trik
    HQ (409 `workspace-deletion-pending`), checked when asking and again when accepting; the target organization's
    workspace limit (403 `workspace-limit`).


## Saved views and sharing them (`TeamViews`)

A saved view is a name and a list's own filters: the inbox (`inbox_saved_views`), the orders list and the confirmation board (`orders_saved_views`). Models extend `App\Support\Views\View`; the rules are one class:

- Private by default. A `shared` one is seen by everybody who may see that list; somebody else's private view doesn't exist for you (404).
- Only its author changes it or stops sharing it (403 `not-your-view`), the owner of the workspace neither.
- Its author deletes it. A shared one may also be deleted, at any time, by whoever has `workspace.members.manage` (owners and admins): a bad name or clutter in everybody's menu must be removable. Deleting
  somebody else's is audited (`inbox.view_deleted`, `orders.view_deleted`, with the name and the author).
- The API says it for each view: `can_change` and `can_delete`.
- **When the author leaves the workspace**, a shared view stays, marked `author_left`. Whoever has `workspace.members.manage` may now change it too: then it is theirs. An author who comes back before that
  still has it. Nothing runs when a member leaves: it is worked out when the views are read. Their private views stay unseen, and are there if they come back.
- 20 per person and list, 50 shared per list in a workspace. A search (`q`) is never shared (422 `search-not-shareable`): it may be a customer's name or phone, and not everybody sees phones.
- A view gives no access. The list applies the filters with the viewer's own permissions, on the viewer's request.

## Feature views (feature flags v2)

`GET /v1/workspace/features` keeps `features` (every feature and a boolean, the same answer as the `feature:` gate) and
adds `items` (`Application\FeatureViews`): each feature a seller may know about, with `view` (`on`, `locked` in a bigger
plan with the cheapest such `plan` and its `plan_names`, `coming_soon` with `expected_at`), `badge` (`beta`, `pilot`), `until` (an override's
end), `new_since` (turned on in the last 14 days) and this person's marks. A feature that is off and hidden, stopped for
everyone, turned off for the workspace by staff, or without a rule in HQ is simply absent. Never the rule, the percent,
the reason or other customers.

| Route | Who | What |
|---|---|---|
| `POST /workspace/features/{f}/seen` | any member | The New dot goes for this person |
| `POST /workspace/features/{f}/notify` | any member, a coming-soon feature | One email (`FeatureNoticeMail` `ready`), once, when it turns on for the shop (`platform:features-tick`) |
| `POST /workspace/features/{f}/upgrade-request` | members who aren't owners, a locked feature; verified email, Idempotency-Key | An email to the owners (`upgrade`), at most once a week per person and feature (`sent` false otherwise) |
| `PUT /workspace/features/{f}/team-visibility` | `workspace.workspace.update` | Display only: the screens hide it for everyone but owners. Never the inbox, orders, customers or confirmation reminders (`FeatureNames::ALWAYS_SHOWN`). Audited as `workspace.feature_hidden` / `workspace.feature_shown` |

Marks live in `workspaces_feature_marks` (catalog, row-level security). The scheduler finds waiting "tell me" marks
through the definer function `workspaces_feature_waiting()` (ids and feature keys), then works inside each workspace;
someone who left the team, or is suspended, isn't told.
