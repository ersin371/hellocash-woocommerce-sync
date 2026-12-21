<?php
/**
 * helloCash-Artikelauswahl im Produkteditor.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Admin;

use HelloCashWooSync\Sync\ProductLinker;

if (! defined('ABSPATH')) {
	exit;
}

final class ProductFields {

	private ProductLinker $linker;

	public function __construct(?ProductLinker $linker = null) {
		$this->linker = $linker ?? new ProductLinker();
	}

	public function register(): void {
		add_action('woocommerce_product_options_general_product_data', array($this, 'simple_field'));
		add_action('woocommerce_process_product_meta', array($this, 'save_simple'));
		add_action('woocommerce_variation_options', array($this, 'variation_field'), 10, 3);
		add_action('woocommerce_save_product_variation', array($this, 'save_variation'), 10, 2);
	}

	public function simple_field(): void {
		global $post;
		$product_id = $post ? (int) $post->ID : 0;
		$article_id = $this->linker->get_article_id($product_id);
		echo '<div class="options_group hellocash-article-field">';
		echo '<p class="form-field"><label for="hellocash_article_search">' . esc_html__('helloCash Artikel', 'hellocash-woocommerce-sync') . '</label>';
		echo '<input type="hidden" name="_hellocash_article_id" id="_hellocash_article_id" value="' . esc_attr((string) $article_id) . '" />';
		echo '<input type="search" class="hellocash-article-search" data-target="#_hellocash_article_id" placeholder="' . esc_attr__('Artikel suchen…', 'hellocash-woocommerce-sync') . '" />';
		echo '<span class="hellocash-article-current">' . ( $article_id ? esc_html(sprintf(__('Verknüpft mit Artikel #%d', 'hellocash-woocommerce-sync'), $article_id)) : esc_html__('Nicht verknüpft', 'hellocash-woocommerce-sync') ) . '</span>';
		echo '<span class="hellocash-article-results"></span></p></div>';
	}

	public function save_simple(int $product_id): void {
		if (! current_user_can('manage_woocommerce')) {
			return;
		}
		if (! isset($_POST['_hellocash_article_id'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}
		$this->linker->set_article_id($product_id, absint(wp_unslash($_POST['_hellocash_article_id']))); // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}

	/**
	 * @param int     $loop           Index.
	 * @param array   $variation_data Daten.
	 * @param object  $variation      Variation.
	 */
	public function variation_field($loop, $variation_data, $variation): void {
		unset($variation_data);
		$variation_id = is_object($variation) ? (int) $variation->ID : 0;
		$article_id   = $this->linker->get_article_id($variation_id);
		echo '<div class="form-row form-row-full hellocash-article-field">';
		echo '<label>' . esc_html__('helloCash Artikel', 'hellocash-woocommerce-sync') . '</label>';
		echo '<input type="hidden" name="_hellocash_article_id[' . esc_attr((string) $loop) . ']" value="' . esc_attr((string) $article_id) . '" />';
		echo '<input type="search" class="hellocash-article-search" data-target="input[name=\'_hellocash_article_id[' . esc_attr((string) $loop) . ']\']" placeholder="' . esc_attr__('Artikel suchen…', 'hellocash-woocommerce-sync') . '" />';
		echo '<span class="hellocash-article-current">' . ( $article_id ? esc_html(sprintf(__('Verknüpft mit Artikel #%d', 'hellocash-woocommerce-sync'), $article_id)) : esc_html__('Nicht verknüpft', 'hellocash-woocommerce-sync') ) . '</span>';
		echo '<span class="hellocash-article-results"></span></div>';
	}

	public function save_variation(int $variation_id, int $loop): void {
		if (! current_user_can('manage_woocommerce')) {
			return;
		}
		if (! isset($_POST['_hellocash_article_id'][ $loop ])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}
		$this->linker->set_article_id($variation_id, absint(wp_unslash($_POST['_hellocash_article_id'][ $loop ]))); // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}
}
