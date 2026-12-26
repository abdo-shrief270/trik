---
title: Products, stock and selling in chat
description: Keep your products and their stock in Trik, see who waits for a product to come back, and set up discounts and receipts.
order: 10.9
updated: 2026-12-26
---

# Products, stock and selling in chat

## What it's for

**Products** lists what you sell: the products of your connected store, which arrive by themselves, and the ones you add
in Trik. The list is used when your team makes an order by hand, and to tell customers when something is back in stock.

It is there if it is on for your workspace. Until then, **Orders** has no **Products** in its side panel. Agents, supervisors and
read-only members can see products. Owners and admins add and change them.

## Add a product

1. On a computer, open **Orders**, then **Products** in the side panel. On a phone, choose **More**, then **Products**.
2. Choose **Add product**.
3. Type the **Name** and the **Price**. **SKU**, **Description**, **Weight** and the links are optional.
4. Under **In stock**, type how many you have. Leave it empty if you don't track it: the product is then never out of
   stock.
5. For sizes or colours, choose **Add variant** and give each its own stock. An empty price uses the product's price.
6. Set **Status** to **Active** to sell it, or **Draft** to finish it later.
7. Choose **Add product**.

A product from your store can't be edited in Trik. Change its name, price and stock in the store.

## Change the stock

1. Choose the product. It opens beside the list (on a phone, under its row).
2. Choose the pencil next to the stock, type the new number and save.

When a customer places an order themselves in the chat, Trik takes it from the stock of products added in Trik, and gives
it back if the order is cancelled. An order your team makes by hand doesn't change the stock.

## Use products in a new order

In **New order**, choose **Pick from products** and pick what the customer wants. The name, the price and the stock are
filled in.

**Collections** groups up to 30 products under a name, to filter the list and to send them together in a chat.

<a id="send"></a>

## Send products in a chat

1. In the **Inbox**, open a WhatsApp chat while the 24-hour window is open.
2. Choose **Products** under the reply box (on a phone: the **+** button first).
3. Tick what you want to send, up to 10 products, then choose **Send**. To send a whole collection, choose **Send** next to
   its name.

One product goes as a card. Several, or a collection, go as a list the customer picks from. A list leaves out products
without a price or out of stock, and holds the first 10 of a bigger collection: Trik says so before you send, and how many
went after. Only active products in stock are offered. The button shows if selling in chat and lists in messages are on for your workspace.

<a id="stock-alerts"></a>

## Back-in-stock alerts

A customer who asks in the chat to be told when a product is back joins its waiting list. Choose a product to see
who is **Waiting for this product**, or choose a list under **Stock alerts** in the side panel.

When the product is back, Trik writes to them by itself, outside quiet hours:

- if the customer wrote to you in the last 24 hours, with a normal message;
- otherwise with your **Alert template**. Without one, the alert waits until the customer writes again.

To set it up, open **Settings** › **Selling in chat** › **Back-in-stock alerts**. Choose an approved template with one
value, the product, and how long to **Keep a request for** (30 days unless you change it, up to 90).

## Discounts and receipts

**Settings** › **Selling in chat** also holds:

- **Send a receipt after a chat checkout** and **Checkout links**, saved as you switch them;
- **Discounts**: choose **New discount**, then **With a code** or **Automatic**, what it takes off and its limits. An
  order takes one discount: the customer's code, or else the best automatic one.

Delivery fees for these orders are in **Settings** › **Shipping**, under **Shipping rates**.

## What each label means

| Label | What it means |
|---|---|
| **Not tracked** | No number was given, so it never runs out. |
| **Waiting** | The customer hasn't been told yet. |
| **Told** | Trik wrote to the customer. |
| **Expired** | The request passed its time without the product coming back. |

## Common problems

### "This product comes from your store. Change it there."

Products synced from a store are read-only in Trik.

### "This product has no price and no web page, so it can't be sent."

A card needs a price, or a link to the product's page. Add one in **Products**, or in your store if the product comes from
there, then send it again.

### "back in stock, waiting for them to write"

The 24 hours are over and no **Alert template** is chosen. Choose one in **Settings** › **Selling in chat**.

## Related guides

- [Orders](./orders.md)
- [Connect your store](./connect-store.md)
- [Message templates](./message-templates.md)
