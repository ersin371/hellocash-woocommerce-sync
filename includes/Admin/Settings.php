<?php
/**
 * Plugin-Einstellungen.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Admin;

if (! defined('ABSPATH')) {
	exit;
}

final class Settings {

	public const OPTION = 'hellocash_woo_sync_settings';

	/**
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'api_token'                 => '',
			'github_token'              => '',
			'api_base_url'              => 'https://myhellocash.com/api/v2',
			'employee_id'               => 0,
			'test_mode'                 => 'no',
			'invoice_trigger'           => 'processing',
			'delivery_note_trigger'     => 'manual',
			'locale'                    => 'de_AT',
			'hide_order_number'         => 'no',
			'order_number_text'         => 'Bestellnummer: [order_number]',
			'eu_delivery_text'          => 'Innergemeinschaftliche Lieferung – steuerfreie ig. Lieferung gemäß Art. 6 Abs. 1 i.V.m. Art. 7 UStG. UID des Leistungsempfängers: [vat_id]',
			'disable_auto_cancel'       => 'no',
			'payment_map'               => array(),
			'sync_stock'                => 'no',
			'sync_price'                => 'no',
			'import_articles'           => 'no',
			'import_status'             => 'draft',
			'import_image'              => 'yes',
			'email_attach_invoice'      => 'no',
			'email_attach_delivery_note'=> 'no',
			'debug'                     => 'yes',
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function all(): array {
		$stored = get_option(self::OPTION, array());
		if (! is_array($stored)) {
			$stored = array();
		}
		return array_merge(self::defaults(), $stored);
	}

	public function get(string $key, $default = null) {
		$all = $this->all();
		return array_key_exists($key, $all) ? $all[ $key ] : $default;
	}

	public function is_yes(string $key): bool {
		return 'yes' === $this->get($key);
	}

	public function token(): string {
		return trim((string) $this->get('api_token', ''));
	}

	public function has_token(): bool {
		return '' !== $this->token();
	}

	public function github_token(): string {
		return trim((string) $this->get('github_token', ''));
	}

	public function base_url(): string {
		$url = untrailingslashit((string) $this->get('api_base_url', self::defaults()['api_base_url']));
		/**
		 * Filtert die helloCash-API-Basis-URL.
		 *
		 * @param string $url Basis-URL.
		 */
		return (string) apply_filters('hellocash_woo_sync_api_base_url', $url);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	public function sanitize(array $input): array {
		$current = $this->all();
		$clean   = self::defaults();

		$token = isset($input['api_token']) ? trim((string) $input['api_token']) : '';
		if ('' === $token || self::is_masked_token($token)) {
			$clean['api_token'] = (string) $current['api_token'];
		} else {
			$clean['api_token'] = sanitize_text_field($token);
		}

		$github_token = isset($input['github_token']) ? trim((string) $input['github_token']) : '';
		if ('' === $github_token || self::is_masked_token($github_token)) {
			$clean['github_token'] = (string) $current['github_token'];
		} else {
			$clean['github_token'] = sanitize_text_field($github_token);
		}

		$base = isset($input['api_base_url']) ? esc_url_raw(trim((string) $input['api_base_url'])) : '';
		$clean['api_base_url'] = $base ? untrailingslashit($base) : (string) self::defaults()['api_base_url'];

		$clean['employee_id'] = isset($input['employee_id']) ? absint($input['employee_id']) : 0;

		$clean['test_mode']             = self::checkbox($input, 'test_mode');
		$clean['hide_order_number']     = self::checkbox($input, 'hide_order_number');
		$clean['disable_auto_cancel']   = self::checkbox($input, 'disable_auto_cancel');
		$clean['sync_stock']            = self::checkbox($input, 'sync_stock');
		$clean['sync_price']            = self::checkbox($input, 'sync_price');
		$clean['import_articles']       = self::checkbox($input, 'import_articles');
		$clean['import_image']          = self::checkbox($input, 'import_image');

		$import_status = isset($input['import_status']) ? sanitize_key((string) $input['import_status']) : 'draft';
		$clean['import_status'] = in_array($import_status, array('draft', 'pending'), true) ? $import_status : 'draft';
		$clean['email_attach_invoice']  = self::checkbox($input, 'email_attach_invoice');
		$clean['email_attach_delivery_note'] = self::checkbox($input, 'email_attach_delivery_note');
		$clean['debug']                 = self::checkbox($input, 'debug');

		$invoice_trigger = isset($input['invoice_trigger']) ? sanitize_key((string) $input['invoice_trigger']) : 'processing';
		$clean['invoice_trigger'] = in_array($invoice_trigger, array('processing', 'completed', 'manual'), true) ? $invoice_trigger : 'processing';

		$dn_trigger = isset($input['delivery_note_trigger']) ? sanitize_key((string) $input['delivery_note_trigger']) : 'manual';
		$clean['delivery_note_trigger'] = in_array($dn_trigger, array('processing', 'completed', 'manual'), true) ? $dn_trigger : 'manual';

		$locale = isset($input['locale']) ? sanitize_text_field((string) $input['locale']) : 'de_AT';
		$clean['locale'] = in_array($locale, array('de_AT', 'de_DE', 'en_GB', 'cs_CZ', 'fr_FR', 'es_ES', 'pl_PL'), true) ? $locale : 'de_AT';

		$clean['order_number_text'] = isset($input['order_number_text']) ? sanitize_text_field((string) $input['order_number_text']) : (string) self::defaults()['order_number_text'];
		$clean['eu_delivery_text']  = isset($input['eu_delivery_text']) ? sanitize_textarea_field((string) $input['eu_delivery_text']) : (string) self::defaults()['eu_delivery_text'];

		$map = array();
		if (isset($input['payment_map']) && is_array($input['payment_map'])) {
			foreach ($input['payment_map'] as $gateway => $method) {
				$gateway = self::sanitize_payment_map_key((string) $gateway);
				$method  = sanitize_text_field((string) $method);
				if ('' !== $gateway) {
					$map[ $gateway ] = $method;
				}
			}
		}
		if (isset($input['payment_map_key'], $input['payment_map_value']) && is_array($input['payment_map_key']) && is_array($input['payment_map_value'])) {
			foreach ($input['payment_map_key'] as $index => $gateway) {
				$gateway = self::sanitize_payment_map_key((string) $gateway);
				$method  = isset($input['payment_map_value'][ $index ]) ? sanitize_text_field((string) $input['payment_map_value'][ $index ]) : '';
				if ('' !== $gateway) {
					$map[ $gateway ] = $method;
				}
			}
		}
		$clean['payment_map'] = $map;

		return $clean;
	}

	/**
	 * @param array<string, mixed> $input
	 */
	public function update(array $input): void {
		update_option(self::OPTION, $this->sanitize($input), false);
		self::clear_list_caches();
	}

	public static function clear_list_caches(): void {
		delete_transient('hellocash_woo_sync_cache_employees');
		delete_transient('hellocash_woo_sync_cache_payment_methods');
		delete_transient('hellocash_woo_sync_cache_tax_rates');
	}

	public static function sanitize_payment_map_key(string $key): string {
		$key = trim(wp_strip_all_tags($key));
		$key = preg_replace('/[^\p{L}\p{N} :_\.\-]/u', '', $key) ?? '';
		return trim($key);
	}

	public static function mask_token(string $token): string {
		$token = trim($token);
		if ('' === $token) {
			return '';
		}
		$tail = substr($token, -4);
		return '********' . $tail;
	}

	public static function is_masked_token(string $value): bool {
		return (bool) preg_match('/^\*{4,}/', $value);
	}

	/**
	 * @param array<string, mixed> $input
	 */
	private static function checkbox(array $input, string $key): string {
		return ! empty($input[ $key ]) && 'no' !== $input[ $key ] ? 'yes' : 'no';
	}
}
