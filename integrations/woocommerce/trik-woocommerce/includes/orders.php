<?php
/**
 * The confirmation of each order inside WooCommerce: one column in the orders list (drawing WC4) and a box on an order (SH6), for
 * both ways WooCommerce keeps orders (its own tables and the old posts).
 *
 * The list never waits for Trik: the page prints at once with what was asked in the last minute, and the script asks for the
 * rest in one request for the whole page. With Trik away the cells show a dash and everything else works.
 *
 * @package Trik
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

const TRIK_WC_COLUMN     = 'trik_confirmation';
const TRIK_WC_LOOKUP_TTL = MINUTE_IN_SECONDS;

/** Whether this person sees Trik on the orders: allowed, and Trik answers this shop's key about them. */
function trik_wc_on_orders(): bool {
	$settings = trik_wc_settings();

	return '' !== $settings['api_key'] && $settings['pages'] && trik_wc_allowed();
}

/**
 * What Trik said about these orders in the last minute, asking (once) for the ones it hasn't. Null: Trik could not be asked.
 *
 * @param int[] $ids  At most 50 are asked.
 * @param bool  $fresh Ask again even for the ones known.
 * @return array<int, array<mixed>>|null
 */
function trik_wc_lookup( array $ids, bool $fresh = false ): ?array {
	$known = trik_wc_known();
	$out   = $fresh ? array() : array_intersect_key( $known, array_flip( $ids ) );
	$ask   = array_values( array_slice( array_diff( $ids, array_keys( $out ) ), 0, 50 ) );
	if ( array() === $ask ) {
		return array_map( static fn ( array $e ): array => $e['order'], $out );
	}
	if ( ! $fresh && false !== get_transient( 'trik_wc_down' ) ) {
		return null; // it didn't answer a moment ago: don't make every page wait for the same silence.
	}
	$answer = trik_wc_call( 'POST', '/v1/store-pages/orders/lookup', array( 'external_ids' => array_map( strval( ... ), $ask ) ), 6 );
	if ( 200 !== $answer['status'] ) {
		set_transient( 'trik_wc_down', 1, 20 );
		return null;
	}
	foreach ( $answer['data'] as $order ) {
		if ( is_array( $order ) && isset( $order['external_id'] ) ) {
			$entry = array(
				'at'    => time(),
				'order' => $order,
			);

			$known[ (int) $order['external_id'] ] = $entry;
			$out[ (int) $order['external_id'] ]   = $entry;
		}
	}
	set_transient( 'trik_wc_lookup', array_slice( $known, -300, null, true ), TRIK_WC_LOOKUP_TTL );

	return array_map( static fn ( array $e ): array => $e['order'], $out );
}

/**
 * The answers less than a minute old, by order id: one entry for the whole list, so a page of orders reads it once.
 *
 * @return array<int, array{at: int, order: array<mixed>}>
 */
function trik_wc_known(): array {
	$kept = get_transient( 'trik_wc_lookup' );

	return is_array( $kept ) ? array_filter( $kept, static fn ( $e ): bool => is_array( $e ) && ( $e['at'] ?? 0 ) > time() - TRIK_WC_LOOKUP_TTL ) : array();
}

/**
 * The column's chip.
 *
 * @param array<mixed> $order Trik's answer for one order.
 */
function trik_wc_cell( array $order ): string {
	ob_start();
	if ( ! empty( $order['found'] ) ) {
		trik_wc_chip( trik_wc_say( $order['confirmation']['label'] ?? null ), (string) ( $order['confirmation']['tone'] ?? '' ) );
	} else {
		echo '<span class="trik-none" aria-label="' . esc_attr__( 'Not in Trik', 'trik-woocommerce' ) . '">–</span>';
	}

	return (string) ob_get_clean();
}

/**
 * Adds the column at the end, after the total.
 *
 * @param mixed $columns WooCommerce's columns.
 * @return mixed
 */
function trik_wc_add_column( $columns ) {
	if ( is_array( $columns ) && trik_wc_on_orders() ) {
		$label = '<span class="trik-col">' . esc_html__( 'Confirmation', 'trik-woocommerce' ) . '</span>';
		$at    = array_search( 'order_total', array_keys( $columns ), true );
		$after = false === $at ? count( $columns ) : $at + 1;

		return array_slice( $columns, 0, $after, true ) + array( TRIK_WC_COLUMN => $label ) + array_slice( $columns, $after, null, true );
	}
	return $columns;
}
add_filter( 'manage_woocommerce_page_wc-orders_columns', 'trik_wc_add_column', 20 );
add_filter( 'manage_edit-shop_order_columns', 'trik_wc_add_column', 20 );

/**
 * One cell: what is known, or a place the script fills.
 *
 * @param mixed $column Which column.
 * @param mixed $order  The order, or its id.
 */
function trik_wc_print_cell( $column, $order ): void {
	static $known = null;
	if ( TRIK_WC_COLUMN !== $column ) {
		return;
	}
	$known = $known ?? trik_wc_known();
	$id    = $order instanceof WC_Order ? $order->get_id() : absint( $order );
	if ( isset( $known[ $id ] ) ) {
		echo trik_wc_cell( $known[ $id ]['order'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped as it is built.
	} else {
		printf( '<span class="trik-cell" data-trik-order="%d"><span class="trik-none">…</span></span>', (int) $id );
	}
}
add_action( 'manage_woocommerce_page_wc-orders_custom_column', 'trik_wc_print_cell', 10, 2 );
add_action( 'manage_shop_order_posts_custom_column', 'trik_wc_print_cell', 10, 2 );

add_action(
	'wp_ajax_trik_wc_orders',
	static function (): void {
		trik_wc_ajax_guard();
		$ids = array_values( array_unique( array_filter( array_map( absint( ... ), explode( ',', sanitize_text_field( wp_unslash( $_POST['ids'] ?? '' ) ) ) ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- trik_wc_ajax_guard() checked it.
		$all = trik_wc_lookup( $ids );
		if ( null === $all ) {
			wp_send_json_error();
		}
		wp_send_json_success( array( 'cells' => (object) array_map( trik_wc_cell( ... ), $all ) ) );
	}
);

/** The screens of WooCommerce's orders: the list and one order, for both ways it keeps them. */
function trik_wc_order_screen(): string {
	return function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
}

add_action(
	'admin_enqueue_scripts',
	static function (): void {
		$screen = get_current_screen();
		if ( null !== $screen && in_array( $screen->id, array( trik_wc_order_screen(), 'edit-shop_order' ), true ) && trik_wc_on_orders() ) {
			trik_wc_admin_assets();
		}
	}
);

/**
 * What the box on an order holds until the script fills it.
 *
 * @param mixed $post_or_order The post (old way) or the order (its own tables).
 */
function trik_wc_print_box( $post_or_order ): void {
	$order = $post_or_order instanceof WP_Post ? wc_get_order( $post_or_order->ID ) : $post_or_order;
	if ( $order instanceof WC_Order && $order->get_id() > 0 && 'auto-draft' !== $order->get_status() ) {
		printf( '<div class="trik trik-box" data-trik-box="%d" aria-live="polite" aria-busy="true"><p class="trik-sub">%s</p></div>', (int) $order->get_id(), esc_html__( 'Asking Trik…', 'trik-woocommerce' ) );
	} else {
		echo '<div class="trik trik-box"><p class="trik-sub">' . esc_html__( 'Save the order first: it reaches Trik by itself.', 'trik-woocommerce' ) . '</p></div>';
	}
}

add_action(
	'add_meta_boxes',
	static function ( $screen ): void {
		global $wp_meta_boxes;
		if ( trik_wc_order_screen() !== $screen || ! trik_wc_on_orders() ) {
			return;
		}
		add_meta_box( 'trik-order', 'Trik', 'trik_wc_print_box', $screen, 'side', 'high' );
		// "Can I ship this?" belongs next to the order's actions, not under everything else (a person's own order of boxes still wins).
		$side = $wp_meta_boxes[ $screen ]['side']['high'] ?? array();
		if ( isset( $side['trik-order'], $side['woocommerce-order-actions'] ) ) {
			$first = array(
				'woocommerce-order-actions' => $side['woocommerce-order-actions'],
				'trik-order'                => $side['trik-order'],
			);

			$wp_meta_boxes[ $screen ]['side']['high'] = $first + $side; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- only the order of two boxes.
		}
	},
	100
);

add_action(
	'wp_ajax_trik_wc_box',
	static function (): void {
		trik_wc_ajax_guard();
		$order = wc_get_order( absint( wp_unslash( $_POST['order'] ?? 0 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- trik_wc_ajax_guard() checked it.
		if ( ! $order instanceof WC_Order ) {
			wp_send_json_error( null, 404 );
		}
		$all = trik_wc_lookup( array( $order->get_id() ), true );
		ob_start();
		trik_wc_view_box( $order, $all[ $order->get_id() ] ?? null );
		wp_send_json_success( array( 'html' => ob_get_clean() ) );
	}
);

/**
 * SH6: "can I ship this?".
 *
 * @param WC_Order          $order The order here.
 * @param array<mixed>|null $trik  What Trik says; null: it can't be reached.
 */
function trik_wc_view_box( WC_Order $order, ?array $trik ): void {
	if ( null === $trik || empty( $trik['found'] ) ) {
		echo '<p>' . esc_html( null === $trik ? __( 'Trik can\'t be reached right now', 'trik-woocommerce' ) : __( 'This order isn\'t in Trik yet. New orders arrive within a minute or two.', 'trik-woocommerce' ) ) . '</p>';
		echo '<p class="trik-acts"><button type="button" class="trik-btn" data-trik-retry>' . esc_html__( 'Try again', 'trik-woocommerce' ) . '</button></p>';
		return;
	}
	$said   = (array) ( $trik['confirmation'] ?? array() );
	$detail = trik_wc_say( $said['detail'] ?? null );
	$reason = trik_wc_say( $trik['reason']['label'] ?? null );
	trik_wc_row( __( 'Confirmation', 'trik-woocommerce' ), '' !== $reason ? $reason : $detail, static fn () => trik_wc_chip( trik_wc_say( $said['label'] ?? null ), (string) ( $said['tone'] ?? '' ) ) );
	$risk = $trik['risk'] ?? null;
	if ( is_array( $risk ) ) {
		$tone = array(
			'low'    => 'ok',
			'medium' => 'warning',
			'high'   => 'danger',
		)[ (string) ( $risk['band'] ?? '' ) ] ?? 'neutral';
		trik_wc_row( __( 'Refusal risk', 'trik-woocommerce' ), trik_wc_say( $risk['detail'] ?? null ), static fn () => trik_wc_chip( trik_wc_say( $risk['label'] ?? null ) . ' · ' . (int) ( $risk['score'] ?? 0 ), $tone ) );
	}
	$address = (array) ( $trik['address'] ?? array() );
	$tone    = 'clear' === (string) ( $address['state'] ?? '' ) ? 'ok' : 'warning';
	$score   = isset( $address['score'] ) ? ' · ' . (int) $address['score'] : '';
	trik_wc_row( __( 'Address', 'trik-woocommerce' ), '', static fn () => trik_wc_chip( trik_wc_say( $address['label'] ?? null ) . $score, $tone ) );

	echo '<div class="trik-acts">';
	trik_wc_open( $trik['chat_url'] ?? '', __( 'Open chat', 'trik-woocommerce' ), 'trik-btn trik-primary' );
	$phone = (string) preg_replace( '/[^0-9+]/', '', '' !== $order->get_billing_phone() ? $order->get_billing_phone() : $order->get_shipping_phone() );
	if ( '' !== $phone ) {
		printf( '<a class="trik-btn" href="%s">%s</a>', esc_url( 'tel:' . $phone, array( 'tel' ) ), esc_html__( 'Call', 'trik-woocommerce' ) );
	}
	printf( '<button type="button" class="trik-btn" data-trik-again="%d"%s>%s</button>', (int) $order->get_id(), empty( $trik['can_send_again'] ) ? ' disabled' : '', esc_html__( 'Send again', 'trik-woocommerce' ) );
	echo '</div><p class="trik-said" role="status"></p>';
}

add_action(
	'wp_ajax_trik_wc_again',
	static function (): void {
		trik_wc_ajax_guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- trik_wc_ajax_guard() checked it.
		$order = wc_get_order( absint( wp_unslash( $_POST['order'] ?? 0 ) ) );
		$once  = sanitize_key( wp_unslash( $_POST['once'] ?? '' ) );
		// phpcs:enable
		if ( ! $order instanceof WC_Order || strlen( $once ) < 16 ) {
			wp_send_json_error( null, 400 );
		}
		$answer = trik_wc_call( 'POST', '/v1/store-pages/orders/' . $order->get_id() . '/send-again', null, 10, array( 'Idempotency-Key' => $once ) );
		$result = (string) ( $answer['data']['result'] ?? '' );
		if ( 202 === $answer['status'] && 'skipped' !== $result ) {
			wp_send_json_success( array( 'text' => __( 'Sent again on WhatsApp.', 'trik-woocommerce' ) ) );
		}
		wp_send_json_error(
			array(
				'text' => match ( $answer['status'] ) {
					202 => __( 'Not sent: the order is settled, or no WhatsApp number is connected.', 'trik-woocommerce' ),
					429 => __( 'Sent a few times already. Wait an hour, or call.', 'trik-woocommerce' ),
					403 => __( 'This key can\'t send messages. Connect again from Trik\'s page.', 'trik-woocommerce' ),
					404 => __( 'This order isn\'t in Trik yet. New orders arrive within a minute or two.', 'trik-woocommerce' ),
					default => __( 'Trik can\'t be reached right now', 'trik-woocommerce' ),
				},
			)
		);
	}
);
