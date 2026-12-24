<?php
/**
 * The plugin's own rules, without WordPress: `php tests/plugin.php` (CI runs it on the oldest and the newest PHP). The few
 * WordPress functions it needs are stand-ins below; the pages and both checkouts are tried in a real WordPress (README.md).
 */

declare(strict_types=1);

const ABSPATH = __DIR__;
const MINUTE_IN_SECONDS = 60;
const HOUR_IN_SECONDS = 3600;
const KB_IN_BYTES = 1024;
const TRIK_WC_OPTION = 'trik_woocommerce';
const TRIK_WC_PAGE = 'trik-woocommerce';
const TRIK_WC_DEFAULT_API = 'https://api.trik.chat';
const TRIK_WC_DEFAULT_APP = 'https://app.trik.chat';

final class Left extends Exception {}

final class World
{
    public static array $db = [];         // the options table
    public static array $cache = [];      // this process's copy of it
    public static array $transients = [];
    public static array $hooks = [];
    public static array $sent = [];
    public static float $takes = 0.0;     // how long Trik holds a request
    public static array $answers = [];    // what Trik answers, in order
    public static mixed $during = null;   // what happens elsewhere while Trik answers
    public static object $wc;

    public static function reset(array $option = []): void
    {
        [self::$db, self::$cache, self::$transients, self::$sent, self::$takes, self::$answers, self::$during] = [[TRIK_WC_OPTION => $option], [], [], [], 0.0, [], null];
        $_POST = $_GET = [];
        self::$wc = (object) ['session' => new Session, 'cart' => new Cart];
    }

    public static function call(array $args): array
    {
        self::$sent[] = $args;
        if (self::$takes > 0) {
            usleep((int) (min(self::$takes, $args['timeout']) * 1000000));
        }
        if (self::$during !== null) {
            (self::$during)();
        }
        [$status, $body] = array_shift(self::$answers) ?? [200, ['data' => []]];

        return ['status' => $status, 'body' => json_encode($body)];
    }

    /** What WordPress runs at the end of a request. */
    public static function end(): void
    {
        foreach (self::$hooks['shutdown'] ?? [] as $do) {
            $do();
        }
    }
}

final class Session
{
    public array $kept = [];

    public function get(string $k, mixed $default = null): mixed { return $this->kept[$k] ?? $default; }

    public function set(string $k, mixed $v): void { $this->kept[$k] = $v; }

    public function __unset(string $k): void { unset($this->kept[$k]); }
}

class WC_Product
{
    public function get_name(): string { return 'Cotton sheet'; }

    public function get_price(): string { return '480'; }

    public function get_sku(): string { return ''; }

    public function get_id(): int { return 10; }
}

final class Cart
{
    public int $quantity = 1;

    public function get_cart(): array { return [['data' => new WC_Product, 'quantity' => $this->quantity]]; }

    public function get_total(string $context): string { return (string) (480 * $this->quantity); }
}

function WC(): object { return World::$wc; }
function get_option(string $k, mixed $default = false): mixed { return World::$cache[$k] ??= World::$db[$k] ?? $default; }
function update_option(string $k, mixed $v): void { World::$db[$k] = World::$cache[$k] = $v; }
function wp_cache_delete(string $k, string $group = ''): void { if ($k === 'alloptions') { World::$cache = []; } }
function get_transient(string $k): mixed { return World::$transients[$k] ?? false; }
function set_transient(string $k, mixed $v, int $ttl = 0): void { World::$transients[$k] = $v; }
function delete_transient(string $k): void { unset(World::$transients[$k]); }
function add_action(string $hook, callable $do): void { World::$hooks[$hook][] = $do; }
function add_filter(string $hook, callable $do): void { World::$hooks[$hook][] = $do; }
function wp_remote_request(string $url, array $args): array { return World::call(['url' => $url] + $args); }
function wp_remote_post(string $url, array $args): array { return World::call(['url' => $url, 'method' => 'POST'] + $args); }
function wp_remote_retrieve_response_code(array $r): int { return $r['status']; }
function wp_remote_retrieve_body(array $r): string { return $r['body']; }
function is_wp_error(mixed $r): bool { return false; }
function untrailingslashit(string $s): string { return rtrim($s, '/'); }
function wp_json_encode(mixed $v): string { return (string) json_encode($v); }
function wp_generate_uuid4(): string { return bin2hex(random_bytes(16)); }
function wp_strip_all_tags(string $s): string { return strip_tags($s); }
function wp_unslash(mixed $v): mixed { return $v; }
function sanitize_text_field(string $s): string { return trim(strip_tags($s)); }
function sanitize_email(string $s): string { return $s; }
function esc_url_raw(string $s, array $schemes): string { return in_array(parse_url($s, PHP_URL_SCHEME), $schemes, true) ? $s : ''; }
function get_woocommerce_currency(): string { return 'EGP'; }
function wc_get_cart_url(): string { return 'https://shop.example/cart/'; }
function current_user_can(string $what): bool { return true; }
function get_current_user_id(): int { return 1; }
function check_admin_referer(string $action): void {}
function admin_url(string $path = ''): string { return 'https://shop.example/wp-admin/'.$path; }
function wp_clear_scheduled_hook(string $hook): void {}
function __(string $s, string $domain): string { return $s; }
function wp_safe_redirect(string $to): void { throw new Left($to); }

$root = dirname(__DIR__).'/trik-woocommerce/includes/';
foreach (['money', 'settings', 'api', 'carts', 'connect'] as $file) {
    require $root.$file.'.php';
}

const KEY = 'trk_live_0a1b2c3d_KKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKK';
const NEW_KEY = 'trk_live_1a1b2c3d_NNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNN';

$failed = 0;
function check(string $what, bool $holds): void
{
    global $failed;
    echo $holds ? '  ok    ' : '  FAILS ', $what, "\n";
    $failed += $holds ? 0 : 1;
}
/** One of the plugin's admin-post.php forms, up to the redirect. */
function press(string $action, array $post = []): string
{
    $_POST = $post;
    try {
        World::$hooks['admin_post_'.$action][0]();
    } catch (Left) {
    }

    return (string) (get_transient('trik_wc_notice_1')['text'] ?? '');
}

// ---- an install of 0.1.1
World::reset(['api_url' => 'https://api.trik.chat', 'api_key' => KEY]);
$s = trik_wc_settings();
check('an update from 0.1.1 keeps the key, and switches nothing on', $s['api_key'] === KEY && ! $s['thank_you'] && ! $s['button'] && ! $s['pages']);

// ---- carts
World::reset(['api_key' => KEY]);
trik_wc_checkout_details('01012345678', 'Mona Ali', '');
check('a cart waits for the end of the request: the page is made first', World::$sent === []);
World::end();
check('and is sent then, once', count(World::$sent) === 1 && World::$sent[0]['blocking'] === false);
World::end();
trik_wc_checkout_details('01012345678', 'Mona Ali', '');
World::end();
check('the same cart is not sent again', count(World::$sent) === 1);

World::reset(['api_key' => KEY]);
World::$takes = 60; // Trik holds every request
trik_wc_checkout_details('01012345678', 'Mona Ali', '');
World::end();
$from = microtime(true);
foreach ([2, 3, 4] as $quantity) {
    WC()->cart->quantity = $quantity;
    trik_wc_push_cart(trik_wc_cart_payload());
    World::end();
}
check('with Trik hanging, only the first request of a minute notices', microtime(true) - $from < 0.5 && count(World::$sent) === 1);
$from = microtime(true);
trik_wc_cart_done();
World::end();
$last = json_decode(end(World::$sent)['body'], true)['carts'][0];
check('an order is still told, in a second at most', $last['completed'] === true && microtime(true) - $from < 1.5);
World::$takes = 0;
World::$transients = []; // a minute later
WC()->session->set('trik_phone', '01012345678');
trik_wc_push_cart(trik_wc_cart_payload());
World::end();
check('the cart that was held back goes out with the next change', count(World::$sent) === 3);

// ---- the key
World::reset(['api_key' => KEY, 'api_url' => 'https://api.trik.chat']);
$said = press('trik_wc_key', ['trik_key' => '', 'trik_url' => 'https://evil.example']);
check('the saved key never goes to a new address without being typed again', trik_wc_settings()['api_url'] === 'https://api.trik.chat' && World::$sent === [] && $said !== 'Saved.');
press('trik_wc_key', ['trik_key' => NEW_KEY, 'trik_url' => 'https://other.example']);
check('a new address with its key is taken', trik_wc_settings()['api_key'] === NEW_KEY && trik_wc_settings()['api_url'] === 'https://other.example');

World::reset(['api_key' => KEY]);
World::$during = static function (): void { World::$db[TRIK_WC_OPTION] = ['api_key' => NEW_KEY, 'rest_key_id' => 7]; }; // connected again in another tab meanwhile
World::$answers = [[200, ['data' => ['connection' => ['whatsapp' => ['number' => '+201000000000', 'status' => 'connected']]]]]];
trik_wc_summary();
World::$cache = [];
check('an answer that comes late never brings an old key back', trik_wc_settings()['api_key'] === NEW_KEY && trik_wc_settings()['rest_key_id'] === 7);
check('nor says anything about the new one', trik_wc_settings()['phone'] === '' && ! trik_wc_settings()['pages']);

// ---- disconnecting
foreach ([200 => true, 401 => true, 503 => false] as $status => $done) {
    World::reset(['api_key' => KEY, 'thank_you' => true, 'button' => true]);
    World::$answers = [[$status, ['data' => []]]];
    $said = press('trik_wc_disconnect');
    $s = trik_wc_settings();
    check("Disconnect ends it here and turns the switches off (Trik answered {$status})", $s['api_key'] === '' && ! $s['thank_you'] && ! $s['button']);
    check($done ? '  and says so' : '  and says when Trik could not be told', ($said === 'Your shop is disconnected from Trik.') === $done);
}

exit($failed > 0 ? 1 : 0);
