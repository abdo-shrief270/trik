# Identity

Users, teams, roles and permissions, two-step sign-in, single sign-on, audit log.

**Phase:** Launch  ·  **Table prefix:** `identity_`

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| _to be defined_ | |

## The sign-in lock, for Trik HQ (ui-refresh H6, H7)

Twenty failed sign-ins in an hour, from any address, lock the account (`LoginRequest`, the limiter key
`AccountAdministration::signInLockKey()`). The limiter in Redis decides; when the lock starts, `users.sign_in_locked_until`
mirrors its end so HQ can list locked accounts. `AccountAdministration::unlockSignIn()` clears both (HQ's "unlock",
audited by Platform as `user.unlocked`). The column is hidden from the user's own JSON.

## Language (#89)

`users.locale` is `ar` or `en` (default `ar`). Sign-up takes `locale` from the body, else the first of ar/en in
`Accept-Language`, else Arabic. `GET /v1/auth/me` returns it in `user.locale`; `PATCH /v1/auth/me` with `{"locale": "en"}`
changes it (nothing else). `User` implements `HasLocalePreference`, so Laravel sends every notification to a person in
their language: the verification and password reset emails and the account notices use `identity::mail.*`
(`lang/{ar,en}/mail.php`); the mail layout's own strings are in `apps/api/lang/ar.json`. The help desk's reply email
(Support) uses the requester's language too. Still English only: HQ staff emails and the workspace deletion notices.

## Calendar and last workspace (#296, #290)

`users.calendar` (`gregorian`, `hijri`, or null for the workspace's) and `users.last_workspace_id` (the switcher's
fallback), changed with `PATCH /v1/auth/me` (any of `locale`, `calendar`, `last_workspace_id`; the workspace must be
one the person belongs to) and returned by `/v1/auth/me`.

## Bot protection on sign-up and password reset (#364)

`POST /v1/auth/register` and `POST /v1/auth/forgot-password` run the `bot-check:<action>` middleware
(`App\Http\Middleware\VerifyBotCheck`, actions `register` and `forgot_password`). Off unless both
`TURNSTILE_ENABLED=true` and `TURNSTILE_SECRET_KEY` are set; then the form's Cloudflare Turnstile token must come as
`cf-turnstile-response` and pass Cloudflare's siteverify (`App\Support\BotCheck\TurnstileBotCheck`: the secret, the
token, the client's address; the token's action must be exactly the route's action, so a token from the other form or
from a widget without `data-action` is refused, and a refusal logs Cloudflare's `error-codes`, never the token) **before** validation, so a script learns
nothing (not even that an email is taken) and no email goes out. Missing or refused: 422 `bot-check-failed`;
Cloudflare not answering: 503 `bot-check-unavailable` (fail closed: the API is behind Cloudflare anyway). Tests bind
`FakeBotCheck` (`pass`, `pass:<action>`, `unavailable`). Still to do: the widget on the web sign-up and forgot-password
forms (`NUXT_PUBLIC_TURNSTILE_SITE_KEY`, with `data-action` set to `register` / `forgot_password`), then turning it on; mobile will need an attestation alternative (no app yet).

## Events

| Emits | Listens to |
|---|---|
| _to be defined_ | |
