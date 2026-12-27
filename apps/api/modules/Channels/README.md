# Channels

Where conversations come from, and the channels beyond WhatsApp. Click-to-chat (#139, #128, #129, #243): tracked chat
links and their QR codes, the website chat button, campaign click tracking, Click-to-WhatsApp ad referrals and order
attribution. More channels (WP26): Instagram messages (#81) and Facebook Messenger (#82) in the inbox, comments on
posts and ads (#274) with comment-to-message private replies (#254), and the website chat with its WhatsApp hand-off
(#275). SMS and email come later.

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
  the seller reads is what the customer sent). `EntryPoints` listens to `MessageReceived` (at the end of the drain's batch)
  and, when the text holds `ref: <code>` of a link of the same workspace and of the number the customer wrote to, or
  the message has Meta's `referral`
  (Click-to-WhatsApp ad: source type and id, URL, headline, ctwa_clid only; the URL only when it is an absolute
  `https:` link, `Domain\AdSourceUrl`, checked again when read so rows kept before the rule never return an http,
  `javascript:` or malformed link), queues `RecordEntry`, which writes one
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

`ChannelsMergeStep` moves clicks, touches and order attributions to the merged customer, and back on undo; so do the
Messenger, Instagram and website chat people linked or suggested to the customer and their WhatsApp hand-offs (WP26:
the people are never merged, only the customer they point at changes). Merging a Messenger, Instagram or website chat
conversation from the inbox (`POST /inbox/conversations/{id}/merge`) is 422: link its person instead.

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
| `GET /c/{code}`, `GET /r/{code}{token}`, `GET /w/{key}.js` (public, no `/v1`) | none; `throttle:channels-public` (`CHAT_LINKS_PER_MINUTE`, 1,200 per IP) and `customer-link` (60 codes a minute per IP that lead nowhere) |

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
| `CHAT_LINKS_PER_MINUTE` | 1200 | Public opens a minute per IP |
| `CHAT_LINKS_MAX` | 500 | Links per workspace (422 `chat-link-limit`) |

# More channels (WP26)

The owner chose the Meta Tech Provider path (ADR 0009's later step): Instagram and Messenger go through **Trik's own
Meta app** (`META_APP_ID`, `META_APP_SECRET`, the same app as the WhatsApp Cloud API), never a BSP.

## The channel dimension

- `inbox_conversations.channel`: `whatsapp`, `messenger`, `instagram` or `webchat`. WhatsApp keeps **one conversation
  per customer** (`contact_id`; its webhook drain and upsert are unchanged, and `BatchProcessingTest`'s query budgets
  hold). The others have **one conversation per person on an account** (`identity_id`), with `contact_id` null: those
  people have no phone, so they are not contacts (no campaigns, no automations, no orders) until someone links them.
- **Identities** (`channels_identities`): an Instagram-scoped id, a Page-scoped id (PSID) or a website visitor, on one
  account. `contact_id` is the customer a person on the team linked them to (`PUT /v1/channels/identities/{id}/contact`,
  `channels.identities.link`, audited); **never automatic**. A WhatsApp hand-off only fills `suggested_contact_id`.
  Linked, the conversation shows that customer (`contact`), and the customer panel, orders and order draft work on it;
  the conversations stay apart (each channel keeps its thread) and nothing is merged. Unlinking undoes it.
- **Messages** (`channels_messages`): both directions, with the same API shape as WhatsApp's in the inbox (`channel`,
  `account_id`, `number_id` and `contact_phone` null, `content` = text, attachments, story, reply_to). Every message of
  the inbox now says its `channel` (WhatsApp's say `whatsapp`). Not partitioned: these channels are far smaller than
  WhatsApp's log; partition like `whatsapp_messages` if they grow.
- The conversation is kept up to date by `Inbox\Application\RecordChannelActivity` (one set-based upsert per batch,
  inside the transaction that writes the messages, the same rules as WhatsApp's: opening, reopening, waking a snooze,
  unread counts, the response clock, real time and badges after commit). Not yet for these channels: Team's
  automatic assignment and auto messages, and automations (they send on WhatsApp).
- **Search** (the inbox's `q`): people are found by name or username (`Identities::search`, normalised like the
  customers' name search, at most 200, newest first) and through the customer they are linked to. Names and usernames go
  through `channels_search_identities(query, limit)` (#592 review), a narrow `SECURITY DEFINER` function (ids only,
  `search_path` pinned, the active workspace read from the session like `contacts_search_names`) on the GIN trigram
  index `channels_identities_search_idx` (the workspace, and the name and username in one normalised text joined by
  `chr(1)`, stripped from searches so a match never spans both; one index, because with one per column the planner took
  either for the workspace alone): under row-level security `like` can't use an index.

## Accounts (`channels_accounts`)

A Facebook Page (`messenger`, `external_id` = Page id), an Instagram professional account (`instagram`,
`external_id` = its id, `page_id` = the Page it sends through) or a website chat widget (`webchat`, `external_id` = its
public key). Page tokens are encrypted (`credentials`, `EncryptedColumns`); an unreadable token fails closed for that
account (409 `secret-unreadable`). One active account per external id on a shard (unique index); another workspace on
any shard is refused before anything is written (409 `account-connected-elsewhere`, through `channels_account_route`).

**Connecting** (Facebook Login for Business, the same state rules as WhatsApp's signup): `POST /channels/meta/connect`
(a 48-character state, only its SHA-256 kept, 60 minutes) → the web app opens Meta's login with `launch` → `POST
…/{session}/authorize {state, code}` (the user token, encrypted, and the granted Pages without tokens) → `POST
…/{session}/accounts {state, page_id, channels}`: the Page's token is read again, Trik's app is subscribed to the Page
(`subscribed_apps`: messages, postbacks, echoes, reads, deliveries, reactions, feed), the accounts are written
(a disconnected one comes back with its history). Wrong state 403 `connect-state-invalid`, another workspace's session
or one another member started 404 (a session is bound to the member who started it, like the store consents of #566), expired 410, Meta down 503 `meta-unavailable`. `DELETE /channels/accounts/{id}` keeps the history, deletes the
token and unsubscribes the app when no other account uses the Page. Audited.

## Meta webhook (`/webhooks/meta/messaging`)

GET: the handshake (`META_MESSAGING_VERIFY_TOKEN`). POST: `X-Hub-Signature-256` must be the HMAC-SHA256 of the raw body
with the app secret (401 otherwise, before anything is read; invalid deliveries are counted per IP and refused for a
minute after 60). `object: page` is Messenger, `object: instagram` Instagram. Each entry is routed by its id (the Page
or the Instagram account) through `channels_account_route(kind, external_id)` (a narrow `SECURITY DEFINER` function,
`search_path` pinned, ids only, active accounts only, asked on each shard), stored in its workspace
(`channels_meta_events`) and processed on the queue (`ProcessMetaEvent`, in that workspace). Unknown accounts are dropped;
a workspace whose channel flag is off gets `ignored`. `channels:prune-meta-events` deletes processed deliveries after
30 days.

`MetaInbound` (inside the workspace): people are created set-based and their names read once from Meta (best effort);
messages are inserted once each (`unique (account_id, provider_message_id)`: Meta redelivers, and the echo of a message
Trik sent finds its row; an echo that arrives before Meta's answer to the send is dropped when the answer comes); text, attachments (https URLs only), Instagram **story replies** (`story_reply`) and **story
mentions** (`story_mention`), shares, postbacks and reactions; read and delivery receipts move outbound statuses.
A delivery is written in one transaction: messages, conversations, comments, the note that it is `done`, **and the jobs it sets off** (a comment's rules, telling the teammate it belongs to:
`App\Support\Queue\StoredJobs`, the mechanism of WhatsApp's batches). So a worker killed at any moment leaves all of it or nothing, and what a killed one stored but didn't queue is queued by
`queue:resume-stored` within a minute, once. The delivery's own job is stored with it, too (a request that dies before the queue has it), and so is what a website chat message sets off. A listener of
`AssignedCustomersWrote` therefore runs inside that transaction: it only queues jobs and writes rows.

## Replying (the inbox)

`POST /v1/inbox/conversations/{id}/messages` on such a conversation takes `{type: text, text, tag?}` (2,000
characters, 1,000 on Instagram) and the same collision guard (`last_seen_message_id`, `force`).

- **Messenger and Instagram**: free-form within 24 hours of the person's last message; after that a person may answer
  with Meta's **human agent tag** (`tag: human_agent`) up to 7 days, only when `META_HUMAN_AGENT_TAG` is on (the app has
  the permission); otherwise 409 `window-closed` with `window`. The conversation's `window` shows `open`, `closes_at`
  and `human_agent_until`. Logged `queued`, sent by `SendChannelMessage` (in its workspace) **at most once**: the attempt
  is marked before Meta is asked, so a worker that died mid-call, or a request Meta took without answering (a read
  timeout: `meta-no-answer`), leaves `failed` / `send-outcome-unknown`; retryable refusals (rate limits, Meta down,
  a connection that never reached Meta) are tried again, others fail with Meta's reason (`token-invalid`,
  `recipient-unavailable`, `window-closed`).
  Replies to one person leave **in the order they were written** (`Turns`): the next one waits until this one is sent or has failed; one that can't be sent for 10 minutes while another
  waits is failed (`send-overtaken`). The sending is stored with the message (`App\Support\Queue\StoredJobs`): a process killed right after storing it, or a queue that is away, delays it by a minute at
  most. Nothing is sent later than 2 hours after it was written (`send-too-late`).
- **The website chat**: stored as `sent` and pushed to the visitor's channel (below).

## Meta client (`Application\Contracts\MetaMessagingClient`)

`exchangeCode`, `pages`, `subscribe`, `unsubscribe`, `profile`, `send`, `privateReply` (a `PrivateReplySent`: the message
id and the recipient's id when Meta names it), `publicReply`, `hideComment`.

| Implementation | When |
|---|---|
| `FakeMetaMessaging` | `META_MESSAGING_CLIENT=fake` (the default outside production), and **always for System Lab workspaces**; deterministic, records its calls; refused in production |
| `GraphMetaMessaging` | the Graph API (`META_GRAPH_URL`, `META_GRAPH_VERSION`), every call with `appsecret_proof`; errors mapped to stable codes. **Tested with HTTP fakes only: untested against the live API** until the app's permissions are approved |

## Comments (#274) and comment-to-message (#254)

`feed` changes of a Page (new comments) and `comments` changes of an Instagram account become `channels_comments`
(once each; the business's own comments are dropped). The queue: `GET /channels/comments?status=open|done|all&account_id=&post_id=&channel=`.

- `POST …/{id}/reply`: one public reply per comment (409 `comment-replied`). The row is claimed (`public_reply_at`) before
  Meta is asked, so two people (or a rule and a person) answering at once never both post; a refusal or the hourly
  limit gives the claim back. A claim still without a reply id after `CHANNELS_PUBLIC_REPLY_CLAIM_SECONDS` (120, at
  least 30, above the Graph client's 15 s timeout) can be claimed again (#592 review: an error that escaped after the
  claim, or a worker that died, left the comment unanswerable); the claim is one conditional update, so two people
  taking a stale claim over at once still get one 200 and one 409. A request whose claim got old before Meta was asked
  (a stalled worker) gives it back without posting (503 `meta-unavailable`), and a late failure gives back only its own
  claim: a takeover never posts next to a request still on its way.
  When Meta got the request but the outcome is unknown (a read timeout, a 5xx, a success without an id) the claim is
  not given back: it holds until it gets stale (503 `meta-no-answer`, `Retry-After`), so a retry never posts a second
  reply (review follow-up 2026-12-22). Only an answer that proves nothing was posted gives it back at once.
- `POST …/{id}/private-reply`: **one private message per comment** (Meta's rule), within 7 days of the comment (409
  `private-reply-window-closed`). The comment row is claimed under a lock before Meta is asked, so two people (or a rule
  and a person) never both send one (409 `private-reply-sent`); a refusal gives the claim back. The person's answer
  arrives as a normal Messenger or Instagram conversation.
- `POST …/{id}/hide`, `PATCH …/{id} {status}`.
- **Rules** (`channels_comment_rules`, up to 50, `channels.comments.rules`: marketers, owners, admins; audited): an
  account (or all), posts (or all), keywords (whole words or phrases, Arabic letter forms, diacritics, tatweel, case and
  Eastern digits folded; none = every comment), a private message and/or public replies (one chosen per comment). On a
  new comment `AnswerComment` (queued, in the workspace, once: `rule_outcome` is set first) runs the first active rule by
  position. Never a reply inside a thread; at most one automatic private message per person and post in
  `CHANNELS_AUTO_REPLY_AUTHOR_HOURS` (24). A commenter the team linked to a customer (the person with the same id on
  that account, linked in the inbox) gets no automatic answer, private or public, when that customer is blocked
  (`rule_outcome: blocked`) or opted out of messages (ContactConsents' utility rule: `opted-out`); the comment stays
  open for a person. Commenters nobody linked are answered as before (Meta gives no phone to check).
- **Facebook commenters** (#592 review): a Page's `feed` names a commenter by an id that is not their Messenger
  (Page-scoped) id, so matching by id alone worked only on Instagram (one Instagram-scoped id for both). Meta's answer to
  a private reply names its recipient (`recipient_id`, the Page-scoped id): `Identities::rememberCommenter` keeps it in
  `channels_commenter_links` (account, commenter id, Page-scoped id, the comment; ids only; RLS), and
  `Identities::linkedContactsOfCommenter` looks up both ids, so the commenter's later comments find the Messenger person
  the team linked. No link yet (the first comment, or Meta named nobody): the comment is answered as any stranger's, as
  before. The rows go with the account, and with the person on a customer's erasure.
- **Limits**: `CHANNELS_PRIVATE_REPLIES_PER_HOUR` (200) and `CHANNELS_PUBLIC_REPLIES_PER_HOUR` (60) per account, for
  people and rules alike (429 `reply-rate-limited`); a comment over a limit stays open for a person. Meta's own limits
  are higher and change: check them before raising these.

**The post a comment is on (W16).** `channels_posts` keeps what Meta's webhooks say about the business's own posts: a Page's
`feed` names its new and edited posts (caption, picture; a visitor's post on the Page is skipped) and a comment names its
post's permalink. Meta is never asked for more, so posts from before the account was connected and Instagram's (its webhooks
give the media's id only) show null; Meta's picture addresses expire. Each comment's `post` also has its `comments` and
`open` totals, and the list's `meta.open` counts every open comment.

## Website chat (#275)

**A15 (the widget's screen):** the session answers `shop` (the workspace's name, and the widget's `logo_url`: an https picture
the seller sets); messages carry `agent` (the first name of who answered, never more: `Domain\FirstName`); `meta.seen_up_to`
is the visitor's newest message the team has seen (from the conversation's unread count), pushed as `messages.seen` on the
visitor's channel when someone opens the conversation.

Widgets (`POST /v1/channels/web-widgets`, `PATCH …/{id}`; `channels.accounts.manage`, flag `webchat`; up to
`WEBCHAT_MAX_WIDGETS`, 10): a name, **allowed origins** (`https://host[:port]`, http only for localhost; matched exactly
against the browser's `Origin`), an optional chat link for the WhatsApp hand-off, a greeting (ar, en), on/off.

The public API (outside `/v1`; no session, no cookies; `throttle:webchat-public`, 1,200 a minute per IP first):

| Route | |
|---|---|
| `OPTIONS /webchat/{key}/{session\|messages\|handoff}` | CORS preflight: `Access-Control-Allow-Origin` = the request's origin only when the widget allows it (no credentials) |
| `POST /webchat/{key}/session {visitor_token?}` | a fresh visitor token (30 days), the greeting, `whatsapp` (a hand-off is offered) and `realtime` ({token, channel}, null when Centrifugo isn't configured) |
| `GET /webchat/{key}/messages?after={id}` | the visitor's messages, oldest first (50), `from: visitor|business`, no team ids |
| `POST /webchat/{key}/messages {text, name?, website}` | a message (2,000 characters, at most 3 links); `website` is a honeypot: filled, the message is accepted and dropped |
| `POST /webchat/{key}/handoff {language?}` | `{url}`: wa.me to the chat link's number with `ref: <one-off code>`; 409 `handoff-unavailable` without a working chat link |

The visitor's token travels in `X-Visitor-Token`: `wv1.<widget|visitor|expiry>.<HMAC-SHA256>` with a key derived from
APP_KEY (a key rotation starts visitors afresh). Nothing is written until the first message (identity, conversation and
message in one transaction). An unknown key, a widget that is off, the flag off or a suspended workspace all answer 404
`webchat-not-found`; another site 403 `origin-not-allowed` without CORS headers; a bad token 401
`visitor-token-invalid`. Limits: `WEBCHAT_MESSAGES_PER_MINUTE` (12) per visitor, `WEBCHAT_IP_MESSAGES_PER_MINUTE` (30)
per IP, `WEBCHAT_WIDGET_MESSAGES_PER_MINUTE` (600) per widget, `WEBCHAT_NEW_VISITORS_PER_HOUR` (20) per IP,
`WEBCHAT_SESSIONS_PER_MINUTE` (300) per IP, 5 hand-offs an hour per visitor.

**Real time**: a team reply is published (after commit) on `webchat:{visitor}` (`message.created` with the visitor's
shape). The visitor's connection token names only that channel (Centrifugo namespace `webchat`). The widget's page must
be an allowed origin of Centrifugo (`client.allowed_origins`) or be served from a Trik origin; otherwise it polls.
There is no embeddable script yet (the web task builds it on this API).

**Continue on WhatsApp**: the customer sends the prefilled text with `ref: <code>` from their WhatsApp. `EntryPoints`
sees a ref that is no chat link's, and `Handoffs::claim` (once, before `WEBCHAT_HANDOFF_HOURS`, 72, and only on the chat
link's own number) records the WhatsApp customer on the hand-off, suggests them on the visitor's identity (unless
someone linked it already) and records the entry as that chat link's touch, so the usual attribution counts it.

## HTTP (WP26, `/v1`, signed in, `X-Workspace-Id`)

| Route | Permission |
|---|---|
| `GET /channels/accounts?kind=`, `DELETE /channels/accounts/{id}` | `channels.accounts.view` / `channels.accounts.manage` |
| `POST /channels/meta/connect`, `…/{session}/authorize`, `…/{session}/accounts` | `channels.accounts.manage` (404 when `instagram` and `messenger` are both off) |
| `POST /channels/web-widgets`, `PATCH /channels/web-widgets/{id}` | `channels.accounts.manage`, flag `webchat` |
| `GET /channels/identities/{id}` | `inbox.conversations.view` |
| `PUT`, `DELETE /channels/identities/{id}/contact` | `channels.identities.link` |
| `GET /channels/comments`, `GET /channels/comments/{id}`, `GET /channels/comment-rules` | `channels.comments.view` |
| `PATCH /channels/comments/{id}`, `POST …/reply`, `…/private-reply` (Idempotency-Key), `…/hide` | `channels.comments.reply` |
| `POST /channels/comment-rules`, `PATCH`, `DELETE /channels/comment-rules/{id}` | `channels.comments.rules` |

Roles: agents get `channels.comments.view`, `channels.comments.reply`, `channels.identities.link`; supervisors also
`channels.accounts.view`; marketers `channels.accounts.view` and the comments permissions with the rules; read-only the
two `.view`; owners and admins everything.

## Settings (WP26, `config/channels.php`)

| Env | Default | Meaning |
|---|---|---|
| `META_MESSAGING_CLIENT` | `graph` in production, `fake` elsewhere | `fake` is refused in production |
| `META_MESSAGING_VERIFY_TOKEN` | empty | The webhook handshake (empty: refused) |
| `META_LOGIN_CONFIG_ID`, `META_LOGIN_REDIRECT_URI` | empty | Facebook Login for Business |
| `META_HUMAN_AGENT_TAG` | false | People may answer up to 7 days (needs Meta's approval) |
| `CHANNELS_PRIVATE_REPLIES_PER_HOUR`, `CHANNELS_PUBLIC_REPLIES_PER_HOUR`, `CHANNELS_AUTO_REPLY_AUTHOR_HOURS` | 200, 60, 24 | Comment replies |
| `CHANNELS_PUBLIC_REPLY_CLAIM_SECONDS` | 120 | A public reply's claim with no reply id is taken over after this long (at least 30) |
| `WEBCHAT_*` | see the file | Widgets, visitor tokens, limits, hand-off codes |

## Privacy requests (#293)

`ChannelsPersonalData` (registered with the other sources): only the people the team linked to the subject's customer
are exported with their messages (a person a hand-off merely suggested may be someone else: never exported, #586); a customer's own erasure (`erase`) deletes the linked people with
their messages, conversations and hand-offs, and forgets the suggestions. A store's request leaves them. Comments are not
reached (Meta gives no phone to match).

The erasure deletes the people's Facebook commenter links in one statement per batch of 500 customers (review
follow-up 2026-12-22). Attribution, conversation and order sources, link and click-to-chat stats name the workspace in their raw
SQL (not row-level security alone); link stats carry the attribution window (`attribution_days`).

## Not yet (WP26)

- The script a shop pastes to show the website chat. The chat's page exists (`/widget/<key>` in the seller app), but the edge
  sends `X-Frame-Options: DENY` for the whole app, so no site can frame it yet.
- A screen to link an Instagram, Messenger or website chat person to a customer (`/channels/identities`); the mobile app.
- Sending media, quick replies or templates on Messenger and Instagram (text only); Instagram's ice breakers and
  persistent menus.
- Team's automatic assignment, auto messages and automations on these channels.
- The AI assistant and agent on these channels (their endpoints answer 422 `ai-channel-unsupported`).
- Instagram mentions in posts and comments on Instagram Live.
- Merging a linked person's conversation into the customer's (by design: linking never merges).

