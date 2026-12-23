---
title: Users
description: Find a user, read their account and security history, unlock their sign-in, sign them out, resend verification, reset two-step sign-in, change their email or suspend them.
order: 3
updated: 2026-12-23
---

# Users

## What it's for

**Users** lists everyone with a Trik account, newest first. It never shows passwords, codes or tokens. A user's page
shows their security state, their workspaces and devices, and lets admins fix account problems.

Who can do what:

- Every staff role can see users.
- **Security history** of one user: owner, admin, support.
- **Unlock now**, **Sign out everywhere**, **Resend verification**, **Reset two-step sign-in**, **Change email**: owner
  and admin.
- **Suspend user** and **Reactivate user**: owner and admin.

The actions are beside the account, under **Account actions**, and in the panel of the list, under **Quick actions**.
Every action asks for a **Reason**, needs a fresh code and is written to the audit log. You can't act on your own
account, and only the owner can act on another staff member's account.

## Find a user

1. Open **Users**.
2. In **Search**, type an email, a name or an id.
3. Or choose a list: **Not verified**, **No 2FA**, **Locked or suspended** or **Trik staff**.
4. Select a row to see the account beside the list. Select the name, or **Open account**, for the whole page.

The list shows the name and email, the first workspace and role, **Security** (**Verified** or **Not verified**, **2FA**
or **No 2FA**, **Locked** or **Suspended**), **Joined** and **Last active**.

## Read the user's page

- The four boxes at the top: **Email** (**Verified** or **Not verified**), **Two-step sign-in** (**On** or **Off**),
  **Failed attempts** this hour, and **Sessions and devices**.
- A red strip when the account is **Suspended** or **Locked (too many failures)**.
- **Workspaces**: each workspace with the user's role there, and their organizations.
- **Sessions and devices**: browsers and app tokens, when each was created and last used. Networks only (a.b.\*.\*):
  never full IP addresses.
- **Recent security changes**: **Last password reset**, **Last email change**, **Last two-step sign-in reset**. Select a
  date to open it in the audit log.
- **Security history**: this user's security changes only, with the reason and who did it. **All in the audit log** opens
  the log filtered to the user, if your role may read it.
- **Internal notes**: staff-only notes about this user.

A **Trik staff · {role}** badge means the user is on Trik's staff, with their role.

## Unlock a sign-in

Too many wrong passwords lock a sign-in for a while. It unlocks on its own, and the page says when. To end it now:

1. Make sure it is really the seller who is trying.
2. Select **Unlock now**.
3. Enter the **Reason** and confirm with your code.

This ends the lock only. It doesn't change the password.

## Sign a user out everywhere

Use this when a seller lost a device or thinks someone else is in their account.

1. Select **Sign out everywhere**.
2. Enter the **Reason** and confirm with your code.

Every session and token of the user ends at once.

## Resend the verification email

Shown only when the email is not verified.

1. Select **Resend verification**.
2. Enter the **Reason** and confirm.

A new verification link goes to the user's email. It can be resent at most 3 times an hour per account; after that you
see a message telling you to try again later.

## Reset two-step sign-in

Only after checking the person's identity. Follow the [two-step sign-in reset
runbook](../../../runbooks/two-factor-reset.md) every time.

1. Stop first: under **Recent security changes**, look for an email change, a password reset or another two-step
   sign-in reset in the last 7 days. If there is one, don't reset: escalate to the owner.
2. Do both identity checks by hand, as the runbook says (Trik HQ has no "send code" action yet): a code sent to the
   account's email as Trik HQ shows it, and a code sent to the WhatsApp number on the account, each read back to you.
3. Select **Reset two-step sign-in**.
4. Under **Identity checks (runbook)**, tick **A code sent to the account’s email was read back to me** and **A code
   sent to their WhatsApp number was read back to me**.
5. Enter the **Reason** and confirm with your code.

Two-step sign-in is turned off, the user is signed out everywhere and gets an email. The reset is refused unless both
checks are ticked.

## Change a user's email

1. Select **Change email**.
2. Enter the **New email** and the **Reason**, and confirm.

The new address must be verified: a verification link goes to it, and the old address is told about the change. An
address already used by another account is refused.

## Suspend or reactivate a user

Suspending signs the user out everywhere, and they can't sign in until reactivated. Their workspaces keep working for
the other members.

1. Select **Suspend user**, enter the **Reason**, type the user's email to confirm, and confirm with your code.
2. To undo it, select **Reactivate user**, enter the reason and confirm.

## What each status means

| Label | Meaning |
|---|---|
| **Verified** / **Not verified** | Whether the user confirmed their email |
| **2FA** / **No 2FA** | Whether two-step sign-in is on |
| **Locked** / **Locked (too many failures)** | Too many wrong passwords: sign-in is blocked for a while |
| **Suspended** | Staff suspended the account: the user can't sign in |
| **Trik staff · {role}** | The user is Trik staff, with that role |
| **admin** (on a token) | A Trik HQ session token |

## Common problems

### "You can't do this to your own account: ask another admin."

You are acting on your own account. Ask another staff member.

### "Only the owner can do this to a staff member's account."

The user is Trik staff. Ask the owner.

### The seller doesn't get the verification email

Check the address on the user's page for typos (then **Change email**), ask them to check spam, and use
**Resend verification** once. If they hit the hourly limit, wait an hour.

### The seller lost their phone with the authenticator app

Follow the "Reset two-step sign-in" section above. Never skip the identity checks.

## Related guides

- [Workspaces](./workspaces.md)
- [Support desk](./support-desk.md)
- [Audit log](./audit-log.md)
- [Runbook: two-step sign-in reset](../../../runbooks/two-factor-reset.md)
