<?php
/**
 * Carts shoppers left behind. WooCommerce's REST API has none (a cart lives in the shopper's session until it becomes an
 * order), so the shop sends the cart of a shopper who typed a phone number at checkout, and marks it completed once the
 * order is placed. Nothing is sent for anybody else, and the shopper never waits for Trik.
 *
 * @package Trik
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

/**
 * The cart of this session as Trik's store API takes it, or null without a phone number.
 *
 * @param bool $completed The order was placed.
 * @return array<string, mixed>|null
 */
function trik_wc_cart_payload( bool $completed = false ): ?array {
	if ( ! function_exists( 'WC' ) || null === WC()->session || null === WC()->cart ) {
		return null;
	}
	$phone = (string) WC()->session->get( 'trik_phone', '' );
	if ( '' === $phone ) {
		return null;
	}
	$id = (string) WC()->session->get( 'trik_cart_id', '' );
	if ( '' === $id ) {
		$id = wp_generate_uuid4();
		WC()->session->set( 'trik_cart_id', $id );
	}
	$currency = get_woocommerce_currency();
	$items    = array();
	foreach ( WC()->cart->get_cart() as $line ) {
		$product = $line['data'] ?? null;
		if ( ! $product instanceof WC_Product ) {
			continue;
		}
		$items[] = array(
			'title'      => mb_substr( wp_strip_all_tags( $product->get_name() ), 0, 255 ),
			'quantity'   => max( 1, (int) $line['quantity'] ),
			'unit_price' => trik_wc_minor( (float) $product->get_price(), $currency ),
			'sku'        => '' !== $product->get_sku() ? mb_substr( $product->get_sku(), 0, 100 ) : null,
			'product_id' => (string) $product->get_id(),
		);
	}
	if ( array() === $items && ! $completed ) {
		return null;
	}
	$name  = (string) WC()->session->get( 'trik_name', '' );
	$email = (string) WC()->session->get( 'trik_email', '' );

	return array(
		'external_id'  => $id,
		'phone'        => $phone,
		'name'         => '' !== $name ? mb_substr( $name, 0, 255 ) : null,
		'email'        => '' !== $email ? $email : null,
		'currency'     => $currency,
		'total'        => trik_wc_minor( (float) WC()->cart->get_total( 'edit' ), $currency ),
		'items'        => array_slice( $items, 0, 100 ),
		'recovery_url' => wc_get_cart_url(),
		'completed'    => $completed,
		'updated_at'   => gmdate( 'c' ),
	);
}

/**
 * Sends the cart once the page is made (the "shutdown" action below), so the shopper never waits for Trik. When Trik held a
 * request up a moment ago, the carts of the next minute stay here: each goes out with its next change.
 *
 * @param array<string, mixed>|null $cart The payload, or null for nothing to send.
 */
function trik_wc_push_cart( ?array $cart ): void {
	if ( null === $cart || '' === trik_wc_settings()['api_key'] || ( ! $cart['completed'] && false !== get_transient( 'trik_wc_carts_slow' ) ) ) {
		return;
	}
	// WooCommerce says "cart updated" several times a page: the same cart is sent once.
	$same = md5( (string) wp_json_encode( array_diff_key( $cart, array( 'updated_at' => 1 ) ) ) );
	if ( WC()->session->get( 'trik_sent' ) === $same ) {
		return;
	}
	WC()->session->set( 'trik_sent', $same );
	trik_wc_carts_to_send( $cart );
}

/**
 * The carts of this request, the last state of each.
 *
 * @param array<string, mixed>|null $add One more, or null to take them out.
 * @return list<array<string, mixed>>
 */
function trik_wc_carts_to_send( ?array $add = null ): array {
	static $carts = array();
	if ( null !== $add ) {
		$carts[ $add['external_id'] ] = $add;
		return array();
	}
	$all   = array_values( $carts );
	$carts = array();

	return $all;
}

/** The request is over: the answer is on its way to the shopper (PHP-FPM, LiteSpeed), or, elsewhere, waits a moment once a minute at most. */
function trik_wc_send_carts(): void {
	$carts = trik_wc_carts_to_send();
	$key   = trik_wc_settings()['api_key'];
	if ( array() === $carts || '' === $key ) {
		return;
	}
	foreach ( array( 'fastcgi_finish_request', 'litespeed_finish_request' ) as $finish ) {
		if ( function_exists( $finish ) ) {
			$finish();
			break;
		}
	}
	$from = microtime( true );
	// Not waiting for the answer still waits for the connection, and cURL until its time is up.
	wp_remote_post(
		trik_wc_api_url() . '/v1/store-api/carts',
		array(
			'blocking'    => false,
			'timeout'     => false === get_transient( 'trik_wc_carts_slow' ) ? 3 : 1,
			'redirection' => 0,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $key,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			),
			'body'        => wp_json_encode( array( 'carts' => $carts ) ),
		)
	);
	if ( microtime( true ) - $from > 1.5 ) {
		set_transient( 'trik_wc_carts_slow', 1, MINUTE_IN_SECONDS );
	}
}
add_action( 'shutdown', 'trik_wc_send_carts', 100 ); // after WooCommerce saved the session (20).

/**
 * The shopper typed their details at checkout: remember them for this cart, and send it.
 *
 * @param string $phone As typed.
 * @param string $name  First and last name.
 * @param string $email May be empty.
 */
function trik_wc_checkout_details( string $phone, string $name, string $email ): void {
	$phone = (string) preg_replace( '/[^0-9+]/', '', $phone );
	if ( strlen( $phone ) < 8 || strlen( $phone ) > 20 || '' === trik_wc_settings()['api_key'] || null === WC()->session ) {
		return;
	}
	WC()->session->set( 'trik_phone', $phone );
	WC()->session->set( 'trik_name', trim( sanitize_text_field( $name ) ) );
	WC()->session->set( 'trik_email', sanitize_email( $email ) );
	trik_wc_push_cart( trik_wc_cart_payload() );
}

// Classic checkout: the order review refresh carries the form.
add_action(
	'woocommerce_checkout_update_order_review',
	static function ( $posted ): void {
		parse_str( is_string( $posted ) ? $posted : '', $form );
		$field = static fn ( string $name ): string => is_string( $form[ $name ] ?? null ) ? $form[ $name ] : '';
		trik_wc_checkout_details( $field( 'billing_phone' ), $field( 'billing_first_name' ) . ' ' . $field( 'billing_last_name' ), $field( 'billing_email' ) );
	}
);

// The classic checkout refreshes the review for the address only, and the phone usually comes after it: refresh for the phone too.
add_filter(
	'woocommerce_billing_fields',
	static function ( $fields ) {
		if ( is_array( $fields ) && isset( $fields['billing_phone'] ) && '' !== trik_wc_settings()['api_key'] ) {
			$fields['billing_phone']['class'] = array_merge( (array) ( $fields['billing_phone']['class'] ?? array() ), array( 'update_totals_on_change' ) );
		}
		return $fields;
	}
);

// Block checkout: the address is saved as it is typed.
add_action(
	'woocommerce_store_api_cart_update_customer_from_request',
	static function ( $customer ): void {
		if ( $customer instanceof WC_Customer ) {
			$phone = $customer->get_billing_phone();
			$phone = '' !== $phone ? $phone : $customer->get_shipping_phone();
			trik_wc_checkout_details( $phone, $customer->get_billing_first_name() . ' ' . $customer->get_billing_last_name(), $customer->get_billing_email() );
		}
	}
);

// The cart changed after the phone was known.
add_action(
	'woocommerce_cart_updated',
	static function (): void {
		if ( function_exists( 'WC' ) && null !== WC()->session && WC()->session->get( 'trik_phone' ) ) {
			trik_wc_push_cart( trik_wc_cart_payload() );
		}
	}
);

/** The order was placed: the cart is no longer left behind. */
function trik_wc_cart_done(): void {
	trik_wc_push_cart( trik_wc_cart_payload( true ) );
	if ( function_exists( 'WC' ) && null !== WC()->session ) {
		WC()->session->__unset( 'trik_cart_id' );
		WC()->session->__unset( 'trik_phone' );
	}
}
add_action( 'woocommerce_checkout_order_processed', 'trik_wc_cart_done', 10, 0 );
add_action( 'woocommerce_store_api_checkout_order_processed', 'trik_wc_cart_done', 10, 0 );
