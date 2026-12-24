<?php
/**
 * What shoppers see, each with its own switch, off until the shop turns it on: "Confirm on WhatsApp" on the thank-you page
 * (drawing SH7) and the WhatsApp button (SH8). Plain links: no script, no cookie, nothing about the shopper, and a page
 * that a cache may keep. Neither page calls Trik: the confirm link asks Trik only when it is tapped.
 *
 * @package Trik
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

/**
 * Whether an order can be confirmed on WhatsApp from the shop: cash on delivery, and still wanted.
 *
 * @param mixed $order What WooCommerce gave.
 */
function trik_wc_confirmable( $order ): bool {
	return $order instanceof WC_Order && 'cod' === $order->get_payment_method() && $order->has_status( array( 'pending', 'on-hold', 'processing' ) );
}

/**
 * The styles both share, once a page.
 *
 * @param bool $here Printed where it stands (after the head).
 */
function trik_wc_shop_style( bool $here = false ): void {
	wp_enqueue_style( 'trik-wc-shop', plugins_url( 'assets/shop.css', TRIK_WC_FILE ), array(), TRIK_WC_VERSION );
	wp_style_add_data( 'trik-wc-shop', 'rtl', false ); // the file uses logical properties: one for both directions.
	if ( $here && did_action( 'wp_head' ) ) {
		wp_print_styles( 'trik-wc-shop' );
	}
}

add_action(
	'wp_enqueue_scripts',
	static function (): void {
		$settings = trik_wc_settings();
		if ( $settings['phone_on'] && ( $settings['button'] || ( $settings['thank_you'] && function_exists( 'is_order_received_page' ) && is_order_received_page() ) ) ) {
			trik_wc_shop_style();
		}
	}
);

/**
 * The card of the thank-you page, or nothing. Once a page, wherever it is asked for first.
 *
 * @param mixed $order The order just placed.
 */
function trik_wc_confirm_card( $order ): string {
	static $shown = false;
	$settings     = trik_wc_settings();
	if ( $shown || ! $settings['thank_you'] || ! $settings['phone_on'] || ! trik_wc_confirmable( $order ) ) {
		return '';
	}
	$shown = true;
	$link  = add_query_arg(
		array(
			'trik-confirm' => $order->get_id(),
			'key'          => $order->get_order_key(),
		),
		home_url( '/' )
	);
	ob_start();
	trik_wc_shop_style( true );
	?>
	<section class="trik-confirm">
		<h2><?php esc_html_e( 'One last step', 'trik-woocommerce' ); ?></h2>
		<p><?php esc_html_e( 'Confirm on WhatsApp and we start preparing it now.', 'trik-woocommerce' ); ?></p>
		<a class="trik-wa" href="<?php echo esc_url( $link ); ?>" rel="nofollow"><?php esc_html_e( 'Confirm on WhatsApp', 'trik-woocommerce' ); ?></a>
		<p class="trik-sub"><?php esc_html_e( 'Changed your mind? You can change or cancel there too.', 'trik-woocommerce' ); ?></p>
	</section>
	<?php
	return (string) ob_get_clean();
}

// The block thank-you page: right under "Thank you", where the shopper looks.
add_filter(
	'render_block_woocommerce/order-confirmation-status',
	static function ( $html ) {
		global $wp;
		$key   = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the order's own key, as WooCommerce reads it here.
		$order = '' === $key ? null : wc_get_order( absint( $wp->query_vars['order-received'] ?? 0 ) );

		return $order instanceof WC_Order && hash_equals( $order->get_order_key(), $key ) ? $html . trik_wc_confirm_card( $order ) : $html;
	}
);

// The classic thank-you page: right under "Thank you" too, before the order's numbers.
add_action(
	'woocommerce_after_template_part',
	static function ( $template, $path, $located, $args ): void {
		if ( 'checkout/order-received.php' === $template ) {
			echo trik_wc_confirm_card( is_array( $args ) ? ( $args['order'] ?? null ) : null ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped as it is built.
		}
	},
	10,
	4
);

// A theme with its own thank-you page, or a block page without the status block: before the order's details.
add_action(
	'woocommerce_thankyou',
	static function ( $order_id ): void {
		echo trik_wc_confirm_card( wc_get_order( $order_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped as it is built.
	},
	5
);

/**
 * The WhatsApp link of the shop's own number.
 *
 * @param string $text What the shopper's message starts with.
 */
function trik_wc_chat_link( string $text ): string {
	return 'https://wa.me/' . trik_wc_settings()['phone'] . '?text=' . rawurlencode( $text );
}

/**
 * Where "Confirm on WhatsApp" leads: Trik's link, whose code ties the message to this order, kept while it is good. When Trik can't
 * be reached the shopper still gets to the shop's chat, and a person reads the message.
 *
 * @param WC_Order $order Checked (trik_wc_confirmable, and the order's own key).
 */
function trik_wc_confirm_link( WC_Order $order ): string {
	$lang = str_starts_with( determine_locale(), 'ar' ) ? 'ar' : 'en';
	$slot = 'trik_wc_link_' . $order->get_id() . '_' . $lang;
	$kept = get_transient( $slot );
	if ( is_string( $kept ) && '' !== $kept ) {
		return $kept;
	}
	$key    = trik_wc_settings()['api_key'];
	$number = (string) preg_replace( '/[^\p{L}\p{N}#._\/ -]+/u', '', $order->get_order_number() );
	$answer = trik_wc_call(
		'GET',
		'/v1/store-pages/shopper/confirm-link?' . http_build_query(
			array(
				'order'    => (string) $order->get_id(),
				'number'   => mb_substr( '' !== trim( $number ) ? trim( $number ) : (string) $order->get_id(), 0, 32 ),
				'language' => $lang,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		),
		null,
		5
	);
	$url    = 200 === $answer['status'] ? (string) ( $answer['data']['url'] ?? '' ) : '';
	if ( str_starts_with( $url, 'https://wa.me/' ) ) {
		$left = (int) strtotime( (string) ( $answer['data']['expires_at'] ?? '' ) ) - time() - 10 * MINUTE_IN_SECONDS;
		if ( $left > 0 ) {
			set_transient( $slot, $url, min( $left, HOUR_IN_SECONDS ) );
		}
		return $url;
	}

	if ( 'whatsapp-not-connected' === $answer['code'] ) {
		trik_wc_remember_phone( trik_wc_settings()['phone'], false, $key ); // the next pages don't offer it until the number is back.
	}

	/* translators: %s: the order's number. The shopper sends this message to the shop. */
	return trik_wc_chat_link( sprintf( __( 'Hello, I want to confirm my order #%s', 'trik-woocommerce' ), $order->get_order_number() ) );
}

// The shopper tapped "Confirm on WhatsApp". The order's own secret key is in the link, as in WooCommerce's thank-you page: an order's
// number alone opens nothing.
add_action(
	'template_redirect',
	static function (): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a shopper's link: the order key is the proof, and it only leads to a chat.
		if ( ! isset( $_GET['trik-confirm'], $_GET['key'] ) || ! is_string( $_GET['trik-confirm'] ) || ! is_string( $_GET['key'] ) || ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( absint( wp_unslash( $_GET['trik-confirm'] ) ) );
		$key   = sanitize_text_field( wp_unslash( $_GET['key'] ) );
		// phpcs:enable
		wc_maybe_define_constant( 'DONOTCACHEPAGE', true ); // page-cache plugins: this answer is one shopper's.
		nocache_headers();
		$settings = trik_wc_settings();
		if ( ! $settings['thank_you'] || ! $settings['phone_on'] || ! trik_wc_confirmable( $order ) || '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}
		$link = trik_wc_confirm_link( $order );
		if ( 1 === preg_match( '#^https://wa\.me/[0-9]{6,15}\?text=[A-Za-z0-9%._~-]+$#D', $link ) ) {
			// Not wp_redirect(): it drops the message's line breaks (%0A), and Trik compares the message word for word.
			header( 'Location: ' . $link, true, 302 );
		} else {
			wp_safe_redirect( home_url( '/' ) );
		}
		exit;
	},
	1
);

// The button, on every page but the ones where the shopper is paying.
add_action(
	'wp_footer',
	static function (): void {
		$settings = trik_wc_settings();
		if ( ! $settings['button'] || ! $settings['phone_on'] || ( function_exists( 'is_checkout' ) && is_checkout() ) ) {
			return;
		}
		$text = __( 'Hello, I have a question', 'trik-woocommerce' );
		if ( function_exists( 'is_product' ) && is_product() ) {
			/* translators: 1: a product's name, 2: its address. The shopper sends this message to the shop. */
			$text = sprintf( __( 'Hello, I have a question about %1$s %2$s', 'trik-woocommerce' ), wp_strip_all_tags( get_the_title() ), (string) get_permalink() );
		}
		printf(
			'<a class="trik-wa trik-float" href="%s" target="_blank" rel="noopener nofollow">%s</a>',
			esc_url( trik_wc_chat_link( $text ) ),
			esc_html__( 'Ask us on WhatsApp', 'trik-woocommerce' )
		);
	}
);
