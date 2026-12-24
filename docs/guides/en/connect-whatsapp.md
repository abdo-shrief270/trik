---
title: Connect your WhatsApp number
description: Connect the WhatsApp Business number your customers know, through 360dialog or the Meta Cloud API, and disconnect it when you need to.
order: 2
updated: 2026-12-24
---

# Connect your WhatsApp number

## What it's for

Trik sends confirmation messages and receives customer chats through your own WhatsApp Business number. Until a number
is connected, nothing can be sent: no confirmations, no replies from the **Inbox**.

The quickest way is **Connect WhatsApp**: you sign in to your WhatsApp provider in a window, pick or register your
number, and Trik finishes the setup on its own. Where **Connect WhatsApp** isn't on yet, you connect the number with the
details your provider gave you. Trik works with:

- **360dialog**: the simplest option. You get an API key and a channel id from the 360dialog hub.
- **Meta Cloud API (advanced)**: if you already run your own app on Meta for Developers.

With **Connect WhatsApp** on, you can also try everything on a **test number** before connecting a real one: it behaves
like a real number but never sends anything to WhatsApp.

## Before you start

- Confirm your email. Trik refuses to connect a number before that (the setup checklist on **Home** shows
  **Confirm your email first**).
- Only owners, admins and custom roles with the right permission can connect or disconnect numbers. Agents see the
  numbers but not the buttons.
- The number must be a WhatsApp Business API number with your provider. A number used in the WhatsApp Business app on
  a phone has to be moved to the API with the provider first.

## Connect with Connect WhatsApp

This is the guided way. It shows where Trik has turned it on for your workspace. If **Settings** › **WhatsApp** has
**Connect a number** instead, use one of the two sections after this one; the parts of this guide on the test message,
the test number, several numbers and number health don't apply to you yet.

**Step 1: What you need.** Have these ready:

- **A phone number that is not on the WhatsApp app.** A number can't be on the WhatsApp or WhatsApp Business app and
  on Trik at once. Use a new number, or delete its WhatsApp account from the phone first (in WhatsApp: Settings ›
  Account › Delete account). It must be able to receive an SMS or a call for the code.
- **A Facebook account for your business.** You sign in with Facebook and choose your business. If you don't have
  one, the window creates it with you.
- **Your business details**: the name customers will see, your website or store page, and about 10 minutes.

**Step 2: Sign in and pick the number.**

1. Go to **Settings** › **WhatsApp**. On the **Numbers** tab choose **Connect WhatsApp** (with a number connected
   already, choose **Add a number** first). The first step of the [guided setup](./guided-setup.md) is the same.
2. Trik takes you to your WhatsApp provider. Sign in, choose your business, then choose the number (or add a new one
   and enter the code WhatsApp sends to it).
3. Accept the permissions Trik asks for. The provider sends you back to Trik by itself.
4. Trik shows **Connecting your number…** while it checks the number, sets up the messages from WhatsApp to Trik and
   reads the number's quality. Then it shows **Number connected.**

**Step 3: Check that messages arrive.** Type your own phone number and choose **Send a test message** (see
"Check that messages arrive" below). Then choose **Next: message templates**, or **Done**.

If something goes wrong, Trik says what happened, why, and what to do next, with one button for that step:
**Start again**, **Try again**, **See plans** or **Contact support**. **Connection problems and fixes** opens a page with
every way it can stop and the fix; the common ones are in "Common problems" below. Nothing is connected until Trik shows **Number connected.**, and a started connection is
valid for 60 minutes.

## Connect a number with 360dialog

1. In the 360dialog hub, open your number and create an API key. The channel id is in the same place.
2. In Trik, go to **Settings** › **WhatsApp** and choose **Connect a number**.
3. In **Provider**, keep **360dialog**.
4. Paste the **API key** and the **Channel id**.
5. Optional: type the number in **Phone number (optional)** as customers see it, for example +20 10 1234 5678. Trik
   shows it in lists so your team knows which number is which.
6. Choose **Connect a number**. The window closes, Trik shows **Number connected.**, and the number is in the list as
   **Connected**.

## Connect a number with the Meta Cloud API

1. In Meta for Developers, open your app › **WhatsApp** › **API setup**. Copy the phone number id and the WhatsApp
   Business Account id, and create a permanent access token from a system user.
2. In Trik, go to **Settings** › **WhatsApp** › **Connect a number**.
3. In **Provider**, choose **Meta Cloud API (advanced)**.
4. Fill in **Phone number id**, **WhatsApp Business Account id** and **Access token**, and optionally
   **Phone number (optional)**.
5. Choose **Connect a number**.
6. Trik shows a callback URL. Choose **Copy**, then in your Meta app › **WhatsApp** › **Configuration**, set it as the
   callback URL. Without this step, customer messages and button taps never reach Trik.
7. Choose **Done**.

## Check that messages arrive

In the list of numbers, the **Messages** column says **Not checked yet** until WhatsApp has reported to Trik for the
number once.

1. Choose the number, then **Send a test message** at the bottom of its panel (the last step of **Connect WhatsApp** has
   the same form).
2. In **Your phone number**, type your own number with the country code. It must have WhatsApp.
3. Choose **Send a test message**. Trik shows "Sent. Waiting for WhatsApp to report it delivered…".
4. When WhatsApp reports the message delivered, Trik shows **Messages arrive**, and the list says **Arrive**.

If Trik shows **Nothing came back yet** after two minutes, check that the message reached your phone. If it did,
WhatsApp's reports aren't reaching Trik: see "Customers write but nothing shows in the Inbox" below, or contact
support.

<a id="test-number"></a>

## Your test number

On the **Numbers** tab, under your numbers, choose **Create a test number**. Each workspace has one. It is marked
**Test** wherever it appears: in the numbers list, on its templates, in the Inbox filter and on its conversations.

- Nothing it sends reaches WhatsApp or a customer, so you can try confirmations, replies and templates safely.
- To play a customer, fill in **Customer's phone** (any number: nothing is sent to it), optionally
  **Customer's name (optional)**, and the **Message**, then choose **A customer writes**. Trik shows
  **Message received.** and the conversation appears in the **Inbox** as if a customer sent it. Automatic replies and
  confirmation buttons work as they would.
- Templates on the test number are approved at once.
- It doesn't count towards the numbers your plan allows, and it is never the default number for sending.

## Several numbers

You can connect more than one number, for example one for sales and one for support. Your plan sets how many: above
the list Trik shows, for example, "2 of 2 numbers on Growth". When the plan is full, **Connect WhatsApp** is off and a notice
leads to **See plans**; the test number doesn't count. To add one, choose **Add a number**.

Choose a number in the list to open its panel. Under **Settings** there, set the following and choose **Save number**:

- **Label**: a name your team understands, for example "Sales". Customers never see it.
- **Colour**: shown next to this number's conversations in the Inbox.
- **Default team**: new conversations on this number start in that team's queue (teams are made in **Settings** ›
  **Teams and hours**).

In the **Inbox**, once two numbers are connected, each conversation carries a small coloured marker with its number's
label, and **Filters** has a **WhatsApp number** filter to see one number's conversations. You can save that filter as
a view.

<a id="number-health"></a>

## Number health

The list on the **Numbers** tab shows each number's **Quality**, how much of its limit is **Used in 24 hours**, and its
**Account**. Choose a number to open its panel: the **Number health** card there shows everything WhatsApp reports about
it.

| What | What it means |
|---|---|
| **Quality** | **Green** (customers are happy with your messages), **Yellow** (more customers are blocking or reporting you) or **Red** (at risk of limits). **Not rated yet** until the number has sent some messages. |
| **Messaging limit** | How many different customers you can start conversations with in 24 hours (250, 1,000, 2,000, 10,000, 100,000 or **No limit**). It rises as you send good messages. |
| **Used in the last 24 hours** | Customers you started conversations with from this number (templates and campaigns), against the limit. The bar turns amber from 80% and red at the limit. |
| **Sending speed** | How many messages a second Trik sends from this number (80, or 1,000 when WhatsApp allows it). |
| **Display name** | Whether WhatsApp approved the business name customers see: **Approved**, **In review** or **Declined**. |
| **Account** | **Connected**, **Flagged**, **Restricted** or **Disabled**, with WhatsApp's reasons. |

Trik checks it every hour and as soon as WhatsApp tells it something changed; "Checked 5 minutes ago" shows when.
Owners and admins can choose **Check now** (once a minute).

**Alerts.** Owners get an email, and an **Alerts** card appears under the list of numbers, when:

- **Quality dropped**: send only messages customers expect, and pause campaigns until it recovers.
- **Close to the messaging limit**: the number has reached 80% of its limit. Campaigns never send more in a day than
  the number's limit, so the rest waits for tomorrow.
- **WhatsApp flagged this number** or **WhatsApp restricted this number**: check Meta Business for the reason, or
  contact support.
- **Display name declined**: change the name with your provider to match your business name.

Close an alert with its **Dismiss** button once you have dealt with it. It is hidden for you, on all your devices; your
teammates still see it, and a new alert always shows.

## Disconnect a number

1. Go to **Settings** › **WhatsApp**.
2. Choose the number, then **Disconnect** at the bottom of its panel (without **Connect WhatsApp**, the button is next to
   the number).
3. Choose **Disconnect** again in the window that opens.

Trik stops sending and receiving on this number straight away. Conversations and messages stay, and you can connect
the number again later with the same steps.

## After connecting

Your next step is a message template that Meta approves: WhatsApp only lets a business start a conversation with an
approved template. See [Message templates](./message-templates.md).

## What each status means

| Status | What it means |
|---|---|
| **Connected** | Trik sends and receives on this number. |
| **Disconnected** | Someone disconnected it. Nothing is sent or received; old chats stay. |
| **Test** | Your test number: nothing leaves Trik. |
| **Arrive** | WhatsApp has reported to Trik for this number: customer messages and delivery reports reach Trik. |
| **Not checked yet** | Nothing has come back from WhatsApp for this number yet. Send a test message. |

<a id="problems"></a>

## Common problems

### "The provider refused these details. Check the key and the id, then try again."

The API key or the id doesn't match. Copy them again from your provider (no spaces before or after) and make sure the
key belongs to the same number as the id.

### "This number is connected to another Trik workspace. Disconnect it there first."

A number can be connected to one workspace only. Switch to the other workspace (the workspace name at the top of the
side panel, or **More** on a phone) and disconnect it there, or ask its owner to.

### "You closed the WhatsApp window before finishing."

Nothing was connected and nothing changed on your number. Choose **Start again** and go to the end of the window,
until it sends you back to Trik.

### "WhatsApp didn't accept this number."

The provider refused the number or the business, often because the business details are incomplete or the number
can't be used on the WhatsApp Business API. Check the business name and details in the provider's window, then choose
**Start again**. If it is refused again, choose **Contact support**.

### "This number is registered on WhatsApp somewhere else."

The number is still in use in the WhatsApp app on a phone, or with another provider. Delete the WhatsApp account on
the phone (or ask the other provider to release it), wait a few minutes, then try again.

### "The sign-in with WhatsApp expired or was refused."

The window took too long, or the permission Trik needs was removed. Choose **Start again** and accept the permissions
in the window.

### "This connection took more than an hour."

For your safety a started connection is valid for 60 minutes. Choose **Start again**. Nothing you did at the provider
is lost: pick the same number.

### "This link doesn't match the connection you started."

Trik only finishes a connection that was started from this browser, so nothing was connected. Choose **Start again**
from Trik. If you didn't open that link yourself, ignore it.

### "We couldn't find the connection you started."

The page was opened without a connection started from this browser: another browser, a private window, or cleared
browsing data. Nothing was connected. Choose **Start again** and finish in the same browser window.

### "The WhatsApp provider isn't answering right now."

Your connection is saved and nothing is lost. Wait a minute, then choose **Try again**. You don't need to sign in at
the provider again.

### "Connect WhatsApp isn't set up here yet."

Trik hasn't finished setting up the provider. Choose **Contact support** and we'll connect your number with you.

### "This connection has already ended."

It was finished or cancelled before. Start a new one with **Start again**.

### "Your browser blocked the WhatsApp window."

The signup opens in a new window and the browser stopped it. Allow pop-ups for Trik, then choose **Start again**.

### "The WhatsApp signup window couldn't open."

An ad blocker or your network stopped the signup window from loading. Turn off the ad blocker for Trik or try another
browser, then choose **Start again**.

### "Your plan allows N WhatsApp numbers."

You have connected all the numbers your plan includes. Disconnect one you don't use, or choose **See plans** to pick a
bigger plan in **Settings** › **Billing**. The test number doesn't count.

### "You have reached the limit of N WhatsApp numbers."

A workspace can have that many connected numbers. Disconnect one you don't use, or choose **Contact support** to ask
for more.

### "This number is already connected here."

It is already in the list. Nothing to do.

### Customers write but nothing shows in the Inbox (Meta Cloud API)

The callback URL is missing or wrong in your Meta app. Set it again in **WhatsApp** › **Configuration** of your Meta app.
If you lost the URL, disconnect the number and connect it again: Trik shows it again after connecting.

### "Nothing came back yet"

The test message was sent, but WhatsApp hasn't reported it delivered after two minutes. Check the message reached
your phone and that the number you typed has WhatsApp, then choose **Send again**. If the message arrives but this
still shows, contact support.

### I can't see the Connect a number button

Your role can't manage numbers. Ask an owner or admin. Where **Connect WhatsApp** is on, its button is there instead.

## Related guides

- [Set up step by step](./guided-setup.md)
- [Message templates](./message-templates.md)
- [Confirmation rules](./confirmation-rules.md)
- [Inbox](./inbox.md)
- [Getting started](./getting-started.md)
