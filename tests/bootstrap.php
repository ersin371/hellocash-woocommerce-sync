<?php
/**
 * PHPUnit bootstrap with minimal WordPress stubs.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
	define('ABSPATH', sys_get_temp_dir() . '/hellocash-woo-sync-abspath/');
}

if (! defined('HELLOCASH_WOO_SYNC_VERSION')) {
	define('HELLOCASH_WOO_SYNC_VERSION', '1.2.0');
}
if (! defined('HELLOCASH_WOO_SYNC_PATH')) {
	define('HELLOCASH_WOO_SYNC_PATH', dirname(__DIR__) . '/');
}
if (! defined('HELLOCASH_WOO_SYNC_BASENAME')) {
	define('HELLOCASH_WOO_SYNC_BASENAME', 'hellocash-woocommerce-sync/hellocash-woocommerce-sync.php');
}
if (! defined('HOUR_IN_SECONDS')) {
	define('HOUR_IN_SECONDS', 3600);
}
if (! defined('MINUTE_IN_SECONDS')) {
	define('MINUTE_IN_SECONDS', 60);
}

$GLOBALS['hellocash_test_options']     = array();
$GLOBALS['hellocash_test_transients']  = array();
$GLOBALS['hellocash_test_filters']     = array();

require_once HELLOCASH_WOO_SYNC_PATH . 'includes/Autoloader.php';
HelloCashWooSync\Autoloader::register();

if (! function_exists('__')) {
	function __(string $text, string $domain = 'default'): string {
		return $text;
	}
}

if (! function_exists('apply_filters')) {
	function apply_filters(string $hook, $value, ...$args) {
		if (empty($GLOBALS['hellocash_test_filters'][ $hook ])) {
			return $value;
		}
		foreach ($GLOBALS['hellocash_test_filters'][ $hook ] as $callback) {
			$value = $callback($value, ...$args);
		}
		return $value;
	}
}

if (! function_exists('add_filter')) {
	function add_filter(string $hook, $callback, int $priority = 10, int $accepted_args = 1): bool {
		$GLOBALS['hellocash_test_filters'][ $hook ][] = $callback;
		return true;
	}
}

if (! function_exists('add_action')) {
	function add_action(string $hook, $callback, int $priority = 10, int $accepted_args = 1): bool {
		return add_filter($hook, $callback, $priority, $accepted_args);
	}
}

if (! function_exists('get_option')) {
	function get_option(string $key, $default = false) {
		return array_key_exists($key, $GLOBALS['hellocash_test_options'])
			? $GLOBALS['hellocash_test_options'][ $key ]
			: $default;
	}
}

if (! function_exists('update_option')) {
	function update_option(string $key, $value, $autoload = true): bool {
		$GLOBALS['hellocash_test_options'][ $key ] = $value;
		return true;
	}
}

if (! function_exists('get_transient')) {
	function get_transient(string $key) {
		return $GLOBALS['hellocash_test_transients'][ $key ] ?? false;
	}
}

if (! function_exists('set_transient')) {
	function set_transient(string $key, $value, int $ttl = 0): bool {
		$GLOBALS['hellocash_test_transients'][ $key ] = $value;
		$GLOBALS['hellocash_test_transient_ttls'][ $key ] = $ttl;
		return true;
	}
}

if (! function_exists('delete_transient')) {
	function delete_transient(string $key): bool {
		unset($GLOBALS['hellocash_test_transients'][ $key ], $GLOBALS['hellocash_test_transient_ttls'][ $key ]);
		return true;
	}
}

if (! function_exists('sanitize_text_field')) {
	function sanitize_text_field(string $value): string {
		return trim(strip_tags($value));
	}
}

if (! function_exists('sanitize_textarea_field')) {
	function sanitize_textarea_field(string $value): string {
		return trim($value);
	}
}

if (! function_exists('sanitize_key')) {
	function sanitize_key(string $value): string {
		return strtolower(preg_replace('/[^a-z0-9_\-]/', '', $value) ?? '');
	}
}

if (! function_exists('esc_url_raw')) {
	function esc_url_raw(string $url): string {
		return $url;
	}
}

if (! function_exists('absint')) {
	function absint($value): int {
		return abs((int) $value);
	}
}

if (! function_exists('wp_strip_all_tags')) {
	function wp_strip_all_tags(string $value): string {
		return trim(strip_tags($value));
	}
}

if (! function_exists('untrailingslashit')) {
	function untrailingslashit(string $value): string {
		return rtrim($value, '/\\');
	}
}

if (! function_exists('trailingslashit')) {
	function trailingslashit(string $value): string {
		return untrailingslashit($value) . '/';
	}
}

if (! function_exists('esc_html')) {
	function esc_html(string $text): string {
		return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
	}
}

if (! function_exists('wp_parse_url')) {
	function wp_parse_url(string $url, int $component = -1) {
		return parse_url($url, $component);
	}
}

if (! function_exists('wpautop')) {
	function wpautop(string $text): string {
		return '<p>' . str_replace("\n\n", '</p><p>', $text) . '</p>';
	}
}

if (! function_exists('current_user_can')) {
	function current_user_can(string $cap): bool {
		return true;
	}
}
