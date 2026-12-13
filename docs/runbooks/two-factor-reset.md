# Runbook: resetting someone's two-step sign-in

A seller lost their phone (or the authenticator app) and has no recovery codes left. Trik HQ can turn two-step sign-in
off for them: **Accounts → the user → Reset two-step sign-in** (`POST /v1/admin/users/{user}/reset-two-factor`, #423,
#424). Done wrong, this is how an attacker takes over an account, so the identity checks below are not optional.

## How you notice

A ticket in the help desk, or a WhatsApp message to Trik support: "I can't sign in, I lost my phone / my codes".

## Who can do it

| Account | Who resets it |
|---|---|
| a seller (not staff) | staff with `platform.accounts.manage` (owner, admin) |
| a staff member | **the owner only** (otherwise 403 `staff-account`) |
| your own account | nobody through HQ (409 `own-account`): ask the owner |

Every reset needs a reason and a fresh authenticator code (step-up), and is written to the platform audit log
(`user.two_factor_reset`, with the identity checks you confirmed).

## Identity checks (both, every time)

Do them **before** opening the reset dialog. Never accept "I'm in a hurry", a screenshot or a forwarded message.

1. **Email code.** From Trik HQ, use the account's email address as it is in Trik (not one the person gives you):
   send a one-time code (six random digits you make up for this case) from the support mailbox to that address and ask
   the person to read it back. Proves they control the account's email.
2. **WhatsApp code.** Send a second, different code from Trik's support WhatsApp number to the phone number on the
   account (the owner's number in the workspace's settings, or the one on earlier tickets). Never to a number the
   person gives you in this conversation. Ask them to read it back.

Both must match. If either fails, or the email or number on the account was changed in the last 7 days (check the
user's timeline and the audit log for `user.email_changed`), **stop**: tell the person you can't reset it this way and
escalate to the owner.

For a **staff account**, the owner also confirms by a call or in person, and checks Cloudflare Access's log for
sign-in attempts from unknown places first.

## Doing it

1. Open the user in Trik HQ. Check you have the right account (email, workspaces).
2. **Reset two-step sign-in**: tick both identity checks (`identity_checks.email_code` and
   `identity_checks.whatsapp_code`: the API refuses the reset unless both are true), write the reason with the ticket
   number, enter your authenticator code.
3. Reply on the ticket: two-step sign-in is off; sign in with the password and turn it back on in
   Settings → Account → Two-step sign-in right away.

## What the user receives

- Two-step sign-in is off on the account (secret and recovery codes cleared).
- They are **signed out everywhere** (every app token and web session).
- An email to the account's address: "Two-step sign-in was turned off on your Trik account", saying Trik support did
  it at their request, to turn it back on in Settings → Account, and to reply on WhatsApp to Trik support at once if
  they did not ask for it. (English only for now.)

## How to confirm it is done

- The user's page in Trik HQ shows two-step sign-in off; the audit log has a `user.two_factor_reset` row with your
  reason and both checks `true`.
- The person signs in and turns two-step sign-in back on. Follow up on the ticket within a day if they haven't.

## If it was not them

Someone reports "I didn't ask for this" after a reset: suspend the user at once (Accounts → Suspend), revoke their
sessions, and handle it as an incident (`incident-template.md`). If staff did the reset, the owner reviews that
staff member's audit log (`admin.md` §4).
