---
title: Campaigns and consent
description: Send one approved WhatsApp template to every customer who may receive it, and keep the record of who agreed.
order: 15
updated: 2026-12-14
---

# Campaigns and consent

## What it's for

A **campaign** sends one approved WhatsApp template to many customers at once: an offer, a product back in stock, a
delivery update. You choose the template, Trik works out who may receive it, and you send it now or schedule it.

Owners and admins see **Campaigns** in the menu. Campaigns are being opened store by store: until yours is on, the
menu has no **Campaigns** entry, and the page says **Campaigns aren't on for your store yet**.

Before your first campaign you need:

- a connected WhatsApp number ([Connect your WhatsApp number](./connect-whatsapp.md));
- an approved **Marketing** or **Utility** template ([Message templates](./message-templates.md));
- for marketing, customers who agreed to receive it (see below).

<a id="consent"></a>
## Who gets which kind of message

| Template type | Who receives it |
|---|---|
| **Marketing** | Only customers who opted in, and you recorded their agreement. |
| **Utility** | Your existing customers, unless they opted out. |

A customer who writes STOP (or "إيقاف") is opted out of every campaign at once, marketing and utility. Messages
about their own orders (the order confirmation, the address request, delivery updates) still reach them: they are
not campaigns. The list of customers is fixed when the
campaign starts: anyone who opts out before then is left out.

## Import customers who agreed

1. Open **Campaigns** › **Import consent**.
2. Choose **Choose a file**: a CSV or .txt file with one phone number per row, up to 1 MB and 50,000 rows. Trik reads
   the first column, or the column named phone, mobile or whatsapp.
3. Under **They agreed to**, keep **Marketing messages**.
4. Tick **I have proof these customers agreed to receive marketing messages**. Keep that proof (a signup form, a tick
   box at checkout, a chat): WhatsApp or a customer may ask for it.
5. Choose **Import**.

**Import finished** then shows what happened: **Newly opted in**, **Already opted in**, **Opted out, left out**,
**Repeated in the file** and **Rows we couldn't use**, with the row numbers. Customers who opted out are never opted
in again by an import. Uploading the same file twice changes nothing.

## Record one customer's consent

1. Open the conversation in **Inbox** and open the customer's panel.
2. Under **Messaging consent**, choose **Record opt-in**, tick the confirmation and choose **Record opt-in** again.
3. To stop campaigns for this customer, choose **Opt out**.

**Show history** lists every change, who made it and when. Agents can see consent; only owners and admins change it.

## Create and send a campaign

1. Open **Campaigns** › **New campaign**.
2. **Template**: give the campaign a name (only your team sees it), choose the template and fill in its values. Every
   customer gets the same values. **What customers will see** shows the message. Choose **Next**.
3. **Audience**: check **Customers who can receive it now**. Choose **Next**.
4. **Review and send**: check the **Daily sending limit** and how long **Sending takes**, then pick **Send now** or
   **Schedule** (a day and time within the next 30 days).
5. Choose **Send now** or **Schedule campaign**, and confirm.

The campaign is saved as a draft when you leave the first step. You can come back to it from **Campaigns**.

Marketing never goes out during quiet hours (22:00 to 09:00 by default, in your store's time zone). A start inside
those hours moves to when they end.

## The daily sending limit and campaigns in parts

Each workspace can send a set number of campaign messages a day: 10,000 on Starter, 50,000 on Growth and 250,000 on
Pro (50,000 without a plan). The Trik team can set a different limit for your account; WhatsApp's own limit for your
number can also be lower. **Review and send** shows the limit, how much is left today, where the limit comes from and
when it starts again (midnight in your store's time zone).

A campaign bigger than what is left today still goes out: Trik sends what fits today and **the rest on the next days**,
in parts. The review step shows how many parts and when the last one goes. Each later part starts when the new day's
limit starts (after quiet hours for marketing) and checks consent again: a customer who opted out in between gets
nothing more.

On the campaign's page you see **Part 1 of 2: the rest sends tomorrow** and how many customers are waiting.
**Cancel remaining parts** stops the parts that haven't gone yet; what was already sent stays sent. If today's limit
was already used up, a campaign you send now is scheduled for when the limit starts again.

## Follow and cancel a campaign

Open the campaign from **Campaigns**. **How far the messages got** shows **Sent**, **Delivered** and **Read** out of
every customer in the campaign, and the numbers update by themselves.

**Cancel campaign** stops a draft, a scheduled campaign or one that is sending. Messages still waiting are not sent;
messages already sent stay sent.

## What each status means

| Label | What it means |
|---|---|
| **Draft** | Saved, nothing sent. |
| **Scheduled** | It starts at the time shown. **Moved past quiet hours** means the start was moved to the end of quiet hours. |
| **Sending** | Messages are going out. A campaign in parts stays **Sending** between parts (**Part 1 of 2**). |
| **Completed** | Every message was handed to WhatsApp. Delivered and read counts can still rise for a while. |
| **Cancelled** | You stopped it. |
| **Didn't start** | Something stopped it when it was due to start. The page says what. |
| **Opted in** / **Opted out** / **Not recorded** | The customer's consent for marketing messages. |

## Common problems

### "Nobody can receive this campaign yet"

No customer has agreed to marketing messages. Import the customers who agreed, or record it on a customer in the
inbox.

### "Your daily sending limit is 0"

No campaign messages can go out from your account. Contact support to set a limit. (A campaign bigger than what is
left today is not a problem: it goes out in parts.)

### "The remaining parts stopped"

A later part couldn't go out: the WhatsApp number was disconnected, the template was no longer approved, or the daily
limit became 0. The parts already sent stay sent. Fix that, then create a new campaign for the rest.

### "This campaign didn't start"

The page gives the reason: the daily limit was 0, the template was no longer approved, the WhatsApp number was
disconnected, or nobody could receive it. Fix that, then create the campaign again.

### A template is missing from the list

Only approved **Marketing** and **Utility** templates of the chosen number show. Templates marked **Not available
yet** (for example with an image at the top) can't be sent in a campaign yet.

## Related guides

- [Message templates and the 24-hour window](./message-templates.md)
- [Connect your WhatsApp number](./connect-whatsapp.md)
- [The inbox](./inbox.md)
