<?php
/**
 * Plugin Name:       Trik for WooCommerce
 * Plugin URI:        https://trik.chat/help
 * Description:       Sends abandoned carts to Trik so they can be followed up on WhatsApp. Orders, customers and products reach Trik without this plugin (WooCommerce's REST API and webhooks).
 * Version:           0.1.1
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Trik
 * License:           MIT
 * Text Domain:       trik-woocommerce
 * WC requires at least: 8.0
 *
 * Why a plugin at all: WooCommerce's REST API has no abandoned carts (a cart lives in the shopper's session until it
 * becomes an order). This plugin pushes the cart of a shopper who typed a phone number at checkout to Trik's store
 * API (POST /v1/store-api/carts, a store API key with the carts:write scope), and marks it completed once the order is
 * placed. Nothing else: no tracking scripts, no data beyond the cart, the name, the phone and the email.
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__.'/money.php';

const TRIK_WC_OPTION = 'trik_woocommerce';
const TRIK_WC_DEFAULT_API = 'https://api.trik.chat';

// HPOS (custom order tables) and the block checkout: the plugin reads no order tables.
add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

/** @return array{api_url: string, api_key: string} */
function trik_wc_settings(): array
{
    $saved = get_option(TRIK_WC_OPTION, []);

    return [
        'api_url' => is_array($saved) && ! empty($saved['api_url']) ? (string) $saved['api_url'] : TRIK_WC_DEFAULT_API,
        'api_key' => is_array($saved) && ! empty($saved['api_key']) ? (string) $saved['api_key'] : '',
    ];
}

// Settings › Trik: the store API key (created in Trik: Settings › Stores › your WooCommerce store › API keys).
add_action('admin_menu', static function (): void {
    add_options_page('Trik', 'Trik', 'manage_woocommerce', 'trik-woocommerce', 'trik_wc_settings_page');
});

// options.php asks for manage_options by default: shop managers who can open the page can also save it
add_filter('option_page_capability_trik_woocommerce', static fn (): string => 'manage_woocommerce');

add_action('admin_init', static function (): void {
    register_setting('trik_woocommerce', TRIK_WC_OPTION, [
        'type' => 'array',
        'sanitize_callback' => static function ($value): array {
            $value = is_array($value) ? $value : [];
            $url = esc_url_raw(trim((string) ($value['api_url'] ?? '')), ['https']);
            $key = trim((string) ($value['api_key'] ?? ''));
            if ($key === '') {
                $key = trik_wc_settings()['api_key']; // an empty field keeps the saved key (it is never shown again)
            } elseif (preg_match('/^trk_live_[0-9a-f]{8}_[A-Za-z0-9]{40}$/', $key) !== 1) {
                add_settings_error(TRIK_WC_OPTION, 'trik-key', __('That is not a Trik store API key.', 'trik-woocommerce'));
                $key = trik_wc_settings()['api_key'];
            }

            return ['api_url' => $url !== '' ? $url : TRIK_WC_DEFAULT_API, 'api_key' => $key];
        },
    ]);
});

function trik_wc_settings_page(): void
{
    $s = trik_wc_settings();
    echo '<div class="wrap"><h1>Trik</h1><form method="post" action="options.php">';
    settings_fields('trik_woocommerce');
    echo '<table class="form-table"><tr><th><label for="trik-key">'.esc_html__('Store API key', 'trik-woocommerce').'</label></th><td>';
    echo '<input id="trik-key" type="password" class="regular-text" autocomplete="off" name="'.esc_attr(TRIK_WC_OPTION).'[api_key]" placeholder="'.esc_attr($s['api_key'] !== '' ? substr($s['api_key'], 0, 17).'…' : 'trk_live_…').'">';
    echo '<p class="description">'.esc_html__('Needs the carts:write scope. Leave empty to keep the saved key.', 'trik-woocommerce').'</p></td></tr>';
    echo '<tr><th><label for="trik-url">'.esc_html__('Trik API address', 'trik-woocommerce').'</label></th><td>';
    echo '<input id="trik-url" type="url" class="regular-text" name="'.esc_attr(TRIK_WC_OPTION).'[api_url]" value="'.esc_attr($s['api_url']).'"></td></tr></table>';
    submit_button();
    echo '</form></div>';
}

/** The cart of this session as Trik's store API takes it, or null without a phone number. */
function trik_wc_cart_payload(bool $completed = false): ?array
{
    if (! function_exists('WC') || WC()->session === null || WC()->cart === null) {
        return null;
    }
    $phone = (string) WC()->session->get('trik_phone', '');
    if ($phone === '') {
        return null;
    }
    $id = (string) WC()->session->get('trik_cart_id', '');
    if ($id === '') {
        $id = wp_generate_uuid4();
        WC()->session->set('trik_cart_id', $id);
    }
    $currency = get_woocommerce_currency();
    $items = [];
    foreach (WC()->cart->get_cart() as $line) {
        $product = $line['data'] ?? null;
        if (! $product instanceof WC_Product) {
            continue;
        }
        $items[] = [
            'title' => mb_substr($product->get_name(), 0, 255),
            'quantity' => max(1, (int) $line['quantity']),
            'unit_price' => trik_wc_minor((float) $product->get_price(), $currency),
            'sku' => $product->get_sku() !== '' ? mb_substr($product->get_sku(), 0, 100) : null,
            'product_id' => (string) $product->get_id(),
        ];
    }
    if ($items === [] && ! $completed) {
        return null;
    }

    return [
        'external_id' => $id,
        'phone' => $phone,
        'name' => (string) WC()->session->get('trik_name', '') ?: null,
        'email' => (string) WC()->session->get('trik_email', '') ?: null,
        'currency' => $currency,
        'total' => trik_wc_minor((float) WC()->cart->get_total('edit'), $currency),
        'items' => array_slice($items, 0, 100),
        'recovery_url' => wc_get_cart_url(),
        'completed' => $completed,
        'updated_at' => gmdate('c'),
    ];
}

/** Fire and forget: the shopper never waits on Trik. */
function trik_wc_push(?array $cart): void
{
    $s = trik_wc_settings();
    if ($cart === null || $s['api_key'] === '') {
        return;
    }
    wp_remote_post(rtrim($s['api_url'], '/').'/v1/store-api/carts', [
        'blocking' => false,
        'timeout' => 3,
        'redirection' => 0,
        'headers' => ['Authorization' => 'Bearer '.$s['api_key'], 'Content-Type' => 'application/json', 'Accept' => 'application/json'],
        'body' => wp_json_encode(['carts' => [$cart]]),
    ]);
}

// The shopper typed their details at checkout (classic checkout: the order review refresh carries the form).
add_action('woocommerce_checkout_update_order_review', static function ($posted): void {
    parse_str(is_string($posted) ? $posted : '', $form);
    $phone = preg_replace('/[^0-9+]/', '', (string) ($form['billing_phone'] ?? ''));
    if (! is_string($phone) || strlen($phone) < 8 || WC()->session === null) {
        return;
    }
    WC()->session->set('trik_phone', $phone);
    WC()->session->set('trik_name', trim(sanitize_text_field((string) ($form['billing_first_name'] ?? '')).' '.sanitize_text_field((string) ($form['billing_last_name'] ?? ''))));
    WC()->session->set('trik_email', sanitize_email((string) ($form['billing_email'] ?? '')));
    trik_wc_push(trik_wc_cart_payload());
});

// The cart changed after the phone was known.
add_action('woocommerce_cart_updated', static function (): void {
    if (WC()->session !== null && WC()->session->get('trik_phone')) {
        trik_wc_push(trik_wc_cart_payload());
    }
});

// The order was placed: the cart is no longer abandoned.
add_action('woocommerce_checkout_order_processed', static function (): void {
    trik_wc_push(trik_wc_cart_payload(true));
    if (WC()->session !== null) {
        WC()->session->__unset('trik_cart_id');
    }
});
