<?php
/**
 * What the plugin keeps: one option, the same one since 0.1.0 (an install from then keeps its key and its carts).
 *
 * @package Trik
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

/**
 * The settings, with a default for whatever an older version never saved.
 *
 * - api_url, api_key: Trik's address and the store API key (0.1.x has only these two).
 * - rest_key_id:      the WooCommerce REST key made for Trik by "Connect to Trik"; 0 when the store was connected by hand.
 * - workspace:        the Trik workspace the shop is connected to, to show.
 * - thank_you, button: the shop's two switches, off until someone turns them on.
 * - pages:            whether Trik answers this key about the shop's day and orders (an older key only sends carts).
 * - phone, phone_on:  the shop's WhatsApp number (digits) and whether it is connected, as Trik said last.
 *
 * @return array{api_url: string, api_key: string, rest_key_id: int, workspace: string, thank_you: bool, button: bool, pages: bool, phone: string, phone_on: bool}
 */
function trik_wc_settings(): array {
	$saved = get_option( TRIK_WC_OPTION, array() );
	$saved = is_array( $saved ) ? $saved : array();

	return array(
		'api_url'     => ! empty( $saved['api_url'] ) ? (string) $saved['api_url'] : TRIK_WC_DEFAULT_API,
		'api_key'     => ! empty( $saved['api_key'] ) ? (string) $saved['api_key'] : '',
		'rest_key_id' => (int) ( $saved['rest_key_id'] ?? 0 ),
		'workspace'   => (string) ( $saved['workspace'] ?? '' ),
		'thank_you'   => ! empty( $saved['thank_you'] ),
		'button'      => ! empty( $saved['button'] ),
		'pages'       => ! empty( $saved['pages'] ),
		'phone'       => (string) ( $saved['phone'] ?? '' ),
		'phone_on'    => ! empty( $saved['phone_on'] ),
	);
}

/**
 * The settings as they are saved now: a call to Trik takes seconds, and meanwhile somebody may have connected or disconnected.
 *
 * @return array{api_url: string, api_key: string, rest_key_id: int, workspace: string, thank_you: bool, button: bool, pages: bool, phone: string, phone_on: bool}
 */
function trik_wc_settings_now(): array {
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( TRIK_WC_OPTION, 'options' );

	return trik_wc_settings();
}

/**
 * Saves some of the settings and keeps the others.
 *
 * @param array<string, mixed> $changes Keys of trik_wc_settings().
 * @param string|null          $key     What Trik said with this key: nothing is saved when the shop has another one by now.
 */
function trik_wc_save( array $changes, ?string $key = null ): void {
	$now = trik_wc_settings_now();
	if ( null !== $key && $key !== $now['api_key'] ) {
		return;
	}
	update_option( TRIK_WC_OPTION, array_merge( $now, array_intersect_key( $changes, $now ) ) );
}

/** Trik's API, without a slash at the end. TRIK_WC_API_URL in wp-config.php wins (development). */
function trik_wc_api_url(): string {
	return untrailingslashit( defined( 'TRIK_WC_API_URL' ) ? (string) TRIK_WC_API_URL : trik_wc_settings()['api_url'] );
}

/** Trik's app, where the seller signs in and approves. TRIK_WC_APP_URL in wp-config.php wins (development). */
function trik_wc_app_url(): string {
	return untrailingslashit( defined( 'TRIK_WC_APP_URL' ) ? (string) TRIK_WC_APP_URL : TRIK_WC_DEFAULT_APP );
}

/**
 * Whether this looks like a store API key, before it is saved or sent.
 *
 * @param string $key What was pasted, or what Trik answered.
 */
function trik_wc_is_key( string $key ): bool {
	return 1 === preg_match( '/^trk_live_[0-9a-f]{8}_[A-Za-z0-9]{40}$/D', $key );
}

/** Whether the person may use Trik's page, the column and the box (and WooCommerce is there: WordPress before 6.5 doesn't see to it). */
function trik_wc_allowed(): bool {
	return function_exists( 'WC' ) && current_user_can( 'manage_woocommerce' );
}
