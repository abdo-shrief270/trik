# StorePages

Trik's pages inside a store itself: the API behind the WordPress plugin (`integrations/woocommerce`) and the Shopify app. It shows the
shop's day, the few settings that matter and where each order stands, and gives the shop's thank-you page its "Confirm on WhatsApp"
link. The work itself stays in Trik.

**Feature flag:** `store_pages` (`FEATURE_STORE_PAGES`, `none` in production, needs `commerce`), on top of `orders` and the store's connector flag. No
tables of its own: everything is read through the other modules' Application classes, with one definition of every number.

## Who calls: a store, never a member

`Http\Middleware\AuthenticateStore` asks the tagged `App\Support\Commerce\StoreCallerResolver`s, on every request; the first that
recognises the credential's shape verifies it and answers a `StoreCaller` {workspace, store, channel, actor, scopes, onlyOrder?}.

| Way in | Resolver | Scopes |
|---|---|---|
| Store API key `trk_live_…` (the WooCommerce plugin) | `Commerce\Application\StorePages\StoreKeyCaller` | the key's `pages:read`, `pages:write`; `pages:read` includes `shopper:link` |
| Shopify's session token (`apps/shopify`: the pages in the admin, the box on an order, the thank-you page) | `Commerce\Application\StorePages\ShopifyCaller` | staff: `pages:read`, `pages:write`; a shopper's checkout token: **only** `shopper:link` |

A resolver checks everything itself (signature, audience, expiry, that the store is connected now) and returns null for anything
wrong. The middleware then does what is the same for all: wrong credentials per address (429 after 30 a minute), the flags (404 before
anything about the store is said), a suspended workspace (423), that the store is still active, the scope (403), the limits, the
tenant context, and `Cache-Control: no-store`.

**Only its own orders.** A workspace can have several stores. Every query takes the store's `Orders\Application\OrderScope`
(the ids this store sent, `commerce_order_versions`), inside row-level security. Another store's order, another workspace's
and an id nobody has all answer the same `found: false` or 404.

## HTTP API

| Method | Path | Scope | |
|---|---|---|---|
| GET | `/v1/store-pages/summary` | `pages:read` | Today in the shop's time zone, up to 5 orders that need a call, the connection, the set-up steps, carts left behind (7 days). The numbers are kept 10 seconds; the connection and the switches are read every time |
| GET, PUT | `/v1/store-pages/settings` | `pages:read`, `pages:write` | The fields of the drawing, nothing else. Saved by `Confirmation\Application\SettingsWriter`, the same as the app's page. `expected_revision` is required: 409 `settings-changed` with `current` |
| POST | `/v1/store-pages/orders/lookup` | `pages:read` | Up to 50 ids: state and words, who and when, reason, risk, address, chat link. A fixed number of queries. No phone, no address text |
| POST | `/v1/store-pages/orders/{external_id}/send-again` | `pages:write` | `ConfirmationEngine::remindNow`, the board's reminder. `Idempotency-Key`; 3 an hour per order, 120 per store |
| POST | `/v1/store-pages/test-message` | `pages:write` | `WhatsApp\Application\SendTestMessage`. `Idempotency-Key`; 5 an hour per store |
| DELETE | `/v1/store-pages/connection` | any store key, also where the pages are off; a store key only | The plugin was disconnected or deleted in WordPress (`Commerce\Application\WooCommerce\PluginConnect`). Any other credential: 403 `store-key-only` |
| GET | `/v1/store-pages/shopper/confirm-link` | `shopper:link` | See below |

`needs_call_after` is the whole time from the message to the call (reminders included), as shops say it and as the drawing shows;
Settings › Confirmation counts its last part from the last message. A new template or language is looked up with WhatsApp
before the settings are locked, and must be approved with its three buttons in that language. The words (`Application\Words`) come in both languages from
here, so WordPress and Shopify say the same.

Limits: `config/store_pages.php` (240 requests a minute per store, 300 per address). Shoppers' links have counts of their own, 600 per store
and per address: the shop's own server asks for all of them, and a busy hour there never shuts its team's page. A limit holds
when many requests come at the same moment (the count itself decides).

## The thank-you page's link

`Confirmation\Application\ShopperCodes` makes `https://wa.me/<the shop's number>?text=أكّد طلبي #1041 … ref: <code>`, the code tied to
(store, order id) in `confirmation_order_codes`. Asking never reads the order, so the answer can't tell whether one exists.
When the message arrives it is a yes only if the code is ours, unused and in time (2 hours), the words are exactly the ones Trik wrote
(a shopper who changed them said something else: a person reads it), and it came to the link's number **from the order's own phone**.
Then it is the same as tapping Confirm: a hold, a duplicate the seller holds, the address, the risk line and the deposit still apply, and an
order the plan's limit or the block list left to a person stays with one ("needs a call"). It is never read as the address or the change
another order of theirs waits for. Where `store_pages` is off no message is looked at. The order may arrive after
the message: `HandleOrderCode` tries again for about 25 minutes.

## Security

- **Who inside the store can press what:** whoever the store lets in. The WordPress plugin asks for `manage_woocommerce`; Trik sees the
  store, not the person (Shopify adds its own user id). They can read the day's numbers and names of up to 5 customers, change the settings
  above, send an order's confirmation again and send themselves a test. Connecting or disconnecting WhatsApp, billing, the team, exports
  and conversations stay in Trik, behind Trik's own sign-in.
- **A stolen key can** do just that for one store until it is revoked, within the limits: at most 120 confirmations an hour, each only to
  an order's own customer, and 5 test messages an hour to any phone (the text is fixed). It can't read phones, addresses, chats or
  another store. It can turn confirmations off: that is in the audit log, and the summary shows it.
- **Who can make such a key:** a member with `commerce.stores.manage` who may do the same in the app (`pages:read`: orders and the
  confirmation settings to look at; `pages:write`: confirm orders, manage the confirmation settings and WhatsApp numbers), also to replace one
  (`Commerce\Application\StorePages\PagePermissions`). The WordPress plugin's one button asks the same of the member who approves, and again when the code is swapped.
- **Revoking:** Settings › Stores › the store › API keys, disconnecting the store, or Disconnect in WordPress (all at once: every request looks the key up).
- **In the workspace's audit log** (no phone, no key): `commerce.page_settings_changed` (which fields), `commerce.page_sent_again`,
  `commerce.page_test_sent`, each with the store, the channel and the actor (the key's prefix, or the platform's user id).
