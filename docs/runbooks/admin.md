# Runbook: platform staff and the admin area

The admin area (ADR 0013) is the one place that sees across all workspaces. Treat access to it like access to the production database.

## 1. Cloudflare Access (once, before anyone uses the admin area)

In production the admin API refuses everything until this is set up (it fails closed).

1. **Create the application.** Cloudflare dashboard → **Zero Trust** (free up to 50 users) → **Access → Applications → Add → Self-hosted**:
   - application domains: `admin.trik.chat`, plus `api.trik.chat` with the path `v1/admin`;
   - **policy:** *Allow*, **Emails** = each staff member's email, one by one (not a whole domain);
   - session duration: 8 hours.
2. **Copy two values.** From the application's **Overview**, copy the **Application Audience (AUD) tag**. From **Settings → Custom pages**, copy your team domain (`<team>.cloudflareaccess.com`).
3. **Put them in the vault:** `ansible-vault edit vault.yml`, then set:
   - `platform_access_team_domain: <team>.cloudflareaccess.com`
   - `platform_access_aud: <AUD tag>`
4. **Apply them.** Run Ansible, then `docker compose up -d api worker scheduler` on the server.

### DNS and the admin host

Create the Access application first, then the DNS record: Cloudflare → DNS → `A admin → <server IP>`, **proxied** (orange cloud). Publish a release so the edge image includes the admin app. Check `https://admin.trik.chat`: it should show **Cloudflare's** sign-in page first, then Trik's.

## 2. Granting and revoking staff

Staff need a Trik account **with two-step sign-in on**: Settings → Account → Two-step sign-in. Then, on the server:

```bash
ssh deploy@<server>
cd /srv/trik/infra/production
docker compose exec api php artisan trik:staff grant mona@example.com support --note="pilot support, ticket 12"
docker compose exec api php artisan trik:staff list
docker compose exec api php artisan trik:staff revoke mona@example.com
```

Then add or remove their email in the Cloudflare Access policy too: both are needed to get in.

| Role | Give it to |
|---|---|
| owner | the founder only (everything, including managing staff) |
| admin | operations: feature flags, suspensions, account fixes, maintenance |
| support | support agents: viewing, diagnostics, support sessions the seller granted |
| engineer | on-call: viewing and maintenance, no customer content |
| finance | billing |

Give the least role that does the job. Revoke the same day someone leaves or changes job.

## 3. Quarterly access review

1. **List staff:** `trik:staff list`. For each person, is the role still needed? Revoke what isn't.
2. **Check Cloudflare Access:** the policy's emails must match the list exactly.
3. **Read the audit log** (admin area → Audit, or `platform_audit_events`):
   - sign-ins outside working hours;
   - refused sign-ins and step-ups;
   - support sessions and break-glass;
   - staff changes.
4. **Write down** the date and what changed, in the ops log.

## 4. If an admin account may be compromised

1. **Revoke the person:** `trik:staff revoke <email>`. Their admin session ends at their next request.
2. **Remove them** from the Cloudflare Access policy.
3. **Review their activity:** read the audit log for their `staff_user_id` since the suspected time.
4. **Reset their Trik password,** and have them set up two-step sign-in again.
5. **Treat any workspace they touched** as a possible personal data breach: follow the privacy policy's notification duties.
