<?php
/**
 * Calls to Trik, always from the shop's server, always with a short timeout.
 *
 * @package Trik
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

/**
 * One call. `status` 0: Trik could not be reached in time (or answered something that isn't JSON).
 *
 * @param string                    $method  GET, POST, PUT or DELETE.
 * @param string                    $path    Below the API's address, e.g. /v1/store-pages/summary.
 * @param array<string, mixed>|null $body    Sent as JSON.
 * @param int                       $timeout Seconds.
 * @param array<string, string>     $headers More headers.
 * @return array{status: int, data: array<mixed>, code: string}
 */
function trik_wc_call( string $method, string $path, ?array $body = null, int $timeout = 8, array $headers = array() ): array {
	$key = trik_wc_settings()['api_key'];
	if ( '' !== $key ) {
		$headers['Authorization'] = 'Bearer ' . $key;
	}
	$response = wp_remote_request(
		trik_wc_api_url() . $path,
		array(
			'method'              => $method,
			'timeout'             => $timeout,
			'redirection'         => 0, // the key never follows a redirect to another host.
			'limit_response_size' => 512 * KB_IN_BYTES,
			'headers'             => array_merge(
				array(
					'Accept'       => 'application/json',
					'Content-Type' => 'application/json',
				),
				$headers
			),
			'body'                => null === $body ? null : wp_json_encode( $body ),
		)
	);
	if ( is_wp_error( $response ) ) {
		return array(
			'status' => 0,
			'data'   => array(),
			'code'   => 'unreachable',
		);
	}
	$status = (int) wp_remote_retrieve_response_code( $response );
	$json   = json_decode( (string) wp_remote_retrieve_body( $response ), true );

	return array(
		'status' => is_array( $json ) ? $status : ( $status >= 400 ? $status : 0 ),
		'data'   => is_array( $json ) && is_array( $json['data'] ?? null ) ? $json['data'] : array(),
		'code'   => is_array( $json ) && is_string( $json['code'] ?? null ) ? $json['code'] : '',
	);
}

/**
 * The shop's day. Also remembers the WhatsApp number for the shop's pages, which never call Trik themselves.
 *
 * @param int $timeout Seconds.
 * @return array{status: int, data: array<mixed>, code: string}
 */
function trik_wc_summary( int $timeout = 8 ): array {
	$key    = trik_wc_settings()['api_key'];
	$answer = trik_wc_call( 'GET', '/v1/store-pages/summary', null, $timeout );
	if ( 0 !== $answer['status'] && $answer['status'] < 429 ) {
		$pages = 200 === $answer['status'];
		if ( trik_wc_settings()['pages'] !== $pages ) {
			trik_wc_save( array( 'pages' => $pages ), $key );
		}
	}
	if ( 200 === $answer['status'] ) {
		$number = $answer['data']['connection']['whatsapp'] ?? array();
		trik_wc_remember_phone( (string) ( $number['number'] ?? '' ), 'connected' === ( $number['status'] ?? '' ), $key );
	} elseif ( in_array( $answer['status'], array( 401, 403, 404, 423 ), true ) ) {
		trik_wc_remember_phone( trik_wc_settings()['phone'], false, $key ); // Trik said no: nothing in the shop may lead there.
	}
	return $answer;
}

/**
 * Saves the number when it changed.
 *
 * @param string $phone As Trik shows it.
 * @param bool   $on    Whether it is connected.
 * @param string $key   The key Trik was asked with.
 */
function trik_wc_remember_phone( string $phone, bool $on, string $key ): void {
	$now    = trik_wc_settings();
	$digits = (string) preg_replace( '/\D+/', '', $phone );
	$on     = $on && strlen( $digits ) >= 6 && strlen( $digits ) <= 15;
	if ( $digits !== $now['phone'] || $on !== $now['phone_on'] ) {
		trik_wc_save(
			array(
				'phone'    => $digits,
				'phone_on' => $on,
			),
			$key
		);
	}
}

// Once an hour, so the shop's button and thank-you page follow the number without anybody opening Trik's page.
add_action(
	'trik_wc_refresh',
	static function (): void {
		if ( '' !== trik_wc_settings()['api_key'] ) {
			trik_wc_summary();
		}
	}
);
add_action(
	'admin_init',
	static function (): void {
		$settings = trik_wc_settings();
		$wanted   = '' !== $settings['api_key'] && ( $settings['thank_you'] || $settings['button'] );
		$next     = wp_next_scheduled( 'trik_wc_refresh' );
		if ( $wanted && false === $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'trik_wc_refresh' );
		} elseif ( ! $wanted && false !== $next ) {
			wp_clear_scheduled_hook( 'trik_wc_refresh' );
		}
	}
);
