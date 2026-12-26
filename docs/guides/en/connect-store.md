---
title: Connect your store
description: Connect Shopify, EasyOrders, WooCommerce, Google Sheets or your own store so new orders reach Trik by themselves, choose what Trik tells the store, and fix a broken connection.
order: 4
updated: 2026-12-24
---

# Connect your store

## What it's for

When your store is connected, every new order arrives in Trik by itself and joins the confirmation board. Trik can
also tell the store what happened: tag the order, send a fixed address, or cancel it there too.

Trik connects to **Shopify**, **EasyOrders** and **WooCommerce**, to a **Google Sheets** spreadsheet, and to a store
you built yourself (a **custom store**, through Trik's store API). No store at all? Add orders by hand in
**Orders** › **New order** (see [Orders](./orders.md)).

WooCommerce, Google Sheets and custom stores are opened to sellers separately: if they aren't listed under
**Connect another store** in **Settings** › **Stores**, they aren't on for your workspace yet.

Store connections are being opened to sellers in stages. If **Settings** › **Stores** says
**Store connections are coming**, the feature isn't on for your workspace yet: ask [Trik support](./get-support.md).

Owners, admins and custom roles with the right permission connect and change stores. Supervisors and read-only members
can look. Agents don't see **Stores**.

You can also connect a store from the [guided setup](./guided-setup.md). Either way, it then lives in **Settings** ›
**Stores**: **Your stores** lists every store with its status, its first import and when Trik last heard from it. Choose
a store to open its panel, with its **Health**, what Trik tells it, and its buttons.

## Connect Shopify

1. Go to **Settings** › **Stores**.
2. Under **Connect another store**, next to Shopify, type your myshopify.com address, for example
   laila.myshopify.com (not your own domain).
3. Choose **Connect**. Shopify opens and asks you to approve Trik.
4. Approve. You come back to Trik and see **Shopify connected. Your recent orders are being imported.**

Trik imports your recent orders, so the results page has something to compare with, and so the risk score knows your
customers. It asks for up to 90 days, but Shopify may share only the last 60: the store's panel shows the date it started
from. Orders placed more than 48 hours ago never get a confirmation message, so your customers aren't
asked about something they bought weeks ago. New orders arrive as they are placed.

If you started from the Shopify App Store instead, Trik opens on **Settings** › **Stores** and asks
"Connect *your shop*?": choose **Connect** to link it to the workspace you are in, or **Not now**.

<a id="inside-shopify"></a>

## Trik inside Shopify

Trik can also live inside your Shopify admin. It is being opened to shops in stages: Trik support sends you the link to install it.

**First time.** Open **Trik** under **Apps**. If your store is already connected to Trik, its page is there at once. If not:

1. Choose **Continue in Trik**. A new tab opens: sign in, or open an account.
2. Check the shop's name and your workspace, then choose **Connect**. Trik shows six digits.
3. Go back to the Shopify tab, type the digits and choose **Connect**.

Never type digits somebody sent you, and never give yours to anybody: they give the shop's page to the wrong person.

**What you find there**

- **Home:** today's orders, the ones that need a call, and whether your store and your WhatsApp number are connected.
- **Confirmation:** the message, the reminder, when an order moves to "Needs a call", quiet hours, and what Trik tells the store. They are the
  same settings as in Trik: a change in one shows in the other.
- **A box on every order:** whether the customer confirmed, the refusal risk and the address, with **Open chat**, **Call** and **Send again**. Add it
  once: open any order, scroll to the apps' blocks, choose **Trik**, and pin it.

Everyone who can open Trik in your Shopify admin sees these pages and can change these settings. Choose who in Shopify, under
**Settings** › **Users**. Your WhatsApp number, your team, the plan and the chats stay in Trik, behind each person's own sign-in.

**On your shop's own pages**

- **"Confirm on WhatsApp" on the thank-you page:** in Shopify, **Settings** › **Checkout** › **Customize**, open the **Thank you** page, then add
  **Confirm on WhatsApp**. Only cash on delivery customers see it.
- **The WhatsApp button:** **Online Store** › **Themes** › **Customize** › **App embeds**, then turn on **WhatsApp button**. It appears once your
  WhatsApp number is connected in Trik.

## Connect EasyOrders

1. Go to **Settings** › **Stores**.
2. Choose **Connect EasyOrders**. EasyOrders opens and asks you to approve Trik.
3. Approve. Trik shows **EasyOrders connected. New orders will arrive as they are placed.**

EasyOrders can't share past orders: only new orders arrive, from now on.

<a id="woocommerce"></a>

## Connect WooCommerce

You need your site's address (for example https://laila-shop.com) and an administrator account in WordPress.

1. Go to **Settings** › **Stores**.
2. Under **Connect another store**, next to WooCommerce, type your site's address.
3. Choose **Connect**. Your WordPress admin opens and asks you to approve Trik (Read/Write).
4. Approve. You come back to Trik and see **WooCommerce connected. Your last 90 days of orders are being imported.**

Prefer to create the keys yourself? In WordPress go to **WooCommerce** › **Settings** › **Advanced** › **REST API** ›
**Add key**, choose **Read/Write**, and copy the **Consumer key** and **Consumer secret**. In Trik, choose
**I have REST API keys**, paste both and choose **Connect**.

Trik then sets up WooCommerce's webhooks by itself (orders, customers and products, each signed), imports your last
90 days of orders and your products, and receives new orders as they are placed. Trik keeps the keys encrypted and
never shows them again.

The address must be your site's public https address. Trik refuses addresses that start with http://, IP addresses,
and addresses on a private network, with **That address points to a private network.** or a similar message.

<a id="wordpress-plugin"></a>

### Trik inside your WordPress

The **Trik for WooCommerce** plugin puts Trik in your WordPress menu and connects the store with one button, so you can skip the steps
above. Trik opens the page inside WordPress to shops step by step; until it is open for yours, connect as above.

1. In Trik, go to **Settings** › **Stores**. Next to WooCommerce, choose **Download the WordPress plugin**.
2. In WordPress, go to **Plugins** › **Add New Plugin** › **Upload Plugin**, choose the file, then install and activate it.
3. Open **Trik** in the WordPress menu and choose **Connect to Trik**. Sign in to Trik if you are asked to, check the site's name, and
   approve. You come back to WordPress, connected.

Then you have, for everyone who manages WooCommerce in your WordPress:

- **Your day:** cash on delivery orders of today, how many are confirmed, who needs a call, and whether your store and your WhatsApp number
  are connected. **Open Trik** takes you to the work itself.
- **Confirmation** in the orders list, next to the total: **Trik'd**, waiting for a reply, needs a call, cancelled, or paid online.
- **A Trik box on every order:** who confirmed and when, the refusal risk, the address, and three buttons: **Open chat**, **Call** and
  **Send again**.

Two more things are for your shop's visitors. Both are off until you turn them on, under **In your shop** on Trik's page:

- **"Confirm on WhatsApp" after checkout.** The thank-you page of a cash on delivery order gets a button that opens WhatsApp with
  a ready message. When the customer sends it as it is, from the phone number on the order, the order is confirmed, after the same checks as
  the **Confirm** button. If they change the message, your team reads it in the inbox.
- **WhatsApp button.** "Ask us on WhatsApp" at the corner of every page, except while the customer is paying.

**Abandoned carts.** WooCommerce doesn't share carts that weren't turned into orders. The plugin sends them: the cart of a shopper who
typed a phone number at checkout and didn't order. Nothing is sent about other visitors.

**Have an older version of the plugin?** Install the new one over it: it keeps its key and goes on sending carts. Press **Connect to
Trik** once to see your orders in WordPress too.

**Prefer a key?** In Trik, choose the WooCommerce store, then **API keys and webhooks** › **New key**, with **carts:write**,
**pages:read** and **pages:write**. In WordPress, on Trik's page, choose **I have a key** and paste it.

**To disconnect,** choose **Disconnect** at the bottom of Trik's page in WordPress, or delete the plugin. If the plugin connected the store,
this disconnects the store too. You can also do it in Trik, from **Settings** › **Stores**.

| You see | What to do |
|---|---|
| New orders are not being confirmed | Your WhatsApp number is disconnected. Choose **Connect again**; the orders that wait go out by themselves |
| Trik can't be reached right now | Nothing to do: your shop works as usual, and the orders reach Trik when it is back |
| Trik connects to shops with a secure address (https) only | Turn on https for your site (your hosting company can help), then try again |
| Trik's page isn't open for your shop yet | Your store stays connected and your orders are in Trik. Ask [Trik support](./get-support.md) when it opens |

<a id="google-sheets"></a>

## Connect Google Sheets

For sellers who keep their orders in a spreadsheet.

1. Go to **Settings** › **Stores** and choose **Connect Google Sheets**. Google asks you to choose an account and to
   allow Trik to see and edit your spreadsheets.
2. You come back to Trik and see **Google connected. Now choose the spreadsheet.** The page of this sheet opens, below
   **Stores**. Left it? Choose the store in the list, then **Choose the spreadsheet**.
3. Paste the **Spreadsheet link**, type the **Tab name** (for example Orders) and choose the **Sheet language**.
4. Under **Columns**, choose which column holds what. **Order number** and **Status** are required; the others are
   optional (**Not used**).
5. Choose **Save and sync**. If the tab is empty, Trik writes the header row first.

From then on, every few minutes:

- every new order in Trik gets a row (orders from before the set-up aren't added);
- when Trik confirms, cancels or moves an order, its **Status** cell changes;
- when someone types a new status in a **Status** cell (for example مؤكد, Confirmed, ملغي or Cancelled), Trik moves the
  order too.

If both change the same order between two syncs, the person's change in the sheet wins when that move is allowed.
If it isn't (an unknown word, or a move the order can't make, such as back to **New** from **Delivered**), Trik keeps
its own status, doesn't touch the cell, and shows the order numbers in the store's panel under
**Some status cells have a status Trik doesn't know, or a change that isn't allowed.**

In the store's panel, choose **Sync now** to sync at once, **Open the spreadsheet** to see it, and **Change the
spreadsheet** to choose another one or change the columns.

<a id="custom-store"></a>

## Connect your own store

If you built your own site, your developer connects it to Trik:

1. Go to **Settings** › **Stores**. Next to **Your own store**, type a **Store name** and choose **Create**. The store's
   **API keys and webhooks** page opens. To come back to it later, choose the store in the list, then
   **API keys and webhooks**.
2. Choose **New key**, name it, choose what it can do, and choose **Create**. Copy the key: it is shown once.
3. To be told when Trik confirms or cancels an order, choose **Add an endpoint**, paste your server's https address and
   choose the events. Copy the signing secret: it is shown once.

Your developer finds the details, with examples, in [The store API for developers](./custom-store-api.md).

## Choose what Trik tells the store

Choose a store in the list. Its panel has a **What Trik tells the store** section, where each switch saves straight away
(**Saved.**).

For Shopify:

- **Tag confirmed and cancelled orders**: adds trik-confirmed or trik-cancelled to the order in Shopify.
- **Send fixed addresses**: replaces the order's shipping address when your team or the customer fixes it in Trik,
  keeping the customer's name and phone. An address that was changed in Shopify meanwhile isn't touched.
- **Send changed items**: when items, quantities or the delivery fee change with the customer, Trik edits the order and
  puts removed items back in stock. Shopify doesn't email the customer. An order that was changed there meanwhile isn't
  touched: its timeline in Trik says so. Stores connected before this switch existed choose **Connect again** first.
- **Send what the customer paid**: a deposit or an online payment is recorded on the order. Shopify takes part payments on
  Shopify Plus only: elsewhere the order's note says what is left to collect.
- **Cancel in Shopify too**: cancels the order there and puts the items back in stock. No refund, no email to the
  customer.
- **Mark shipped orders as fulfilled** (off until you turn it on): when an order ships with a tracking number, Trik
  fulfils it in Shopify with the number. Shopify doesn't email the customer. Stores connected before this switch
  existed approve Trik again in Shopify (**Connect again**) for it to work.

For EasyOrders:

- **Update the order status**: sets the order to confirmed or canceled in EasyOrders.
- **Add fixed addresses as a note**: EasyOrders can't edit addresses, so Trik adds a private note.
- **Add changed items as a note**: EasyOrders can't change an order's items either. Edit the order there.
- **Add what the customer paid as a note**: the note says what is left to collect.

For WooCommerce:

- **Update the order status**: sets confirmed orders to Processing and cancelled ones to Cancelled, with a private
  note.
- **Send fixed addresses**: replaces the order's delivery address, and adds a private note. An address that was changed
  there meanwhile isn't touched.
- **Send changed items**: changes the order's items, and WooCommerce adjusts the stock. An order that was changed there
  meanwhile, or that has fees or taxes, isn't touched: its timeline in Trik says so.
- **Add what the customer paid as a note**: a private note and the custom field trik_amount_to_collect say what is left to
  collect.

For Google Sheets:

- **Add new orders to the sheet**: every new order gets a row.
- **Follow status changes made in the sheet**: when someone changes a status cell, Trik moves the order too.

When the items, the address or the amount to collect change in Trik, their cells follow, except a cell somebody edited.

Shopify, WooCommerce and custom stores also send Trik their products, customers and abandoned carts (Shopify and
custom stores directly; WooCommerce through the plugin). The store's panel shows how many under **From the store**.

If the store refuses an update, the order's timeline in Trik says so ("… didn't take the update").

## Import recent orders again (Shopify and WooCommerce)

If the first import didn't finish, or you want to fill a gap, choose the store, then **Import recent orders again**.
Trik shows **The import started.** and the progress under **First import**.

## Disconnect a store

1. Choose the store in **Settings** › **Stores**, then **Disconnect** at the bottom of its panel.
2. Confirm with **Disconnect** (or keep it with **Keep it connected**).

New orders stop arriving and Trik stops updating the store. Orders already in Trik stay. You can also remove Trik's
app from the store's admin.

## What each status means

| Status | What it means |
|---|---|
| **Connected** | Orders arrive and Trik updates the store. |
| **Problem** | It is connected, but Trik can't reach it properly. Choose the store to see why. |
| **Not finished** | Google Sheets: the spreadsheet isn't chosen yet. |
| **App removed** | Trik's app was removed from the store (in the store's admin), so orders stopped arriving. Choose **Connect again** to resume. |
| **Disconnected** | Someone disconnected it in Trik. Connect it again to resume. |

Under **First import**:

| Text | What it means |
|---|---|
| **Not started** | No import has run. |
| **Getting your recent orders ready…** | Shopify is preparing the orders. |
| **Importing… N orders so far** | The import is running. |
| **N orders imported since *date*** | Done. Orders without a phone number are skipped and counted separately. |
| **The import didn't finish.** | Use **Import recent orders again**. |

**Last heard from the store** shows the last time the store sent Trik anything. If it is days old while you have new
orders, the connection is broken. **Last sync** shows the last time Trik reached the store or the sheet without a
problem.

<a id="store-health"></a>

## When a store has a problem

When Trik can't reach a store, a red notice at the top of **Stores** says "… needs attention." with the reason and when
it happened. **See what to do** opens the store. Trik retries by itself; the notice goes away after the next success.

| Message | What to do |
|---|---|
| **The store refused Trik's access. Connect it again.** | The key or approval was removed in the store. Connect it again. |
| **The store asked Trik to slow down. Trik retries by itself.** | Nothing: Trik waits and continues. |
| **Trik couldn't reach the store. Is the site up?** | Check that your site opens. Trik retries. |
| **The store answered with an error. Trik will try again.** | Nothing at first. If it stays, check that your site works. |
| **The store's address redirects somewhere else. Check the address you entered.** | Disconnect and connect again with the final address (for example with or without www). |
| **The key can read but not write. Create a key with Read/Write permissions.** | WooCommerce: create a new key with **Read/Write** and connect again. |
| **Trik couldn't set up the store's webhooks, so new orders may not arrive. Connect it again.** | Connect it again. If it keeps happening, check that your site's security plugin doesn't block the WooCommerce REST API. |
| **Trik can't find that spreadsheet or tab. Check the link and the tab name.** | Choose **Change the spreadsheet** and check both. |
| **The Google account you connected can't open that spreadsheet.** | Share the spreadsheet with that account, or connect another account. |
| **The column set-up is incomplete. Choose the columns again.** | Choose **Change the spreadsheet** and pick the columns, **Order number** and **Status** first. |
| **Trik can't read this store's saved credentials. Connect it again.** | Choose **Connect again**. |
| **Some status cells have a status Trik doesn't know, or a change that isn't allowed.** | Fix the cells of the orders listed. Words Trik knows: New, Confirmed, Ready to ship, Shipped, Delivered, Returned, Cancelled. |

## Common problems

### "That isn't a Shopify store address."

Use the myshopify.com address, for example laila.myshopify.com. You find it in Shopify admin › Settings › Domains.

### "This store is connected to another Trik workspace. Disconnect it there first."

A store (or a spreadsheet) can feed one workspace only. Switch to the other workspace and disconnect it there.

### "Google Sheets isn't set up on this server yet."

Trik's Google connection isn't ready yet. Contact [Trik support](./get-support.md).

### "The store wasn't connected: the approval was cancelled."

You (or Shopify / EasyOrders) closed the approval page. Start again.

### "The connection took too long. Try again." or "Shopify answered for another store. Try again."

Start again from **Settings** › **Stores**, in the same browser, without switching Shopify accounts in between.

### Orders don't arrive any more

Check the store status. **App removed** means someone removed Trik's app in the store: choose **Connect again**. If it
says **Connected** but **Last heard from the store** is old, contact [Trik support](./get-support.md).

### Some orders were skipped in the import

Orders without a phone number can't be confirmed on WhatsApp, so the import skips them.

## Related guides

- [Set up step by step](./guided-setup.md)
- [Confirmation rules](./confirmation-rules.md)
- [The confirmation board](./confirmation-board.md)
- [Orders](./orders.md)
- [Asking customers for their address](./address-capture.md)
- [The store API for developers](./custom-store-api.md)
