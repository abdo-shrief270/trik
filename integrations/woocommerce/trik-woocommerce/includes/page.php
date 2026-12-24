<?php
/**
 * Trik's page in the WordPress menu: connecting (drawing WC2), the shop's day (WC3), and what to do when the connection breaks
 * (XX1). The page opens at once; the day is asked from Trik after it, so a slow or absent Trik never holds the admin up.
 *
 * @package Trik
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

add_action(
	'admin_menu',
	static function (): void {
		$icon = 'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="#a7aaad" d="M1.6 10.2 3 8.8l2.4 2.4 4.3-5.4 1.6 1.2-5.7 7.2zm5.9 3 5.9-7.4 1.6 1.2-5.7 7.2-1.8-1zm5 1 4.5-7.4 1.6 1.2-5 7.2z"/></svg>' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- how WordPress takes a menu icon.
		$hook = add_menu_page( 'Trik', 'Trik', 'manage_woocommerce', TRIK_WC_PAGE, 'trik_wc_page', $icon, 58 );
		add_action( 'load-' . $hook, 'trik_wc_maybe_return' );
	}
);

/** The styles and the script of Trik's page, the orders list and an order. */
function trik_wc_admin_assets(): void {
	wp_enqueue_style( 'trik-wc-admin', plugins_url( 'assets/admin.css', TRIK_WC_FILE ), array(), TRIK_WC_VERSION );
	wp_enqueue_script(
		'trik-wc-admin',
		plugins_url( 'assets/admin.js', TRIK_WC_FILE ),
		array(),
		TRIK_WC_VERSION,
		array(
			'in_footer' => true,
			'strategy'  => 'defer',
		)
	);
	wp_localize_script(
		'trik-wc-admin',
		'trikWc',
		array(
			'url'   => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'trik_wc_ajax' ),
			'down'  => __( 'Trik can\'t be reached right now', 'trik-woocommerce' ),
		)
	);
}
add_action(
	'admin_enqueue_scripts',
	static function ( $hook ): void {
		if ( 'toplevel_page_' . TRIK_WC_PAGE === $hook && trik_wc_allowed() ) {
			trik_wc_admin_assets();
		}
	}
);

// The words for the shop's own privacy policy (Settings › Privacy › Policy guide).
add_action(
	'admin_init',
	static function (): void {
		wp_add_privacy_policy_content(
			'Trik for WooCommerce',
			'<p>' . esc_html__( 'We use Trik (trik.chat) to confirm orders on WhatsApp. When you type your phone number at checkout we share your name, phone number, email address and cart with Trik, so we can confirm your order or help you complete it.', 'trik-woocommerce' ) . '</p>'
		);
	}
);

/** Every answer to the script below: the nonce, who may, and no cache. */
function trik_wc_ajax_guard(): void {
	check_ajax_referer( 'trik_wc_ajax' );
	if ( ! trik_wc_allowed() ) {
		wp_send_json_error( null, 403 );
	}
	nocache_headers();
}

/** The page. */
function trik_wc_page(): void {
	if ( ! trik_wc_allowed() ) {
		return;
	}
	echo '<div class="wrap trik">';
	$slot   = 'trik_wc_notice_' . get_current_user_id();
	$notice = get_transient( $slot );
	if ( is_array( $notice ) ) {
		delete_transient( $slot );
		printf( '<div class="notice notice-%s inline is-dismissible"><p>%s</p></div>', 'success' === $notice['type'] ? 'success' : 'error', esc_html( (string) $notice['text'] ) );
	}
	if ( '' === trik_wc_settings()['api_key'] ) {
		trik_wc_view_connect();
	} else {
		echo '<div id="trik-day" aria-live="polite" aria-busy="true">';
		trik_wc_head( 'Trik', __( 'Asking Trik…', 'trik-woocommerce' ) );
		echo '<div class="trik-stats" aria-hidden="true"><div class="trik-stat trik-wait"></div><div class="trik-stat trik-wait"></div><div class="trik-stat trik-wait"></div><div class="trik-stat trik-wait"></div></div>';
		echo '<noscript><p>' . esc_html__( 'Turn on JavaScript to see your day here, or open Trik.', 'trik-woocommerce' ) . ' <a href="' . esc_url( trik_wc_app_url() ) . '">' . esc_html__( 'Open Trik', 'trik-woocommerce' ) . '</a></p></noscript>';
		echo '</div>';
	}
	echo '</div>';
}

// The day, after the page is there.
add_action(
	'wp_ajax_trik_wc_day',
	static function (): void {
		trik_wc_ajax_guard();
		$answer = trik_wc_summary();
		ob_start();
		match ( $answer['status'] ) {
			200 => trik_wc_view_day( $answer['data'] ),
			401 => trik_wc_view_connect( __( 'Trik doesn\'t accept this shop\'s key any more. Connect again.', 'trik-woocommerce' ) ),
			403 => trik_wc_view_connect( __( 'This shop\'s carts still reach Trik. Connect once to see your orders here too.', 'trik-woocommerce' ), 'info' ),
			404 => trik_wc_view_message( __( 'Trik\'s page isn\'t open for your shop yet', 'trik-woocommerce' ), __( 'Your shop is still connected and nothing else changed. Your orders and settings are in Trik.', 'trik-woocommerce' ) ),
			423 => trik_wc_view_message( __( 'This Trik workspace is paused', 'trik-woocommerce' ), __( 'Open Trik to see why and what to do.', 'trik-woocommerce' ) ),
			default => trik_wc_view_message( __( 'Trik can\'t be reached right now', 'trik-woocommerce' ), __( 'Your shop works as usual, and orders reach Trik by themselves when it is back.', 'trik-woocommerce' ), true ),
		};
		wp_send_json_success( array( 'html' => ob_get_clean() ) );
	}
);

/**
 * Something is in the way: what, and one button.
 *
 * @param string $title What happened.
 * @param string $body  What it means.
 * @param bool   $retry Whether to ask again here, instead of opening Trik.
 */
function trik_wc_view_message( string $title, string $body, bool $retry = false ): void {
	trik_wc_head( 'Trik', '' );
	echo '<div class="trik-card"><h2>' . esc_html( $title ) . '</h2><p>' . esc_html( $body ) . '</p><p class="trik-acts">';
	if ( $retry ) {
		echo '<button type="button" class="trik-btn trik-primary" data-trik-retry>' . esc_html__( 'Try again', 'trik-woocommerce' ) . '</button>';
	} else {
		echo '<a class="trik-btn trik-primary" href="' . esc_url( trik_wc_app_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open Trik', 'trik-woocommerce' ) . '</a>';
	}
	echo '</p></div>';
	trik_wc_disconnect_form();
}

/**
 * WC2: what the shop approves, one button, and the key for who has one.
 *
 * @param string $note Why the shop is asked to connect again; may be empty.
 * @param string $tone danger or info.
 */
function trik_wc_view_connect( string $note = '', string $tone = 'danger' ): void {
	$settings = trik_wc_settings();
	trik_wc_head( __( 'Connect your store to Trik', 'trik-woocommerce' ), __( 'Confirm cash on delivery orders on WhatsApp before you ship.', 'trik-woocommerce' ) );
	if ( '' !== $note ) {
		printf( '<div class="trik-note trik-note-%s" role="status">%s</div>', 'info' === $tone ? 'info' : 'danger', esc_html( $note ) );
	}
	?>
	<div class="trik-two">
		<div class="trik-card">
			<h2><?php esc_html_e( 'You will approve', 'trik-woocommerce' ); ?></h2>
			<?php
			trik_wc_row( __( 'Orders', 'trik-woocommerce' ), '', static fn () => print esc_html__( 'Read and update', 'trik-woocommerce' ) );
			trik_wc_row( __( 'Products and customers', 'trik-woocommerce' ), '', static fn () => print esc_html__( 'Read', 'trik-woocommerce' ) );
			trik_wc_row( __( 'Carts left behind', 'trik-woocommerce' ), __( 'Only from shoppers who typed a phone number', 'trik-woocommerce' ), static fn () => print esc_html__( 'Read', 'trik-woocommerce' ) );
			trik_wc_row( __( 'Confirmation settings', 'trik-woocommerce' ), __( 'Including automatic confirmation on or off, the message and its times', 'trik-woocommerce' ), static fn () => print esc_html__( 'Read and update', 'trik-woocommerce' ) );
			trik_wc_row( __( 'WhatsApp messages', 'trik-woocommerce' ), __( 'The confirmation again, and a test message', 'trik-woocommerce' ), static fn () => print esc_html__( 'Send', 'trik-woocommerce' ) );
			?>
			<div class="trik-acts">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="trik_wc_connect">
					<?php wp_nonce_field( 'trik_wc_connect' ); ?>
					<button type="submit" class="trik-btn trik-primary"><?php esc_html_e( 'Connect to Trik', 'trik-woocommerce' ); ?></button>
				</form>
				<button type="button" class="trik-link" aria-expanded="false" aria-controls="trik-key-form" data-trik-toggle="trik-key-form"><?php esc_html_e( 'I have a key', 'trik-woocommerce' ); ?></button>
			</div>
			<form id="trik-key-form" class="trik-key" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" hidden>
				<input type="hidden" name="action" value="trik_wc_key">
				<?php wp_nonce_field( 'trik_wc_key' ); ?>
				<label for="trik-key"><?php esc_html_e( 'Store API key', 'trik-woocommerce' ); ?></label>
				<input id="trik-key" name="trik_key" type="password" dir="ltr" autocomplete="off" placeholder="<?php echo esc_attr( '' !== $settings['api_key'] ? substr( $settings['api_key'], 0, 17 ) . '…' : 'trk_live_…' ); ?>">
				<p class="trik-sub"><?php esc_html_e( 'From Trik › Settings › Stores › your store › API keys, with carts:write, pages:read and pages:write. Leave empty to keep the saved key.', 'trik-woocommerce' ); ?></p>
				<label for="trik-url"><?php esc_html_e( 'Trik API address', 'trik-woocommerce' ); ?></label>
				<input id="trik-url" name="trik_url" type="url" dir="ltr" value="<?php echo esc_attr( $settings['api_url'] ); ?>">
				<p><button type="submit" class="trik-btn"><?php esc_html_e( 'Save', 'trik-woocommerce' ); ?></button></p>
			</form>
		</div>
		<?php trik_wc_sample_message(); ?>
	</div>
	<?php
}

/**
 * A link that opens Trik.
 *
 * @param mixed  $url  From Trik's answer.
 * @param string $text The link's words.
 * @param string $css  Its class.
 */
function trik_wc_open( $url, string $text, string $css = 'trik-link' ): void {
	printf( '<a class="%s" href="%s" target="_blank" rel="noopener">%s</a>', esc_attr( $css ), esc_url( is_string( $url ) && '' !== $url ? $url : trik_wc_app_url(), array( 'https', 'http' ) ), esc_html( $text ) );
}

/**
 * WC3, or XX1 while the WhatsApp number is off.
 *
 * @param array<mixed> $day Trik's summary.
 */
function trik_wc_view_day( array $day ): void {
	$whatsapp = (array) ( $day['connection']['whatsapp'] ?? array() );
	$links    = (array) ( $day['links'] ?? array() );
	if ( 'disconnected' === ( $whatsapp['status'] ?? '' ) ) {
		trik_wc_view_broken( $day );
		return;
	}
	$zone = trik_wc_zone( $day['timezone'] ?? null );
	$now  = time();
	trik_wc_head(
		'Trik',
		/* translators: %s: the day, e.g. "Thursday 24 December". */
		sprintf( __( 'Today, %s', 'trik-woocommerce' ), (string) wp_date( 'l j F', $now, $zone ) ),
		static fn () => trik_wc_open( $links['app'] ?? '', __( 'Open Trik', 'trik-woocommerce' ), 'trik-btn trik-primary' )
	);

	$numbers = (array) ( $day['numbers'] ?? array() );
	$oldest  = trik_wc_since( $numbers['oldest_needs_call_at'] ?? null );
	$count   = static fn ( string $name ): string => number_format( (int) ( $numbers[ $name ] ?? 0 ) );
	echo '<div class="trik-stats">';
	trik_wc_stat( __( 'Orders today', 'trik-woocommerce' ), $count( 'cod_orders' ), __( 'cash on delivery', 'trik-woocommerce' ) );
	/* translators: %s: a number of orders the customers confirmed themselves. */
	$alone = sprintf( __( '%s without a person', 'trik-woocommerce' ), $count( 'confirmed_without_agent' ) );
	trik_wc_stat( __( 'Confirmed', 'trik-woocommerce' ), $count( 'confirmed' ), $alone, 'good' );
	/* translators: %s: how long the oldest order has waited, e.g. "2 h". */
	$waited = null === $oldest ? '' : sprintf( __( 'oldest: %s', 'trik-woocommerce' ), trik_wc_span( $oldest, true ) );
	trik_wc_stat( __( 'Needs a call', 'trik-woocommerce' ), $count( 'needs_call' ), $waited, (int) ( $numbers['needs_call'] ?? 0 ) > 0 ? 'bad' : '' );
	trik_wc_stat( __( 'Cancelled before shipping', 'trik-woocommerce' ), $count( 'cancelled_before_shipping' ), trik_wc_say( $numbers['cancelled_amount']['text'] ?? null ) );
	echo '</div><div class="trik-two"><div>';

	$calls = (array) ( $day['needs_call'] ?? array() );
	echo '<div class="trik-card"><div class="trik-card-head"><h2>' . esc_html__( 'Needs a call', 'trik-woocommerce' ) . '</h2>';
	trik_wc_open( $links['needs_call'] ?? '', __( 'Open all in Trik', 'trik-woocommerce' ) );
	echo '</div>';
	if ( array() === $calls ) {
		echo '<p class="trik-sub">' . esc_html__( 'Nobody to call now.', 'trik-woocommerce' ) . '</p>';
	}
	foreach ( $calls as $order ) {
		$here = wc_get_order( absint( $order['external_id'] ?? 0 ) );
		echo '<div class="trik-call">';
		if ( $here instanceof WC_Order ) {
			printf( '<a class="trik-link" href="%s"><bdi>%s</bdi></a>', esc_url( $here->get_edit_order_url() ), esc_html( (string) ( $order['number'] ?? '' ) ) );
		} else {
			printf( '<strong><bdi>%s</bdi></strong>', esc_html( (string) ( $order['number'] ?? '' ) ) );
		}
		printf( '<span class="trik-name"><bdi>%s</bdi></span><span class="trik-money"><bdi>%s</bdi></span>', esc_html( (string) ( $order['customer_name'] ?? '' ) ), esc_html( trik_wc_say( $order['total']['text'] ?? null ) ) );
		trik_wc_chip( trik_wc_say( $order['reason']['label'] ?? null ), 'warning' );
		echo '</div>';
	}
	echo '</div>';
	trik_wc_shop_card();
	echo '</div><div>';

	echo '<div class="trik-card"><h2>' . esc_html__( 'Connection', 'trik-woocommerce' ) . '</h2>';
	$last = trik_wc_since( $day['last_order_at'] ?? null );
	$ago  = __( 'No orders yet', 'trik-woocommerce' );
	if ( null !== $last ) {
		/* translators: %s: how long ago, e.g. "4 minutes". */
		$ago = sprintf( __( 'Last order %s ago', 'trik-woocommerce' ), trik_wc_span( $last ) );
	}
	trik_wc_row( __( 'Store', 'trik-woocommerce' ), $ago, static fn () => trik_wc_chip( __( 'Connected', 'trik-woocommerce' ), 'ok' ) );
	$on = 'connected' === ( $whatsapp['status'] ?? '' );
	trik_wc_whatsapp_row( $whatsapp, $links );
	if ( $on ) {
		$auto = ! empty( $day['connection']['automatic_confirmation'] );
		trik_wc_row(
			__( 'Automatic confirmation', 'trik-woocommerce' ),
			'',
			static function () use ( $auto, $day, $links ): void {
				if ( ! $auto && empty( $day['setup']['message'] ) ) {
					trik_wc_open( $links['confirmation'] ?? '', __( 'Choose the message', 'trik-woocommerce' ) );
				}
				trik_wc_switch( 'automatic', __( 'Automatic confirmation', 'trik-woocommerce' ), $auto, (string) ( $day['settings_revision'] ?? '' ) );
			}
		);
	}
	echo '</div>';

	$carts = $day['carts'] ?? null;
	if ( is_array( $carts ) ) {
		$back = (int) ( $carts['recovered'] ?? 0 );
		echo '<div class="trik-card"><h2>' . esc_html__( 'Carts left behind', 'trik-woocommerce' ) . '</h2>';
		trik_wc_row(
			__( 'This week', 'trik-woocommerce' ),
			/* translators: %s: a number of shoppers. */
			sprintf( _n( '%s came back and ordered', '%s came back and ordered', $back, 'trik-woocommerce' ), number_format( $back ) ),
			static fn () => print '<strong>' . esc_html( number_format( (int) ( $carts['left'] ?? 0 ) ) ) . '</strong>'
		);
		echo '</div>';
	}
	echo '</div></div>';
	trik_wc_disconnect_form();
}

/**
 * One number of the day.
 *
 * @param string $label What it counts.
 * @param string $value The number.
 * @param string $under Under it; may be empty.
 * @param string $tone  good, bad or nothing.
 */
function trik_wc_stat( string $label, string $value, string $under, string $tone = '' ): void {
	printf( '<div class="trik-stat"><span>%s</span><strong class="%s">%s</strong><em><bdi>%s</bdi></em></div>', esc_html( $label ), 'good' === $tone ? 'trik-good' : ( 'bad' === $tone ? 'trik-bad' : '' ), esc_html( $value ), esc_html( $under ) );
}

/**
 * The WhatsApp line of the Connection card.
 *
 * @param array<mixed> $whatsapp Trik's answer.
 * @param array<mixed> $links    Trik's pages.
 */
function trik_wc_whatsapp_row( array $whatsapp, array $links ): void {
	$quality = array(
		'good'   => __( 'good quality', 'trik-woocommerce' ),
		'medium' => __( 'medium quality', 'trik-woocommerce' ),
		'low'    => __( 'low quality', 'trik-woocommerce' ),
	)[ (string) ( $whatsapp['quality'] ?? '' ) ] ?? '';
	$phone   = (string) ( $whatsapp['number'] ?? '' );
	$status  = (string) ( $whatsapp['status'] ?? 'none' );
	// the number reads left to right in both languages (U+2066 … U+2069).
	$detail = implode( ' · ', array_filter( array( '' === $phone ? '' : "\u{2066}{$phone}\u{2069}", $quality ) ) );
	trik_wc_row(
		'WhatsApp',
		$detail,
		static function () use ( $status, $links ): void {
			if ( 'connected' === $status ) {
				trik_wc_chip( __( 'Connected', 'trik-woocommerce' ), 'ok' );
			} elseif ( 'disconnected' === $status ) {
				trik_wc_chip( __( 'Disconnected', 'trik-woocommerce' ), 'danger' );
			} else {
				trik_wc_open( $links['whatsapp'] ?? '', __( 'Connect', 'trik-woocommerce' ), 'trik-btn' );
			}
		}
	);
}

/**
 * XX1: the number is off, so new orders are not being confirmed.
 *
 * @param array<mixed> $day Trik's summary.
 */
function trik_wc_view_broken( array $day ): void {
	$whatsapp = (array) ( $day['connection']['whatsapp'] ?? array() );
	$links    = (array) ( $day['links'] ?? array() );
	$waiting  = (int) ( $day['connection']['waiting_orders'] ?? 0 );
	$zone     = trik_wc_zone( $day['timezone'] ?? null );
	$at       = is_string( $whatsapp['disconnected_at'] ?? null ) ? strtotime( $whatsapp['disconnected_at'] ) : false;
	trik_wc_head( 'Trik', '' );

	if ( false === $at ) {
		$what = __( 'Your WhatsApp number is disconnected.', 'trik-woocommerce' );
	} elseif ( wp_date( 'Y-m-d', $at, $zone ) === wp_date( 'Y-m-d', null, $zone ) ) {
		/* translators: %s: a time today, e.g. "10:42". */
		$what = sprintf( __( 'Your WhatsApp number was disconnected at %s.', 'trik-woocommerce' ), (string) wp_date( 'H:i', $at, $zone ) );
	} else {
		/* translators: %s: a day and a time, e.g. "23 December, 10:42". */
		$what = sprintf( __( 'Your WhatsApp number was disconnected on %s.', 'trik-woocommerce' ), (string) wp_date( 'j F، H:i', $at, $zone ) );
		$what = trik_wc_is_arabic() ? $what : str_replace( '،', ',', $what );
	}
	if ( $waiting > 0 ) {
		/* translators: %s: a number of orders. */
		$what .= ' ' . sprintf( _n( '%s order is waiting. It goes out by itself when the number is back.', '%s orders are waiting. They go out by themselves when it is back.', $waiting, 'trik-woocommerce' ), number_format( $waiting ) );
	}
	echo '<div class="trik-warn" role="alert"><strong>' . esc_html__( 'New orders are not being confirmed', 'trik-woocommerce' ) . '</strong><p>' . esc_html( $what ) . '</p>';
	trik_wc_open( $links['whatsapp'] ?? '', __( 'Connect again', 'trik-woocommerce' ), 'trik-btn trik-primary' );
	echo '</div><div class="trik-two"><div class="trik-card"><h2>' . esc_html__( 'Connection', 'trik-woocommerce' ) . '</h2>';
	trik_wc_row( __( 'Store', 'trik-woocommerce' ), '', static fn () => trik_wc_chip( __( 'Connected', 'trik-woocommerce' ), 'ok' ) );
	trik_wc_whatsapp_row( array_diff_key( $whatsapp, array( 'quality' => 1 ) ), $links );
	$auto = ! empty( $day['connection']['automatic_confirmation'] );
	trik_wc_row( __( 'Automatic confirmation', 'trik-woocommerce' ), '', static fn () => $auto ? trik_wc_chip( __( 'Waiting', 'trik-woocommerce' ), 'warning' ) : trik_wc_chip( __( 'Off', 'trik-woocommerce' ), 'neutral' ) );
	echo '</div><div class="trik-card"><h2>' . esc_html__( 'Meanwhile', 'trik-woocommerce' ) . '</h2><p>';
	$after = (int) ( $day['connection']['needs_call_after'] ?? 240 ) * MINUTE_IN_SECONDS;
	/* translators: %s: how long, e.g. "4 hours". */
	echo esc_html( sprintf( __( 'Orders that wait more than %s move to "Needs a call", so your team can phone.', 'trik-woocommerce' ), trik_wc_span( $after ) ) );
	echo '</p>';
	if ( $waiting > 0 ) {
		/* translators: %s: a number of orders. */
		trik_wc_open( $links['waiting'] ?? '', sprintf( _n( 'See the %s order', 'See the %s orders', $waiting, 'trik-woocommerce' ), number_format( $waiting ) ) );
	}
	echo '</div></div>';
	trik_wc_disconnect_form();
}

/** The shop's own two switches. */
function trik_wc_shop_card(): void {
	$settings = trik_wc_settings();
	echo '<div class="trik-card"><h2>' . esc_html__( 'In your shop', 'trik-woocommerce' ) . '</h2>';
	trik_wc_row( __( '"Confirm on WhatsApp" after checkout', 'trik-woocommerce' ), __( 'On the thank-you page of cash on delivery orders', 'trik-woocommerce' ), static fn () => trik_wc_switch( 'thank_you', __( '"Confirm on WhatsApp" after checkout', 'trik-woocommerce' ), $settings['thank_you'] ) );
	trik_wc_row( __( 'WhatsApp button', 'trik-woocommerce' ), __( '"Ask us on WhatsApp" at the corner of every page', 'trik-woocommerce' ), static fn () => trik_wc_switch( 'button', __( 'WhatsApp button', 'trik-woocommerce' ), $settings['button'] ) );
	echo '</div>';
}

/**
 * A switch the script saves at once.
 *
 * @param string $name     automatic, thank_you or button.
 * @param string $label    For screen readers.
 * @param bool   $on       How it is.
 * @param string $revision For Trik's settings: what the person saw.
 */
function trik_wc_switch( string $name, string $label, bool $on, string $revision = '' ): void {
	printf( '<button type="button" class="trik-switch" role="switch" aria-checked="%s" aria-label="%s" data-trik-switch="%s" data-revision="%s"><i></i></button>', $on ? 'true' : 'false', esc_attr( $label ), esc_attr( $name ), esc_attr( $revision ) );
}

add_action(
	'wp_ajax_trik_wc_switch',
	static function (): void {
		trik_wc_ajax_guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- trik_wc_ajax_guard() checked it.
		$name     = sanitize_key( wp_unslash( $_POST['name'] ?? '' ) );
		$on       = '1' === sanitize_key( wp_unslash( $_POST['on'] ?? '' ) );
		$revision = sanitize_key( wp_unslash( $_POST['revision'] ?? '' ) );
		// phpcs:enable
		if ( in_array( $name, array( 'thank_you', 'button' ), true ) ) {
			trik_wc_save( array( $name => $on ) );
			wp_send_json_success();
		}
		if ( 'automatic' !== $name ) {
			wp_send_json_error( array( 'text' => __( 'That didn\'t work. Try again.', 'trik-woocommerce' ) ), 400 );
		}
		$answer = trik_wc_call(
			'PUT',
			'/v1/store-pages/settings',
			array(
				'expected_revision' => $revision,
				'enabled'           => $on,
			)
		);
		if ( 200 === $answer['status'] ) {
			wp_send_json_success( array( 'revision' => (string) ( $answer['data']['revision'] ?? '' ) ) );
		}
		wp_send_json_error(
			array(
				'text' => match ( $answer['status'] ) {
					409 => __( 'Someone changed these settings a moment ago. Look again.', 'trik-woocommerce' ),
					422 => __( 'Choose the message in Trik first, then turn it on.', 'trik-woocommerce' ),
					403 => __( 'This key can\'t change settings. Connect again.', 'trik-woocommerce' ),
					default => __( 'Trik can\'t be reached right now', 'trik-woocommerce' ),
				},
			)
		);
	}
);

/** Where the shop is connected, and the way out. */
function trik_wc_disconnect_form(): void {
	$workspace = trik_wc_settings()['workspace'];
	?>
	<form class="trik-foot" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-trik-ask="<?php esc_attr_e( 'Disconnect this shop from Trik? New orders are no longer confirmed on WhatsApp.', 'trik-woocommerce' ); ?>">
		<input type="hidden" name="action" value="trik_wc_disconnect">
		<?php wp_nonce_field( 'trik_wc_disconnect' ); ?>
		<?php
		if ( '' !== $workspace ) {
			/* translators: %s: the name of the workspace in Trik. */
			echo '<span>' . esc_html( sprintf( __( 'Connected to %s', 'trik-woocommerce' ), $workspace ) ) . '</span>';
		}
		?>
		<button type="submit" class="trik-link"><?php esc_html_e( 'Disconnect', 'trik-woocommerce' ); ?></button>
	</form>
	<?php
}
