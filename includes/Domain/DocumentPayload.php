<?php
/**
 * Baut Positions- und Textpayloads für Rechnung und Lieferschein.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Domain;

if (! defined('ABSPATH')) {
	exit;
}

final class DocumentPayload {

	/**
	 * @param array<string, mixed>             $snapshot
	 * @param array<string, mixed>             $settings
	 * @param array<int, array<string, mixed>> $tax_rates
	 * @return array<int, array<string, mixed>>
	 */
	public static function items(array $snapshot, array $tax_rates, bool $for_delivery_note = false): array {
		$lines = array();
		foreach (array('items', 'shipping_lines', 'fees') as $group) {
			foreach (($snapshot[ $group ] ?? array()) as $row) {
				$item = self::line($row, $tax_rates, $for_delivery_note);
				if (null !== $item) {
					$lines[] = $item;
				}
			}
		}

		/**
		 * Filtert die Positionen vor dem API-Aufruf.
		 *
		 * @param array<int, array<string, mixed>> $lines            Positionen.
		 * @param array<string, mixed>             $snapshot         Bestellung.
		 * @param bool                             $for_delivery_note Lieferschein.
		 */
		return apply_filters('hellocash_woo_sync_document_items', $lines, $snapshot, $for_delivery_note);
	}

	/**
	 * @param array<string, mixed>             $row
	 * @param array<int, array<string, mixed>> $tax_rates
	 * @return array<string, mixed>|null
	 */
	public static function line(array $row, array $tax_rates, bool $for_delivery_note = false): ?array {
		$qty = (float) ($row['quantity'] ?? 0);
		if ($for_delivery_note && $qty < 0.001) {
			return null;
		}
		if (! $for_delivery_note && abs($qty) < 0.00001) {
			return null;
		}

		$net   = (float) ($row['line_total'] ?? 0);
		$tax   = (float) ($row['line_tax'] ?? 0);
		$gross = $net + $tax;
		$price = round($gross / $qty, 2);
		$rate  = isset($row['tax_rate']) ? (float) $row['tax_rate'] : TaxMapper::from_amounts($net, $tax);
		$rate  = TaxMapper::closest($rate, $tax_rates, $rate);

		$name = self::clip((string) ($row['name'] ?? 'Position'), 100);
		if ('' === $name) {
			$name = 'Position';
		}

		$item = array(
			'name'     => $name,
			'quantity' => $qty,
			'price'    => $price,
			'tax_rate' => $rate,
		);

		$article_id = (int) ($row['article_id'] ?? 0);
		if ($article_id > 0) {
			$item['article_id'] = $article_id;
			$item['type']       = 'article';
		} else {
			$item['type'] = 'service';
		}

		return $item;
	}

	/**
	 * @param array<string, mixed> $snapshot
	 * @param array<string, mixed> $settings
	 */
	public static function note_text(array $snapshot, array $settings): string {
		$parts = array();

		if (empty($settings['hide_order_number']) || 'yes' !== $settings['hide_order_number']) {
			$template = (string) ($settings['order_number_text'] ?? 'Bestellnummer: [order_number]');
			$parts[]  = str_replace('[order_number]', (string) ($snapshot['number'] ?? ''), $template);
		}

		$vat_id  = (string) ($snapshot['vat_id'] ?? '');
		$country = (string) (($snapshot['billing']['country'] ?? '') ?: '');
		$shop    = (string) ($snapshot['shop_country'] ?? 'AT');
		if (VatHelper::is_reverse_charge($shop, $country, $vat_id)) {
			$text = (string) ($settings['eu_delivery_text'] ?? '');
			$text = str_replace(array('[vat_id]', '[uid]'), $vat_id, $text);
			if ('' !== trim($text)) {
				$parts[] = $text;
			}
		}

		$note = trim((string) ($snapshot['customer_note'] ?? ''));
		if ('' !== $note) {
			$parts[] = $note;
		}

		$text = trim(implode("\n", array_filter($parts)));

		/**
		 * Filtert den Zusatztext auf Rechnung/Lieferschein.
		 *
		 * @param string               $text     Text.
		 * @param array<string, mixed> $snapshot Bestellung.
		 * @param array<string, mixed> $settings Einstellungen.
		 */
		return self::clip((string) apply_filters('hellocash_woo_sync_document_text', $text, $snapshot, $settings), 1000);
	}

	public static function payment_method_name(array $settings, string $gateway_id, string $title = '', string $sub_method = ''): string {
		$name = PaymentMethods::resolve($settings, $gateway_id, $title, $sub_method);

		/**
		 * Filtert die helloCash-Zahlungsart einer Bestellung.
		 *
		 * @param string               $name       Zahlungsart.
		 * @param string               $gateway_id WooCommerce-Gateway.
		 * @param array<string, mixed> $settings   Einstellungen.
		 */
		return (string) apply_filters('hellocash_woo_sync_payment_method', $name, $gateway_id, $settings);
	}

	private static function clip(string $value, int $max): string {
		if (function_exists('mb_substr')) {
			return mb_substr($value, 0, $max);
		}
		return substr($value, 0, $max);
	}
}
