---
title: Chat links, QR codes and the website button
description: Make links and QR codes that open a WhatsApp chat with your number, add a chat button to your website, and see where each conversation came from.
order: 15.5
updated: 2026-12-23
---

# Chat links, QR codes and the website button

## What it's for

A chat link opens a WhatsApp chat with your number, with a message already written for the customer. Put it in your
Instagram bio, a Facebook post, a TikTok video, a printed flyer or your website. Each link has its own QR code.

Trik counts the clicks on each link, and when the customer sends the message, the conversation is tagged with the link
it came from. Orders the customer places in the days after are counted for the link, so you see which places bring
customers who buy.

Owners, admins and marketers make links. Supervisors and read-only members can see them and their numbers.

## Make a chat link

1. Open **Settings** › **Chat links** and choose **New link**. The form opens beside the list.
2. Give it a name you will recognise, for example "Instagram bio" or "Flyer, December".
3. If you have more than one number, choose the **WhatsApp number** the chat opens with.
4. Write the message the customer will send in **Message in Arabic**, **Message in English** or both. The customer sees
   it in WhatsApp and can change it before sending.
5. Under **Where you'll post it**, choose Instagram, Facebook, TikTok, website, Google, print or other.
   **Add UTM tags** is there if you use them in your other reports.
6. Choose **Save link**.
7. Copy the link from the list. Its QR code is under the form: download it as SVG (for print) or PNG.

The link looks like `https://api.trik.chat/c/7k2m9qx4ab`. It always opens your own number in WhatsApp and never
another page.

Turn a link off with its switch in the list to stop it: anyone who opens it then sees a page saying the link isn't
available. A link the website button uses can't be deleted; choose another link for the button first.

<a id="ref"></a>

## The reference at the end of the message

Trik adds a short reference at the end of the message, for example `ref: 7k2m9qx4ab`. That is how Trik knows which
link the conversation came from, so please leave it in when you share the link. If the customer deletes it before
sending, the chat still works; it just isn't counted for the link.

The language of the message follows the customer's phone: English when their browser asks for English, Arabic
otherwise. A link with only one language always uses it.

## Read a link's numbers

The list shows for each link (search it, or filter it by where you posted it):

| Number | Meaning |
|---|---|
| **Clicks** | People who opened the link or scanned its QR code. Link previews and bots aren't counted. |
| **Visitors** | Different people among those clicks, counted per day. |
| **Conversations** | Customers who sent the message with the link's reference. |
| **Orders** | Orders those customers placed within 7 days of their first message. |
| **Delivered revenue** | The total of those orders that were delivered (cash on delivery collected). |

An order counts for one source only: the newest one before the order, within 7 days. If a customer came from a link
and then received a campaign message, the order counts for the campaign.

Trik never stores the visitor's IP address. Clicks keep only a daily code that can't be turned back into an address.

<a id="website-button"></a>

## The website button

The website button is a round WhatsApp button in a corner of your website. A click opens the chat through one of your
chat links, so its clicks and conversations show on that link. It is set up in **Settings** › **Website chat**, not in
**Chat links**.

The WhatsApp button is the only thing you can add to your website today. If your workspace shows **Chat widgets** on the
same page, you can prepare a chat window there, but Trik doesn't have the code to put it on your site yet.

1. Make a chat link for it first (source **Website**).
2. Open **Settings** › **Website chat** and go to **Website button**.
3. Turn on **Show the button** and choose the **Chat link**, the **Corner**, the **Colour** and an optional greeting
   shown above the button, in Arabic and English. **Language** can follow your page's language. **Preview** shows the
   result.
4. Save. Under **Add it to your site**, choose **Copy code** and paste it before `</body>` on every page of your site
   (in Shopify: **Online Store** › **Themes** › **Edit code** › `theme.liquid`).

The code is one line:

```
<script src="https://api.trik.chat/w/YOURKEY.js" async></script>
```

The button sets no cookies and loads nothing else. Changes you save show on your site within about five minutes.
Turn **Show the button** off to hide it without removing the code.

If your site has a Content Security Policy, allow `https://api.trik.chat` in `script-src`.

<a id="conversation-source"></a>

## Where a conversation came from

In the inbox, the customer panel shows **Came from** when Trik knows the source:

- **Chat link** and the link's name, when the customer sent a link's message.
- **Ad** and the ad's headline, when the customer started the chat from a Click-to-WhatsApp ad on Facebook or
  Instagram. Meta sends this with the first message; you don't need to do anything.

Conversations that started any other way show nothing.

## Links in campaigns

A campaign can track clicks on the links in its template. The template's link button must point to
`https://api.trik.chat/r/{{1}}`; Trik fills in a different link for every customer and sends them on to your page.
Trik records which customer clicked (never their phone number) and counts their orders for the campaign. Ask Trik
support to set this up for your first campaign.

## Related guides

- [Campaigns and consent](./campaigns.md)
- [The inbox](./inbox.md)
- [Results](./results.md)
- [Connect your WhatsApp number](./connect-whatsapp.md)
