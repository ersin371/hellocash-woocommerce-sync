<?php
/**
 * Produktkatalog auf Basis von WooCommerce.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Sync;

use HelloCashWooSync\Domain\TaxMapper;

if (! defined('ABSPATH')) {
	exit;
}

final class WooProductCatalog implements ProductCatalog {

	private ProductLinker $linker;

	/** @var array<string, int> */
	private array $category_cache = array();

	public function __construct(?ProductLinker $linker = null) {
		$this->linker = $linker ?? new ProductLinker();
	}

	public function find_product_id_by_article_id(int $article_id): int {
		if ($article_id <= 0) {
			return 0;
		}

		$ids = get_posts(
			array(
				'post_type'      => array('product', 'product_variation'),
				'post_status'    => array('publish', 'private', 'draft', 'pending'),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array(
					'relation' => 'OR',
					array(
						'key'   => ProductLinker::META_KEY,
						'value' => $article_id,
					),
					array(
						'key'   => ProductLinker::META_KEY_ALIAS,
						'value' => $article_id,
					),
				),
			)
		);

		return ! empty($ids[0]) ? (int) $ids[0] : 0;
	}

	public function find_product_id_by_sku(string $sku): int {
		return $this->linker->find_product_id_by_sku($sku);
	}

	public function sku_exists(string $sku): bool {
		return $this->find_product_id_by_sku($sku) > 0;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function get_product_snapshot(int $product_id): ?array {
		$product = wc_get_product($product_id);
		if (! $product) {
			return null;
		}

		return array(
			'id'                => $product->get_id(),
			'name'              => $product->get_name(),
			'sku'               => $product->get_sku(),
			'description'       => $product->get_description(),
			'short_description' => $product->get_short_description(),
			'image_id'          => $product->get_image_id(),
			'gallery_ids'       => $product->get_gallery_image_ids(),
			'sale_price'        => $product->get_sale_price(),
			'article_id'        => $this->linker->get_article_id($product_id),
		);
	}

	public function link_article(int $product_id, int $article_id): void {
		$this->linker->set_article_id($product_id, $article_id);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function create_draft_product(array $data): int {
		$product = new \WC_Product_Simple();
		$product->set_name((string) ($data['name'] ?? ''));
		$product->set_status((string) ($data['status'] ?? 'draft'));
		$product->set_catalog_visibility('visible');

		if (! empty($data['sku'])) {
			$product->set_sku((string) $data['sku']);
		}

		$price = isset($data['regular_price']) ? (string) $data['regular_price'] : '';
		$product->set_regular_price($price);
		$product->set_price($price);
		$product->set_tax_status('taxable');
		$product->set_tax_class((string) ($data['tax_class'] ?? ''));

		$manage = ! empty($data['manage_stock']);
		$product->set_manage_stock($manage);
		if ($manage) {
			$product->set_stock_quantity((float) ($data['stock_quantity'] ?? 0));
			$product->set_backorders(! empty($data['backorders']) ? 'yes' : 'no');
			$product->set_stock_status(((float) ($data['stock_quantity'] ?? 0)) > 0 ? 'instock' : 'outofstock');
		}

		if (! empty($data['category_id'])) {
			$product->set_category_ids(array((int) $data['category_id']));
		}

		$product_id = $product->save();

		if (! empty($data['article_id'])) {
			$this->link_article($product_id, (int) $data['article_id']);
		}
		if (! empty($data['ean'])) {
			update_post_meta($product_id, '_hcwc_ean_code', (string) $data['ean']);
			if ($this->supports_global_unique_id()) {
				update_post_meta($product_id, '_global_unique_id', (string) $data['ean']);
				$fresh = wc_get_product($product_id);
				if ($fresh && method_exists($fresh, 'set_global_unique_id')) {
					$fresh->set_global_unique_id((string) $data['ean']);
					$fresh->save();
				}
			}
		}
		if (! empty($data['unit'])) {
			update_post_meta($product_id, '_hcwc_unit', (string) $data['unit']);
		}
		if (! empty($data['comment'])) {
			update_post_meta($product_id, '_hcwc_comment', (string) $data['comment']);
		}

		unset($data);
		return (int) $product_id;
	}

	public function ensure_category(string $name): int {
		$name = trim($name);
		if ('' === $name) {
			return 0;
		}
		$key = strtolower($name);
		if (isset($this->category_cache[ $key ])) {
			return $this->category_cache[ $key ];
		}

		$term = get_term_by('name', $name, 'product_cat');
		if ($term && ! is_wp_error($term)) {
			$this->category_cache[ $key ] = (int) $term->term_id;
			return (int) $term->term_id;
		}

		$created = wp_insert_term($name, 'product_cat');
		if (is_wp_error($created)) {
			$existing_id = (int) $created->get_error_data('term_exists');
			$this->category_cache[ $key ] = $existing_id;
			return $existing_id;
		}

		$this->category_cache[ $key ] = (int) $created['term_id'];
		return (int) $created['term_id'];
	}

	public function sideload_featured_image(int $product_id, string $url): int {
		if (! preg_match('#^https?://#i', $url)) {
			return 0;
		}

		if (! function_exists('media_sideload_image')) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$attachment_id = media_sideload_image($url, $product_id, null, 'id');
		if (is_wp_error($attachment_id) || ! $attachment_id) {
			return 0;
		}

		$product = wc_get_product($product_id);
		if ($product) {
			$product->set_image_id((int) $attachment_id);
			$product->save();
		}

		return (int) $attachment_id;
	}

	public function edit_url(int $product_id): string {
		return admin_url('post.php?post=' . $product_id . '&action=edit');
	}

	public static function tax_class_for_rate(float $rate): string {
		return TaxMapper::woo_tax_class($rate);
	}

	private function supports_global_unique_id(): bool {
		return defined('WC_VERSION') && version_compare((string) WC_VERSION, '9.2', '>=');
	}
}
