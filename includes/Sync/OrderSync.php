<?php
/**
 * Bestellstatus-Trigger und Storno.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Sync;

use HelloCashWooSync\Admin\Settings;
use HelloCashWooSync\Api\ApiException;
use HelloCashWooSync\Logging\Logger;
use HelloCashWooSync\Support\ApiFactory;
use HelloCashWooSync\Support\OrderMeta;

if (! defined('ABSPATH')) {
	exit;
}

final class OrderSync {

	private Settings $settings;
	private Logger $logger;

	public function __construct(?Settings $settings = null, ?Logger $logger = null) {
		$this->settings = $settings ?? new Settings();
		$this->logger   = $logger ?? new Logger();
	}

	public function register(): void {
		add_action('woocommerce_order_status_processing', array($this, 'on_status'), 20, 2);
		add_action('woocommerce_order_status_completed', array($this, 'on_status'), 20, 2);
		add_action('woocommerce_order_status_refunded', array($this, 'on_refunded'), 20, 2);
	}

	/**
	 * @param int         $order_id Bestell-ID.
	 * @param object|null $order    Bestellung.
	 */
	public function on_status($order_id, $order = null): void {
		$order = $order ?: wc_get_order($order_id);
		if (! $order) {
			return;
		}
		$status = $order->get_status();
		$this->maybe_create_documents($order, $status, false);
	}

	/**
	 * @param int         $order_id Bestell-ID.
	 * @param object|null $order    Bestellung.
	 */
	public function on_refunded($order_id, $order = null): void {
		$order = $order ?: wc_get_order($order_id);
		if (! $order) {
			return;
		}
		if ($this->settings->is_yes('disable_auto_cancel')) {
			$this->logger->info('Automatisches Storno ist deaktiviert', array('order_id' => $order->get_id()));
			return;
		}
		if (! OrderMeta::has_invoice($order) || OrderMeta::invoice_is_cancelled($order)) {
			return;
		}

		try {
			$this->invoice_service()->cancel_for_order($order, 'WooCommerce-Bestellung rückerstattet');
		} catch (ApiException $e) {
			$this->remember_error($order, $e);
		}
	}

	/**
	 * @param object $order WC_Order.
	 */
	public function maybe_create_documents($order, string $status, bool $manual): void {
		if (! $this->settings->has_token()) {
			return;
		}

		do_action('hellocash_woo_sync_before_order_sync', $order, $status, $manual);

		$invoice_trigger = (string) $this->settings->get('invoice_trigger', 'processing');
		$dn_trigger      = (string) $this->settings->get('delivery_note_trigger', 'manual');

		$create_dn      = $manual || $dn_trigger === $status;
		$create_invoice = $manual || $invoice_trigger === $status;

		// Lieferschein zuerst, damit die Rechnung ihn verknüpfen kann.
		if ($create_dn && ! OrderMeta::has_delivery_note($order) && ($manual || 'manual' !== $dn_trigger)) {
			try {
				$this->delivery_note_service()->create_for_order($order);
			} catch (ApiException $e) {
				$this->remember_error($order, $e);
			}
		}

		if ($create_invoice && ! OrderMeta::has_invoice($order) && ($manual || 'manual' !== $invoice_trigger)) {
			try {
				$this->invoice_service()->create_for_order($order);
			} catch (ApiException $e) {
				$this->remember_error($order, $e);
			}
		}

		do_action('hellocash_woo_sync_after_order_sync', $order, $status, $manual);
	}

	/**
	 * Stellt sicher, dass eine Rechnung existiert, z. B. für E-Mail-Anhänge.
	 *
	 * @param object $order WC_Order.
	 */
	public function ensure_invoice($order): bool {
		if (OrderMeta::has_invoice($order)) {
			return true;
		}
		if (! $this->settings->has_token()) {
			return false;
		}
		try {
			$this->invoice_service()->create_for_order($order);
			return OrderMeta::has_invoice($order);
		} catch (ApiException $e) {
			$this->remember_error($order, $e);
			return false;
		}
	}

	/**
	 * @param object $order WC_Order.
	 */
	public function ensure_delivery_note($order): bool {
		if (OrderMeta::has_delivery_note($order)) {
			return true;
		}
		if (! $this->settings->has_token()) {
			return false;
		}
		try {
			$this->delivery_note_service()->create_for_order($order);
			return OrderMeta::has_delivery_note($order);
		} catch (ApiException $e) {
			$this->remember_error($order, $e);
			return false;
		}
	}

	public function invoice_service(): InvoiceService {
		$client = ApiFactory::make($this->settings, $this->logger);
		return new InvoiceService($client, $this->settings, $this->logger);
	}

	public function delivery_note_service(): DeliveryNoteService {
		$client = ApiFactory::make($this->settings, $this->logger);
		return new DeliveryNoteService($client, $this->settings, $this->logger);
	}

	/**
	 * @param object       $order WC_Order.
	 * @param ApiException $e     Fehler.
	 */
	private function remember_error($order, ApiException $e): void {
		$message = $e->getMessage();
		OrderMeta::set($order, OrderMeta::LAST_ERROR, $message);
		OrderMeta::save($order);
		$this->logger->error(
			'helloCash-Synchronisierung fehlgeschlagen',
			array(
				'order_id' => $order->get_id(),
				'code'     => $e->get_error_code(),
				'message'  => $message,
			)
		);
		$order->add_order_note(sprintf(__('helloCash: %s', 'hellocash-woocommerce-sync'), $message));
	}
}
