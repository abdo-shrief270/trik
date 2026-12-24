# Trik for WooCommerce, the WordPress plugin

`trik-woocommerce/` is the plugin, exactly as sellers get it. Everything else here is for building and checking it.

| File | What it does |
|---|---|
| `includes/connect.php` | "Connect to Trik" (authorization code with PKCE), "I have a key", disconnecting |
| `includes/page.php` | Trik's page: the day, a broken connection, the shop's two switches |
| `includes/orders.php` | The Confirmation column and the box on an order, for both ways WooCommerce keeps orders |
| `includes/storefront.php` | "Confirm on WhatsApp" on the thank-you page, the WhatsApp button |
| `includes/carts.php` | Carts left behind |
| `includes/api.php`, `settings.php`, `words.php`, `money.php` | Calls to Trik, the one option, small pieces of the pages |
| `uninstall.php` | Revokes the key and removes everything it kept |

**Rules:** the key never leaves the shop's server; no page of the shop or the admin waits for Trik; nothing is loaded from another site; every text goes
through gettext in both languages; what Trik answers is escaped like anything else from outside.

```bash
composer install && composer check   # WordPress coding standards, escaping, nonces, PHP 8.1 and up
php tests/plugin.php                 # the plugin's own rules, without WordPress
./i18n.sh                            # after changing a text: the .pot, the Arabic .po (translate the new ones) and its .mo
node build.mjs                       # dist/trik-woocommerce-<version>.zip, the same bytes every time
```

**Trying it.** A throwaway WordPress with https and WooCommerce, and in its `wp-config.php` the local API and app:

```php
define( 'TRIK_WC_API_URL', 'http://api:8080' );
define( 'TRIK_WC_APP_URL', 'http://localhost:3000' );
```

Trik refuses sites on a private network (`App\Support\Http\SafeUrl`), so connecting a local site needs that check replaced in the local API, never in
the code. Walk through: connect, an order through the classic and the block checkout, the thank-you page with a classic theme (Storefront) and a block theme,
the orders list with its own tables and with posts, an order, Trik stopped, disconnect, delete, and an update from the version before.

`--trik-bottom` (CSS) lifts the WhatsApp button for a theme with a bar at the bottom of a phone; Storefront is handled.

Releasing and support: `docs/runbooks/wordpress-plugin.md`.
