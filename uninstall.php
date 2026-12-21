<?php
/**
 * Aufräumen bei Deinstallation. Bestell-Metadaten bleiben erhalten,
 * damit Rechnungs- und Lieferscheinnummern nachvollziehbar bleiben.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

if (! defined('WP_UNINSTALL_PLUGIN')) {
	exit;
}

$options = array(
	'hellocash_woo_sync_settings',
	'hellocash_woo_sync_export_job',
	'hellocash_woo_sync_import_job',
	'hellocash_woo_sync_cache_employees',
	'hellocash_woo_sync_cache_payment_methods',
	'hellocash_woo_sync_cache_tax_rates',
);

$transients = array(
	'hellocash_woo_sync_github_release',
);

foreach ($options as $option) {
	delete_option($option);
}

foreach ($transients as $transient) {
	delete_transient($transient);
}

wp_clear_scheduled_hook('hellocash_woo_sync_stock');
wp_clear_scheduled_hook('hellocash_woo_sync_price');
wp_clear_scheduled_hook('hellocash_woo_sync_import');

$upload = wp_upload_dir();
if (empty($upload['error'])) {
	$log = trailingslashit($upload['basedir']) . 'hellocash-woocommerce-sync/debug.log';
	if (is_string($log) && file_exists($log)) {
		wp_delete_file($log);
	}
}
