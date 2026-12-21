<?php
/**
 * HPOS-sichere Bestell-Metadaten.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Support;

if (! defined('ABSPATH')) {
	exit;
}

final class OrderMeta {

	public const CUSTOMER_ID            = '_hellocash_customer_id';
	public const INVOICE_ID             = '_hellocash_invoice_id';
	public const INVOICE_NUMBER         = '_hellocash_invoice_number';
	public const INVOICE_STATUS         = '_hellocash_invoice_status';
	public const INVOICE_CANCELLED      = '_hellocash_invoice_cancelled';
	public const DELIVERY_NOTE_ID       = '_hellocash_delivery_note_id';
	public const DELIVERY_NOTE_NUMBER   = '_hellocash_delivery_note_number';
	public const DELIVERY_NOTE_STATUS   = '_hellocash_delivery_note_status';
	public const LAST_ERROR             = '_hellocash_last_error';

	/**
	 * @param object $order WC_Order.
	 */
	public static function get($order, string $key, $default = '') {
		if (! is_object($order) || ! method_exists($order, 'get_meta')) {
			return $default;
		}
		$value = $order->get_meta($key, true);
		return ('' === $value || null === $value) ? $default : $value;
	}

	/**
	 * @param object $order WC_Order.
	 * @param mixed  $value Wert.
	 */
	public static function set($order, string $key, $value): void {
		$order->update_meta_data($key, $value);
	}

	/**
	 * @param object $order WC_Order.
	 */
	public static function save($order): void {
		$order->save();
	}

	/**
	 * @param object $order WC_Order.
	 */
	public static function has_invoice($order): bool {
		return (int) self::get($order, self::INVOICE_ID, 0) > 0;
	}

	/**
	 * @param object $order WC_Order.
	 */
	public static function has_delivery_note($order): bool {
		return (int) self::get($order, self::DELIVERY_NOTE_ID, 0) > 0;
	}

	/**
	 * @param object $order WC_Order.
	 */
	public static function invoice_is_cancelled($order): bool {
		$status = (string) self::get($order, self::INVOICE_STATUS, '');
		return 'cancelled' === $status || 'yes' === self::get($order, self::INVOICE_CANCELLED, '');
	}
}
