---
title: Staff
description: See who has access to Trik HQ, and how the owner grants, changes and removes staff access.
order: 11
updated: 2026-12-23
---

# Staff

## What it's for

**Staff** lists who has access to Trik HQ: **Name**, **Email**, **Role**, **Security** (**2FA** or **No 2FA**), **Access
granted** (when, and by whom) and **Last active**. Under it, **Roles** shows what each role may do. Owner and admin can
open it. The page is read only: access is granted and revoked only on the server, never over the
web. That way a stolen staff session can't create more staff.

Getting in takes two things, and removing someone takes removing both:

1. A staff role in Trik, granted on the server.
2. Their email in the Cloudflare Access policy for trikhq.cloud.

## Choose the role

| Role | Give it to |
|---|---|
| **Owner** | The founder only: everything, including approving deletions and managing staff |
| **Admin** | Operations: features, suspensions, account fixes, maintenance |
| **Support** | Support agents: the desk, viewing, diagnostics, asking sellers for support access |
| **Engineer** | On-call: health, operations, the System Lab, maintenance; no account actions |
| **Finance** | Billing: trials, credit, partner and promotion codes |

Give the smallest role that does the job. **Roles** on this page has every permission, a column for each role. On a phone,
pick a role to see what it may do. [Overview and staff roles](./overview.md) explains them.

## Grant access (owner, on the server)

1. The new staff member creates a Trik account and turns on two-step sign-in (**Settings** › **Security**, in the
   seller app). The grant is refused without it.
2. The owner runs the grant command on the server, with the role and a note:

   ```bash
   php artisan trik:staff grant mona@example.com support --note="pilot support, ticket 12"
   ```

3. The owner adds the same email to the Cloudflare Access policy.
4. The new staff member signs in to trikhq.cloud (see [Overview and staff roles](./overview.md)).

The exact server steps are in the [admin runbook](../../../runbooks/admin.md).

## Change a role or remove access (owner)

- To change a role, run the grant command again with the new role.
- To remove someone, run `php artisan trik:staff revoke <email>` and remove their email from Cloudflare Access. They
  lose Trik HQ at their next request.
- `php artisan trik:staff list` shows the same list as this page.

Remove access on the day someone leaves or changes job. Every grant and revoke is in the audit log.

## Common problems

### A new staff member can't get in

Check both: their email in Cloudflare Access, and their row on **Staff**. They also need two-step sign-in on their
Trik account.

### Someone turned off two-step sign-in on their account

Staff access requires it: they can't use Trik HQ until it is on again.

## Related guides

- [Overview and staff roles](./overview.md)
- [Audit log](./audit-log.md)
- [Runbook: staff and the admin area](../../../runbooks/admin.md)
