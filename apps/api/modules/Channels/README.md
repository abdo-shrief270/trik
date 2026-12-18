# Channels

Where conversations come from, and (later) channels beyond WhatsApp. Today: click-to-chat (#139, #128, #129, #243):
tracked chat links and their QR codes, the website chat button, campaign click tracking, Click-to-WhatsApp ad
referrals and order attribution. Instagram, Messenger, SMS and email come later, behind one channel interface.

**Phase:** Launch → Scale  ·  **Table prefix:** `channels_`  ·  **Permissions:** `channels.links.view`,
`channels.links.manage` (owner, admin, marketer manage; supervisor and read-only view)

## How it works

- **Chat link** (`channels_chat_links`): a name, a WhatsApp number of the workspace, a prefilled message (ar/en), a
  source (instagram, facebook, tiktok, website, google, print, other) and UTM tags, optionally a campaign. Its public
  URL is `<CHAT_LINKS_URL>/c/{code}` (10 lowercase Crockford base32 characters, 50 random bits). Opening it records a
  click and redirects (302, `no-store`, `no-referrer`) to `https://wa.me/<the number's digits>?text=<message>\n\nref: <code>`.
  The target is always wa.me and always the link's own number: nothing in the request can change it. `?v=q` marks a
  QR scan, `?v=b` the website button; `?l=en` (or the browser's Accept-Language) picks English.
- **The reference** stays in the customer's message (they see and send it; we don't strip it from the inbox, so what
  the seller reads is what the customer sent). `EntryPoints` listens to `MessageReceived` (after the drain commits)
  and, when the text holds `ref: <code>` of a link of the same workspace and of the number the customer wrote to, or
  the message has Meta's `referral`
  (Click-to-WhatsApp ad: source type and id, URL, headline, ctwa_clid only), queues `RecordEntry`, which writes one
  touch per message (`channels_touches`, unique per message id: redeliveries count once). A link wins over an ad on
  the same message.
- **Clicks** (`channels_clicks`): bots, link previews (WhatsApp, Facebook, Telegram…), HEAD and prefetch requests are
  redirected but not counted. No IP is stored: `visitor` is the first 32 hex of HMAC(app key, day | IP | user agent),
  so a visitor is counted once a day and can't be traced back. No cookie is set.
- **Website button** (`channels_website_buttons`, one per workspace): `GET /w/{key}.js` (16-character key) returns a
  small script that draws the button with DOM and CSSOM only (no `innerHTML`, no inline style attributes, no cookies,
  no storage, no other request), opening the chosen chat link with `?v=b`. Served with `Cross-Origin-Resource-Policy:
  cross-origin` and cached 5 minutes; an unknown or disabled key answers a 404 script comment.
- **Campaign links** (`channels_tracked_links`, up to 3 per campaign): a campaign's `tracked_links` put a marker in its
  template components (`TrackedLinks::apply`); `DrainBroadcast` replaces it per recipient through the
  `App\Support\Messaging\PersonalLinks` contract (bound here to `PersonalCampaignLinks`). The personal part is 22
  characters: AES-128 of the recipient's phone and a check, under a per-link secret, so nothing is stored per
  recipient. A click on `/r/{code}{token}` decrypts it, finds the contact and stores the contact id (never the phone),
  writes a `campaign_click` touch, and redirects to the stored https URL. A draft's links lead nowhere (404 page) until
  the campaign starts, so the short domain is never a redirect to any URL before the messages go out. A button link needs a template URL button
  `<CHAT_LINKS_URL>/r/{{1}}`; a body link a `{{n}}` variable of the template.
- **Attribution** (`channels_attributions`, one row per order): on `OrderChanged` (created) `AttributeOrder` takes the
  newest touch of the order's customer within `ANALYTICS_ATTRIBUTION_DAYS` (7) before the order: a chat link
  conversation, an ad, a campaign click, or a campaign message (`ContactBroadcasts::lastSentTo`, the same rule as the
  campaign results of #560: sent, delivered or read, at `coalesce(sent_at, created_at)`). Last touch, exclusive.
  Delivered revenue is read when asked (`Orders\Application\OrderOutcomes`), so a later delivery counts.

## Customer merges (#273)

`ChannelsMergeStep` moves clicks, touches and order attributions to the merged customer, and back on undo.

## Public API (Application layer)

| Class | Purpose |
|---|---|
| `ClickToChatResults` | For analytics (#560): `forLinks(ids)` and `forCampaigns(ids)` → clicks, unique clickers, conversations, orders, delivered orders, delivered revenue (integer piastres) and currency; `clicks()` the cursor list of a campaign's clicks |
| `ConversationSources` | Where a conversation (or contact) came from: the latest chat link or ad touch |
| `TrackedLinks` | A campaign's tracked links: validate against the approved template, replace, present, apply the marker |
| `ChatLinks`, `WebsiteButtons` | Create, change and delete links; read and save the button (audited) |
| `PublicLinks` | The public redirects and the button config, routed before a workspace is known |

## HTTP

| Route | Permission |
|---|---|
| `GET/POST /v1/chat-links`, `GET/PATCH/DELETE /v1/chat-links/{link}` | `channels.links.view` / `channels.links.manage` |
| `GET/PUT /v1/website-button` | `channels.links.view` / `channels.links.manage` |
| `GET /v1/inbox/conversations/{conversation}/source` | `inbox.conversations.view` (feature `inbox`) |
| `GET /v1/campaigns/{campaign}/clicks` (Campaigns module) | `campaigns.campaigns.view` |
| `GET /c/{code}`, `GET /r/{code}{token}`, `GET /w/{key}.js` (public, no `/v1`) | none; `throttle:channels-public` (`CHAT_LINKS_PER_MINUTE`, 60 per IP) |

The public routes find the workspace through `channels_link_route(kind, code)`, a `SECURITY DEFINER` function that
returns ids only, asked on each shard (`ShardRouter`). An unknown code, a link that is off, a disconnected number or a
suspended workspace all answer the same bilingual HTML 404 page (`NotFoundPage`, strict CSP, `noindex`): nothing tells
a code that exists from one that doesn't.

## Events

| Emits | Listens to |
|---|---|
| (none) | `WhatsApp\MessageReceived` (refs and ad referrals), `Orders\OrderChanged` (created: attribution) |

## Settings (`config/channels.php`)

| Env | Default | Meaning |
|---|---|---|
| `CHAT_LINKS_URL` | `APP_URL` | Base of the public links. Changing it breaks printed QR codes and approved campaign templates |
| `ANALYTICS_ATTRIBUTION_DAYS` | 7 | Attribution window (shared with Analytics) |
| `CHAT_LINKS_PER_MINUTE` | 60 | Public opens a minute per IP |
| `CHAT_LINKS_MAX` | 500 | Links per workspace (422 `chat-link-limit`) |
