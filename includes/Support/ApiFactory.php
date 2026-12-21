<?php
/**
 * Erzeugt den API-Client aus den gespeicherten Einstellungen.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Support;

use HelloCashWooSync\Admin\Settings;
use HelloCashWooSync\Api\ApiClient;
use HelloCashWooSync\Logging\Logger;

if (! defined('ABSPATH')) {
	exit;
}

final class ApiFactory {

	public static function make(?Settings $settings = null, ?Logger $logger = null): ApiClient {
		$settings = $settings ?? new Settings();
		$logger   = $logger ?? new Logger();

		return new ApiClient(
			$settings->token(),
			null,
			$logger,
			$settings->base_url()
		);
	}
}
