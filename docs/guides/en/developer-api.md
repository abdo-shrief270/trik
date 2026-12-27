---
title: The Trik developer API
description: Connect your own systems, Zapier, Make or n8n to Trik with an API key, send WhatsApp messages and login codes, and receive signed webhooks when something happens.
order: 4.6
updated: 2026-12-26
---

# The Trik developer API

## What it's for

The developer API lets your own server, or an automation tool such as Zapier, Make or n8n, work with your Trik
workspace:

- read and change customers, conversations and orders, read templates, campaigns and reports;
- send a WhatsApp message or an approved template to a customer;
- send a one-time login code over WhatsApp and check the code the customer types;
- receive a signed webhook when an order, a conversation, a customer, a campaign or an automation changes;
- show customers where their order is, on your own site, without a login.

Only owners and admins of the workspace create keys and webhooks. A key belongs to the workspace, not to the person
who created it, and it can only do what its scopes allow.

The developer API is opened to sellers separately: you have it once Trik has turned it on. Until then
**Settings** has no **Developers** page (or marks it locked or coming soon) and every address below answers 404.

You manage it in **Settings** › **Developers**: **API keys**, **Webhooks** and **Usage** (requests each month, per key).

If you only want to send your store's orders to Trik, use [the store API](./custom-store-api.md) instead.

<a id="keys"></a>

## Create a key

A key starts with `trk_dev_` (live) or `trk_test_` (the sandbox: Trik checks everything and sends nothing). It is shown
once: Trik keeps only a fingerprint of it. Keep it on your server, never in a web page or an app.

1. Go to **Settings** › **Developers** and choose **New key**.
2. Type a **Name** that says what uses it, choose the **Mode** (**Live** or **Test**) and, if you want, the day it
   **Ends**.
3. Under **May**, tick what the key can do. Each choice shows its scope under it.
4. Under **Limits**, keep the defaults or set your own (see below).
5. Choose **Make the key** and copy it.

Give the key only the scopes it needs. You can only give a key what you can do yourself in Trik, and the key keeps doing
only what you can do: if your role changes, the key loses what you lost, and if you leave the workspace it stops
working (`key-suspended`). Replacing (rotating) a key also needs every scope it has, and the new key becomes yours.

| Scope | What it allows |
|---|---|
| contacts:read | List and read customers; receive customer events |
| contacts:write | Add customers and change their name, email, language and custom fields |
| conversations:read | List and read conversations; receive conversation events |
| conversations:write | Assign and close conversations |
| messages:read | Read a conversation's messages; receive incoming messages |
| messages:write | Send WhatsApp messages and templates |
| orders:read | List and read orders; receive order events |
| orders:write | Create orders, fix their address or note, cancel them |
| templates:read | List your message templates |
| campaigns:read | List and read campaigns; receive campaign events |
| campaigns:write | Start a draft campaign made in the app |
| reports:read | Read the dashboard numbers and the order funnel |
| otp:write | Send and check one-time login codes |
| webhooks:read | List the key's own webhook subscriptions |
| webhooks:write | Subscribe and unsubscribe webhooks (Zapier, Make, n8n) |
| contacts.pii | See full phone numbers and emails; without it they are masked (+2010••••5678) |

For each key you can also set:

- **Allowed IP addresses** (one per line, or ranges such as 203.0.113.0/24): requests from anywhere else are refused;
- **Requests a minute** (120 by default, at most 1,200; all the workspace's keys together get 600) and **Requests a month**
  (no limit unless you set one);
- the day it **Ends** (only when you make it; empty means never).

Choose a key in the list to change it. **Replace** gives a new key with the same scopes and keeps the old one working for
24 hours, so you can deploy without downtime. **Revoke** stops a key at once and removes the webhooks it subscribed.

## Call the API

Every request carries the key in the `Authorization` header. The address is `https://api.trik.chat/v1/public/…`.
Check a key with `GET /v1/public/me`:

```bash
curl https://api.trik.chat/v1/public/me \
  -H "Authorization: Bearer $TRIK_API_KEY"
```

```js
const res = await fetch('https://api.trik.chat/v1/public/me', {
  headers: { Authorization: `Bearer ${process.env.TRIK_API_KEY}` },
})
console.log(await res.json()) // { data: { workspace: { id, name }, key: { prefix, mode, scopes } } }
```

```php
$res = (new GuzzleHttp\Client)->get('https://api.trik.chat/v1/public/me', [
    'headers' => ['Authorization' => 'Bearer '.getenv('TRIK_API_KEY')],
]);
echo $res->getBody();
```

The full list of operations is the OpenAPI document at `https://api.trik.chat/v1/public/openapi.json` (no key needed).
Import it into Postman or Insomnia.

Requests that send something need an `Idempotency-Key` header: any unique text, the same when you retry the same
request. A retry with the same key gets the first answer and sends nothing again.

<a id="resources"></a>

## Customers, conversations, orders and more

| Address | What it does | Scope |
|---|---|---|
| GET /v1/public/contacts | Customers, newest first (filters: phone, which needs contacts.pii; blocked, updated_since) | contacts:read |
| GET /v1/public/contacts/{id} | One customer | contacts:read |
| POST /v1/public/contacts | Add a customer, or find them by phone and update them | contacts:write |
| PATCH /v1/public/contacts/{id} | Change the name, email, language or custom fields | contacts:write |
| GET /v1/public/conversations | Conversations, latest message first (filters: status, contact_id, assignee_id, updated_since) | conversations:read |
| GET /v1/public/conversations/{id}/messages | A conversation's messages, newest first | messages:read |
| POST /v1/public/conversations/{id}/assign | Assign to a teammate who can see conversations, or to nobody | conversations:write |
| POST /v1/public/conversations/{id}/close | Close a conversation | conversations:write |
| GET /v1/public/orders | Orders, newest first (filters: status, source, external_id, contact_id, updated_since) | orders:read |
| GET /v1/public/orders/{id} | One order with its items | orders:read |
| POST /v1/public/orders | Create an order (confirmed on WhatsApp like any other) | orders:write |
| PATCH /v1/public/orders/{id} | Fix the address, flag it, or change the note | orders:write |
| POST /v1/public/orders/{id}/cancel | Cancel an order that isn't shipped yet | orders:write |
| GET /v1/public/templates | Your message templates (`status=approved` for the ones you can send) | templates:read |
| GET /v1/public/campaigns | Campaigns and their counts | campaigns:read |
| POST /v1/public/campaigns/{id}/start | Start a draft campaign made in the app, now or at `schedule_at` | campaigns:write |
| GET /v1/public/reports/dashboard | Today, this week and this month | reports:read |
| GET /v1/public/reports/funnel | The order funnel for `from` and `to` | reports:read |

Lists come a page at a time: `per_page` (up to 100) and the `meta.next_cursor` of the previous page as `cursor`. A
request with a field or filter Trik doesn't know is refused, so a typo never goes unnoticed. Money is in piastres
(475.00 EGP is 47500).

```bash
curl "https://api.trik.chat/v1/public/orders?status=confirmed&per_page=50" \
  -H "Authorization: Bearer $TRIK_API_KEY"
```

<a id="send-message"></a>

## Send a WhatsApp message

`POST /v1/public/messages` with the scope messages:write.

```bash
curl https://api.trik.chat/v1/public/messages \
  -H "Authorization: Bearer $TRIK_API_KEY" \
  -H "Idempotency-Key: order-1001-shipped" \
  -H "Content-Type: application/json" \
  -d '{"to": "+201012345678", "type": "template",
       "template": {"name": "order_shipped", "language": "ar", "params": ["#1001", "Bosta"]}}'
```

- A **text** (`"type": "text", "text": {"body": "…"}`) goes only to a customer who wrote to you in the last 24 hours.
  Outside that window, send an approved template.
- A **template** must be approved by Meta, in the MARKETING or UTILITY category. `params` fill the template's
  variables in order.
- The message goes from the number the customer last wrote to, or your default number. Send `number_id` to choose.

Trik refuses to send when the customer is blocked, when they opted out (marketing needs their consent), during quiet
hours for marketing (the answer says when to try again) and when your monthly WhatsApp budget has reached its hard
stop. The answer is 202 with the message id; the message is then queued like any message sent from the inbox.

<a id="one-time-codes"></a>

## Send a login code

`POST /v1/public/otp` with the scope otp:write sends a 6-digit code that works for 10 minutes.

```bash
curl https://api.trik.chat/v1/public/otp \
  -H "Authorization: Bearer $TRIK_API_KEY" \
  -H "Idempotency-Key: $(uuidgen)" \
  -H "Content-Type: application/json" \
  -d '{"to": "+201012345678", "template": {"name": "login_code", "language": "ar"}, "sms_fallback": true}'
```

Over WhatsApp, the code goes through an approved template in the AUTHENTICATION category (create one in the Template
library first). Trik has no SMS provider yet: `"channel": "sms"` answers 409 `sms-unavailable`, and `"sms_fallback": true` is
accepted but changes nothing. Keep the `id` from the answer, then check what the customer typed:

```bash
curl https://api.trik.chat/v1/public/otp/$CODE_ID/verify \
  -H "Authorization: Bearer $TRIK_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"code": "482913"}'
```

A code can be checked 5 times and used once. One phone gets at most one code every 30 seconds and 5 an hour. Trik never
stores or logs the code itself: the message log shows dots. With a `trk_test_` key nothing is sent and the code is
always 000000.

<a id="webhooks"></a>

## Receive webhooks

A webhook subscription sends a signed POST to your https address when an event happens. In **Settings** › **Developers**,
choose **Add an endpoint**, type the **Address**, tick the **Events**, and choose **Add endpoint**. Copy the secret: it
is shown once. A workspace can have up to 20 endpoints. A tool can also subscribe by itself with its key (see Zapier,
Make and n8n below); its endpoint is then in the same list. Events:

| Event | When |
|---|---|
| order.created, order.updated, order.status_changed, order.address_fixed, order.delivery_changed | An order arrives or changes |
| conversation.opened, conversation.assigned, conversation.closed | A conversation starts, is reopened, assigned or closed |
| message.received | A customer writes |
| contact.created, contact.updated | A new customer, or a change to one (name, block, flag) |
| campaign.started, campaign.completed, campaign.failed, campaign.cancelled | A campaign's progress |
| automation.run_completed, automation.run_failed | An automation finished for a customer |

You can subscribe to a group with a wildcard (`order.*`) or to everything (`*`). Every request carries three headers:
`Trik-Webhook-Id` (the event id, the same on retries: ignore an id you have already handled),
`Trik-Webhook-Timestamp` and `Trik-Signature: v1=<HMAC-SHA256 of "<timestamp>.<body>" with your secret>`. Check the
signature and refuse timestamps more than 5 minutes old:

```js
import crypto from 'node:crypto'

function verify(rawBody, headers, secret) {
  const ts = headers['trik-webhook-timestamp']
  if (Math.abs(Date.now() / 1000 - Number(ts)) > 300) return false
  const expected = 'v1=' + crypto.createHmac('sha256', secret).update(`${ts}.${rawBody}`).digest('hex')
  const given = headers['trik-signature'] ?? ''
  return given.length === expected.length && crypto.timingSafeEqual(Buffer.from(given), Buffer.from(expected))
}
```

```php
function trik_verify(string $rawBody, string $ts, string $signature, string $secret): bool
{
    if (! ctype_digit($ts) || abs(time() - (int) $ts) > 300) {
        return false;
    }

    return hash_equals('v1='.hash_hmac('sha256', $ts.'.'.$rawBody, $secret), $signature);
}
```

Answer with any 2xx status within 10 seconds. Anything else is tried again after 1 minute, 5 minutes, 30 minutes,
2 hours, 6 hours and 12 hours. Events come within seconds, in the order they happened; while your server doesn't answer, or says
"not now" (429, 502, 503, 504), Trik waits a minute before it tries again, and the others wait with it. An event that failed twice may come after newer ones: `created_at` says when each happened. Trik never follows redirects and only sends to public https addresses on port 443. Every
attempt is in the endpoint's **Delivery log** for 30 days (choose the endpoint in the list), where you can send an event
again. **Send a test** sends a test ping, and **New secret** replaces the secret at once. A subscription that keeps failing for 3 days (10 failures in a row) is switched off and the workspace owners get an email;
switch it back on in the list when your server is fixed.

<a id="zapier-make-n8n"></a>

## Zapier, Make and n8n

There is no Trik app in the Zapier or Make directories yet. You can still connect them with a key that has
webhooks:write and the scope that reads the events you want:

- **Zapier**: in a Zap, use Webhooks by Zapier › Catch Hook and copy its address. Then subscribe that address once:
  `POST /v1/public/hooks` with `{"target_url": "<the address>", "event": "order.created"}`. To act in Trik from a
  Zap, use Webhooks by Zapier › POST to `/v1/public/messages` with the `Authorization` and `Idempotency-Key` headers.
- **Make**: add a Webhooks › Custom webhook module, copy its address and subscribe it the same way. Use the HTTP ›
  Make a request module to call the API.
- **n8n**: add a Webhook node (POST), copy its production address and subscribe it the same way. Use the HTTP Request
  node with a Header Auth credential (`Authorization: Bearer trk_dev_…`) to call the API.

The answer to a subscription contains its own signing secret; check signatures as shown above if the tool lets you.
`GET /v1/public/hooks` lists the key's subscriptions and `DELETE /v1/public/hooks/<id>` removes one. Every event has a
unique `id`: use it to skip duplicates.

If a tool can't receive webhooks, poll instead: ask for `GET /v1/public/orders?updated_since=<the last time you
asked>` (or contacts, or conversations) every few minutes, and skip any `id` you have already seen.

<a id="order-tracking"></a>

## Order tracking on your site

Each order in the API and in webhooks has a `tracking_token`. `GET https://api.trik.chat/v1/track/<tracking_token>`
answers with what the customer already knows: the order number, its status, where the parcel is, the items and the
total. Never the phone, the name or the address. Any site can read it, without a key, so you can show it on your own
order-tracking page.

## Limits and errors

Errors come as `application/problem+json` with a `code` that never changes:

| Status | Code | What to do |
|---|---|---|
| 401 | invalid-api-key | The key is missing, wrong, revoked or past its end date. |
| 403 | ip-not-allowed | The request came from an address outside the key's allow-list. |
| 403 | insufficient-scope | The key can't do this: add the scope (the answer names it). |
| 403 | pii-required | Filtering customers by phone needs the contacts.pii scope. |
| 403 | key-suspended | The member who made the key left the workspace: make a new key. |
| 404 | | The developer API (or the part of Trik you call, such as campaigns or reports) isn't on for this workspace, or the thing isn't in it. |
| 409 | window-closed, opted-out, quiet-hours, message-budget-reached, contact-blocked | Trik won't send this message: see Send a WhatsApp message. |
| 409 | sms-unavailable | Codes can't go by SMS yet: send this one on WhatsApp. |
| 422 | unknown-fields, invalid-phone, code-incorrect | The body is wrong: `errors` or `detail` says what. |
| 429 | rate-limited, monthly-quota-exceeded, otp-too-soon, otp-phone-limit | Too many requests: wait `Retry-After` seconds. |

Every answer has `X-RateLimit-Limit` and `X-RateLimit-Remaining`. Answers to a sandbox key carry `Trik-Sandbox: true`.

## Common problems

### Every request answers 404

The developer API isn't on for your workspace yet. Ask Trik support.

### A template answers "template-not-approved"

The template's name or language doesn't match an approved template. Names are lowercase with underscores
(`order_shipped`); the language is the one you chose in Meta (`ar`, `en`).

### The webhook was switched off

Your address failed for 3 days. Fix the server, switch the subscription back on and send the failed events again from
the delivery log.

## Related guides

- [The store API](./custom-store-api.md)
- [Message templates and the 24-hour window](./message-templates.md)
- [Campaigns and consent](./campaigns.md)
- [WhatsApp costs and budget](./costs-and-budget.md)
