# Platform module

Platform administration for Trik staff (superadmin), designed in [ADR 0013](../../../../docs/architecture/adr/0013-platform-administration.md). Epic #414. This is phase **A0, the foundations**:
- who is staff;
- how they get in;
- what gets recorded.

Viewing, control, support sessions and maintenance build on it (#419–#434).

## Staff

- `platform_admins` holds one active role per user: **owner, admin, support, engineer, finance** (`Domain\PlatformRole`), each mapped to the `platform.*` permission catalogue.
- Staff are **granted only on the server**, never over HTTP:

```bash
php artisan trik:staff grant mona@example.com support --note="pilot support"   # needs two-step sign-in on
php artisan trik:staff revoke mona@example.com
php artisan trik:staff list
```

## Getting in (`/v1/admin`)

| Layer | What |
|---|---|
| Cloudflare Access | Every admin request carries Cloudflare's JWT (`Cf-Access-Jwt-Assertion`). `CloudflareAccess` verifies it: RS256 against the team's keys (cached an hour), audience = the AUD tag, issuer = the team, not expired, and the **same email** as the staff member. Required in production (`PLATFORM_ACCESS_REQUIRED`); missing `PLATFORM_ACCESS_TEAM_DOMAIN` or `PLATFORM_ACCESS_AUD` there means no admin access at all |
| Admin sign-in | `POST /v1/admin/session`: email, password and an authenticator code. Every failure is the same 422; 5 tries per email per 15 minutes. It gives a bearer token with the single ability `platform`, 8 hours at most |
| Token separation | An admin token **doesn't authenticate outside `/v1/admin`** (`Sanctum::authenticateAccessTokensUsing`). A normal token, a browser session, or nobody gets **404** on admin routes: the API doesn't advertise itself |
| `platform` middleware | Staff (not revoked), two-step sign-in still on, 30 idle minutes, 120 requests a minute per session. It sets `StaffContext` for the request. Revoked staff lose access at their next request (the token is deleted) |
| Step-up | `platform.step-up` on sensitive routes: a code from the last 10 minutes (`POST /v1/admin/step-up`; signing in counts). Otherwise 401 `step-up-required` |
| Permissions | `can:platform.…` answered by `PlatformGate` from the staff role, never from workspace or organization roles |

No `throttle:` middleware on authenticated admin routes: Laravel runs throttles before `platform`, so a stranger would see 429 instead of 404. Sign-in uses the named limiter `platform-sign-in`.

## The platform audit log

`platform_audit_events` keeps:
- every admin request, reads included (the `platform.audit` middleware);
- every action, recorded inside its own transaction: who, what, which tenant, why, IP, user agent, and the Cloudflare identity.

It's **append-only**:
- the app role may only insert and read, on the parent and on every monthly partition (`AuditLockdown`, which runs after each partition is created);
- `platform:maintain` (daily at 02:20) creates partitions ahead and drops those older than 24 months.

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `StaffDirectory` | Role of a user; grant, revoke, list (grant and revoke: console only) |
| `StaffContext` | The staff member behind the current admin request (scoped per request) |
| `PlatformAudit` | Record an audit event |

It uses Identity only through `Identity\Application\StaffCredentials` (password, code, scoped token, profile).
