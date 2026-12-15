=== Trik for WooCommerce ===
Tags: whatsapp, abandoned cart, cod
Requires at least: 6.4
Tested up to: 6.7
Requires PHP: 8.1
Stable tag: 0.1.0
License: MIT

Sends abandoned carts to Trik (trik.chat), so the seller can follow them up on WhatsApp.

== Description ==

Connecting a WooCommerce store to Trik needs no plugin: Trik reads orders, customers and products through
WooCommerce's REST API and webhooks (Trik › Settings › Stores › WooCommerce).

This plugin adds the one thing the REST API cannot give: carts that were not turned into orders. When a shopper types
a phone number at checkout, the plugin sends their cart (items, total, name, phone, email and a link back to the cart)
to Trik's store API, and marks it completed when the order is placed.

== Installation ==

1. In Trik: Settings › Stores › your WooCommerce store › API keys › New key, with the `carts:write` scope. Copy the
   key (it is shown once).
2. Upload the `trik-woocommerce` folder to `wp-content/plugins/` and activate it.
3. WordPress › Settings › Trik: paste the key and save.

== Privacy ==

Only the cart of a shopper who typed a phone number at checkout is sent, over HTTPS, to the Trik workspace that owns
the key. Nothing is sent for other visitors. Trik deletes carts with the customer's data on a privacy request.
