# Runbook: platform staff and the admin area

The admin area (ADR 0013) is the one place that sees across all workspaces. Treat access to it like access to the production database.

## 1. The admin domain, trikhq.cloud, and Cloudflare Access (once, before anyone uses the admin area)

The admin panel lives on its **own domain**, **trikhq.cloud**, separate from trik.chat. Its API is served from the same domain (`trikhq.cloud/v1/admin`); `api.trik.chat` refuses `/v1/admin`. In production the admin API refuses everything until all of this is set up (it fails closed).

### The domain

1. **Registrar:** turn on WHOIS privacy, as for trik.chat.
2. **Add it to Cloudflare** (the same account): **Add a site → trikhq.cloud → Free**, then set the two Cloudflare nameservers at the registrar. Wait until the zone is **Active**.
3. **SSL/TLS → Overview:** **Full (strict)**. Edge Certificates: **Always Use HTTPS** on, minimum TLS **1.2**.
4. **SSL/TLS → Origin Server → Create Certificate:** hostnames `trikhq.cloud` and `*.trikhq.cloud`, 15 years. Put the certificate and the key in the vault as `origin_hq_cert_pem` and `origin_hq_cert_key` (`ansible-vault edit vault.yml`). Until they're there, the server uses trik.chat's certificate in its place, so trikhq.cloud fails TLS and nothing else is affected.
5. **Leave every other default.** No email, no other records.

### Cloudflare Access

1. **Create the application.** Cloudflare dashboard → **Zero Trust** (free up to 50 users) → **Access → Applications → Add → Self-hosted**:
   - application domains: `trikhq.cloud` **and** `*.trikhq.cloud` (the panel, its API, and any other name: all staff-only);
   - **policy:** *Allow*, **Emails** = each staff member's email, one by one (not a whole domain);
   - session duration: 8 hours.
   - **Then a second application, for the public status page:** **Add → Self-hosted**, domain `status.trikhq.cloud`, policy action **Bypass**, include **Everyone**. Access applies the most specific hostname, so only this name is public.
   - **Staff sign-in method:** under **Settings → Authentication**, turn on passkeys (or a hardware-key identity provider) and use them for staff. The email PIN stays as a fallback only.
2. **Copy two values.** From the application's **Overview**, copy the **Application Audience (AUD) tag**. From **Settings → Custom pages**, copy your team domain (`<team>.cloudflareaccess.com`).
3. **Put them in the vault:** `ansible-vault edit vault.yml`, then set:
   - `platform_access_team_domain: <team>.cloudflareaccess.com`
   - `platform_access_aud: <AUD tag>`
4. **Apply them.** Run Ansible, then `docker compose up -d api worker scheduler` on the server.

### Going live (in this order)

1. **Run Ansible.** It writes the trikhq.cloud certificate and the Access settings; then `docker compose up -d api worker scheduler`.
2. **Publish a release,** so the edge image includes the admin app and the trikhq.cloud site.
3. **Add the DNS record last,** in the trikhq.cloud zone: `A @ → <server IP>`, **proxied** (orange cloud).
4. **Check:**
   - `https://trikhq.cloud` must show **Cloudflare's** sign-in page first, then Trik's;
   - `https://api.trik.chat/v1/admin/me` must answer **404**.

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
