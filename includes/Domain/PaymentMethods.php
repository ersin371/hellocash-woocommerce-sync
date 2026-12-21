<?php
/**
 * Erkennt WooCommerce-Zahlungsarten und ordnet sie helloCash zu.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Domain;

if (! defined('ABSPATH')) {
	exit;
}

final class PaymentMethods {

	/**
	 * @param array<string, string> $saved_map
	 * @return array<string, string>
	 */
	public static function detect_live(array $saved_map = array()): array {
		$gateways = array();
		if (function_exists('WC') && WC() && method_exists(WC(), 'payment_gateways') && WC()->payment_gateways()) {
			$gateways = WC()->payment_gateways()->payment_gateways();
		}

		$orders = array();
		if (function_exists('wc_get_orders')) {
			$found = wc_get_orders(
				array(
					'limit'  => 100,
					'return' => 'objects',
					'orderby'=> 'date',
					'order'  => 'DESC',
				)
			);
			if (is_array($found)) {
				$orders = $found;
			}
		}

		return self::detect(is_array($gateways) ? $gateways : array(), $orders, $saved_map);
	}

	/**
	 * @param array<int|string, mixed> $gateways
	 * @param array<int, mixed>        $orders
	 * @param array<string, string>    $saved_map
	 * @return array<string, string>
	 */
	public static function detect(array $gateways, array $orders = array(), array $saved_map = array()): array {
		$methods = array();

		foreach ($gateways as $gateway) {
			$id = self::gateway_id($gateway);
			if ('' === $id || ! self::gateway_is_enabled($gateway, $id)) {
				continue;
			}

			$title = self::gateway_title($gateway, $id);
			$methods[ $id ] = $title;

			foreach (self::sub_methods_for_gateway($id, $gateway) as $sub_id => $sub_title) {
				$methods[ $id . ':' . $sub_id ] = $sub_title;
				if (in_array($sub_id, array('apple_pay', 'google_pay'), true) && ! isset($methods[ $sub_id ])) {
					$methods[ $sub_id ] = $sub_title;
				}
			}
		}

		foreach ($orders as $order) {
			$gateway_id = self::order_gateway_id($order);
			$title      = self::order_title($order);
			$sub        = self::sub_method_from_order($order);

			if ('' !== $gateway_id && ! isset($methods[ $gateway_id ])) {
				$methods[ $gateway_id ] = '' !== $title ? $title : $gateway_id;
			}
			if ('' !== $gateway_id && '' !== $sub) {
				$composite = $gateway_id . ':' . $sub;
				if (! isset($methods[ $composite ])) {
					$methods[ $composite ] = self::sub_method_label($sub);
				}
			}
			if ('' !== $title && ! isset($methods[ $title ])) {
				$methods[ $title ] = $title;
			}
			if ('' !== $sub && in_array($sub, array('apple_pay', 'google_pay'), true) && ! isset($methods[ $sub ])) {
				$methods[ $sub ] = self::sub_method_label($sub);
			}
		}

		foreach ($saved_map as $key => $unused) {
			unset($unused);
			$key = trim((string) $key);
			if ('' !== $key && ! isset($methods[ $key ])) {
				$methods[ $key ] = $key;
			}
		}

		return $methods;
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	public static function resolve(array $settings, string $gateway_id, string $title = '', string $sub_method = ''): string {
		$map = isset($settings['payment_map']) && is_array($settings['payment_map']) ? $settings['payment_map'] : array();
		$gateway_id = trim($gateway_id);
		$title      = trim($title);
		$sub_method = self::normalize_sub_method($sub_method);

		if ('' === $sub_method) {
			$sub_method = self::infer_sub_method($gateway_id, $title);
		}

		$candidates = array();
		if ('' !== $gateway_id && '' !== $sub_method) {
			$candidates[] = $gateway_id . ':' . $sub_method;
		}
		if ('' !== $sub_method) {
			$candidates[] = $sub_method;
		}
		if ('' !== $gateway_id) {
			$candidates[] = $gateway_id;
		}

		foreach ($candidates as $candidate) {
			$mapped = self::mapped_value($map, $candidate, false);
			if ('' !== $mapped) {
				return $mapped;
			}
		}

		if ('' !== $title) {
			$mapped = self::mapped_value($map, $title, true);
			if ('' !== $mapped) {
				return $mapped;
			}
		}

		return 'Bar';
	}

	/**
	 * @param object|array<string, mixed> $order
	 */
	public static function sub_method_from_order($order): string {
		foreach (array('_stripe_payment_method_type', '_wcpay_payment_method_type', '_payment_method_type', 'payment_method_type') as $meta_key) {
			$value = self::order_meta($order, $meta_key);
			if ('' !== $value) {
				return self::normalize_sub_method($value);
			}
		}

		return self::infer_sub_method(self::order_gateway_id($order), self::order_title($order));
	}

	public static function sub_method_label(string $id): string {
		$id = self::normalize_sub_method($id);
		$labels = array(
			'card'           => 'Karte',
			'klarna'         => 'Klarna',
			'apple_pay'      => 'Apple Pay',
			'google_pay'     => 'Google Pay',
			'eps'            => 'EPS',
			'paypal'         => 'PayPal',
			'sepa_debit'     => 'SEPA-Lastschrift',
			'bancontact'     => 'Bancontact',
			'ideal'          => 'iDEAL',
			'p24'            => 'Przelewy24',
			'giropay'        => 'giropay',
			'sofort'         => 'Sofort',
			'link'           => 'Link',
			'affirm'         => 'Affirm',
			'afterpay_clearpay' => 'Afterpay',
			'alipay'         => 'Alipay',
			'mobilepay'      => 'MobilePay',
			'revolut_pay'    => 'Revolut Pay',
		);

		if (isset($labels[ $id ])) {
			return $labels[ $id ];
		}

		$label = str_replace(array('_', '-'), ' ', $id);
		return '' !== $label ? ucwords($label) : $id;
	}

	/**
	 * @param object|array<string, mixed> $gateway
	 * @return array<string, string>
	 */
	private static function sub_methods_for_gateway(string $gateway_id, $gateway): array {
		$ids = array();

		if ('woocommerce_payments' === $gateway_id) {
			$settings = get_option('woocommerce_woocommerce_payments_settings', array());
			$ids      = self::string_list(is_array($settings) ? ($settings['upe_enabled_payment_method_ids'] ?? array()) : array());
			$ids      = array_merge($ids, self::string_list(self::gateway_field($gateway, 'upe_enabled_payment_method_ids')));
		}

		if ('stripe' === $gateway_id) {
			$settings = get_option('woocommerce_stripe_settings', array());
			if (! is_array($settings)) {
				$settings = array();
			}
			$ids = self::string_list($settings['upe_checkout_experience_accepted_payments'] ?? array());
			$ids = array_merge($ids, self::string_list(self::gateway_field($gateway, 'upe_checkout_experience_accepted_payments')));
			$request = $settings['payment_request'] ?? self::gateway_field($gateway, 'payment_request');
			if ('yes' === $request || true === $request) {
				$ids[] = 'apple_pay';
				$ids[] = 'google_pay';
			}
		}

		$out = array();
		foreach (array_unique($ids) as $sub_id) {
			$sub_id = self::normalize_sub_method($sub_id);
			if ('' !== $sub_id) {
				$out[ $sub_id ] = self::sub_method_label($sub_id);
			}
		}

		return $out;
	}

	/**
	 * @param object|array<string, mixed> $gateway
	 */
	private static function gateway_is_enabled($gateway, string $id): bool {
		$enabled = self::gateway_field($gateway, 'enabled');
		if ('yes' === $enabled) {
			return true;
		}

		if (is_object($gateway) && method_exists($gateway, 'is_enabled') && $gateway->is_enabled()) {
			return true;
		}
		if (is_array($gateway) && ! empty($gateway['is_enabled'])) {
			return true;
		}

		$settings = get_option('woocommerce_' . $id . '_settings', array());
		return is_array($settings) && isset($settings['enabled']) && 'yes' === $settings['enabled'];
	}

	/**
	 * @param object|array<string, mixed> $gateway
	 */
	private static function gateway_id($gateway): string {
		$id = self::gateway_field($gateway, 'id');
		return is_string($id) ? trim($id) : '';
	}

	/**
	 * @param object|array<string, mixed> $gateway
	 */
	private static function gateway_title($gateway, string $fallback): string {
		if (is_object($gateway) && method_exists($gateway, 'get_title')) {
			$title = trim((string) $gateway->get_title());
			if ('' !== $title) {
				return $title;
			}
		}
		$title = self::gateway_field($gateway, 'title');
		$title = is_string($title) ? trim($title) : '';
		return '' !== $title ? $title : $fallback;
	}

	/**
	 * @param object|array<string, mixed> $gateway
	 * @return mixed
	 */
	private static function gateway_field($gateway, string $field) {
		if (is_array($gateway) && array_key_exists($field, $gateway)) {
			return $gateway[ $field ];
		}
		if (is_object($gateway) && isset($gateway->$field)) {
			return $gateway->$field;
		}
		return null;
	}

	/**
	 * @param object|array<string, mixed> $order
	 */
	private static function order_gateway_id($order): string {
		if (is_object($order) && method_exists($order, 'get_payment_method')) {
			return trim((string) $order->get_payment_method());
		}
		if (is_array($order)) {
			return trim((string) ($order['payment_method'] ?? ''));
		}
		return '';
	}

	/**
	 * @param object|array<string, mixed> $order
	 */
	private static function order_title($order): string {
		if (is_object($order) && method_exists($order, 'get_payment_method_title')) {
			return trim((string) $order->get_payment_method_title());
		}
		if (is_array($order)) {
			return trim((string) ($order['payment_method_title'] ?? ''));
		}
		return '';
	}

	/**
	 * @param object|array<string, mixed> $order
	 */
	private static function order_meta($order, string $key): string {
		if (is_object($order) && method_exists($order, 'get_meta')) {
			return trim((string) $order->get_meta($key, true));
		}
		if (is_array($order) && isset($order['meta'][ $key ])) {
			return trim((string) $order['meta'][ $key ]);
		}
		return '';
	}

	private static function infer_sub_method(string $gateway_id, string $title): string {
		$haystack = strtolower($gateway_id . ' ' . $title);
		if (false !== strpos($haystack, 'apple pay') || false !== strpos($haystack, 'apple_pay')) {
			return 'apple_pay';
		}
		if (false !== strpos($haystack, 'google pay') || false !== strpos($haystack, 'google_pay')) {
			return 'google_pay';
		}
		if (false !== strpos($haystack, 'klarna') || false !== strpos($haystack, 'pay now')) {
			return 'klarna';
		}
		if (false !== strpos($haystack, 'paypal')) {
			return 'paypal';
		}

		$normalized_title = strtolower(trim($title));
		if (in_array($normalized_title, array('karte', 'card', 'credit card', 'debit card', 'kreditkarte'), true)) {
			return 'card';
		}

		return '';
	}

	private static function normalize_sub_method(string $value): string {
		$value = strtolower(trim($value));
		$value = str_replace(array(' ', '-'), '_', $value);
		return preg_replace('/[^a-z0-9_]/', '', $value) ?? '';
	}

	/**
	 * @param array<string, mixed> $map
	 */
	private static function mapped_value(array $map, string $needle, bool $case_insensitive): string {
		if (! $case_insensitive && isset($map[ $needle ])) {
			return trim((string) $map[ $needle ]);
		}

		if (! $case_insensitive) {
			return '';
		}

		$needle_normalized = self::lower($needle);
		foreach ($map as $key => $value) {
			if (self::lower((string) $key) === $needle_normalized) {
				return trim((string) $value);
			}
		}

		return '';
	}

	/**
	 * @param mixed $value
	 * @return array<int, string>
	 */
	private static function string_list($value): array {
		if (is_string($value) && '' !== trim($value)) {
			$value = preg_split('/\s*,\s*/', $value) ?: array();
		}
		if (! is_array($value)) {
			return array();
		}

		$out = array();
		foreach ($value as $item) {
			if (is_string($item) || is_numeric($item)) {
				$item = trim((string) $item);
				if ('' !== $item) {
					$out[] = $item;
				}
			}
		}
		return $out;
	}

	private static function lower(string $value): string {
		return function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
	}
}
