---
title: Pay Meta for messages
description: Add a payment method at Meta, know which WhatsApp messages are free and which cost money, and what stops without one.
order: 2.7
updated: 2026-12-27
---

# Pay Meta for messages

## What it's for

WhatsApp belongs to Meta, and Meta charges for some of the messages your business sends. You pay Meta directly, with a card you add on
Meta's own pages. Your Trik plan covers Trik only: Trik never sees your card, and adds nothing to Meta's price.

Do it once, right after you [connect your number](./connect-whatsapp.md). Without it, order confirmations don't go out.

- This guide is for a number connected through Meta, or with [your own Meta app](./own-meta-app.md).
- **Your number is connected through 360dialog?** Then Meta's fees come through 360dialog, not from a card at Meta. See
  [360dialog's page on prices](https://docs.360dialog.com/docs/get-started/pricing).

What this guide says about Meta is what Meta's own pages said on 27 December 2026. They are listed at the end: when they differ, they are
right.

<a id="add-card"></a>

## Add a payment method

Have ready:

- a Visa or Mastercard. Meta doesn't take American Express or digital payments such as PayPal, and takes cards only from businesses in
  [the countries on its list](https://www.facebook.com/business/help/419761233006366). Egypt, Saudi Arabia, the UAE and Kuwait are on it;
- the right to manage payments for the account your number is on. Its owner has it; anybody else asks the owner;
- your tax details: Meta may ask for them.

Then:

1. Open **Settings** in Meta Business Suite (business.facebook.com).
2. Choose **Billing and payments**, then **Messaging accounts**. A messaging account is the account at Meta that
   your number's messages are charged to.
3. Beside the account your number is on, choose **Add payment method**. If you see **View details** instead, it already has one.
4. Follow Meta's steps, then choose **Next**.
5. Write your card's details and choose **Save**.
6. Write your business's details and choose **Save**.

The card then shows in the same settings. Your bank may send you a code on the way: keep your phone near.

Meta changes the words and places on its pages from time to time.

<a id="free-and-paid"></a>

## What is free, and what costs money

Meta charges for each message that is **delivered**, never for one that didn't arrive. The price depends on the kind of message and the
country of the customer's number.

| Message | What Meta charges |
|---|---|
| What a customer sends you | Nothing |
| Your replies within 24 hours of the customer's last message, without a template | The first 1,000 a month are free on each number. After them, each one has a price (since 1 October 2026). What you don't use doesn't move to the next month |
| **Utility** templates: an order confirmation, a shipping update | Each one, also when the customer wrote within the last 24 hours (since 1 October 2026) |
| **Authentication** templates: login codes | Each one |
| **Marketing** templates: offers and campaigns | Each one |
| Everything you send a customer who came from an ad that opens WhatsApp on their phone, once you answered within 24 hours | Nothing, for as long as Meta keeps that free time open: up to 7 days. The ad itself isn't free |

**About the days after an ad:**

- They were 72 hours until Meta changed its page on 28 September 2026. Meta says "up to 7 days" and doesn't say what ends them sooner, so
  don't count on the last ones.
- They make messages free. They don't make the 24 hours longer: after those, only a template goes out.
- The inbox in Trik shows **Free** until the end that Meta says with your first message to them; until Meta has said it, Trik counts 72 hours.
  The cost report follows what Meta says about each message.

The prices change, so they aren't in this guide. Find them in Trik, in **Settings** › **Message costs** under **What Meta charges** (if reports are on
for you), or on [Meta's page](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing).

**The currency** is chosen when the account is made and can't be changed later. Meta has 16, US dollars, Saudi riyals and UAE dirhams among
them. The Egyptian pound isn't one. Trik counts in US dollars, at Meta's prices in dollars, whatever currency your account is in.

## What happens without a payment method

| You want to send | Without a payment method |
|---|---|
| A template: order confirmations, reminders, campaigns | It doesn't go. Meta asks for a payment method before you send, and says a missing one is the likely reason when templates can't be sent |
| A reply within 24 hours | It is delivered while the number has free replies left this month. After the first 1,000, it isn't |

Meta's pages don't agree on whether your customers' messages reach you in the meantime: one asks for the payment method before you "send and receive". So
add it before you give the number to customers.

Trik can't see whether your account at Meta has a payment method, so it can't warn you before messages stop. Look at Meta yourself after you
connect a number.

## Know what you will pay

Trik counts what your messages cost as they are delivered, and can alert you or stop campaigns at an amount you choose: see
[WhatsApp costs and budget](./costs-and-budget.md). Meta's invoice is the one you pay: it is on Meta's **Billing and payments** page.

## Common problems

### There is no "Add payment method"

- **View details** in its place means the account has a payment method already.
- You may not have the right to manage payments. Ask the person who owns the account at Meta.
- If the number is on your own Meta app, finish adding the number there first: Meta doesn't take a card before that.

### Meta doesn't accept the card

| Meta says | What to do |
|---|---|
| The card hasn't been verified | Type the code your bank sends exactly. No code? Ask the bank whether it blocked the card. Try again after a few days, or with another card |
| You've already saved this payment method to the maximum number of ad accounts | Use another card. Meta doesn't raise this limit |
| "Request Not Completed" | Ask your bank whether the card is restricted, or use another card |
| "Something went wrong" | Try again in a few days, or with another card |

Still stuck? Ask Meta: [Direct Support](https://business.facebook.com/direct-support/), topic **Dev: Billing, Credit & Pricing**, type **Credit Card
Billing**. If you don't see that topic, write to [Trik support](./get-support.md).

### The card is saved and templates still don't go out

Check that the card is on the account your number is on, not on an ad account or another WhatsApp account: open **Messaging accounts** and look for
**View details** beside the right one. If it is there, the reason is something else: see
[When WhatsApp doesn't connect](./connect-whatsapp.md#problems).

## Meta's pages

Read on 27 December 2026:

- [How to add a credit card to your messaging account](https://www.facebook.com/business/help/488291839463771): the steps above.
- [Pricing on the WhatsApp Business Platform](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing): what is charged, what is free, the prices.
- [WhatsApp changelog](https://developers.facebook.com/documentation/business-messaging/whatsapp/changelog): 28 September 2026, the free time after an ad.
- [Supported countries](https://www.facebook.com/business/help/419761233006366): where Meta takes a card.
- [Support for clients of a partner](https://developers.facebook.com/documentation/business-messaging/whatsapp/solution-providers/support/business-customer-support/): the
  messages a card can meet, and how to reach Meta.
- [About billing for your WhatsApp Business account](https://www.facebook.com/business/help/2225184664363779): this one still describes the time before 1 October 2026 (all replies
  free, and 72 hours after an ad). The pricing page is the newer one.

## Related guides

- [WhatsApp costs and budget](./costs-and-budget.md)
- [Connect your WhatsApp number](./connect-whatsapp.md)
- [Use your own Meta app](./own-meta-app.md)
- [Message templates and the 24-hour window](./message-templates.md)
