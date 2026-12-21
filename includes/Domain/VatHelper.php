<?php
/**
 * UID-/Reverse-Charge-Hilfen inkl. Germanized und German Market.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Domain;

if (! defined('ABSPATH')) {
	exit;
}

final class VatHelper {

	public const EU_COUNTRIES = array(
		'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
	);

	/**
	 * helloCash v2 akzeptiert beim Anlegen von Kunden nur diese Ländercodes.
	 *
	 * @var array<int, string>
	 */
	public const HELLOCASH_COUNTRIES = array('at', 'de', 'cz', 'ch', 'sk', 'hu', 'bg', 'pl', 'ro', 'fr', 'es');

	/**
	 * @return array<int, string>
	 */
	public static function meta_keys(): array {
		$keys = array(
			'_billing_vat_id',
			'_vat_id',
			'vat_id',
			'_billing_eu_vat_id',
			'billing_vat_id',
			'vat_number',
			'_vat_number',
			'billing_vat_number',
			'_billing_vat_number',
			'_eu_vat_number',
		);

		/**
		 * Filtert die Meta-Schlüssel, aus denen die UID gelesen wird.
		 *
		 * @param array<int, string> $keys Meta-Schlüssel.
		 */
		return array_values(array_unique(apply_filters('hellocash_woo_sync_vat_meta_keys', $keys)));
	}

	/**
	 * @param object $order WC_Order oder kompatibles Objekt.
	 */
	public static function vat_id_from_order($order): string {
		$vat = '';
		if (is_object($order) && method_exists($order, 'get_meta')) {
			foreach (self::meta_keys() as $key) {
				$value = $order->get_meta($key, true);
				if (is_string($value) && '' !== trim($value)) {
					$vat = trim($value);
					break;
				}
			}
		}

		/**
		 * Filtert die ermittelte UID einer Bestellung.
		 *
		 * @param string $vat   UID.
		 * @param object $order Bestellung.
		 */
		return strtoupper(preg_replace('/\s+/', '', (string) apply_filters('hellocash_woo_sync_vat_id', $vat, $order)) ?? '');
	}

	public static function looks_valid(string $vat_id): bool {
		$vat_id = strtoupper(preg_replace('/\s+/', '', $vat_id) ?? '');
		return (bool) preg_match('/^[A-Z]{2}[A-Z0-9]{2,12}$/', $vat_id);
	}

	public static function is_eu_country(string $country): bool {
		return in_array(strtoupper($country), self::EU_COUNTRIES, true);
	}

	public static function is_reverse_charge(string $shop_country, string $customer_country, string $vat_id): bool {
		$shop_country     = strtoupper($shop_country);
		$customer_country = strtoupper($customer_country);
		if ('' === $customer_country || $customer_country === $shop_country) {
			return false;
		}
		if (! self::is_eu_country($shop_country) || ! self::is_eu_country($customer_country)) {
			return false;
		}
		return self::looks_valid($vat_id);
	}

	public static function normalize_country(string $country, string $fallback = 'at'): string {
		$code = strtolower(trim($country));
		if (3 === strlen($code)) {
			$map = array(
				'aut' => 'at',
				'deu' => 'de',
				'che' => 'ch',
			);
			$code = $map[ $code ] ?? $code;
		}

		/**
		 * Filtert den an helloCash gesendeten Ländercode.
		 *
		 * @param string $code     ISO-3166-1 alpha-2.
		 * @param string $fallback Fallback.
		 */
		$code = strtolower((string) apply_filters('hellocash_woo_sync_customer_country_code', $code, $fallback));

		if (in_array($code, self::HELLOCASH_COUNTRIES, true)) {
			return $code;
		}

		return strtolower($fallback);
	}
}
