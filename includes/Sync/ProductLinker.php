<?php
/**
 * Verknüpft WooCommerce-Produkte mit helloCash-Artikeln.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Sync;

use HelloCashWooSync\Api\ApiClient;
use HelloCashWooSync\Api\ApiException;
use HelloCashWooSync\Logging\Logger;
use HelloCashWooSync\Support\ApiFactory;
use HelloCashWooSync\Admin\Settings;

if (! defined('ABSPATH')) {
	exit;
}

final class ProductLinker {

	public const META_KEY       = '_hellocash_article_id';
	public const META_KEY_ALIAS = '_hcwc_article_id';

	private Settings $settings;
	private Logger $logger;

	public function __construct(?Settings $settings = null, ?Logger $logger = null) {
		$this->settings = $settings ?? new Settings();
		$this->logger   = $logger ?? new Logger();
	}

	public function get_article_id(int $product_id): int {
		$article_id = (int) get_post_meta($product_id, self::META_KEY, true);
		if ($article_id > 0) {
			return $article_id;
		}
		return (int) get_post_meta($product_id, self::META_KEY_ALIAS, true);
	}

	/**
	 * Findet ein WooCommerce-Produkt anhand der SKU.
	 */
	public function find_product_id_by_sku(string $sku): int {
		$sku = trim($sku);
		if ('' === $sku || ! function_exists('wc_get_product_id_by_sku')) {
			return 0;
		}
		return (int) wc_get_product_id_by_sku($sku);
	}

	public function set_article_id(int $product_id, int $article_id): void {
		if ($article_id > 0) {
			update_post_meta($product_id, self::META_KEY, $article_id);
			update_post_meta($product_id, self::META_KEY_ALIAS, $article_id);
		} else {
			delete_post_meta($product_id, self::META_KEY);
			delete_post_meta($product_id, self::META_KEY_ALIAS);
		}

		/**
		 * Nach dem Speichern einer Artikelverknüpfung.
		 *
		 * @param int $product_id Produkt- oder Variations-ID.
		 * @param int $article_id helloCash-Artikel-ID.
		 */
		do_action('hellocash_woo_sync_product_linked', $product_id, $article_id);
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function search_articles(string $term): array {
		if (! $this->settings->has_token()) {
			return array();
		}
		$client = ApiFactory::make($this->settings, $this->logger);
		$query  = array(
			'limit'  => 25,
			'offset' => 0,
			'status' => 'active',
		);
		$term = trim($term);
		if ('' !== $term) {
			$query['search'] = function_exists('mb_substr') ? mb_substr($term, 0, 100) : substr($term, 0, 100);
		}
		try {
			$page = $client->list_articles($query);
			return $page['data'];
		} catch (ApiException $e) {
			$this->logger->error('Artikelsuche fehlgeschlagen', array('error' => $e->getMessage()));
			return array();
		}
	}

	/**
	 * @return array{items: array<int, array<string, mixed>>, total:int}
	 */
	public function table_page(int $page, int $per_page, string $search = ''): array {
		$page     = max(1, $page);
		$per_page = max(1, min(100, $per_page));

		$args = array(
			'status'   => array('publish', 'private', 'draft', 'pending'),
			'limit'    => $per_page,
			'page'     => $page,
			'paginate' => true,
			'orderby'  => 'title',
			'order'    => 'ASC',
			'type'     => array('simple', 'variation'),
			'return'   => 'objects',
		);
		if ('' !== $search) {
			$args['s'] = $search;
		}

		$results = wc_get_products($args);
		$products = is_object($results) && isset($results->products) ? $results->products : array();
		$total    = is_object($results) && isset($results->total) ? (int) $results->total : count($products);

		$client = $this->settings->has_token() ? ApiFactory::make($this->settings, $this->logger) : null;
		$items  = array();

		foreach ($products as $product) {
			$article_id = $this->get_article_id($product->get_id());
			$hc_stock   = null;
			$hc_name    = '';
			if ($client && $article_id > 0) {
				try {
					$article  = $client->get_article($article_id);
					$hc_stock = isset($article['stocks']) ? (float) $article['stocks'] : null;
					$hc_name  = (string) ($article['name'] ?? '');
				} catch (ApiException $e) {
					$hc_name = __('Artikel nicht gefunden', 'hellocash-woocommerce-sync');
				}
			}

			$items[] = array(
				'id'           => $product->get_id(),
				'name'         => $product->get_name(),
				'sku'          => $product->get_sku(),
				'wc_stock'     => $product->managing_stock() ? $product->get_stock_quantity() : null,
				'article_id'   => $article_id,
				'article_name' => $hc_name,
				'hc_stock'     => $hc_stock,
				'type'         => $product->get_type(),
			);
		}

		return array(
			'items' => $items,
			'total' => $total,
		);
	}
}
