<?php
/**
 * helloCash-Lieferscheine aus WooCommerce-Bestellungen.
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

final class DeliveryNoteService {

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
		if (OrderMeta::has_delivery_note($order)) {
			$existing = array(
				'id'         => (int) OrderMeta::get($order, OrderMeta::DELIVERY_NOTE_ID, 0),
				'number'     => OrderMeta::get($order, OrderMeta::DELIVERY_NOTE_NUMBER, ''),
				'status'     => (string) OrderMeta::get($order, OrderMeta::DELIVERY_NOTE_STATUS, 'open'),
				'idempotent' => true,
			);
			$this->logger->info('Lieferschein bereits vorhanden, Erstellung übersprungen', array('order_id' => $order->get_id(), 'delivery_note_id' => $existing['id']));
			return $existing;
		}

		$lock = (int) OrderMeta::get($order, '_hellocash_delivery_note_lock', 0);
		if ($lock > 0 && ( time() - $lock ) < 120) {
			throw new ApiException('Die Lieferscheinerstellung läuft bereits.', 409, 'delivery_note_locked');
		}
		OrderMeta::set($order, '_hellocash_delivery_note_lock', time());
		OrderMeta::save($order);

		try {
			$snapshot = OrderSnapshot::from_order($order);
			$customer = $this->customers->sync_order_customer($order, $snapshot);
			$snapshot['customer_id'] = (int) ($customer['id'] ?? 0);

			$payload = $this->build_payload($snapshot, $this->settings->all(), $this->tax_rates());

			/**
			 * Vor dem Erstellen des Lieferscheins.
			 *
			 * @param array<string, mixed> $payload Payload.
			 * @param object               $order   Bestellung.
			 */
			$payload = apply_filters('hellocash_woo_sync_delivery_note_payload', $payload, $order);
			do_action('hellocash_woo_sync_before_delivery_note_create', $payload, $order);

			$note = $this->client->create_delivery_note($payload);
		} catch (ApiException $e) {
			OrderMeta::set($order, '_hellocash_delivery_note_lock', 0);
			OrderMeta::save($order);
			throw $e;
		}

		OrderMeta::set($order, OrderMeta::DELIVERY_NOTE_ID, (int) ($note['id'] ?? 0));
		OrderMeta::set($order, '_hellocash_delivery_note_lock', 0);
		OrderMeta::set($order, OrderMeta::DELIVERY_NOTE_NUMBER, (string) ($note['number'] ?? ''));
		OrderMeta::set($order, OrderMeta::DELIVERY_NOTE_STATUS, (string) ($note['status'] ?? 'open'));
		OrderMeta::set($order, OrderMeta::LAST_ERROR, '');
		OrderMeta::save($order);

		do_action('hellocash_woo_sync_after_delivery_note_create', $note, $order);

		$this->logger->info(
			'helloCash-Lieferschein erstellt',
			array(
				'order_id' => $order->get_id(),
				'id'       => $note['id'] ?? 0,
				'number'   => $note['number'] ?? '',
			)
		);

		return $note;
	}

	/**
	 * @param array<string, mixed>             $snapshot
	 * @param array<string, mixed>             $settings
	 * @param array<int, array<string, mixed>> $tax_rates
	 * @return array<string, mixed>
	 */
	public function build_payload(array $snapshot, array $settings, array $tax_rates = array()): array {
		$items = DocumentPayload::items($snapshot, $tax_rates, true);
		if (! $items) {
			throw new ApiException('Die Bestellung enthält keine übertragbaren Positionen.', 422, 'invalid_positions');
		}

		$payload = array(
			'items'           => $items,
			'remark'          => $this->clip('Bestellung ' . (string) ($snapshot['number'] ?? ''), 150),
			'additional_text' => DocumentPayload::note_text($snapshot, $settings),
		);

		$customer_id = (int) ($snapshot['customer_id'] ?? 0);
		if ($customer_id > 0) {
			$payload['customer_id'] = $customer_id;
		}

		$employee = (int) ($settings['employee_id'] ?? 0);
		if ($employee > 0) {
			$payload['employee_id'] = $employee;
		}

		if ('' === $payload['additional_text']) {
			unset($payload['additional_text']);
		}

		return $payload;
	}

	public function pdf_for_order($order): string {
		$id = (int) OrderMeta::get($order, OrderMeta::DELIVERY_NOTE_ID, 0);
		if ($id <= 0) {
			throw new ApiException('Für diese Bestellung existiert kein helloCash-Lieferschein.', 404, 'delivery_note_missing');
		}
		return $this->client->get_delivery_note_pdf($id, (string) $this->settings->get('locale', 'de_AT'));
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

	private function clip(string $value, int $max): string {
		return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
	}
}
