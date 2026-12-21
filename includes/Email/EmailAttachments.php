<?php
/**
 * Hängt helloCash-PDFs an WooCommerce-E-Mails an.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Email;

use HelloCashWooSync\Admin\Settings;
use HelloCashWooSync\Api\ApiException;
use HelloCashWooSync\Logging\Logger;
use HelloCashWooSync\Sync\OrderSync;
use HelloCashWooSync\Support\OrderMeta;

if (! defined('ABSPATH')) {
	exit;
}

final class EmailAttachments {

	private Settings $settings;
	private Logger $logger;

	public function __construct(?Settings $settings = null, ?Logger $logger = null) {
		$this->settings = $settings ?? new Settings();
		$this->logger   = $logger ?? new Logger();
	}

	public function register(): void {
		add_filter('woocommerce_email_settings_customer_processing_order', array($this, 'email_settings'));
		add_filter('woocommerce_email_settings_customer_completed_order', array($this, 'email_settings'));
		add_filter('woocommerce_email_attachments', array($this, 'attach'), 20, 4);
	}

	/**
	 * @param array<int, array<string, mixed>> $settings
	 * @return array<int, array<string, mixed>>
	 */
	public function email_settings(array $settings): array {
		$settings[] = array(
			'title'   => __('helloCash-Rechnungs-PDF anhängen', 'hellocash-woocommerce-sync'),
			'desc'    => __('Hängt das helloCash-Rechnungs-PDF an diese E-Mail an. Fehlt die Rechnung noch, wird sie zuvor erstellt.', 'hellocash-woocommerce-sync'),
			'id'      => 'hellocash_attach_invoice',
			'type'    => 'checkbox',
			'default' => 'no',
		);
		$settings[] = array(
			'title'   => __('helloCash-Lieferschein-PDF anhängen', 'hellocash-woocommerce-sync'),
			'desc'    => __('Hängt das helloCash-Lieferschein-PDF an diese E-Mail an.', 'hellocash-woocommerce-sync'),
			'id'      => 'hellocash_attach_delivery_note',
			'type'    => 'checkbox',
			'default' => 'no',
		);
		return $settings;
	}

	/**
	 * @param array<int, string> $attachments
	 * @param string             $email_id
	 * @param object|null        $order
	 * @param object|null        $email
	 * @return array<int, string>
	 */
	public function attach($attachments, $email_id, $order, $email = null) {
		unset($email);
		if (! is_array($attachments)) {
			$attachments = array();
		}
		if (! $order || ! is_a($order, 'WC_Order')) {
			return $attachments;
		}
		if (! in_array($email_id, array('customer_processing_order', 'customer_completed_order'), true)) {
			return $attachments;
		}

		$sync = new OrderSync($this->settings, $this->logger);

		if ($this->email_option_enabled($email_id, 'hellocash_attach_invoice') || $this->settings->is_yes('email_attach_invoice')) {
			if ($sync->ensure_invoice($order) && OrderMeta::has_invoice($order)) {
				$path = $this->store_pdf($order, 'invoice');
				if ($path) {
					$attachments[] = $path;
				}
			}
		}

		if ($this->email_option_enabled($email_id, 'hellocash_attach_delivery_note') || $this->settings->is_yes('email_attach_delivery_note')) {
			if ($sync->ensure_delivery_note($order) && OrderMeta::has_delivery_note($order)) {
				$path = $this->store_pdf($order, 'delivery_note');
				if ($path) {
					$attachments[] = $path;
				}
			}
		}

		return $attachments;
	}

	private function email_option_enabled(string $email_id, string $key): bool {
		$option = get_option('woocommerce_' . $email_id . '_settings', array());
		return is_array($option) && isset($option[ $key ]) && 'yes' === $option[ $key ];
	}

	/**
	 * @param object $order WC_Order.
	 */
	private function store_pdf($order, string $kind): string {
		try {
			$sync = new OrderSync($this->settings, $this->logger);
			$pdf  = 'invoice' === $kind
				? $sync->invoice_service()->pdf_for_order($order)
				: $sync->delivery_note_service()->pdf_for_order($order);
		} catch (ApiException $e) {
			$this->logger->error('PDF für E-Mail konnte nicht geladen werden', array('order_id' => $order->get_id(), 'error' => $e->getMessage()));
			return '';
		}

		$upload = wp_upload_dir();
		$dir    = trailingslashit($upload['basedir']) . 'hellocash-woocommerce-sync/pdf';
		wp_mkdir_p($dir);
		$number = 'invoice' === $kind
			? (string) OrderMeta::get($order, OrderMeta::INVOICE_NUMBER, (string) $order->get_id())
			: (string) OrderMeta::get($order, OrderMeta::DELIVERY_NOTE_NUMBER, (string) $order->get_id());
		$filename = sanitize_file_name(('invoice' === $kind ? 'Rechnung-' : 'Lieferschein-') . $number . '.pdf');
		$path     = $dir . '/' . $filename;
		file_put_contents($path, $pdf);
		return $path;
	}
}
