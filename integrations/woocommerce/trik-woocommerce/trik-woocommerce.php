<?php
/**
 * Plugin Name:       Trik for WooCommerce
 * Plugin URI:        https://trik.chat/help/connect-store
 * Description:       Confirm cash on delivery orders on WhatsApp before you ship: Trik's day view and each order's confirmation inside WordPress, "Confirm on WhatsApp" after checkout, a WhatsApp button, and the carts shoppers left behind.
 * Version:           0.2.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * Author:            Trik
 * Author URI:        https://trik.chat
 * License:           MIT
 * License URI:       https://opensource.org/license/mit
 * Text Domain:       trik-woocommerce
 * Domain Path:       /languages
 * WC requires at least: 8.2
 * WC tested up to:   10.4
 *
 * Everything that talks to Trik goes from the shop's own server, with a store API key the browser never sees. No code, font or
 * image is loaded from anywhere else, no shopper is tracked, and the shop works the same when Trik can't be reached.
 *
 * @package Trik
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

const TRIK_WC_VERSION     = '0.2.0';
const TRIK_WC_OPTION      = 'trik_woocommerce';
const TRIK_WC_PAGE        = 'trik-woocommerce';
const TRIK_WC_DEFAULT_API = 'https://api.trik.chat';
const TRIK_WC_DEFAULT_APP = 'https://app.trik.chat';
const TRIK_WC_FILE        = __FILE__;

require_once __DIR__ . '/includes/money.php';
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/api.php';
require_once __DIR__ . '/includes/carts.php';
require_once __DIR__ . '/includes/storefront.php';

if ( is_admin() ) {
	require_once __DIR__ . '/includes/words.php';
	require_once __DIR__ . '/includes/connect.php';
	require_once __DIR__ . '/includes/page.php';
	require_once __DIR__ . '/includes/orders.php';
}

// HPOS (custom order tables) and the block checkout: the plugin reads orders through WooCommerce's own functions only.
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action(
	'init',
	static function (): void {
		load_plugin_textdomain( 'trik-woocommerce', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}
);

// Every Arabic a shop may run in (ar, ary, arq…) reads the one Arabic translation.
add_filter(
	'load_textdomain_mofile',
	static function ( $mofile, $domain ) {
		if ( 'trik-woocommerce' === $domain && ! is_readable( (string) $mofile ) && 1 === preg_match( '/-ar[a-z]?(_[A-Z]{2})?\.mo$/', (string) $mofile ) ) {
			return __DIR__ . '/languages/trik-woocommerce-ar.mo';
		}
		return $mofile;
	},
	10,
	2
);

register_deactivation_hook(
	__FILE__,
	static function (): void {
		wp_clear_scheduled_hook( 'trik_wc_refresh' );
	}
);
