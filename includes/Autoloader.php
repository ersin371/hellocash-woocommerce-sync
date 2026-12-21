<?php
/**
 * PSR-4 Autoloader für HelloCashWooSync.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync;

if (! defined('ABSPATH')) {
	exit;
}

final class Autoloader {

	public static function register(): void {
		spl_autoload_register(array(self::class, 'load'));
	}

	public static function load(string $class): void {
		$prefix = __NAMESPACE__ . '\\';
		if (strncmp($prefix, $class, strlen($prefix)) !== 0) {
			return;
		}

		$relative = substr($class, strlen($prefix));
		$file     = HELLOCASH_WOO_SYNC_PATH . 'includes/' . str_replace('\\', '/', $relative) . '.php';

		if (is_readable($file)) {
			require_once $file;
		}
	}
}
