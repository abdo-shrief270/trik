=== Trik for WooCommerce ===
Contributors: trikchat
Tags: whatsapp, cash on delivery, order confirmation, abandoned cart, woocommerce
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.2.0
License: MIT
License URI: https://opensource.org/license/mit

Confirm cash on delivery orders on WhatsApp before you ship, and see each order's confirmation inside WordPress.

== Description ==

Trik (trik.chat) asks every cash on delivery customer on WhatsApp, from your own number, before you ship. This plugin puts Trik
inside your WordPress, in Arabic and English:

* **Connect with one button.** Approve once in Trik; no key to copy.
* **Your day on one page:** orders, confirmed, needs a call, cancelled, and whether everything is connected.
* **Each order's confirmation** in the orders list and in a box on the order: who confirmed and when, the refusal risk, the address,
  and buttons to open the chat, call, or send the message again.
* **"Confirm on WhatsApp" on the thank-you page**, for cash on delivery orders (off until you turn it on).
* **A WhatsApp button** in your shop (off until you turn it on).
* **Carts left behind:** the carts of shoppers who typed a phone number at checkout and didn't order.

It works with both checkouts (classic and blocks), with both ways WooCommerce keeps orders, and with page caching. Your shop never
waits for Trik: when Trik can't be reached, everything else works as usual.

You need a Trik account. Trik's page inside WordPress is opened to shops step by step.

== Installation ==

1. In Trik: Settings › Stores › WooCommerce › Download the WordPress plugin.
2. In WordPress: Plugins › Add New Plugin › Upload Plugin, choose the file, install and activate it.
3. Open **Trik** in the menu and press **Connect to Trik**. Sign in to Trik if you are asked to, and approve.

Already have a store API key from Trik? Choose **I have a key** and paste it. An install from before 0.2.0 keeps its key and goes on
sending carts; connect once to see your orders in WordPress too.

Your site needs a secure address (https).

== Frequently Asked Questions ==

= Who can see Trik in WordPress? =

People who can manage WooCommerce (administrators and shop managers).

= How do I disconnect? =

Trik › Disconnect, or delete the plugin. Trik's key and its access to your shop end at once. In Trik you can do the same from
Settings › Stores.

= Does it slow my shop down? =

No. The two things shoppers see are plain links, without scripts. Nothing on your shop's pages waits for Trik.

== External services ==

This plugin connects to Trik (https://trik.chat), the service that confirms your orders on WhatsApp. It is what the plugin is for, and
nothing is sent before you connect your shop. Terms: https://trik.chat/terms. Privacy: https://trik.chat/privacy.

What is sent, always from your server over https:

* **When you connect:** your site's address and name, and a WooCommerce REST API key made for Trik, with which Trik reads your
  orders, products and customers and updates your orders.
* **When you open Trik's page, your orders list or an order:** the numbers (ids) of the orders on the screen, to show their confirmation.
* **When a shopper types a phone number at checkout:** the cart (products, total), the name, phone and email they typed, and a
  link back to the cart; and that it became an order. Nothing is sent for other visitors.
* **When a customer taps "Confirm on WhatsApp":** the order's number. They then go to WhatsApp (wa.me).

The WhatsApp button and "Confirm on WhatsApp" are links to wa.me, a service of WhatsApp LLC (https://www.whatsapp.com/legal).

== Privacy ==

The plugin sets no cookies, loads nothing from other sites and doesn't follow visitors. It keeps in your site: Trik's key, your
WhatsApp number, your choices, and each order's last confirmation for one minute. Deleting the plugin deletes them. Trik deletes a
customer's carts and orders on a privacy request.

A text you can add to your privacy policy: "We use Trik (trik.chat) to confirm orders on WhatsApp. When you type your phone number at checkout
we share your name, phone number, email address and cart with Trik, so we can confirm your order or help you complete it."

== Changelog ==

= 0.2.0 =
* Connect with one button, instead of copying a key.
* Trik's page: your day, the orders that need a call, the connection, carts left behind.
* The confirmation in the orders list and on each order.
* "Confirm on WhatsApp" on the thank-you page and a WhatsApp button, each off until you turn it on.
* Carts from the block checkout too, sent after the shopper has the page, so checkout never waits for Trik.
* A saved key is never sent to a new Trik address: paste it again to change the address.
* Arabic.

= 0.1.1 =
* Amounts in currencies with three decimals.

= 0.1.0 =
* Carts left behind.

== Upgrade Notice ==

= 0.2.0 =
Your key and carts keep working. Open Trik in the menu and connect once to see your orders' confirmation in WordPress.
