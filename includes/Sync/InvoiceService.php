<?php
/**
 * helloCash-Rechnungen aus WooCommerce-Bestellungen.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Sync;

use HelloCashWooSync\Admin\Settings;
use HelloCashWooSync\Api\ApiClient;
use HelloCashWooSync\Api\ApiException;
use HelloCashWooSync\Domain\DocumentPayload;
use HelloCashWooSync\Domain\OrderSnapshot;
use HelloCashWooSync\Logging\Logger;
use HelloCashWooSync\Support\OrderMeta;

if (! defined('ABSPATH')) {
	exit;
}

final class InvoiceService {

	private ApiClient $client;
	private Settings $settings;
	private Logger $logger;
	private CustomerSync $customers;

	public function __construct(ApiClient $client, Settings $settings, ?Logger $logger = null, ?CustomerSync $customers = null) {
		$this->client    = $client;
		$this->settings  = $settings;
		$this->logger    = $logger ?? new Logger();
		$this->customers = $customers ?? new CustomerSync($client, $this->logger);
	}

	/**
	 * @param object $order WC_Order.
	 * @return array<string, mixed>
	 */
	public function create_for_order($order): array {
		if (OrderMeta::has_invoice($order)) {
			$existing = array(
				'id'             => (int) OrderMeta::get($order, OrderMeta::INVOICE_ID, 0),
				'invoice_number' => (string) OrderMeta::get($order, OrderMeta::INVOICE_NUMBER, ''),
				'status'         => (string) OrderMeta::get($order, OrderMeta::INVOICE_STATUS, 'completed'),
				'idempotent'     => true,
			);
			$this->logger->info('Rechnung bereits vorhanden, Erstellung übersprungen', array('order_id' => $order->get_id(), 'invoice_id' => $existing['id']));
			return $existing;
		}

		$lock = (int) OrderMeta::get($order, '_hellocash_invoice_lock', 0);
		if ($lock > 0 && ( time() - $lock ) < 120) {
			throw new ApiException('Die Rechnungserstellung läuft bereits.', 409, 'invoice_locked');
		}
		OrderMeta::set($order, '_hellocash_invoice_lock', time());
		OrderMeta::save($order);

		try {
			$snapshot = OrderSnapshot::from_order($order);
			$customer = $this->customers->sync_order_customer($order, $snapshot);
			$snapshot['customer_id'] = (int) ($customer['id'] ?? 0);

			$tax_rates = $this->tax_rates();
			$payload   = $this->build_payload($snapshot, $this->settings->all(), $tax_rates);

			/**
			 * Vor dem Erstellen der Rechnung.
			 *
			 * @param array<string, mixed> $payload  Payload.
			 * @param object               $order    Bestellung.
			 */
			$payload = apply_filters('hellocash_woo_sync_invoice_payload', $payload, $order);
			do_action('hellocash_woo_sync_before_invoice_create', $payload, $order);

			$invoice = $this->client->create_invoice($payload);
		} catch (ApiException $e) {
			OrderMeta::set($order, '_hellocash_invoice_lock', 0);
			OrderMeta::save($order);
			throw $e;
		}

		OrderMeta::set($order, OrderMeta::INVOICE_ID, (int) ($invoice['id'] ?? 0));
		OrderMeta::set($order, '_hellocash_invoice_lock', 0);
		OrderMeta::set($order, OrderMeta::INVOICE_NUMBER, (string) ($invoice['invoice_number'] ?? ''));
		OrderMeta::set($order, OrderMeta::INVOICE_STATUS, (string) ($invoice['status'] ?? 'completed'));
		OrderMeta::set($order, OrderMeta::INVOICE_CANCELLED, 'no');
		OrderMeta::set($order, OrderMeta::LAST_ERROR, '');
		OrderMeta::save($order);

		/**
		 * Nach dem Erstellen der Rechnung.
		 *
		 * @param array<string, mixed> $invoice Rechnung.
		 * @param object               $order   Bestellung.
		 */
		do_action('hellocash_woo_sync_after_invoice_create', $invoice, $order);

		$this->logger->info(
			'helloCash-Rechnung erstellt',
			array(
				'order_id'       => $order->get_id(),
				'invoice_id'     => $invoice['id'] ?? 0,
				'invoice_number' => $invoice['invoice_number'] ?? '',
			)
		);

		return $invoice;
	}

	/**
	 * @param array<string, mixed>             $snapshot
	 * @param array<string, mixed>             $settings
	 * @param array<int, array<string, mixed>> $tax_rates
	 * @return array<string, mixed>
	 */
	public function build_payload(array $snapshot, array $settings, array $tax_rates = array()): array {
		$items = DocumentPayload::items($snapshot, $tax_rates, false);
		if (! $items) {
			throw new ApiException('Die Bestellung enthält keine übertragbaren Positionen.', 422, 'invalid_positions');
		}

		$payload = array(
			'items'          => $items,
			'output_format'  => 'json',
			'locale'         => (string) ($settings['locale'] ?? 'de_AT'),
			'payment_method' => DocumentPayload::payment_method_name(
				$settings,
				(string) ($snapshot['payment_method'] ?? ''),
				(string) ($snapshot['payment_method_title'] ?? ''),
				(string) ($snapshot['payment_sub_method'] ?? '')
			),
			'text'           => DocumentPayload::note_text($snapshot, $settings),
			'test_mode'      => isset($settings['test_mode']) && 'yes' === $settings['test_mode'],
		);

		$customer_id = (int) ($snapshot['customer_id'] ?? 0);
		if ($customer_id > 0) {
			$payload['customer_id'] = $customer_id;
		}

		$cashier = (int) ($settings['employee_id'] ?? 0);
		if ($cashier > 0) {
			$payload['cashier_id'] = $cashier;
		}

		$delivery_note_id = (int) ($snapshot['delivery_note_id'] ?? 0);
		if ($delivery_note_id > 0) {
			$payload['delivery_note_ids'] = array($delivery_note_id);
		}

		if ('' === $payload['text']) {
			unset($payload['text']);
		}

		return $payload;
	}

	/**
	 * @param object $order WC_Order.
	 * @return array<string, mixed>
	 */
	public function cancel_for_order($order, string $reason = ''): array {
		$invoice_id = (int) OrderMeta::get($order, OrderMeta::INVOICE_ID, 0);
		if ($invoice_id <= 0) {
			throw new ApiException('Für diese Bestellung existiert keine helloCash-Rechnung.', 404, 'invoice_missing');
		}
		if (OrderMeta::invoice_is_cancelled($order)) {
			return array(
				'id'     => $invoice_id,
				'status' => 'cancelled',
			);
		}

		$payload = array();
		$cashier = (int) $this->settings->get('employee_id', 0);
		if ($cashier > 0) {
			$payload['cashier_id'] = $cashier;
		}
		if ('' !== $reason) {
			$payload['reason'] = function_exists('mb_substr') ? mb_substr($reason, 0, 255) : substr($reason, 0, 255);
		}

		$gateway = method_exists($order, 'get_payment_method') ? (string) $order->get_payment_method() : '';
		$title   = method_exists($order, 'get_payment_method_title') ? (string) $order->get_payment_method_title() : '';
		$payload['payment_method'] = DocumentPayload::payment_method_name(
			$this->settings->all(),
			$gateway,
			$title,
			\HelloCashWooSync\Domain\PaymentMethods::sub_method_from_order($order)
		);

		do_action('hellocash_woo_sync_before_invoice_cancel', $invoice_id, $order);

		$result = $this->client->cancel_invoice($invoice_id, $payload);

		OrderMeta::set($order, OrderMeta::INVOICE_STATUS, 'cancelled');
		OrderMeta::set($order, OrderMeta::INVOICE_CANCELLED, 'yes');
		OrderMeta::save($order);

		do_action('hellocash_woo_sync_after_invoice_cancel', $result, $order);

		$this->logger->info('helloCash-Rechnung storniert', array('order_id' => $order->get_id(), 'invoice_id' => $invoice_id));

		return $result;
	}

	public function pdf_for_order($order): string {
		$invoice_id = (int) OrderMeta::get($order, OrderMeta::INVOICE_ID, 0);
		if ($invoice_id <= 0) {
			throw new ApiException('Für diese Bestellung existiert keine helloCash-Rechnung.', 404, 'invoice_missing');
		}
		$cancelled = OrderMeta::invoice_is_cancelled($order);
		return $this->client->get_invoice_pdf($invoice_id, (string) $this->settings->get('locale', 'de_AT'), $cancelled);
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function tax_rates(): array {
		$cached = get_transient('hellocash_woo_sync_cache_tax_rates');
		if (is_array($cached)) {
			return $cached;
		}
		try {
			$rates = $this->client->list_tax_rates();
			set_transient('hellocash_woo_sync_cache_tax_rates', $rates, 10 * MINUTE_IN_SECONDS);
			return $rates;
		} catch (ApiException $e) {
			$this->logger->warning('Steuersätze konnten nicht geladen werden', array('error' => $e->getMessage()));
			return array();
		}
	}
}
