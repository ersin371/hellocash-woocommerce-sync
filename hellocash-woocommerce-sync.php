<?php
/**
 * Plugin Name:       helloCash WooCommerce Sync
 * Plugin URI:        https://myhellocash.com/docs/api
 * Description:       Synchronisiert WooCommerce mit helloCash: Rechnungen, Lieferscheine, Kunden, Lager, Preise, Artikel-Export und Artikel-Import.
 * Version:           1.2.0
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Author:            Laminat & Co / MFA Böden & Co GmbH
 * Text Domain:       hellocash-woocommerce-sync
 * Domain Path:       /languages
 * WC requires at least: 8.4
 * WC tested up to:   9.9
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
	exit;
}

define('HELLOCASH_WOO_SYNC_VERSION', '1.2.0');
define('HELLOCASH_WOO_SYNC_FILE', __FILE__);
define('HELLOCASH_WOO_SYNC_PATH', plugin_dir_path(__FILE__));
define('HELLOCASH_WOO_SYNC_URL', plugin_dir_url(__FILE__));
define('HELLOCASH_WOO_SYNC_BASENAME', plugin_basename(__FILE__));

require_once HELLOCASH_WOO_SYNC_PATH . 'includes/Autoloader.php';

HelloCashWooSync\Autoloader::register();

/**
 * GitHub-Updater früh registrieren, damit Plugin-Updates unabhängig von WooCommerce greifen.
 */
add_action(
	'plugins_loaded',
	static function (): void {
		( new HelloCashWooSync\Updater\GitHubUpdater() )->register();
	},
	5
);

/**
 * HPOS-Kompatibilität deklarieren.
 */
add_action(
	'before_woocommerce_init',
	static function (): void {
		if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				HELLOCASH_WOO_SYNC_FILE,
				true
			);
		}
	}
);

/**
 * Plugin starten, sobald WooCommerce geladen ist.
 */
add_action(
	'plugins_loaded',
	static function (): void {
		load_plugin_textdomain(
			'hellocash-woocommerce-sync',
			false,
			dirname(HELLOCASH_WOO_SYNC_BASENAME) . '/languages'
		);

		if (! class_exists('WooCommerce')) {
			add_action(
				'admin_notices',
				static function (): void {
					echo '<div class="notice notice-error"><p>';
					echo esc_html__('helloCash WooCommerce Sync benötigt WooCommerce 8.4 oder neuer.', 'hellocash-woocommerce-sync');
					echo '</p></div>';
				}
			);
			return;
		}

		HelloCashWooSync\Plugin::instance()->boot();
	},
	20
);

register_activation_hook(
	__FILE__,
	static function (): void {
		HelloCashWooSync\Cron\Cron::activate();
	}
);

register_deactivation_hook(
	__FILE__,
	static function (): void {
		HelloCashWooSync\Cron\Cron::deactivate();
	}
);
