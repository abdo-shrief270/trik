# Trik inside Shopify

What Shopify asks of an app that lives in its admin, read on **2026-12-24** and again on **2026-12-26** (each row links its page; Shopify changes these
often: read them again before a submission), what Trik does about it, and the owner's steps in order.

The code: `apps/shopify` (the pages and three extensions), `apps/api/modules/StorePages` (the shared API),
`apps/api/modules/Commerce` (Shopify's tokens, linking), `infra/edge/Caddyfile` (`embed.trik.chat`). The App Store:
[listing and review checklist](shopify-app-store-listing.md), billing: [ADR 0016](../architecture/adr/0016-shopify-app-store-billing.md).

## Dates that matter now

| When | What | Source |
|---|---|---|
| since 2026-11-20 | A new custom app needs an **IP allowlist** before it installs on a shop outside our organisation | [IP allowlist](https://shopify.dev/docs/apps/build/dev-dashboard/ip-allowlist) |
| since 2026-12-01 | Every new app must use **offline tokens that expire** (an hour, with a refresh token) | [Access tokens](https://shopify.dev/docs/apps/build/authentication-authorization/access-tokens) |
| since 2026-12-08 | An app with a theme extension that is public, or goes to a shop outside our organisation, must say which servers it calls (`[network_access]` in its toml), or **its deploy is refused**. In the file since 2026-12-26 | [Network access](https://shopify.dev/docs/apps/build/security/storefront/declare-network-access) |
| since 2026-12-10 | A new custom app must turn on **protected customer data** itself (step A4); older ones have it by default | [Changelog](https://shopify.dev/changelog/posts/new-custom-apps-must-enable-access-to-protected-customer-data) |
| early January 2027 | **Partner Health:** without the organisation's business details and an owner's identity check (photo ID and selfie), nobody can choose a distribution, make install links, release versions or submit | [Partner Health](https://shopify.dev/docs/apps/build/dev-dashboard/partner-health) |
| 2027-01-01 | Public apps with tokens that don't expire can't be installed; every custom app installed outside our organisation needs the allowlist, or none can be installed | [Migration](https://shopify.dev/docs/apps/build/authentication-authorization/migrate-to-expiring-offline-access-tokens) |
| 2027-01-15 | Public apps without an allowlist are uninstalled everywhere | [IP allowlist](https://shopify.dev/docs/apps/build/dev-dashboard/ip-allowlist) |

Trik's connection asked for tokens without an expiry until this change: an app created today would have been refused (403) on
every call. It now asks for expiring ones, from Trik's own **Connect** too (`SHOPIFY_EXPIRING_TOKENS`, on). Stores connected before
keep their token as it is, for as long as Shopify accepts it from an app created before December 2026.
A 403 from Shopify (the server's address missing from the allowlist, a token of the old kind from a new app) used to mark the store as removed.
Now the store stays connected, with "The store answered with an error" in Settings › Stores until a call works.

## What Shopify asks, and what Trik does

| Subject | Shopify's rule | Trik |
|---|---|---|
| [Embedded apps](https://shopify.dev/docs/api/app-home/latest), [App Bridge](https://shopify.dev/docs/api/app-home/latest/apis) | `app-bridge.js` from Shopify's CDN, the first script; the API key in a meta tag. No version: always the latest | The document has it (`Commerce\Http\ShopifyPage`) |
| [Polaris web components](https://shopify.dev/docs/api/app-home/latest/web-components/versioning) | `polaris-2.js` from the CDN is the channel for production; it follows the admin's look, today's and the new one, by itself | Every control is Shopify's. Only the example of a WhatsApp message and Trik's mark are ours |
| [ID tokens](https://shopify.dev/docs/apps/build/authentication-authorization/id-tokens) (session tokens until recently) | HS256 with the app's secret; check `exp`, `nbf`, `aud`, `iss`, `dest`; they live a minute and App Bridge may send one twice. Pages must work without cookies or storage | Checked on every request (`Domain\Shopify\SessionToken`). A `jti` seen before is therefore not refused; what ends a token's use at once is the store no longer being connected |
| [Token exchange](https://shopify.dev/docs/apps/build/authentication-authorization/implement-token-exchange) | An embedded app takes its offline token with the ID token, no redirect; scopes come from the app's configuration at install | `ShopifyTokens`: at linking, and when a store connected before opens the page. One refresh at a time per store; a quiet store is renewed every month (`RenewShopifyToken`), as a refresh token ends after 90 days |
| [Frames](https://shopify.dev/docs/apps/build/security/app-server/set-up-iframe-protection) | `frame-ancestors https://<the shop> https://admin.shopify.com`, a different value per shop, on every page; review checks it | Only for an address Shopify signed (HMAC, 10 minutes), only on `embed.trik.chat`. Everything else of Trik's stays `'none'` |
| [The app's domain](https://shopify.dev/docs/apps/launch/app-store-review/submit-app-for-review) | No "Shopify" in it, nor an abbreviation | `embed.trik.chat` |
| [Block on the order page](https://shopify.dev/docs/api/admin-extensions/latest) | `admin.order-details.block.render`, Preact, 64 KB. **The seller adds and pins it** once. A path in `fetch()` goes to the app's own address with the ID token; answer CORS. No promotion in it | `extensions/order-box`, 22 KB |
| [Thank-you page](https://shopify.dev/docs/api/checkout-ui-extensions/latest) | **Every plan has it**; only the information, shipping and payment steps need Shopify Plus. Network access is asked in the Dev Dashboard and granted at once. `Access-Control-Allow-Origin: *`. The [session token](https://shopify.dev/docs/api/checkout-ui-extensions/latest/target-apis/platform-apis/session-token-api) (five minutes) proves the shop, **not the order**, and the order may not exist yet when the page shows | `extensions/thank-you`, 30 KB. The link's code counts only from the order's own phone, and the answer is the same for any order id |
| [Theme button](https://shopify.dev/docs/apps/build/online-store/theme-app-extensions/configuration) | An app embed works in every theme and is off until the seller turns it on; themes are changed only through theme extensions | `extensions/whatsapp-button`: Liquid and CSS, no script. Its address is a metafield only this app writes (`trik.chat_url`) |
| [Distribution](https://shopify.dev/docs/apps/launch/distribution/select-distribution-method) | Public or custom, chosen once for good. A custom app installs on one shop (or one Plus organisation) | Several apps side by side: `SHOPIFY_EMBEDDED_APPS` |
| [Protected customer data](https://shopify.dev/docs/apps/launch/protected-customer-data) | Name, phone, address: level 2. A custom app asks in the Dev Dashboard and has it at once; a public app is reviewed | The table below |
| [App Store requirements](https://shopify.dev/docs/apps/launch/shopify-app-store/app-store-requirements) | | [The checklist](shopify-app-store-listing.md#review-checklist) |
| [Billing](https://shopify.dev/docs/apps/launch/billing) | An App Store app charges through Shopify only | [ADR 0016](../architecture/adr/0016-shopify-app-store-billing.md), not built |

**Arabic.** Arabic is among [the languages of a Shopify account](https://help.shopify.com/en/manual/your-account/languages). The pages and extensions are in Arabic,
right to left, when the admin (`shopify.config.locale`) or the checkout is; English otherwise. Whether Shopify mirrors its own admin
in Arabic isn't documented: look at it on the pilot shop.

## How a shop is linked

A shop connected from Trik before is found by its address: opening the app shows its pages, with no new approval.

A shop no workspace has (App Store, install link):

1. The page shows the four steps; **Continue in Trik** opens `app.trik.chat` in a new tab (Trik's sign-in never enters the frame).
2. There the person signs in or signs up, sees which shop asks and which workspace it would join, and agrees. Trik shows **six digits**.
3. They type the digits back in Shopify. Only now is Shopify's token taken and the store connected.

The address in step 1 links nothing by itself: a seller who is sent somebody else's gets digits with nowhere to type them, and somebody
who gets hold of a seller's can't type theirs in that shop's admin. It lasts 30 minutes, for that shop and that Shopify user; five wrong
answers end it. After an uninstall the shop is linked again the same way: it may have another owner by then.

## Protected customer data: what to answer

| Shopify asks | Trik |
|---|---|
| Why each field | Name: to greet the customer in the message. Phone: to send it. Address: to check it can be delivered to, and to fix it. Email: **not asked for** |
| Minimum data | The pages show at most five names; no phone or address leaves the API to them. The order box reads the phone from Shopify itself |
| Retention, deletion | Retention settings, Shopify's three privacy webhooks (`modules/Compliance`), a customer's export and erasure |
| Encryption | In transit: TLS everywhere. Backups: AES-256 (`docs/runbooks/backups.md`). Tokens: encrypted columns. **Disk encryption of the server: to confirm** |
| Staff access and its log | Trik HQ behind Cloudflare Access and two-step sign-in; support enters a workspace only with the seller's permission; audit logs |
| Test and production apart | Tests and the System Lab use made-up data |
| Automated decisions | The refusal score can hold an order; a person decides. Say so in the privacy policy |
| A cart's recovery link | Shopify sends `abandoned_checkout_url` only to apps with **all four** fields, email included (public apps since 2026-12-01, the others from 2027-01-01). Without email, carts still arrive, but a reminder for a Shopify cart has no link (`cart.url` is empty). Recommended: stay without email until cart reminders are offered to Shopify shops |
| **Missing** | A privacy policy and data agreement that name Shopify data, an incident response policy, a public support address (`docs/legal/launch-checklist.md`) |

## The owner's steps, in order

**A. A test shop (nothing public, no review)**
1. DNS: `embed.trik.chat`, proxied by Cloudflare like the others. Check that the origin certificate covers it (`*.trik.chat`).
2. [Dev Dashboard](https://dev.shopify.com/dashboard/), in **an organisation of Trik's own** (the limits in C count per organisation, so nothing else
   should share it). First Organisation settings › Organisation: **Add business details** and **Verify your identity**. Then Apps ›
   **Create app** › **Start from Dev Dashboard**, named `Trik`, and a development store. The client id and secret are in the app's Settings.
3. Organisation settings › Network policies: a policy with the server's outgoing address (IPv4, and IPv6 if it has one); assign the app.
4. The app › Settings › Access requests: **Protected customer data** (customer data, then name, phone and address, with the reasons above)
   and **Network access** (the thank-you page; granted at once).
5. The vault: `shopify_embedded_apps: "<client id>:<secret>"`, then Ansible (`--tags app`, it writes the
   API's `SHOPIFY_*`; the edge's `EMBED_DOMAIN` is there since 2026-12-25) and `docker compose up -d` on the server (commands: `docs/releases/v1.9.0.md`). Keep `store_pages` off.
6. `cd apps/shopify`, copy `shopify.app.embedded.toml` to `shopify.app.test.toml` with the client id, then
   `shopify app deploy --config test` ([Shopify CLI](https://shopify.dev/docs/api/shopify-cli)).
7. Install it on the development store. Link it to a workspace of ours with `commerce` and `store_pages` on (HQ › Features).
8. Walk the list under "Not tested without a shop" below.

**B. One pilot shop**
1. An app of its own: steps 2 to 6 again, then Distribution › **Custom distribution** (for good), the shop's address, **Generate link**.
2. Turn `commerce` and `store_pages` on for the pilot's workspace, then send the link with the guide (Help › Connect your store).
3. The seller pins the box on an order, places **Confirm on WhatsApp** in the checkout editor, and turns the button on under App embeds.

**C. The App Store** (after the pilot; [listing and checklist](shopify-app-store-listing.md))
1. Decide billing ([ADR 0016](../architecture/adr/0016-shopify-app-store-billing.md)) and build it. Without it the app is refused.
2. A new app with **Public distribution**; App Store registration (19 USD, once).
3. Protected customer data again. Shopify reviews it this time, "a couple of weeks" by its own words, and it can't be asked for while the app is in review: ask first.
4. The listing in both languages, a screencast, a test account without two-step sign-in ([notes for the reviewer](shopify-app-store-listing.md#notes-for-the-reviewer)).
5. The automatic checks, then submit. An organisation can have one new app in review at a time, and each app it has already published needs 10 installs on
   paid plans first ([limits](https://shopify.dev/docs/apps/launch/app-store-review/submit-app-for-review)).

## Not tested without a shop

Shopify's parts can't run here. Everything below was tried against a stand-in (`apps/shopify/tests/fake-admin`) or Shopify's own test kit:

- the pages in the real frame: App Bridge's title bar, menu, save bar and toast; the admin in Arabic; Shopify's phone app;
- token exchange, refresh and the 403 of an address outside the allowlist, against Shopify's real answers;
- the claims of a real checkout token (no `iss`, `dest` without `https://`: from the documentation);
- the box on a real order, "Call" with a staff member who may not see customers;
- the thank-you page with the shop's own cash on delivery method (`paymentOnDelivery`, or `manualPayment` when made by hand);
- the metafield behind the theme button, and the button in a few themes, Arabic ones too;
- `shopify app deploy` with these three extensions.
