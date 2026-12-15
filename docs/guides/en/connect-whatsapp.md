---
title: Connect your WhatsApp number
description: Connect the WhatsApp Business number your customers know, through 360dialog or the Meta Cloud API, and disconnect it when you need to.
order: 2
updated: 2026-12-15
---

# Connect your WhatsApp number

## What it's for

Trik sends confirmation messages and receives customer chats through your own WhatsApp Business number. Until a number
is connected, nothing can be sent: no confirmations, no replies from the **Inbox**.

The quickest way is **Connect WhatsApp**: you sign in to your WhatsApp provider in a window, pick or register your
number, and Trik finishes the setup on its own. You can also connect a number with the details your provider gave
you. Trik works with:

- **360dialog**: the simplest option. You get an API key and a channel id from the 360dialog hub.
- **Meta Cloud API (advanced)**: if you already run your own app on Meta for Developers.

Before connecting a real number you can try everything on your **test number**: it behaves like a real number but
never sends anything to WhatsApp.

## Before you start

- Confirm your email. Trik refuses to connect a number before that (the setup checklist on **Home** shows
  **Confirm your email first**).
- Only owners, admins and custom roles with the right permission can connect or disconnect numbers. Agents see the
  numbers but not the buttons.
- The number must be a WhatsApp Business API number with your provider. A number used in the WhatsApp Business app on
  a phone has to be moved to the API with the provider first.

## Connect with Connect WhatsApp

1. Go to **Settings** › **WhatsApp** and choose **Connect WhatsApp**.
2. A window from your WhatsApp provider opens. Sign in, choose your business, then choose the number (or add a new
   one and enter the code WhatsApp sends to it).
3. Accept the permissions Trik asks for. The window closes by itself.
4. Trik checks the number, sets up the messages from WhatsApp to Trik and checks the number's quality. When it shows
   **Number connected.**, the number is in the list as **Connected**, with a tick next to **Messages arrive**.

If you close the window halfway, nothing is connected: start again with **Connect WhatsApp**. A started connection
expires after an hour.

## Connect a number with 360dialog

1. In the 360dialog hub, open your number and create an API key. The channel id is in the same place.
2. In Trik, go to **Settings** › **WhatsApp** and choose **Connect a number**.
3. In **Provider**, keep **360dialog**.
4. Paste the **API key** and the **Channel id**.
5. Optional: type the number in **Phone number (optional)** as customers see it, for example +20 10 1234 5678. Trik
   shows it in lists so your team knows which number is which.
6. Choose **Connect a number**. When Trik shows **Number connected.**, the number appears in the list as **Connected**.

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

Next to a connected number, choose **Send a test message** and type your own phone number. The message arrives on
your phone, and when WhatsApp reports it delivered, Trik shows **Messages arrive** next to the number. If it doesn't
after a few minutes, see "Customers write but nothing shows in the Inbox" below.

## Your test number

Choose **Create a test number** in **Settings** › **WhatsApp**. Each workspace has one. It is marked **Test** wherever
it appears.

- Nothing it sends reaches WhatsApp or a customer, so you can try confirmations, replies and templates safely.
- Choose **A customer writes** to play a customer: type a phone number and a message, and the conversation appears in
  the **Inbox** as if a customer sent it. Automatic replies and confirmation buttons work as they would.
- Templates on the test number are approved at once.
- It doesn't count towards the numbers your plan allows, and it is never the default number for sending.

## Several numbers

You can connect more than one number, for example one for sales and one for support. Your plan sets how many
(**Settings** › **WhatsApp** shows how many you use). For each number, choose **Edit** to set:

- **Label**: a name your team understands, for example "Sales".
- **Colour**: shown next to the number in the Inbox.
- **Default team**: new conversations on this number go to that team's queue.

In the **Inbox**, filter by number to see one number's conversations; you can save that filter as a view.

## Number health

Choose a number to see its health, as WhatsApp reports it:

| What | What it means |
|---|---|
| **Quality** | Green (good), yellow (customers are blocking or reporting you more) or red (at risk of limits). |
| **Messaging limit** | How many different customers you can start conversations with in 24 hours (250, 1,000, 10,000, 100,000 or unlimited). It rises as you send good messages. |
| **Used in the last 24 hours** | Customers you started conversations with from this number (templates and campaigns). |
| **Display name** | Whether WhatsApp approved the business name customers see. |
| **Account** | Connected, flagged, restricted or disabled, with WhatsApp's reasons. |

Trik checks it every hour and as soon as WhatsApp tells it something changed. Owners get an email, and everyone sees a
notice in Trik, when the quality drops, the number is flagged or restricted, the display name is declined, or the
number reaches 80% of its messaging limit. Campaigns never send more in a day than the number's limit.

## Disconnect a number

1. Go to **Settings** › **WhatsApp**.
2. Next to the number, choose **Disconnect**, then **Disconnect** again in the window that opens.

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

## Common problems

### "The provider refused these details. Check the key and the id, then try again."

The API key or the id doesn't match. Copy them again from your provider (no spaces before or after) and make sure the
key belongs to the same number as the id.

### "This number is connected to another Trik workspace. Disconnect it there first."

A number can be connected to one workspace only. Switch to the other workspace (the workspace name at the top of the
menu) and disconnect it there, or ask its owner to.

### "You closed the WhatsApp window before finishing."

Nothing was connected. Choose **Connect WhatsApp** again and go to the end in the window.

### "WhatsApp didn't accept this number."

The provider refused the number or the business, often because the business isn't verified or the number can't be
used on the WhatsApp Business API. Check the details in the provider's window, or ask the provider.

### "This number is registered on WhatsApp somewhere else."

The number is still in use in the WhatsApp app on a phone, or with another provider. Delete the WhatsApp account on
the phone (or ask the other provider to release it), wait a few minutes, then try again.

### "The sign-in with WhatsApp expired or was refused."

The window took too long or the permission was removed. Choose **Connect WhatsApp** and try again.

### "Your plan allows N WhatsApp numbers."

You have connected all the numbers your plan includes. Disconnect one you don't use, or choose a bigger plan in
**Settings** › **Billing**. The test number doesn't count.

### "This number is already connected here."

It is already in the list. Nothing to do.

### Customers write but nothing shows in the Inbox (Meta Cloud API)

The callback URL is missing or wrong in your Meta app. Set it again in **WhatsApp** › **Configuration** of your Meta app.
If you lost the URL, disconnect the number and connect it again: Trik shows it again after connecting.

### I can't see the Connect a number button

Your role can't manage numbers, or your email isn't confirmed yet. Ask an owner or admin, or confirm your email.

## Related guides

- [Message templates](./message-templates.md)
- [Confirmation rules](./confirmation-rules.md)
- [Inbox](./inbox.md)
- [Getting started](./getting-started.md)
