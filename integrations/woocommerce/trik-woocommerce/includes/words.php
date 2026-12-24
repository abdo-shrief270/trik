<?php
/**
 * Small pieces of the admin pages: amounts of time, a card, a chip. Everything they are given is escaped here.
 *
 * @package Trik
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

/** Whether the person's WordPress is in Arabic: Trik's answers carry both languages. */
function trik_wc_is_arabic(): bool {
	return str_starts_with( get_user_locale(), 'ar' );
}

/**
 * The words of Trik's answer ({ar, en}) in the person's language.
 *
 * @param mixed $both From the API.
 */
function trik_wc_say( $both ): string {
	return is_array( $both ) ? (string) ( $both[ trik_wc_is_arabic() ? 'ar' : 'en' ] ?? '' ) : '';
}

/**
 * How long, in words: "4 minutes", "2 hours", "3 days".
 *
 * @param int  $seconds Not negative.
 * @param bool $brief   "4 min", "2 h", "3 d".
 */
function trik_wc_span( int $seconds, bool $brief = false ): string {
	$minutes = max( 1, intdiv( max( 0, $seconds ), 60 ) );
	$hours   = intdiv( $minutes, 60 );
	$days    = intdiv( $hours, 24 );
	if ( $days > 0 ) {
		/* translators: %s: a number of days (brief). */
		$short = _n( '%s d', '%s d', $days, 'trik-woocommerce' );
		/* translators: %s: a number of days. */
		$long = _n( '%s day', '%s days', $days, 'trik-woocommerce' );
		return sprintf( $brief ? $short : $long, number_format( $days ) );
	}
	if ( $hours > 0 ) {
		/* translators: %s: a number of hours (brief). */
		$short = _n( '%s h', '%s h', $hours, 'trik-woocommerce' );
		/* translators: %s: a number of hours. */
		$long = _n( '%s hour', '%s hours', $hours, 'trik-woocommerce' );
		return sprintf( $brief ? $short : $long, number_format( $hours ) );
	}
	/* translators: %s: a number of minutes (brief). */
	$short = _n( '%s min', '%s min', $minutes, 'trik-woocommerce' );
	/* translators: %s: a number of minutes. */
	$long = _n( '%s minute', '%s minutes', $minutes, 'trik-woocommerce' );
	return sprintf( $brief ? $short : $long, number_format( $minutes ) );
}

/**
 * Seconds since a moment Trik gave; null when it gave none.
 *
 * @param mixed $at ISO 8601, or null.
 */
function trik_wc_since( $at ): ?int {
	$time = is_string( $at ) && '' !== $at ? strtotime( $at ) : false;

	return false === $time ? null : max( 0, time() - $time );
}

/**
 * The shop's time zone, as Trik keeps it (its day is the one the numbers are of).
 *
 * @param mixed $name From the API.
 */
function trik_wc_zone( $name ): DateTimeZone {
	try {
		return new DateTimeZone( is_string( $name ) && '' !== $name ? $name : 'Africa/Cairo' );
	} catch ( Exception $e ) {
		return new DateTimeZone( 'Africa/Cairo' );
	}
}

/**
 * Trik's mark.
 *
 * @param int $size In pixels.
 */
function trik_wc_logo( int $size ): void {
	printf(
		'<svg class="trik-logo" viewBox="0 0 32 32" width="%1$d" height="%1$d" aria-hidden="true" focusable="false"><rect width="32" height="32" rx="8" fill="#4F3BF0"/><g transform="translate(3.4 9.6) scale(0.45)" fill="none" stroke-width="7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 19 L11 27 L27 9" stroke="rgba(255,255,255,.42)"/><path d="M15 19 L23 27 L39 9" stroke="rgba(255,255,255,.78)"/><path d="M27 19 L35 27 L51 9" stroke="#B8F25B"/></g></svg>',
		(int) $size
	);
}

/**
 * A small coloured label.
 *
 * @param string $text What it says.
 * @param string $tone confirmed (lime, "Trik'd" only), ok, info, warning, danger or neutral.
 */
function trik_wc_chip( string $text, string $tone = 'neutral' ): void {
	$tones = array( 'confirmed', 'ok', 'info', 'warning', 'danger', 'neutral' );
	printf( '<span class="trik-chip trik-%s">%s</span>', esc_attr( in_array( $tone, $tones, true ) ? $tone : 'neutral' ), esc_html( $text ) );
}

/**
 * One line of a card: a label with a line under it, and something at its end.
 *
 * @param string        $label  What it is about.
 * @param string        $detail Under the label; may be empty.
 * @param callable|null $end    Prints the end.
 */
function trik_wc_row( string $label, string $detail, ?callable $end = null ): void {
	echo '<div class="trik-row"><div><div class="trik-label">' . esc_html( $label ) . '</div>';
	if ( '' !== $detail ) {
		echo '<div class="trik-sub"><bdi>' . esc_html( $detail ) . '</bdi></div>';
	}
	echo '</div><div class="trik-end">';
	if ( null !== $end ) {
		$end();
	}
	echo '</div></div>';
}

/**
 * The page's title with the mark.
 *
 * @param string        $title Heading.
 * @param string        $line  Under it; may be empty.
 * @param callable|null $end   Prints the button at the end.
 */
function trik_wc_head( string $title, string $line, ?callable $end = null ): void {
	echo '<header class="trik-head"><div class="trik-title">';
	trik_wc_logo( 34 );
	echo '<div><h1>' . esc_html( $title ) . '</h1>';
	if ( '' !== $line ) {
		echo '<p>' . esc_html( $line ) . '</p>';
	}
	echo '</div></div>';
	if ( null !== $end ) {
		$end();
	}
	echo '</header>';
}

/** What the shop's customers get (drawing WC2): an example, in the person's language. */
function trik_wc_sample_message(): void {
	?>
	<div class="trik-card">
		<h2><?php esc_html_e( 'What your customer sees', 'trik-woocommerce' ); ?></h2>
		<div class="trik-chat">
			<strong><?php echo esc_html( get_bloginfo( 'name' ) ); ?></strong>
			<div class="trik-bubble">
				<?php esc_html_e( 'Hi Mona 👋 we got your order #1041:', 'trik-woocommerce' ); ?><br>
				<?php esc_html_e( 'Cotton sheet set × 2', 'trik-woocommerce' ); ?><br>
				<?php
				echo wp_kses(
					__( '<b>Total EGP 480</b>, cash on delivery.', 'trik-woocommerce' ),
					array( 'b' => array() )
				);
				?>
				<br>
				<?php esc_html_e( 'Shall we ship it?', 'trik-woocommerce' ); ?>
			</div>
			<span><?php esc_html_e( 'Confirm', 'trik-woocommerce' ); ?></span>
			<span><?php esc_html_e( 'Change something', 'trik-woocommerce' ); ?></span>
			<span><?php esc_html_e( 'Cancel', 'trik-woocommerce' ); ?></span>
		</div>
	</div>
	<?php
}
