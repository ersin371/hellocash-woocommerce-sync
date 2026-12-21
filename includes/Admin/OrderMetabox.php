<?php
/**
 * helloCash-Metabox in der Bestellung (HPOS-sicher).
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Admin;

use HelloCashWooSync\Api\ApiException;
use HelloCashWooSync\Support\OrderMeta;
use HelloCashWooSync\Sync\OrderSync;

if (! defined('ABSPATH')) {
	exit;
}

final class OrderMetabox {

	public function register(): void {
		add_action('add_meta_boxes', array($this, 'add_box'), 30, 2);
		add_action('admin_post_hellocash_woo_sync_pdf', array($this, 'download_pdf'));
		add_action('wp_ajax_hellocash_woo_sync_order_action', array($this, 'ajax_action'));
	}

	/**
	 * @param string      $screen Screen-ID.
	 * @param object|null $order  Bestellung bei HPOS.
	 */
	public function add_box($screen = '', $order = null): void {
		unset($order);
		$screens = array('shop_order', 'woocommerce_page_wc-orders');
		foreach ($screens as $screen_id) {
			add_meta_box(
				'hellocash-woo-sync-order',
				__('helloCash', 'hellocash-woocommerce-sync'),
				array($this, 'render'),
				$screen_id,
				'side',
				'high'
			);
		}
		unset($screen);
	}

	/**
	 * @param object|int $post_or_order Post oder Bestellung.
	 */
	public function render($post_or_order): void {
		$order = $post_or_order instanceof \WC_Order ? $post_or_order : wc_get_order(is_object($post_or_order) ? $post_or_order->ID : $post_or_order);
		if (! $order) {
			echo '<p>' . esc_html__('Bestellung nicht gefunden.', 'hellocash-woocommerce-sync') . '</p>';
			return;
		}

		$customer_id = (int) OrderMeta::get($order, OrderMeta::CUSTOMER_ID, 0);
		$invoice_id  = (int) OrderMeta::get($order, OrderMeta::INVOICE_ID, 0);
		$invoice_no  = (string) OrderMeta::get($order, OrderMeta::INVOICE_NUMBER, '');
		$invoice_st  = (string) OrderMeta::get($order, OrderMeta::INVOICE_STATUS, '');
		$dn_id       = (int) OrderMeta::get($order, OrderMeta::DELIVERY_NOTE_ID, 0);
		$dn_no       = (string) OrderMeta::get($order, OrderMeta::DELIVERY_NOTE_NUMBER, '');
		$dn_st       = (string) OrderMeta::get($order, OrderMeta::DELIVERY_NOTE_STATUS, '');
		$error       = (string) OrderMeta::get($order, OrderMeta::LAST_ERROR, '');

		echo '<div class="hellocash-metabox" data-order-id="' . esc_attr((string) $order->get_id()) . '">';
		echo '<p><strong>' . esc_html__('Kunde', 'hellocash-woocommerce-sync') . ':</strong> ';
		echo $customer_id ? esc_html('#' . $customer_id) : esc_html__('nicht verknüpft', 'hellocash-woocommerce-sync');
		echo '</p>';

		echo '<p><strong>' . esc_html__('Rechnung', 'hellocash-woocommerce-sync') . ':</strong> ';
		if ($invoice_id) {
			echo esc_html(($invoice_no ? $invoice_no : '#' . $invoice_id) . ' (' . ($invoice_st ? $invoice_st : 'completed') . ')');
		} else {
			echo esc_html__('noch nicht erstellt', 'hellocash-woocommerce-sync');
		}
		echo '</p>';

		echo '<p><strong>' . esc_html__('Lieferschein', 'hellocash-woocommerce-sync') . ':</strong> ';
		if ($dn_id) {
			echo esc_html(($dn_no ? $dn_no : '#' . $dn_id) . ' (' . ($dn_st ? $dn_st : 'open') . ')');
		} else {
			echo esc_html__('noch nicht erstellt', 'hellocash-woocommerce-sync');
		}
		echo '</p>';

		if ($error) {
			echo '<p class="hellocash-error">' . esc_html($error) . '</p>';
		}

		echo '<p class="hellocash-actions">';
		if (! $invoice_id) {
			echo '<button type="button" class="button button-primary hellocash-order-action" data-action="create_invoice">' . esc_html__('Rechnung erstellen', 'hellocash-woocommerce-sync') . '</button> ';
		} else {
			echo '<a class="button" href="' . esc_url($this->pdf_url($order->get_id(), 'invoice')) . '">' . esc_html__('PDF herunterladen', 'hellocash-woocommerce-sync') . '</a> ';
			if (! OrderMeta::invoice_is_cancelled($order)) {
				echo '<button type="button" class="button hellocash-order-action" data-action="cancel_invoice">' . esc_html__('Stornieren', 'hellocash-woocommerce-sync') . '</button> ';
			}
		}
		echo '</p><p class="hellocash-actions">';
		if (! $dn_id) {
			echo '<button type="button" class="button hellocash-order-action" data-action="create_delivery_note">' . esc_html__('Lieferschein erstellen', 'hellocash-woocommerce-sync') . '</button> ';
		} else {
			echo '<a class="button" href="' . esc_url($this->pdf_url($order->get_id(), 'delivery_note')) . '">' . esc_html__('Lieferschein-PDF', 'hellocash-woocommerce-sync') . '</a> ';
		}
		echo '</p><p class="hellocash-metabox-status" aria-live="polite"></p></div>';
	}

	public function ajax_action(): void {
		check_ajax_referer('hellocash_woo_sync_admin', 'nonce');
		if (! current_user_can('manage_woocommerce')) {
			wp_send_json_error(array('message' => __('Keine Berechtigung.', 'hellocash-woocommerce-sync')), 403);
		}

		$order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
		$action   = isset($_POST['order_action']) ? sanitize_key(wp_unslash($_POST['order_action'])) : '';
		$order    = wc_get_order($order_id);
		if (! $order) {
			wp_send_json_error(array('message' => __('Bestellung nicht gefunden.', 'hellocash-woocommerce-sync')), 404);
		}

		$sync = new OrderSync();
		try {
			switch ($action) {
				case 'create_invoice':
					$sync->invoice_service()->create_for_order($order);
					break;
				case 'create_delivery_note':
					$sync->delivery_note_service()->create_for_order($order);
					break;
				case 'cancel_invoice':
					$sync->invoice_service()->cancel_for_order($order, 'Manuell im WooCommerce-Backend storniert');
					break;
				default:
					wp_send_json_error(array('message' => __('Unbekannte Aktion.', 'hellocash-woocommerce-sync')), 400);
			}
		} catch (ApiException $e) {
			OrderMeta::set($order, OrderMeta::LAST_ERROR, $e->getMessage());
			OrderMeta::save($order);
			wp_send_json_error(array('message' => $e->getMessage()), 400);
		}

		wp_send_json_success(array('message' => __('Erledigt.', 'hellocash-woocommerce-sync')));
	}

	public function download_pdf(): void {
		if (! current_user_can('manage_woocommerce')) {
			wp_die(esc_html__('Keine Berechtigung.', 'hellocash-woocommerce-sync'));
		}
		$order_id = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
		$type     = isset($_GET['type']) ? sanitize_key(wp_unslash($_GET['type'])) : 'invoice';
		check_admin_referer('hellocash_pdf_' . $order_id . '_' . $type);

		$order = wc_get_order($order_id);
		if (! $order) {
			wp_die(esc_html__('Bestellung nicht gefunden.', 'hellocash-woocommerce-sync'));
		}

		$sync = new OrderSync();
		try {
			if ('delivery_note' === $type) {
				$pdf  = $sync->delivery_note_service()->pdf_for_order($order);
				$name = 'Lieferschein-' . OrderMeta::get($order, OrderMeta::DELIVERY_NOTE_NUMBER, (string) $order_id) . '.pdf';
			} else {
				$pdf  = $sync->invoice_service()->pdf_for_order($order);
				$name = 'Rechnung-' . OrderMeta::get($order, OrderMeta::INVOICE_NUMBER, (string) $order_id) . '.pdf';
			}
		} catch (ApiException $e) {
			wp_die(esc_html($e->getMessage()));
		}

		nocache_headers();
		header('Content-Type: application/pdf');
		header('Content-Disposition: attachment; filename="' . sanitize_file_name($name) . '"');
		header('Content-Length: ' . strlen($pdf));
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	private function pdf_url(int $order_id, string $type): string {
		return wp_nonce_url(
			admin_url('admin-post.php?action=hellocash_woo_sync_pdf&order_id=' . $order_id . '&type=' . $type),
			'hellocash_pdf_' . $order_id . '_' . $type
		);
	}
}
