<?php
/**
 * Normalisierte Bestelldaten für Rechnung und Lieferschein.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Domain;

use HelloCashWooSync\Support\OrderMeta;

if (! defined('ABSPATH')) {
	exit;
}

final class OrderSnapshot {

	/**
	 * @param object $order WC_Order.
	 * @return array<string, mixed>
	 */
	public static function from_order($order): array {
		$items = array();
		foreach ($order->get_items('line_item') as $item) {
			$product    = $item->get_product();
			$qty        = (float) $item->get_quantity();
			$line_total = (float) $item->get_total();
			$line_tax   = (float) $item->get_total_tax();
			$article_id = 0;
			if ($product) {
				$article_id = (int) $product->get_meta('_hellocash_article_id', true);
				if ($article_id <= 0) {
					$article_id = (int) $product->get_meta('_hcwc_article_id', true);
				}
			}
			$items[] = array(
				'name'       => (string) $item->get_name(),
				'quantity'   => $qty,
				'line_total' => $line_total,
				'line_tax'   => $line_tax,
				'tax_rate'   => TaxMapper::from_amounts($line_total, $line_tax),
				'article_id' => $article_id,
				'sku'        => $product ? (string) $product->get_sku() : '',
			);
		}

		$shipping = array();
		foreach ($order->get_items('shipping') as $ship) {
			$total = (float) $ship->get_total();
			$tax   = (float) $ship->get_total_tax();
			$shipping[] = array(
				'name'       => (string) $ship->get_name(),
				'quantity'   => 1,
				'line_total' => $total,
				'line_tax'   => $tax,
				'tax_rate'   => TaxMapper::from_amounts($total, $tax),
			);
		}

		$fees = array();
		foreach ($order->get_items('fee') as $fee) {
			$total = (float) $fee->get_total();
			$tax   = (float) $fee->get_total_tax();
			$fees[] = array(
				'name'       => (string) $fee->get_name(),
				'quantity'   => 1,
				'line_total' => $total,
				'line_tax'   => $tax,
				'tax_rate'   => TaxMapper::from_amounts($total, $tax),
			);
		}

		$billing_country = (string) $order->get_billing_country();
		$shop_country    = function_exists('wc_get_base_location') ? (string) (wc_get_base_location()['country'] ?? 'AT') : 'AT';

		$snapshot = array(
			'id'               => (int) $order->get_id(),
			'number'           => (string) $order->get_order_number(),
			'payment_method'   => (string) $order->get_payment_method(),
			'payment_method_title' => method_exists($order, 'get_payment_method_title') ? (string) $order->get_payment_method_title() : '',
			'payment_sub_method' => PaymentMethods::sub_method_from_order($order),
			'customer_note'    => (string) $order->get_customer_note(),
			'billing'          => array(
				'first_name' => (string) $order->get_billing_first_name(),
				'last_name'  => (string) $order->get_billing_last_name(),
				'company'    => (string) $order->get_billing_company(),
				'email'      => (string) $order->get_billing_email(),
				'phone'      => (string) $order->get_billing_phone(),
				'address_1'  => (string) $order->get_billing_address_1(),
				'address_2'  => (string) $order->get_billing_address_2(),
				'postcode'   => (string) $order->get_billing_postcode(),
				'city'       => (string) $order->get_billing_city(),
				'state'      => (string) $order->get_billing_state(),
				'country'    => $billing_country,
			),
			'shipping'         => array(
				'first_name' => (string) $order->get_shipping_first_name(),
				'last_name'  => (string) $order->get_shipping_last_name(),
				'company'    => (string) $order->get_shipping_company(),
				'address_1'  => (string) $order->get_shipping_address_1(),
				'address_2'  => (string) $order->get_shipping_address_2(),
				'postcode'   => (string) $order->get_shipping_postcode(),
				'city'       => (string) $order->get_shipping_city(),
				'country'    => (string) $order->get_shipping_country(),
			),
			'items'            => $items,
			'shipping_lines'   => $shipping,
			'fees'             => $fees,
			'vat_id'           => VatHelper::vat_id_from_order($order),
			'shop_country'     => $shop_country,
			'customer_id'      => (int) OrderMeta::get($order, OrderMeta::CUSTOMER_ID, 0),
			'delivery_note_id' => (int) OrderMeta::get($order, OrderMeta::DELIVERY_NOTE_ID, 0),
			'invoice_id'       => (int) OrderMeta::get($order, OrderMeta::INVOICE_ID, 0),
		);

		/**
		 * Filtert den normalisierten Bestell-Snapshot.
		 *
		 * @param array<string, mixed> $snapshot Snapshot.
		 * @param object               $order    Bestellung.
		 */
		return apply_filters('hellocash_woo_sync_order_snapshot', $snapshot, $order);
	}
}
