<?php
/**
 * Lager- und Preissync: helloCash ist das führende System.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Sync;

use HelloCashWooSync\Admin\Settings;
use HelloCashWooSync\Api\ApiClient;
use HelloCashWooSync\Api\ApiException;
use HelloCashWooSync\Logging\Logger;
use HelloCashWooSync\Support\ApiFactory;

if (! defined('ABSPATH')) {
	exit;
}

final class StockPriceSync {

	private Settings $settings;
	private Logger $logger;
	private ?ApiClient $client;

	public function __construct(?Settings $settings = null, ?Logger $logger = null, ?ApiClient $client = null) {
		$this->settings = $settings ?? new Settings();
		$this->logger   = $logger ?? new Logger();
		$this->client   = $client;
	}

	/**
	 * Entscheidet, ob und wie der WooCommerce-Lagerstand angepasst wird.
	 *
	 * @return array{changed:bool, quantity:float|null}
	 */
	public static function stock_update(?float $wc_stock, float $hellocash_stock, bool $manage_stock): array {
		if (! $manage_stock) {
			return array(
				'changed'  => false,
				'quantity' => null,
			);
		}
		$target = round($hellocash_stock, 3);
		if (null !== $wc_stock && abs(((float) $wc_stock) - $target) < 0.0001) {
			return array(
				'changed'  => false,
				'quantity' => $target,
			);
		}
		return array(
			'changed'  => true,
			'quantity' => $target,
		);
	}

	/**
	 * helloCash-Preis → WooCommerce-Regulärpreis.
	 */
	public static function price_for_woocommerce(float $gross, float $net, bool $prices_include_tax): float {
		return round($prices_include_tax ? $gross : $net, wc_price_decimals());
	}

	/**
	 * @return array{updated:int, skipped:int, failed:int}
	 */
	public function sync_stock(): array {
		return $this->sync('stock');
	}

	/**
	 * @return array{updated:int, skipped:int, failed:int}
	 */
	public function sync_price(): array {
		return $this->sync('price');
	}

	/**
	 * @return array{updated:int, skipped:int, failed:int}
	 */
	private function sync(string $mode): array {
		$result = array(
			'updated' => 0,
			'skipped' => 0,
			'failed'  => 0,
		);

		if (! $this->settings->has_token()) {
			return $result;
		}

		do_action('hellocash_woo_sync_before_' . $mode . '_sync');

		$client = $this->client ?? ApiFactory::make($this->settings, $this->logger);
		$links  = $this->linked_products();

		foreach ($links as $link) {
			$product_id = (int) $link['product_id'];
			$article_id = (int) $link['article_id'];
			$product    = wc_get_product($product_id);
			if (! $product) {
				++$result['skipped'];
				continue;
			}

			try {
				$article = $client->get_article($article_id);
			} catch (ApiException $e) {
				++$result['failed'];
				$this->logger->error('Artikel für Sync nicht ladbar', array('article_id' => $article_id, 'error' => $e->getMessage()));
				continue;
			}

			if ('stock' === $mode) {
				$decision = self::stock_update(
					$product->managing_stock() ? (float) $product->get_stock_quantity() : null,
					(float) ($article['stocks'] ?? 0),
					(bool) $product->managing_stock()
				);
				if (! $decision['changed']) {
					++$result['skipped'];
					continue;
				}
				wc_update_product_stock($product, $decision['quantity'], 'set');
				++$result['updated'];
				continue;
			}

			$include_tax = function_exists('wc_prices_include_tax') ? wc_prices_include_tax() : true;
			$new_price   = self::price_for_woocommerce(
				(float) ($article['gross_selling_price'] ?? 0),
				(float) ($article['net_selling_price'] ?? 0),
				$include_tax
			);
			$current = (float) $product->get_regular_price();
			if (abs($current - $new_price) < 0.0001) {
				++$result['skipped'];
				continue;
			}
			$product->set_regular_price((string) $new_price);
			if ('' === (string) $product->get_sale_price()) {
				$product->set_price((string) $new_price);
			}
			$product->save();
			++$result['updated'];
		}

		$this->logger->info('helloCash ' . $mode . '-Sync abgeschlossen', $result);
		do_action('hellocash_woo_sync_after_' . $mode . '_sync', $result);

		return $result;
	}

	/**
	 * @return array<int, array{product_id:int, article_id:int}>
	 */
	public function linked_products(): array {
		$ids = get_posts(
			array(
				'post_type'      => array('product', 'product_variation'),
				'post_status'    => array('publish', 'private', 'draft', 'pending'),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					'relation' => 'OR',
					array(
						'key'     => '_hellocash_article_id',
						'compare' => 'EXISTS',
					),
					array(
						'key'     => '_hcwc_article_id',
						'compare' => 'EXISTS',
					),
				),
			)
		);

		$links = array();
		$linker = new ProductLinker($this->settings, $this->logger);
		foreach ($ids as $id) {
			$article_id = $linker->get_article_id((int) $id);
			if ($article_id > 0) {
				$links[] = array(
					'product_id' => (int) $id,
					'article_id' => $article_id,
				);
			}
		}

		return $links;
	}
}
