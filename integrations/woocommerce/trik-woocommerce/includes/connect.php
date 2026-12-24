<?php
/**
 * Connecting the shop to Trik (drawing WC2): one button and one approval in Trik, or a key pasted by hand; and disconnecting.
 *
 * The button is OAuth's authorization code with PKCE. This server keeps a random `verifier` and a `state` for ten minutes, for
 * the person who pressed it; the browser carries only the verifier's hash. The seller approves in Trik, signed in there, and comes back
 * with a one-time code, which this server swaps for the store API key. The key is in no address, page or log.
 *
 * @package Trik
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

/** The plugin's page: where Trik sends the seller back, exactly this address. */
function trik_wc_page_url(): string {
	return admin_url( 'admin.php?page=' . TRIK_WC_PAGE );
}

/**
 * A message for the person's next look at the page (never in the address).
 *
 * @param string $text What it says.
 * @param string $type success or error.
 */
function trik_wc_notice( string $text, string $type = 'error' ): void {
	set_transient(
		'trik_wc_notice_' . get_current_user_id(),
		array(
			'text' => $text,
			'type' => $type,
		),
		5 * MINUTE_IN_SECONDS
	);
}

/** Back to the plugin's page, clean. */
function trik_wc_go_back(): void {
	wp_safe_redirect( trik_wc_page_url() );
	exit;
}

/**
 * The start of every handler below: the nonce and who may.
 *
 * @param string $action The nonce's action.
 */
function trik_wc_guard( string $action ): void {
	if ( ! trik_wc_allowed() ) {
		wp_die( esc_html__( 'You need to manage WooCommerce to do this.', 'trik-woocommerce' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( $action );
}

/**
 * Random, for a verifier or a state.
 *
 * @param int $bytes How many.
 */
function trik_wc_random( int $bytes ): string {
	return rtrim( strtr( base64_encode( random_bytes( $bytes ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url, as PKCE asks.
}

/** Trik only talks to a shop over https, so the button needs it. */
function trik_wc_has_https(): bool {
	return 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ) && 'https' === wp_parse_url( admin_url(), PHP_URL_SCHEME );
}

// "Connect to Trik".
add_action(
	'admin_post_trik_wc_connect',
	static function (): void {
		trik_wc_guard( 'trik_wc_connect' );
		if ( ! trik_wc_has_https() ) {
			trik_wc_notice( __( 'Trik connects to shops with a secure address (https) only. Turn on https for your site, then try again.', 'trik-woocommerce' ) );
			trik_wc_go_back();
		}
		$verifier = trik_wc_random( 48 );
		$state    = trik_wc_random( 32 );
		set_transient(
			'trik_wc_connect_' . get_current_user_id(),
			array(
				'verifier' => $verifier,
				'state'    => $state,
			),
			10 * MINUTE_IN_SECONDS
		);
		$to = trik_wc_app_url() . '/connect/woocommerce?' . http_build_query(
			array(
				'site'      => home_url(),
				'return'    => trik_wc_page_url(),
				'state'     => $state,
				'challenge' => rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url, as PKCE asks.
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
		wp_redirect( $to, 302, 'Trik' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Trik's own app, a constant.
		exit;
	}
);

/** The seller came back from Trik (before anything of the page is printed): swap the code, and clean the address. */
function trik_wc_maybe_return(): void {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- `state` is the proof that this person started it here.
	if ( ! isset( $_GET['trik_code'], $_GET['trik_state'] ) || ! is_string( $_GET['trik_code'] ) || ! is_string( $_GET['trik_state'] ) || ! trik_wc_allowed() ) {
		return;
	}
	$code  = sanitize_text_field( wp_unslash( $_GET['trik_code'] ) );
	$state = sanitize_text_field( wp_unslash( $_GET['trik_state'] ) );
	// phpcs:enable
	$slot    = 'trik_wc_connect_' . get_current_user_id();
	$pending = get_transient( $slot );
	delete_transient( $slot ); // one try, whatever comes of it.
	if ( ! is_array( $pending ) || ! hash_equals( (string) $pending['state'], $state ) || 1 !== preg_match( '/^[A-Za-z0-9]{48}$/D', $code ) ) {
		trik_wc_notice( __( 'That approval is too old, or was started in another browser. Press Connect to Trik again.', 'trik-woocommerce' ) );
		trik_wc_go_back();
	}

	$rest   = trik_wc_create_rest_key();
	$answer = null === $rest ? array(
		'status' => -1,
		'data'   => array(),
		'code'   => '',
	) : trik_wc_call(
		'POST',
		'/v1/commerce/woocommerce/plugin/connect',
		array(
			'code'            => $code,
			'verifier'        => (string) $pending['verifier'],
			'site'            => home_url(),
			'name'            => mb_substr( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), 0, 120 ),
			'consumer_key'    => $rest['key'],
			'consumer_secret' => $rest['secret'],
		),
		20
	);
	$key    = (string) ( $answer['data']['key'] ?? '' );
	if ( 201 !== $answer['status'] || ! trik_wc_is_key( $key ) ) {
		if ( null !== $rest ) {
			trik_wc_delete_rest_key( $rest['id'] );
		}
		trik_wc_notice(
			match ( true ) {
				'store-connected-elsewhere' === $answer['code'] => __( 'This shop is connected to another Trik workspace. Disconnect it there first.', 'trik-woocommerce' ),
				'connect-expired' === $answer['code'] => __( 'That approval is too old, or was started in another browser. Press Connect to Trik again.', 'trik-woocommerce' ),
				'forbidden' === $answer['code'] => __( 'The person who approved can\'t connect shops to that workspace any more.', 'trik-woocommerce' ),
				default => __( 'Trik can\'t be reached right now. Try again in a few minutes.', 'trik-woocommerce' ),
			}
		);
		trik_wc_go_back();
	}

	$before = trik_wc_settings_now()['rest_key_id'];
	if ( $before > 0 ) {
		trik_wc_delete_rest_key( $before ); // connected again: Trik uses the new one.
	}
	trik_wc_save(
		array(
			'api_key'     => $key,
			'rest_key_id' => $rest['id'],
			'workspace'   => mb_substr( sanitize_text_field( (string) ( $answer['data']['workspace']['name'] ?? '' ) ), 0, 120 ),
		)
	);
	delete_transient( 'trik_wc_lookup' );
	trik_wc_summary();
	trik_wc_notice( __( 'Your shop is connected. The orders of the last 90 days are on their way to Trik.', 'trik-woocommerce' ), 'success' );
	trik_wc_go_back();
}

/**
 * A Read/Write WooCommerce REST key for Trik, as WooCommerce's own approval page makes one. Listed in WooCommerce › Settings ›
 * Advanced › REST API as "Trik", where it can be revoked.
 *
 * @return array{id: int, key: string, secret: string}|null
 */
function trik_wc_create_rest_key(): ?array {
	global $wpdb;
	$key    = 'ck_' . wc_rand_hash();
	$secret = 'cs_' . wc_rand_hash();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WooCommerce has no function for it (WC_Auth::create_keys is protected).
	$done = $wpdb->insert(
		$wpdb->prefix . 'woocommerce_api_keys',
		array(
			'user_id'         => get_current_user_id(),
			'description'     => 'Trik',
			'permissions'     => 'read_write',
			'consumer_key'    => wc_api_hash( $key ),
			'consumer_secret' => $secret,
			'truncated_key'   => substr( $key, -7 ),
		),
		array( '%d', '%s', '%s', '%s', '%s', '%s' )
	);

	return 1 === $done ? array(
		'id'     => (int) $wpdb->insert_id,
		'key'    => $key,
		'secret' => $secret,
	) : null;
}

/**
 * Deletes the key made for Trik: its access to the shop's orders ends at once.
 *
 * @param int $id The key's id.
 */
function trik_wc_delete_rest_key( int $id ): void {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- as above.
	$wpdb->delete(
		$wpdb->prefix . 'woocommerce_api_keys',
		array(
			'key_id'      => $id,
			'description' => 'Trik',
		),
		array( '%d', '%s' )
	);
}

/** Deletes the webhooks Trik registered when this plugin connected the shop: nobody listens to them any more. */
function trik_wc_delete_webhooks(): void {
	$ids = WC_Data_Store::load( 'webhook' )->search_webhooks(
		array(
			'search' => 'Trik: ',
			'limit'  => 50,
		)
	);
	foreach ( $ids as $id ) {
		$webhook = wc_get_webhook( $id );
		if ( null !== $webhook && str_starts_with( $webhook->get_name(), 'Trik: ' ) ) {
			$webhook->delete( true );
		}
	}
}

// "I have a key": as before 0.2.0, a key made in Trik › Settings › Stores.
add_action(
	'admin_post_trik_wc_key',
	static function (): void {
		trik_wc_guard( 'trik_wc_key' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- trik_wc_guard() checked it.
		$key = sanitize_text_field( wp_unslash( $_POST['trik_key'] ?? '' ) );
		$url = esc_url_raw( trim( sanitize_text_field( wp_unslash( $_POST['trik_url'] ?? '' ) ) ), array( 'https' ) );
		// phpcs:enable
		$changes = array( 'api_url' => '' !== $url ? $url : TRIK_WC_DEFAULT_API );
		if ( '' !== $key && ! trik_wc_is_key( $key ) ) {
			trik_wc_notice( __( 'That is not a Trik store API key.', 'trik-woocommerce' ) );
			trik_wc_go_back();
		}
		$saved = trik_wc_settings();
		if ( '' === $key && '' !== $saved['api_key'] && untrailingslashit( $changes['api_url'] ) !== untrailingslashit( $saved['api_url'] ) ) {
			trik_wc_notice( __( 'To change the address, paste the key again too: a saved key is never sent to a new address.', 'trik-woocommerce' ) );
			trik_wc_go_back();
		}
		if ( '' !== $key ) { // an empty field keeps the saved key: it is never shown again.
			$changes['api_key']   = $key;
			$changes['workspace'] = '';
		}
		trik_wc_save( $changes );
		delete_transient( 'trik_wc_lookup' );
		trik_wc_summary();
		trik_wc_notice( __( 'Saved.', 'trik-woocommerce' ), 'success' );
		trik_wc_go_back();
	}
);

/**
 * Ends the connection here and, when Trik can be reached, there. The shop's switches go off with it.
 *
 * @return bool Whether the key has ended in Trik too.
 */
function trik_wc_disconnect(): bool {
	$settings = trik_wc_settings();
	$ended    = '' === $settings['api_key'] || in_array( trik_wc_call( 'DELETE', '/v1/store-pages/connection', null, 5 )['status'], array( 200, 401 ), true ); // 401: it had ended already.
	if ( $settings['rest_key_id'] > 0 ) {
		trik_wc_delete_rest_key( $settings['rest_key_id'] );
		trik_wc_delete_webhooks();
	}
	trik_wc_save(
		array(
			'api_key'     => '',
			'rest_key_id' => 0,
			'workspace'   => '',
			'thank_you'   => false,
			'button'      => false,
			'pages'       => false,
			'phone'       => '',
			'phone_on'    => false,
		)
	);
	delete_transient( 'trik_wc_lookup' );
	wp_clear_scheduled_hook( 'trik_wc_refresh' );

	return $ended;
}

add_action(
	'admin_post_trik_wc_disconnect',
	static function (): void {
		trik_wc_guard( 'trik_wc_disconnect' );
		if ( trik_wc_disconnect() ) {
			trik_wc_notice( __( 'Your shop is disconnected from Trik.', 'trik-woocommerce' ), 'success' );
		} else {
			trik_wc_notice( __( 'Your shop is disconnected here, but Trik can\'t be reached. Disconnect it in Trik too: Settings › Stores.', 'trik-woocommerce' ) );
		}
		trik_wc_go_back();
	}
);
