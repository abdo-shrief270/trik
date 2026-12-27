---
title: Use your own Meta app
description: Connect a WhatsApp number through the Meta app your business owns, so Trik sends from it and receives your customers' replies.
order: 2.5
updated: 2026-12-24
---

# Use your own Meta app

## What it's for

Most shops don't need this: [Connect your WhatsApp number](./connect-whatsapp.md) is quicker. Use it when your business made
its own app on Meta for Developers, or wants to own that part. Your number stays on your app and your business account, and Meta
bills you directly.

- Trik turns this on shop by shop. If you don't see **Your own Meta app** or **Meta app** in **Settings** › **WhatsApp**, ask support.
- Only people who can manage numbers (owners, admins) can do it.
- You don't need Meta's App Review for your own number. Verifying your business with Meta is not needed to start, but until then you can
  write first to 250 customers in 24 hours. Customers who write to you are not counted.

## What you need

- A Meta business portfolio (business.facebook.com) and a phone number that is **not** on the WhatsApp or WhatsApp Business app.
- A web page with your privacy policy: Meta asks for its address before the app can go live.

## Step 1: Make the app and add your number

Skip this if you have them.

1. On developers.facebook.com choose **My Apps** › **Create App**, choose WhatsApp, and your business.
2. In the app, open **WhatsApp** › **API Setup** and add your phone number. Meta sends it a code by SMS or call.
3. Add a payment method at Meta, which bills messages to you: [Pay Meta for messages](./pay-meta.md).

Meta changes the words on these pages from time to time.

## Step 2: Copy five things

| In Trik | Where it is at Meta |
|---|---|
| **App ID** | Your app › **App settings** › **Basic** |
| **App secret** | The same page: press **Show** |
| **Phone number ID** | Your app › **WhatsApp** › **API Setup**, with your own number chosen (not the test number) |
| **WhatsApp Business Account ID** | The same page, under it |
| **Access token** | See below |

The token on the **API Setup** page ends within hours, so Trik refuses it. Make a permanent one:

1. Open Business settings (business.facebook.com/settings) › **Users** › **System users** and choose **Add**. The role Admin is the simplest.
2. Choose **Assign assets**: your app, and your WhatsApp account with full control.
3. Choose **Generate token**, your app, **Never** for the end, and tick `whatsapp_business_messaging` and
   `whatsapp_business_management`.
4. Copy the token at once: Meta shows it one time.

Treat the secret and the token like passwords. Paste them only in Trik's form: never in a chat, not with support either.

## Step 3: Paste them in Trik

1. Go to **Settings** › **WhatsApp**. Choose **Connect through your own Meta app (advanced)** under the connect card. Where you
   see **Connect a number** instead: choose it, then **Meta Cloud API (advanced)** in **Provider**, then **Next**.
2. Fill in the five fields and choose **Check and connect**. Trik asks Meta about each one. If something is wrong, it says which one and how
   to fix it, and nothing is saved.
3. If Trik asks for a **Six-digit PIN**, the number isn't registered yet: choose any six digits and keep them.

## Step 4: See the first message arrive

1. Trik sets the address messages are sent to. If Meta doesn't let it, Trik shows a **Callback URL** and a **Verify token**: in your app
   open **WhatsApp** › **Configuration**, press **Edit** next to **Webhook**, paste both, press **Verify and save**, then turn on `messages` under
   **Webhook fields**.
2. Make sure your app is **Live** (the switch at the top of the app's page). Meta holds back some messages in development mode.
3. Send a WhatsApp message to your number from your own phone. **Waiting for the first message** turns to **Messages arrive**.

## A number that sends but doesn't receive

If you connected a number with **Meta Cloud API (advanced)** before this was possible, it keeps sending, and Trik shows that it
**can't receive messages yet**. Choose **Add the details** and fill in the **App ID** and the **App secret**. The token you gave stays.

## Change something later

Open the number (or **Meta app** beside it), then **App details** › **Change details**. Fill in only what changed.

- **A new token:** paste it, then delete the old one at Meta.
- **A new app secret:** at Meta, reset it, then paste the new one in Trik straight away. Meta sends again what Trik refused in between.
- **The verify token is lost:** choose **New verify token**.
- **Move here from 360dialog or from Trik's app:** open the number and choose **Meta app**. It stays the same number, with its conversations. Moving from
  360dialog, take the number out of 360dialog first and add it to your own account at Meta.
- **Move back:** connect the same number with **Connect WhatsApp**. If it says the number has another PIN, turn off two-step verification in
  WhatsApp Manager first.
- **Stop:** **Disconnect**. Trik deletes the token, and the app's secret with its last number. Conversations stay. At Meta, delete the
  token of the system user too.

## What each status means

| Status | Meaning |
|---|---|
| **Can't receive yet** | The app's details are missing. It sends only |
| **Waiting for a message** | The details are right. No message has arrived yet |
| **Messages arrive** | A message signed by your app arrived |

## Common problems

### Still "Waiting for the first message"

Check in this order: the app is **Live**; `messages` is on under **Webhook fields**; the callback URL there is the one Trik shows; you
wrote to this number, not to Meta's test number. Meta's own **Test** button doesn't count: it names a made-up number.

### "The access token ends on …"

The token has an end date. Make one with **Never** and change it in Trik before that day, or sending stops.

### Another tool stopped getting this number's messages

One WhatsApp account sends its messages to one address per app, and that is Trik now. Give the other tool its own app.

### "Another Trik workspace gets this account's messages"

Meta sends an account's messages to one address per app. If two of your workspaces share one WhatsApp account, connect both numbers in
one workspace, or make a second Meta app for the other.

### "Too many tries"

Trik checks details with Meta 30 times an hour for a workspace. Wait, then try again.

## Related guides

- [Connect your WhatsApp number](./connect-whatsapp.md)
- [Message templates and the 24-hour window](./message-templates.md)
- [WhatsApp costs and budget](./costs-and-budget.md)
