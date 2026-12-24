# A seller's own Meta app (WhatsApp Cloud API)

A seller can run their WhatsApp number on a Meta app their own business owns, and use it in Trik: they give Trik the app's id and
secret and a system user's token. Trik's own Meta app (Tech Provider, #336) and 360dialog are not involved.

What Meta says was read on 2026-12-24 in Meta's public pages. No call was made to Meta: **the flow has not been tried against the
real Graph API** (see "Not confirmed" and "Before turning it on"). The seller's guide is `docs/guides/{en,ar}/own-meta-app.md`; how
it is built is in the [WhatsApp README](../../apps/api/modules/WhatsApp/README.md#a-sellers-own-meta-app).

## What was broken

Until v1.8.0, Settings › WhatsApp › "Meta Cloud API (advanced)" took a phone number id, an account id and a token. Sending worked.
Receiving did not: Meta signs a delivery with the secret of the app it comes from, and Trik checked every delivery against its own
app's secret and answered 401. The handshake of the address Trik told the seller to paste also failed, because it only knew Trik's
own verify token. No reply, button tap or delivery receipt ever arrived. The first test in `OwnMetaAppTest` shows it.

## What Meta says

| Question | Answer | Source |
|---|---|---|
| Handshake | `GET` with `hub.mode=subscribe`, `hub.verify_token`, `hub.challenge`; answer 200 with the challenge when the token is the one you chose. Asked again when the address or the token changes | [Create a webhook endpoint](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/create-webhook-endpoint) |
| Signature | `X-Hub-Signature-256: sha256=…`, an HMAC-SHA256 of the raw body "using … your app secret as the secret key" | same page |
| Retries | "with decreasing frequency until the request succeeds, for up to 7 days"; a payload is at most 3 MB. So a delivery refused while a secret is being replaced comes back | [Webhooks overview](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/overview) |
| An address per business account | `POST /{waba}/subscribed_apps` with `override_callback_uri` (at most 200 characters) and `verify_token`. The app must be subscribed to the account first. The same call without a body removes it. A number's own address comes first, then the account's, then the app's | [Webhook overrides](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/override) |
| What the account's address gets | `messages` (replies, taps, receipts) and a few more. `message_template_status_update`, `account_update`, `phone_number_quality_update` and the like **always go to the app's own address** | same page |
| The app's own address and fields | In the app's dashboard: WhatsApp › Configuration. By API, Meta's pages disagree: the webhook page says `POST /{app}/subscriptions` with an app token and `whatsapp_business_account` works; the reference of that call says WhatsApp is not supported there | [Create a webhook endpoint](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/create-webhook-endpoint), [App subscriptions](https://developers.facebook.com/docs/graph-api/reference/app/subscriptions/) |
| The token | A system user's token, made in Business settings, with `whatsapp_business_messaging` and `whatsapp_business_management` (Meta's page also ticks `business_management`; Trik doesn't need it). An employee system user must be given the account | [Access tokens](https://developers.facebook.com/documentation/business-messaging/whatsapp/access-tokens), [Permissions](https://developers.facebook.com/documentation/business-messaging/whatsapp/permissions) |
| App secret proof | `appsecret_proof` = HMAC-SHA256 of the token with the app secret; an app can require it on every call. Trik always sends it for these numbers | [Secure requests](https://developers.facebook.com/docs/graph-api/guides/secure-requests) |
| Checking a token | `GET /debug_token` with the app's token (`{app-id}\|{app-secret}`): `app_id`, `is_valid`, `expires_at`, `scopes` | [debug_token](https://developers.facebook.com/docs/graph-api/reference/debug_token), [App tokens](https://developers.facebook.com/docs/facebook-login/guides/access-tokens) |
| Registering the number | `POST /{phone}/register` with a six-digit PIN, only by API, not in WhatsApp Manager; 10 tries in 72 hours | [Registration](https://developers.facebook.com/documentation/business-messaging/whatsapp/business-phone-numbers/registration) |
| App Review | "if you are using the API for yourself as a Direct Developer, you do not need Advanced access or app review" | [App Review for WhatsApp](https://developers.facebook.com/documentation/business-messaging/whatsapp/solution-providers/app-review) |
| Development or Live | "Make sure your app is in Live mode; some webhooks will not be sent if your app is in Dev mode." Going Live needs a public privacy policy address | [Webhooks overview](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/overview), [Platform Terms](https://developers.facebook.com/terms/) |
| Without business verification | A new business portfolio may start conversations with 250 customers in 24 hours, all its numbers together, and register 2 numbers. Verifying the business, or 2,000 delivered messages in 30 days, raises it to 2,000 and to 20 numbers | [Messaging limits](https://developers.facebook.com/documentation/business-messaging/whatsapp/messaging-limits), [Phone numbers](https://developers.facebook.com/documentation/business-messaging/whatsapp/business-phone-numbers/phone-numbers) |
| A number in the WhatsApp Business app | Can't be registered until its account is deleted there. Keeping the app and the API together goes through a Tech Provider's signup, which this is not | [Phone numbers](https://developers.facebook.com/documentation/business-messaging/whatsapp/business-phone-numbers/phone-numbers), [Business app users](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-business-app-users) |

## May a seller give these to Trik?

What is written, in the [Platform Terms](https://developers.facebook.com/terms/) (last updated 2026-02-03):

- 6.a.iv: "You must protect and not transfer, share, or solicit Meta user IDs, access tokens, or app secrets", "but you may share with
  a Service Provider who helps you build, run, or operate your App."
- 5.a.i: a Service Provider may be used only when it "first agrees in writing" to the terms listed there; 5.a.iv: the business shows
  Meta those agreements when asked.

The [WhatsApp Business Platform Terms](https://www.facebook.com/legal/Meta-Terms-for-WhatsApp-Business-Platform) (read in a translation, so not
quoted) let a company share platform data with a Solution Provider acting for it, and keep the company responsible for what is done
on its account.

Our reading, not Meta's words: the seller may share them with Trik as their Service Provider if Trik's terms contain the written
commitments of section 5.a. Whether a company that does this for many sellers must itself be a Meta Tech Provider is **not
answered** by these pages: partners are described as businesses that provide WhatsApp messaging to other businesses, which
is what Trik is. Trik is on the way to being one (#336). This is a question for a lawyer or Meta, before offering it widely.

## What Trik does with that

- One address per Meta app and workspace (`/webhooks/whatsapp/meta_app/{id}`), shared by the workspace's numbers on that app: an app has one
  address, one secret and one verify token, and an address per number would die with the first number that is disconnected.
- It sets the address in both places it can: the app's own (with the fields) and the account's override. If the app already
  sends to another tool, that address is left alone and only this account's messages are turned to Trik. If either is refused,
  the seller gets the address and the verify token to paste.
- Two Trik workspaces can use one Meta app for different accounts (the app's own address stays the first one's). They can't share one
  account through one app: Meta keeps one address for that pair, so the first workspace would silently stop receiving. The second is
  refused (`own-app-account-elsewhere`) after Meta has agreed that the app and the account are theirs. A number's own address (Meta's
  override per phone number) would lift this; build it if a seller asks.
- Bad calls count per address and caller together: Meta calls from the same few IPs for every seller, so an app that keeps calling after it
  was disconnected must not hold up the others. An unknown address answers 401, as a wrong signature does.
- A signature proves which app sent a delivery, not whose number it names: only the workspace's own numbers on that app are taken
  from it, everything else in it is dropped.

## Not confirmed

- Whether the API call that sets the app's own address works for WhatsApp (Meta's pages disagree). If not, the seller does that step by hand.
- Whether Meta calls an override address's handshake when it is set. Trik answers it either way.
- Which secret signs a delivery to an override address: the pages only speak of "your app secret". Trik expects the app's.
- That a second override of the same app and account replaces the first: Meta's page describes setting and removing one address, and doesn't
  say it. Trik assumes it does, and refuses the second workspace.
- `platform_type` on a phone number: not in the current reference. If Meta stops answering it, Trik skips the "is it registered" check.
- Which webhooks exactly are held back in Development mode, and the full list of what going Live asks for.
- That a system user's token never ends: the page says "long-lived". Trik reads the real end date and warns before it.
- Payment: the pages read don't say what an unverified business without a payment method can send.

## Before turning it on

`own_meta_app` is off in production. With one real test app and number (an owner step, outside this work): connect it, watch which of
the two automatic steps Meta accepts, send a reply and a button tap, replace the secret, disconnect. Then HQ › Features.

## Instagram and Messenger: the same question

Not built. Their messages come through Trik's own app today (`modules/Channels`), with the same limit: one address, one secret, one
verify token, and every page or account is found by its id. A seller's own app would need: the app's id and secret per
connection and an address of its own (the same table shape as `whatsapp_meta_apps`), the signature check and the routing limited to that
app's pages, `subscribed_apps` on the page with the seller's page token, the token's exchange and renewal with the
seller's app instead of Trik's (Instagram's own login tokens end after 60 days, so renewal must use that app), and the person ids: Meta gives
the same customer a different id per app, so conversations started through Trik's app would not continue. There is no account-level override
as for WhatsApp, so an app already used elsewhere could not be shared. Roughly the size of this work again; worth it only if a seller asks.
