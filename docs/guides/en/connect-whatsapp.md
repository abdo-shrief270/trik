---
title: Connect your WhatsApp number
description: Connect the WhatsApp Business number your customers know, through 360dialog or the Meta Cloud API, and disconnect it when you need to.
order: 2
updated: 2026-12-14
---

# Connect your WhatsApp number

## What it's for

Trik sends confirmation messages and receives customer chats through your own WhatsApp Business number. Until a number
is connected, nothing can be sent: no confirmations, no replies from the **Inbox**.

You connect the number with the details your WhatsApp provider gave you. Trik works with:

- **360dialog**: the simplest option. You get an API key and a channel id from the 360dialog hub.
- **Meta Cloud API (advanced)**: if you already run your own app on Meta for Developers.

## Before you start

- Confirm your email. Trik refuses to connect a number before that (the setup checklist on **Home** shows
  **Confirm your email first**).
- Only owners, admins and custom roles with the right permission can connect or disconnect numbers. Agents see the
  numbers but not the buttons.
- The number must be a WhatsApp Business API number with your provider. A number used in the WhatsApp Business app on
  a phone has to be moved to the API with the provider first.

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

## Common problems

### "The provider refused these details. Check the key and the id, then try again."

The API key or the id doesn't match. Copy them again from your provider (no spaces before or after) and make sure the
key belongs to the same number as the id.

### "This number is connected to another Trik workspace. Disconnect it there first."

A number can be connected to one workspace only. Switch to the other workspace (the workspace name at the top of the
menu) and disconnect it there, or ask its owner to.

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
