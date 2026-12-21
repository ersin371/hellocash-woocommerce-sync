<?php
/**
 * Kundenabgleich WooCommerce → helloCash.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Sync;

use HelloCashWooSync\Api\ApiClient;
use HelloCashWooSync\Api\ApiException;
use HelloCashWooSync\Domain\AddressSplitter;
use HelloCashWooSync\Domain\VatHelper;
use HelloCashWooSync\Logging\Logger;
use HelloCashWooSync\Support\OrderMeta;

if (! defined('ABSPATH')) {
	exit;
}

final class CustomerSync {

	private ApiClient $client;
	private Logger $logger;

	public function __construct(ApiClient $client, ?Logger $logger = null) {
		$this->client = $client;
		$this->logger = $logger ?? new Logger();
	}

	/**
	 * @param object               $order    WC_Order.
	 * @param array<string, mixed> $snapshot Snapshot.
	 * @return array<string, mixed>
	 */
	public function sync_order_customer($order, array $snapshot): array {
		$existing_id = (int) OrderMeta::get($order, OrderMeta::CUSTOMER_ID, 0);
		$payload     = $this->build_payload($snapshot);

		/**
		 * Vor dem Kundenabgleich.
		 *
		 * @param array<string, mixed> $payload  Kundendaten.
		 * @param object               $order    Bestellung.
		 */
		$payload = apply_filters('hellocash_woo_sync_before_customer_sync', $payload, $order);

		$customer = null;
		if ($existing_id > 0) {
			try {
				$customer = $this->client->get_customer($existing_id);
			} catch (ApiException $e) {
				$this->logger->warning('Gespeicherte helloCash-Kunden-ID ungültig', array('id' => $existing_id, 'error' => $e->getMessage()));
			}
		}

		if (! $customer) {
			$customer = $this->find_by_email((string) ($payload['email'] ?? ''));
		}

		if ($customer && ! empty($customer['id'])) {
			$updated = $this->update_with_country_fallback((int) $customer['id'], $payload);
			$customer = $updated ?: $customer;
		} else {
			$customer = $this->create_with_country_fallback($payload);
		}

		$customer_id = (int) ($customer['id'] ?? 0);
		if ($customer_id > 0) {
			OrderMeta::set($order, OrderMeta::CUSTOMER_ID, $customer_id);
			OrderMeta::save($order);
			$user_id = method_exists($order, 'get_user_id') ? (int) $order->get_user_id() : 0;
			if ($user_id > 0) {
				update_user_meta($user_id, OrderMeta::CUSTOMER_ID, $customer_id);
			}
		}

		/**
		 * Nach dem Kundenabgleich.
		 *
		 * @param array<string, mixed> $customer Kunde.
		 * @param object               $order    Bestellung.
		 */
		do_action('hellocash_woo_sync_after_customer_sync', $customer, $order);

		return $customer;
	}

	/**
	 * @param array<string, mixed> $snapshot
	 * @return array<string, mixed>
	 */
	public function build_payload(array $snapshot): array {
		$billing = isset($snapshot['billing']) && is_array($snapshot['billing']) ? $snapshot['billing'] : array();
		$split   = AddressSplitter::split((string) ($billing['address_1'] ?? ''), (string) ($billing['address_2'] ?? ''));
		$country = VatHelper::normalize_country((string) ($billing['country'] ?? 'AT'), 'at');

		$last_name = trim((string) ($billing['last_name'] ?? ''));
		$company   = trim((string) ($billing['company'] ?? ''));
		if ('' === $last_name && '' === $company) {
			$last_name = 'Kunde';
		}

		$payload = array(
			'country_code' => $country,
			'first_name'   => $this->clip((string) ($billing['first_name'] ?? ''), 100),
			'last_name'    => $this->clip($last_name, 100),
			'company_name' => $this->clip($company, 100),
			'email'        => $this->clip((string) ($billing['email'] ?? ''), 100),
			'phone_number' => $this->clip((string) ($billing['phone'] ?? ''), 50),
			'street'       => $split['street'],
			'house_number' => $split['house_number'],
			'postal_code'  => $this->clip((string) ($billing['postcode'] ?? ''), 20),
			'city'         => $this->clip((string) ($billing['city'] ?? ''), 100),
			'state'        => $this->clip((string) ($billing['state'] ?? ''), 50),
			'uid_number'   => $this->clip((string) ($snapshot['vat_id'] ?? ''), 50),
		);

		$original_country = strtolower((string) ($billing['country'] ?? ''));
		if ($original_country && $original_country !== $country) {
			$payload['comment'] = 'WooCommerce-Land: ' . strtoupper($original_country);
		}

		foreach ($payload as $key => $value) {
			if ('' === $value && ! in_array($key, array('country_code', 'last_name', 'company_name'), true)) {
				unset($payload[ $key ]);
			}
		}

		return $payload;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function find_by_email(string $email): ?array {
		$email = strtolower(trim($email));
		if ('' === $email) {
			return null;
		}
		$rows = $this->client->search_customers(
			array(
				'search' => $email,
				'limit'  => 25,
				'offset' => 0,
			)
		);
		foreach ($rows as $row) {
			if (isset($row['email']) && strtolower((string) $row['email']) === $email) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private function create_with_country_fallback(array $payload): array {
		try {
			return $this->client->create_customer($payload);
		} catch (ApiException $e) {
			if (422 !== $e->getCode()) {
				throw $e;
			}
			$payload['country_code'] = 'at';
			$payload['comment']      = trim(((string) ($payload['comment'] ?? '')) . ' Land konnte nicht übernommen werden.');
			return $this->client->create_customer($payload);
		}
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private function update_with_country_fallback(int $id, array $payload): array {
		try {
			return $this->client->update_customer($id, $payload);
		} catch (ApiException $e) {
			$this->logger->warning('Kunde konnte nicht aktualisiert werden', array('id' => $id, 'error' => $e->getMessage()));
			return array('id' => $id);
		}
	}

	private function clip(string $value, int $max): string {
		$value = trim($value);
		return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
	}
}
