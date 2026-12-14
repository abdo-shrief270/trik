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
| the owner's own account | another owner in HQ if there is one; otherwise **break-glass** (below) |

Every reset needs a reason and a fresh authenticator code (step-up), and is written to the platform audit log
(`user.two_factor_reset`, with the identity checks you confirmed).

## Stop first: recent changes to the account

Before any identity check, look at the account. **Stop** (tell the person you can't reset it this way, and escalate to
the owner) if any of these happened in the **last 7 days**. An attacker who has just taken over the email or a number
passes both checks, so these come first.

| Change | Where to look in HQ |
|---|---|
| the email changed | the user's page, **Recent security changes** → "Email changed" (`email_changed_at`). The list under it (`GET /v1/admin/users/{user}/audit`) shows each change with its time, the staff member, the reason and **from → to** |
| the password was reset | the user's page, **Recent security changes** → "Password reset" (`password_reset_at`, the `user.password_reset` audit row; actor `system`, since the user did it from the reset email). Also look at the **Tokens** table: a token **created** in the last 7 days on a device the person doesn't recognise is a stop too |
| the account's phone changed | **Trik keeps no personal phone for a user yet (gap).** The only numbers on an account are its workspaces' WhatsApp numbers: open each workspace the user owns (the user's page lists them) and check its **Numbers** table's **Connected** date (and the Timeline for `number.disconnected`) |
| the workspace owner's number changed | **there is no owner contact number on a workspace yet (gap)**: the same Numbers and Timeline check as above |
| two-step sign-in was already reset | the user's page, **Recent security changes** → "Two-step sign-in reset" (`two_factor_reset_at`). A second reset within 7 days goes to the owner |

Who sees what: **support** staff see the user's page and its Recent security changes (`platform.users.audit`: this user's
security rows only, never the full audit log); **admin** and **owner** can also open the full audit log filtered to the
user (Audit → target = this user, `GET /v1/admin/audit?target_type=user&target_id=<user id>`), which also shows
the other staff actions on the account (notes, limits, flags) and the request details.

When in doubt, stop. A real seller can wait a day; a stolen account can't be given back.

## Identity checks (both, every time)

Do them **before** opening the reset dialog. Never accept "I'm in a hurry", a screenshot or a forwarded message. Only
use what is already on the account in Trik: never an address or number the person gives you in this conversation,
and never one from earlier tickets or chats (those can be the attacker's).

Make each code with a tool, never by hand (people pick guessable digits), and a new one for each check:

```bash
php -r 'echo random_int(100000, 999999), PHP_EOL;'
# or: python3 -c 'import secrets; print(f"{secrets.randbelow(10**6):06d}")'
```

(HQ has no "send identity code" action yet: a follow-up. Until then the codes are sent by hand, as below.)

1. **Email code.** Use the account's email address as Trik HQ shows it (not one the person gives you): send the first
   code from the support mailbox to that address and ask the person to read it back. Proves they control the
   account's email.
2. **WhatsApp code.** Send the second code from Trik's support WhatsApp number to a number already on the account: a
   WhatsApp number of a workspace the user owns, connected more than 7 days ago (HQ → the workspace → Numbers: its **Connected** date, or the Timeline's `number.connected` event). Ask
   them to read it back. If that number can't receive the message outside Trik (a number on the WhatsApp Business
   Platform without the WhatsApp Business app shows messages only in Trik's inbox, which the person can't open while
   locked out), the check can't be done: **stop** and escalate to the owner.

Both must match. If either fails, **stop** and escalate to the owner.

For a **staff account**, the owner also confirms by a call or in person, and checks Cloudflare Access's log for
sign-in attempts from unknown places first.

## Doing it

1. Open the user in Trik HQ. Check you have the right account (email, workspaces).
2. **Reset two-step sign-in**: tick both identity checks (`identity_checks.email_code` and
   `identity_checks.whatsapp_code`: the API refuses the reset unless both are true), write the reason with the ticket
   number, enter your authenticator code.
3. **Tell them on WhatsApp too.** Trik emails the account (below), but an attacker who took the email reads that
   email. So also send, from Trik's support WhatsApp number to the number you used for the WhatsApp check: "Two-step
   sign-in on your Trik account was turned off at your request (ticket <number>). If you did not ask for this, reply
   here at once." (Trik can't send this notice by WhatsApp itself yet: a follow-up. Until then it is this manual step.)
4. Reply on the ticket: two-step sign-in is off; sign in with the password and turn it back on in
   Settings → Account → Two-step sign-in right away.

## Break-glass: the owner's own account

HQ never acts on your own account, so when the owner loses their authenticator and recovery codes and there is no
second owner, the reset is done on the server. It needs **two people**: the owner, and a second person (another staff
member, or someone the owner named in advance) who watches the whole session (a shared screen or in person) and
checks each step.

1. The second person confirms it is the owner (a video call or in person, never only a message) and that the owner
   still has the email: they send a code made with the tool above to the owner's account email and hear it back.
2. Sign in to the server as `deploy` (SSH key; root SSH is off), go to the API's current release (`deploy.md`), and
   reset it:

   ```bash
   php artisan tinker
   >>> $u = \Modules\Identity\Infrastructure\Models\User::where('email', '<owner email>')->sole();
   >>> app(\Modules\Identity\Application\AccountAdministration::class)->resetTwoFactor($u->id);
   ```

   This is the same code path as HQ: two-step sign-in off, every session and token revoked, the notice email sent.
3. Record it: an incident note (`incident-template.md`) with the date, both people, the reason and the commands. The
   console path writes no `user.two_factor_reset` audit row today (a follow-up: a `trik:reset-two-factor` command that
   asks for the second person's name and writes the audit row).
4. The owner signs in, turns two-step sign-in back on at once, saves the new recovery codes offline, and signs in to
   HQ again (staff need two-step sign-in).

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
