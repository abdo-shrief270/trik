# Identity

Users, teams, roles and permissions, two-step sign-in, single sign-on, audit log.

**Phase:** Launch  ·  **Table prefix:** `identity_`

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| _to be defined_ | |

## Language (#89)

`users.locale` is `ar` or `en` (default `ar`). Sign-up takes `locale` from the body, else the first of ar/en in
`Accept-Language`, else Arabic. `GET /v1/auth/me` returns it in `user.locale`; `PATCH /v1/auth/me` with `{"locale": "en"}`
changes it (nothing else). `User` implements `HasLocalePreference`, so Laravel sends every notification to a person in
their language: the verification and password reset emails and the account notices use `identity::mail.*`
(`lang/{ar,en}/mail.php`); the mail layout's own strings are in `apps/api/lang/ar.json`. The help desk's reply email
(Support) uses the requester's language too. Still English only: HQ staff emails and the workspace deletion notices.

## Events

| Emits | Listens to |
|---|---|
| _to be defined_ | |
