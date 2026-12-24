<?php
/**
 * The plugin was deleted: its key stops working in Trik (when Trik can be reached), and everything it kept here is removed. Orders,
 * customers and WooCommerce's own settings are not touched.
 *
 * @package Trik
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/** One site's leftovers. */
function trik_wc_uninstall_site(): void {
	global $wpdb;
	$saved = get_option( 'trik_woocommerce', array() );
	$saved = is_array( $saved ) ? $saved : array();
	if ( ! empty( $saved['api_key'] ) ) {
		$base = defined( 'TRIK_WC_API_URL' ) ? (string) TRIK_WC_API_URL : (string) ( $saved['api_url'] ?? '' );
		wp_remote_request(
			untrailingslashit( '' !== $base ? $base : 'https://api.trik.chat' ) . '/v1/store-pages/connection',
			array(
				'method'      => 'DELETE',
				'timeout'     => 5,
				'redirection' => 0,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $saved['api_key'],
					'Accept'        => 'application/json',
				),
			)
		);
	}
	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a one-time clean-up.
	if ( ! empty( $saved['rest_key_id'] ) ) {
		$wpdb->delete(
			$wpdb->prefix . 'woocommerce_api_keys',
			array(
				'key_id'      => (int) $saved['rest_key_id'],
				'description' => 'Trik',
			),
			array( '%d', '%s' )
		);
		if ( function_exists( 'wc_get_webhook' ) ) { // the webhooks Trik registered with that key.
			foreach ( $wpdb->get_col( "SELECT webhook_id FROM {$wpdb->prefix}wc_webhooks WHERE name LIKE 'Trik: %'" ) as $id ) {
				$webhook = wc_get_webhook( (int) $id );
				if ( null !== $webhook ) {
					$webhook->delete( true );
				}
			}
		}
	}
	delete_option( 'trik_woocommerce' );
	wp_clear_scheduled_hook( 'trik_wc_refresh' );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_trik_wc_' ) . '%', $wpdb->esc_like( '_transient_timeout_trik_wc_' ) . '%' ) );
	// phpcs:enable
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $trik_wc_site ) {
		switch_to_blog( (int) $trik_wc_site );
		trik_wc_uninstall_site();
		restore_current_blog();
	}
} else {
	trik_wc_uninstall_site();
}
