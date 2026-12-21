<?php
/**
 * Massenexport WooCommerce → helloCash.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Sync;

use HelloCashWooSync\Admin\Settings;
use HelloCashWooSync\Api\ApiClient;
use HelloCashWooSync\Api\ApiException;
use HelloCashWooSync\Domain\TaxMapper;
use HelloCashWooSync\Logging\Logger;
use HelloCashWooSync\Support\ApiFactory;

if (! defined('ABSPATH')) {
	exit;
}

final class ProductExporter {

	public const JOB_OPTION = 'hellocash_woo_sync_export_job';
	public const BATCH_SIZE = 12;

	private Settings $settings;
	private Logger $logger;
	private ProductLinker $linker;
	private ?ApiClient $client;

	public function __construct(?Settings $settings = null, ?Logger $logger = null, ?ProductLinker $linker = null, ?ApiClient $client = null) {
		$this->settings = $settings ?? new Settings();
		$this->logger   = $logger ?? new Logger();
		$this->linker   = $linker ?? new ProductLinker($this->settings, $this->logger);
		$this->client   = $client;
	}

	/**
	 * Findet einen bestehenden helloCash-Artikel anhand SKU/Code, sonst Name.
	 *
	 * @param array<int, array<string, mixed>> $articles
	 * @return array<string, mixed>|null
	 */
	public static function match_article(string $sku, string $name, array $articles): ?array {
		$sku  = trim($sku);
		$name = trim($name);

		if ('' !== $sku) {
			foreach ($articles as $article) {
				$code = isset($article['code']) ? trim((string) $article['code']) : '';
				if ('' !== $code && 0 === strcasecmp($code, $sku)) {
					return $article;
				}
			}
			$short = self::article_code($sku);
			if ($short !== $sku) {
				foreach ($articles as $article) {
					$code = isset($article['code']) ? trim((string) $article['code']) : '';
					if ('' !== $code && 0 === strcasecmp($code, $short)) {
						return $article;
					}
				}
			}
		}

		if ('' !== $name) {
			foreach ($articles as $article) {
				$article_name = isset($article['name']) ? trim((string) $article['name']) : '';
				if ('' !== $article_name && 0 === strcasecmp($article_name, $name)) {
					return $article;
				}
			}
		}

		return null;
	}

	public static function article_code(string $sku): string {
		$sku = trim($sku);
		if ('' === $sku) {
			return '';
		}
		if (strlen($sku) <= 20) {
			return $sku;
		}
		return substr($sku, 0, 12) . '-' . substr(md5($sku), 0, 7);
	}

	/**
	 * @param array<int, mixed> $ids
	 * @return array<int, array<int, mixed>>
	 */
	public static function chunk_ids(array $ids, int $size = self::BATCH_SIZE): array {
		$size = max(1, $size);
		return array_chunk(array_values($ids), $size);
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array<string, mixed>
	 */
	public function preview(array $options): array {
		$plan = $this->build_plan($options, false);
		return array(
			'create'  => $plan['counts']['create'],
			'link'    => $plan['counts']['link'],
			'skip'    => $plan['counts']['skip'],
			'total'   => count($plan['items']),
			'samples' => array_slice($plan['items'], 0, 25),
		);
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array<string, mixed>
	 */
	public function start(array $options): array {
		$plan = $this->build_plan($options, true);
		$job  = array(
			'status'     => 'running',
			'options'    => $this->normalize_options($options),
			'items'      => $plan['items'],
			'index'      => 0,
			'categories' => $plan['categories'],
			'articles'   => $plan['articles'],
			'counts'     => array(
				'created' => 0,
				'linked'  => 0,
				'skipped' => 0,
				'failed'  => 0,
			),
			'log'        => array(),
			'started_at' => gmdate('c'),
		);
		update_option(self::JOB_OPTION, $job, false);
		do_action('hellocash_woo_sync_export_started', $job);
		return $this->public_job($job);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function process_batch(): array {
		$job = $this->job();
		if (! $job || 'running' !== ($job['status'] ?? '')) {
			return $this->public_job($job ?: array('status' => 'idle'));
		}

		$client   = $this->client();
		$items    = $job['items'];
		$index    = (int) $job['index'];
		$batch    = array_slice($items, $index, self::BATCH_SIZE);
		$articles = isset($job['articles']) && is_array($job['articles']) ? $job['articles'] : array();

		foreach ($batch as $item) {
			$result = $this->export_item($client, $item, $job['options'], $job['categories'], $articles);
			$job['log'][] = $result;
			$status       = $result['status'];
			if (isset($job['counts'][ $status ])) {
				++$job['counts'][ $status ];
			} elseif ('created' === $status) {
				++$job['counts']['created'];
			}
			if (! empty($result['article']) && is_array($result['article'])) {
				$articles[] = $result['article'];
			}
			++$index;
		}

		$job['index']    = $index;
		$job['articles'] = $articles;
		if ($index >= count($items)) {
			$job['status'] = 'done';
		}
		if (count($job['log']) > 500) {
			$job['log'] = array_slice($job['log'], -500);
		}

		update_option(self::JOB_OPTION, $job, false);
		do_action('hellocash_woo_sync_export_batch', $job);

		return $this->public_job($job);
	}

	public function set_status(string $status): array {
		$job = $this->job();
		if (! $job) {
			return array('status' => 'idle');
		}
		if (in_array($status, array('running', 'paused', 'stopped'), true)) {
			$job['status'] = $status;
			update_option(self::JOB_OPTION, $job, false);
		}
		return $this->public_job($job);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function status(): array {
		return $this->public_job($this->job() ?: array('status' => 'idle'));
	}

	/**
	 * @param array<string, mixed> $item
	 * @param array<string, mixed> $options
	 * @param array<string, int>   $categories
	 * @param array<int, array<string, mixed>> $articles
	 * @return array<string, mixed>
	 */
	public function export_item(ApiClient $client, array $item, array $options, array $categories, array $articles): array {
		$product_id = (int) $item['id'];
		$existing   = $this->linker->get_article_id($product_id);
		if ($existing > 0) {
			return array(
				'id'     => $product_id,
				'status' => 'skipped',
				'reason' => 'already_linked',
				'name'   => $item['name'],
			);
		}

		$match = self::match_article((string) $item['sku'], (string) $item['name'], $articles);
		if ($match && ! empty($match['id'])) {
			$this->linker->set_article_id($product_id, (int) $match['id']);
			return array(
				'id'         => $product_id,
				'status'     => 'linked',
				'article_id' => (int) $match['id'],
				'name'       => $item['name'],
			);
		}

		if (! empty($options['link_only'])) {
			return array(
				'id'     => $product_id,
				'status' => 'skipped',
				'reason' => 'not_found',
				'name'   => $item['name'],
			);
		}

		$payload = $this->article_payload($item, $options, $categories);
		/**
		 * Filtert den Artikel-Payload vor dem Anlegen.
		 *
		 * @param array<string, mixed> $payload Payload.
		 * @param array<string, mixed> $item    Exportzeile.
		 */
		$payload = apply_filters('hellocash_woo_sync_export_article_payload', $payload, $item);

		try {
			$created = $client->create_article($payload);
		} catch (ApiException $e) {
			$this->logger->error('Artikelexport fehlgeschlagen', array('product_id' => $product_id, 'error' => $e->getMessage()));
			return array(
				'id'     => $product_id,
				'status' => 'failed',
				'reason' => $e->getMessage(),
				'name'   => $item['name'],
			);
		}

		$article_id = (int) ($created['id'] ?? 0);
		if ($article_id <= 0) {
			return array(
				'id'     => $product_id,
				'status' => 'failed',
				'reason' => 'missing_id',
				'name'   => $item['name'],
			);
		}

		if (! empty($options['include_stock']) && ! empty($item['manage_stock'])) {
			$qty = (float) ($item['stock'] ?? 0);
			if (abs($qty) >= 0.001) {
				try {
					$client->change_stock($article_id, $qty, 'WooCommerce Anfangsbestand');
				} catch (ApiException $e) {
					$this->logger->warning('Anfangsbestand konnte nicht gesetzt werden', array('article_id' => $article_id, 'error' => $e->getMessage()));
				}
			}
		}

		$this->linker->set_article_id($product_id, $article_id);

		return array(
			'id'         => $product_id,
			'status'     => 'created',
			'article_id' => $article_id,
			'name'       => $item['name'],
			'article'    => $created,
		);
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array{items: array<int, array<string, mixed>>, categories: array<string, int>, articles: array<int, array<string, mixed>>, counts: array<string, int>}
	 */
	private function build_plan(array $options, bool $create_categories): array {
		$options    = $this->normalize_options($options);
		$client     = $this->client();
		$articles   = $client->list_all_articles(array('status' => 'all'));
		$categories = $this->sync_categories($client, ! empty($options['export_categories']), $create_categories);
		$products   = $this->exportable_products();
		$items      = array();
		$counts     = array(
			'create' => 0,
			'link'   => 0,
			'skip'   => 0,
		);

		foreach ($products as $row) {
			if ($this->linker->get_article_id((int) $row['id']) > 0) {
				$row['action'] = 'skip';
				++$counts['skip'];
			} elseif (self::match_article((string) $row['sku'], (string) $row['name'], $articles)) {
				$row['action'] = 'link';
				++$counts['link'];
			} elseif (! empty($options['link_only'])) {
				$row['action'] = 'skip';
				++$counts['skip'];
			} else {
				$row['action'] = 'create';
				++$counts['create'];
			}
			$items[] = $row;
		}

		return array(
			'items'      => $items,
			'categories' => $categories,
			'articles'   => $articles,
			'counts'     => $counts,
		);
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function exportable_products(): array {
		$products = wc_get_products(
			array(
				'status' => array('publish', 'private', 'draft'),
				'limit'  => -1,
				'type'   => array('simple', 'variation'),
				'return' => 'objects',
			)
		);

		$rows = array();
		foreach ($products as $product) {
			$parent_id = $product->get_parent_id();
			$parent    = $parent_id ? wc_get_product($parent_id) : null;
			$cat_ids   = $parent ? $parent->get_category_ids() : $product->get_category_ids();
			$cat_name  = '';
			if (! empty($cat_ids[0])) {
				$term = get_term((int) $cat_ids[0], 'product_cat');
				if ($term && ! is_wp_error($term)) {
					$cat_name = (string) $term->name;
				}
			}

			$rows[] = array(
				'id'           => $product->get_id(),
				'name'         => $product->get_name(),
				'sku'          => (string) $product->get_sku(),
				'ean'          => $this->ean_for_product($product),
				'stock'        => $product->managing_stock() ? (float) $product->get_stock_quantity() : 0.0,
				'manage_stock' => (bool) $product->managing_stock(),
				'regular'      => (float) $product->get_regular_price(),
				'tax_class'    => (string) $product->get_tax_class(),
				'tax_status'   => (string) $product->get_tax_status(),
				'short'        => wp_strip_all_tags((string) $product->get_short_description()),
				'category'     => $cat_name,
				'backorders'   => $product->backorders_allowed(),
			);
		}

		return $rows;
	}

	/**
	 * @param object $product WC_Product.
	 */
	private function ean_for_product($product): string {
		$keys = array('_global_unique_id', '_ean', 'ean', '_alg_ean', '_ts_gtin', 'hwp_product_gtin', '_wpm_gtin_code');
		/**
		 * Filtert die Meta-Schlüssel für die EAN.
		 *
		 * @param array<int, string> $keys Schlüssel.
		 */
		$keys = apply_filters('hellocash_woo_sync_ean_meta_keys', $keys);
		foreach ($keys as $key) {
			$value = (string) $product->get_meta($key, true);
			if ('' !== trim($value)) {
				return trim($value);
			}
		}
		return '';
	}

	/**
	 * @return array<string, int>
	 */
	private function sync_categories(ApiClient $client, bool $export, bool $create): array {
		$map = array();
		if (! $export) {
			return $map;
		}

		$existing = $client->list_article_categories();
		foreach ($existing as $category) {
			$name = strtolower(trim((string) ($category['name'] ?? '')));
			if ('' !== $name) {
				$map[ $name ] = (int) $category['id'];
			}
		}

		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
			)
		);
		if (is_wp_error($terms) || ! is_array($terms)) {
			return $map;
		}

		foreach ($terms as $term) {
			$key = strtolower(trim((string) $term->name));
			if ('' === $key || isset($map[ $key ])) {
				continue;
			}
			if (! $create) {
				continue;
			}
			try {
				$created      = $client->create_article_category(array('name' => $this->clip((string) $term->name, 80)));
				$map[ $key ]  = (int) ($created['id'] ?? 0);
			} catch (ApiException $e) {
				$this->logger->warning('Kategorie konnte nicht angelegt werden', array('name' => $term->name, 'error' => $e->getMessage()));
			}
		}

		return $map;
	}

	/**
	 * @param array<string, mixed> $item
	 * @param array<string, mixed> $options
	 * @param array<string, int>   $categories
	 * @return array<string, mixed>
	 */
	private function article_payload(array $item, array $options, array $categories): array {
		$rate = $this->tax_percent_for_item($item);
		$prices_include_tax = function_exists('wc_prices_include_tax') ? wc_prices_include_tax() : true;
		$regular = (float) ($item['regular'] ?? 0);
		if ($prices_include_tax) {
			$gross = round($regular, 2);
			$net   = $rate > 0 ? round($gross / (1 + ($rate / 100)), 4) : $gross;
		} else {
			$net   = round($regular, 4);
			$gross = round($net * (1 + ($rate / 100)), 2);
		}

		$payload = array(
			'name'                => $this->clip((string) $item['name'], 150),
			'tax_rate'            => $rate,
			'net_selling_price'   => $net,
			'gross_selling_price' => $gross,
			'stock_status'        => ! empty($item['manage_stock']) ? 0 : 2,
			'negative_stock'      => ! empty($item['backorders']),
			'status'              => 'active',
		);

		$code = self::article_code((string) ($item['sku'] ?? ''));
		if ('' !== $code) {
			$payload['code'] = $code;
		}
		if (! empty($item['ean'])) {
			$payload['ean_code'] = $this->clip((string) $item['ean'], 40);
		}
		if (! empty($item['short'])) {
			$payload['comment'] = (string) $item['short'];
		}
		$cat_key = strtolower(trim((string) ($item['category'] ?? '')));
		if ($cat_key && ! empty($categories[ $cat_key ])) {
			$payload['category_id'] = (int) $categories[ $cat_key ];
		}

		unset($options);
		return $payload;
	}

	/**
	 * @param array<string, mixed> $item
	 */
	private function tax_percent_for_item(array $item): float {
		if (isset($item['tax_status']) && 'none' === $item['tax_status']) {
			return 0.0;
		}
		if (! class_exists('\WC_Tax')) {
			return 20.0;
		}
		$rates = \WC_Tax::get_rates((string) ($item['tax_class'] ?? ''));
		$rate  = 0.0;
		foreach ($rates as $row) {
			$rate += (float) ($row['rate'] ?? 0);
		}
		$cached = get_transient('hellocash_woo_sync_cache_tax_rates');
		if (is_array($cached) && $cached) {
			return TaxMapper::closest($rate, $cached, $rate > 0 ? $rate : 20.0);
		}
		return $rate > 0 ? round($rate, 2) : 20.0;
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array<string, mixed>
	 */
	private function normalize_options(array $options): array {
		return array(
			'export_categories' => ! empty($options['export_categories']),
			'link_only'         => ! empty($options['link_only']),
			'include_stock'     => ! empty($options['include_stock']),
		);
	}

	private function client(): ApiClient {
		return $this->client ?? ApiFactory::make($this->settings, $this->logger);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function job(): ?array {
		$job = get_option(self::JOB_OPTION, null);
		return is_array($job) ? $job : null;
	}

	/**
	 * @param array<string, mixed> $job
	 * @return array<string, mixed>
	 */
	private function public_job(array $job): array {
		$total = isset($job['items']) && is_array($job['items']) ? count($job['items']) : 0;
		$index = (int) ($job['index'] ?? 0);
		return array(
			'status'   => (string) ($job['status'] ?? 'idle'),
			'total'    => $total,
			'index'    => $index,
			'progress' => $total > 0 ? round(($index / $total) * 100, 1) : 0,
			'counts'   => $job['counts'] ?? array(),
			'log'      => array_slice($job['log'] ?? array(), -50),
		);
	}

	private function clip(string $value, int $max): string {
		return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
	}
}
