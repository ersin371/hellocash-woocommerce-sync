<?php
/**
 * Plugin-Bootstrap.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync;

use HelloCashWooSync\Admin\AdminPages;
use HelloCashWooSync\Admin\OrderMetabox;
use HelloCashWooSync\Admin\ProductFields;
use HelloCashWooSync\Cron\Cron;
use HelloCashWooSync\Email\EmailAttachments;
use HelloCashWooSync\Sync\OrderSync;

if (! defined('ABSPATH')) {
	exit;
}

final class Plugin {

	private static ?self $instance = null;

	public static function instance(): self {
		if (null === self::$instance) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function boot(): void {
		( new OrderSync() )->register();
		( new Cron() )->register();
		( new EmailAttachments() )->register();

		if (is_admin()) {
			( new AdminPages() )->register();
			( new OrderMetabox() )->register();
			( new ProductFields() )->register();
		}

		add_filter(
			'plugin_action_links_' . HELLOCASH_WOO_SYNC_BASENAME,
			static function (array $links): array {
				$url = admin_url('admin.php?page=wc-settings&tab=hellocash');
				array_unshift($links, '<a href="' . esc_url($url) . '">' . esc_html__('Einstellungen', 'hellocash-woocommerce-sync') . '</a>');
				return $links;
			}
		);
	}
}
