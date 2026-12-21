<?php
/**
 * WP-Cron für Lager- und Preissync sowie den Artikel-Import.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Cron;

use HelloCashWooSync\Admin\Settings;
use HelloCashWooSync\Sync\ProductImporter;
use HelloCashWooSync\Sync\StockPriceSync;

if (! defined('ABSPATH')) {
	exit;
}

final class Cron {

	public const STOCK_HOOK  = 'hellocash_woo_sync_stock';
	public const PRICE_HOOK  = 'hellocash_woo_sync_price';
	public const IMPORT_HOOK = 'hellocash_woo_sync_import';
	public const SCHEDULE    = 'hellocash_woo_sync_fifteen_minutes';

	public function register(): void {
		add_filter('cron_schedules', array($this, 'schedules'));
		add_action(self::STOCK_HOOK, array($this, 'run_stock'));
		add_action(self::PRICE_HOOK, array($this, 'run_price'));
		add_action(self::IMPORT_HOOK, array($this, 'run_import'));
		add_action('update_option_' . Settings::OPTION, array($this, 'reschedule'), 10, 0);
		$this->ensure_scheduled();
	}

	/**
	 * @param array<string, array<string, mixed>> $schedules
	 * @return array<string, array<string, mixed>>
	 */
	public function schedules(array $schedules): array {
		$schedules[ self::SCHEDULE ] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __('Alle 15 Minuten (helloCash)', 'hellocash-woocommerce-sync'),
		);
		return $schedules;
	}

	public static function activate(): void {
		$cron = new self();
		$cron->ensure_scheduled();
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook(self::STOCK_HOOK);
		wp_clear_scheduled_hook(self::PRICE_HOOK);
		wp_clear_scheduled_hook(self::IMPORT_HOOK);
	}

	public function reschedule(): void {
		self::deactivate();
		$this->ensure_scheduled();
	}

	public function ensure_scheduled(): void {
		$settings = new Settings();
		if ($settings->is_yes('sync_stock') && ! wp_next_scheduled(self::STOCK_HOOK)) {
			wp_schedule_event(time() + 60, self::SCHEDULE, self::STOCK_HOOK);
		}
		if (! $settings->is_yes('sync_stock')) {
			wp_clear_scheduled_hook(self::STOCK_HOOK);
		}
		if ($settings->is_yes('sync_price') && ! wp_next_scheduled(self::PRICE_HOOK)) {
			wp_schedule_event(time() + 90, self::SCHEDULE, self::PRICE_HOOK);
		}
		if (! $settings->is_yes('sync_price')) {
			wp_clear_scheduled_hook(self::PRICE_HOOK);
		}
		if ($settings->is_yes('import_articles') && ! wp_next_scheduled(self::IMPORT_HOOK)) {
			wp_schedule_event(time() + 120, self::SCHEDULE, self::IMPORT_HOOK);
		}
		if (! $settings->is_yes('import_articles')) {
			wp_clear_scheduled_hook(self::IMPORT_HOOK);
		}
	}

	public function run_stock(): void {
		$settings = new Settings();
		if (! $settings->is_yes('sync_stock')) {
			return;
		}
		( new StockPriceSync($settings) )->sync_stock();
	}

	public function run_price(): void {
		$settings = new Settings();
		if (! $settings->is_yes('sync_price')) {
			return;
		}
		( new StockPriceSync($settings) )->sync_price();
	}

	public function run_import(): void {
		$settings = new Settings();
		if (! $settings->is_yes('import_articles')) {
			return;
		}
		( new ProductImporter($settings) )->run_scheduled();
	}
}
