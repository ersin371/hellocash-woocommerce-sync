<?php
/**
 * Importiert helloCash-Artikel als WooCommerce-Entwürfe.
 *
 * Split-Master: helloCash liefert kaufmännische Stammdaten für neue Artikel.
 * Bereits vorhandene WooCommerce-Produkte werden nur verknüpft, nie inhaltlich überschrieben.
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

final class ProductImporter {

	public const JOB_OPTION = 'hellocash_woo_sync_import_job';
	public const BATCH_SIZE = 12;

	private Settings $settings;
	private Logger $logger;
	private ?ApiClient $client;
	private ProductCatalog $catalog;

	/** @var array<int, string> */
	private array $category_names = array();

	public function __construct(
		?Settings $settings = null,
		?Logger $logger = null,
		?ApiClient $client = null,
		?ProductCatalog $catalog = null
	) {
		$this->settings = $settings ?? new Settings();
		$this->logger   = $logger ?? new Logger();
		$this->client   = $client;
		$this->catalog  = $catalog ?? new WooProductCatalog(new ProductLinker($this->settings, $this->logger));
	}

	public static function price_for_import(float $gross, float $net, bool $prices_include_tax): float {
		$price = $prices_include_tax ? $gross : $net;
		return round($price, function_exists('wc_price_decimals') ? wc_price_decimals() : 2);
	}

	/**
	 * @param array<string, mixed> $article
	 * @return array{manage_stock:bool, stock_quantity:float, backorders:bool}
	 */
	public static function stock_mapping(array $article): array {
		$stock_status = isset($article['stock_status']) ? (int) $article['stock_status'] : 1;
		if (2 === $stock_status) {
			return array(
				'manage_stock'   => false,
				'stock_quantity' => 0.0,
				'backorders'     => false,
			);
		}

		return array(
			'manage_stock'   => true,
			'stock_quantity' => isset($article['stocks']) ? (float) $article['stocks'] : 0.0,
			'backorders'     => ! empty($article['negative_stock']),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function preview(): array {
		$plan = $this->build_plan();
		return array(
			'linked'   => $plan['counts']['linked'],
			'linkable' => $plan['counts']['linkable'],
			'create'   => $plan['counts']['create'],
			'skip'     => $plan['counts']['skip'],
			'total'    => count($plan['items']),
			'samples'  => array_slice($plan['items'], 0, 40),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function start(): array {
		$plan = $this->build_plan();
		$job  = array(
			'status'     => 'running',
			'items'      => $plan['items'],
			'index'      => 0,
			'counts'     => array(
				'created' => 0,
				'linked'  => 0,
				'skipped' => 0,
				'failed'  => 0,
			),
			'log'        => array(),
			'created'    => array(),
			'started_at' => gmdate('c'),
		);
		update_option(self::JOB_OPTION, $job, false);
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

		$items = $job['items'];
		$index = (int) $job['index'];
		$batch = array_slice($items, $index, self::BATCH_SIZE);

		foreach ($batch as $item) {
			$result       = $this->import_article((int) $item['article_id'], $item);
			$job['log'][] = $result;
			$status       = (string) ($result['status'] ?? 'failed');
			if (isset($job['counts'][ $status ])) {
				++$job['counts'][ $status ];
			}
			if ('created' === $status && ! empty($result['product_id'])) {
				$job['created'][] = array(
					'product_id' => (int) $result['product_id'],
					'name'       => (string) ($result['name'] ?? ''),
					'edit_url'   => (string) ($result['edit_url'] ?? ''),
				);
			}
			++$index;
		}

		$job['index'] = $index;
		if ($index >= count($items)) {
			$job['status'] = 'done';
		}
		if (count($job['log']) > 500) {
			$job['log'] = array_slice($job['log'], -500);
		}

		update_option(self::JOB_OPTION, $job, false);
		return $this->public_job($job);
	}

	/**
	 * Cron: startet oder setzt einen Import fort und arbeitet ein Zeitbudget ab.
	 */
	public function run_scheduled(): void {
		if (! $this->settings->is_yes('import_articles') || ! $this->settings->has_token()) {
			return;
		}

		$job = $this->job();
		if (! $job || in_array((string) ($job['status'] ?? ''), array('done', 'stopped', 'idle'), true)) {
			$this->start();
		} elseif ('paused' === ($job['status'] ?? '')) {
			return;
		}

		$deadline = time() + 20;
		do {
			$state = $this->process_batch();
		} while ('running' === ($state['status'] ?? '') && time() < $deadline);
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
	 * @param array<string, mixed> $listed Optional already classified list row.
	 * @return array<string, mixed>
	 */
	public function import_article(int $article_id, array $listed = array()): array {
		$article = $listed;
		if ($article_id <= 0) {
			$article_id = (int) ($listed['article_id'] ?? $listed['id'] ?? 0);
		}

		$linked_id = $this->catalog->find_product_id_by_article_id($article_id);
		if ($linked_id > 0) {
			return array(
				'article_id' => $article_id,
				'product_id' => $linked_id,
				'status'     => 'skipped',
				'reason'     => 'already_linked',
				'name'       => (string) ($listed['name'] ?? ''),
			);
		}

		$code = trim((string) ($listed['code'] ?? $listed['sku'] ?? ''));
		if ('' !== $code) {
			$sku_id = $this->catalog->find_product_id_by_sku($code);
			if ($sku_id > 0) {
				$snapshot = $this->catalog->get_product_snapshot($sku_id);
				$existing = (int) ($snapshot['article_id'] ?? 0);
				if ($existing > 0 && $existing !== $article_id) {
					return array(
						'article_id' => $article_id,
						'product_id' => $sku_id,
						'status'     => 'skipped',
						'reason'     => 'sku_linked_elsewhere',
						'name'       => (string) ($listed['name'] ?? ''),
					);
				}
				$this->catalog->link_article($sku_id, $article_id);
				do_action('hcwc_after_import_article_to_woo', $sku_id, $listed, 'linked');
				return array(
					'article_id' => $article_id,
					'product_id' => $sku_id,
					'status'     => 'linked',
					'name'       => (string) ($listed['name'] ?? ($snapshot['name'] ?? '')),
					'edit_url'   => $this->catalog->edit_url($sku_id),
				);
			}
		}

		try {
			$detail = $this->client()->get_article($article_id);
			$article = array_merge($listed, $detail);
		} catch (ApiException $e) {
			$this->logger->error('Artikel für Import nicht ladbar', array('article_id' => $article_id, 'error' => $e->getMessage()));
			return array(
				'article_id' => $article_id,
				'status'     => 'failed',
				'reason'     => $e->getMessage(),
				'name'       => (string) ($listed['name'] ?? ''),
			);
		}

		/**
		 * Entscheidet, ob ein helloCash-Artikel importiert werden soll.
		 *
		 * @param bool                 $should  Importieren.
		 * @param array<string, mixed> $article Artikel.
		 */
		$should = (bool) apply_filters('hcwc_should_import_article', true, $article);
		if (! $should) {
			return array(
				'article_id' => $article_id,
				'status'     => 'skipped',
				'reason'     => 'filtered',
				'name'       => (string) ($article['name'] ?? ''),
			);
		}

		/**
		 * Vor dem Anlegen des WooCommerce-Entwurfs.
		 *
		 * @param array<string, mixed> $article Artikel.
		 */
		do_action('hcwc_before_import_article_to_woo', $article);

		$payload = $this->build_product_data($article);

		try {
			$product_id = $this->catalog->create_draft_product($payload);
		} catch (\Throwable $e) {
			$this->logger->error('Entwurf konnte nicht angelegt werden', array('article_id' => $article_id, 'error' => $e->getMessage()));
			return array(
				'article_id' => $article_id,
				'status'     => 'failed',
				'reason'     => $e->getMessage(),
				'name'       => (string) ($article['name'] ?? ''),
			);
		}

		$image_note = '';
		if ($this->settings->is_yes('import_image')) {
			$image_url = trim((string) ($article['image_url'] ?? ''));
			if ('' !== $image_url) {
				try {
					$attachment = $this->catalog->sideload_featured_image($product_id, $image_url);
					if ($attachment <= 0) {
						$image_note = 'image_skipped';
					}
				} catch (\Throwable $e) {
					$image_note = 'image_failed';
					$this->logger->warning('Artikelbild konnte nicht übernommen werden', array('product_id' => $product_id, 'error' => $e->getMessage()));
				}
			}
		}

		/**
		 * Nach dem Anlegen oder Verknüpfen.
		 *
		 * @param int                  $product_id Produkt-ID.
		 * @param array<string, mixed> $article    Artikel.
		 * @param string               $action     created|linked.
		 */
		do_action('hcwc_after_import_article_to_woo', $product_id, $article, 'created');

		return array(
			'article_id' => $article_id,
			'product_id' => $product_id,
			'status'     => 'created',
			'name'       => (string) ($article['name'] ?? ''),
			'edit_url'   => $this->catalog->edit_url($product_id),
			'image'      => $image_note,
		);
	}

	/**
	 * @param array<string, mixed> $article
	 * @return array<string, mixed>
	 */
	public function build_product_data(array $article): array {
		$include_tax = function_exists('wc_prices_include_tax') ? wc_prices_include_tax() : true;
		$stock       = self::stock_mapping($article);
		$code        = trim((string) ($article['code'] ?? ''));
		$sku         = '';
		if ('' !== $code && ! $this->catalog->sku_exists($code)) {
			$sku = $code;
		}

		$category_id = 0;
		$category    = $this->category_name($article);
		if ('' !== $category) {
			$category_id = $this->catalog->ensure_category($category);
		}

		$status = (string) $this->settings->get('import_status', 'draft');
		if (! in_array($status, array('draft', 'pending'), true)) {
			$status = 'draft';
		}

		return array(
			'name'           => (string) ($article['name'] ?? ''),
			'status'         => $status,
			'sku'            => $sku,
			'ean'            => trim((string) ($article['ean_code'] ?? '')),
			'regular_price'  => self::price_for_import(
				(float) ($article['gross_selling_price'] ?? 0),
				(float) ($article['net_selling_price'] ?? 0),
				$include_tax
			),
			'tax_class'      => TaxMapper::woo_tax_class((float) ($article['tax_rate'] ?? 20)),
			'manage_stock'   => $stock['manage_stock'],
			'stock_quantity' => $stock['stock_quantity'],
			'backorders'     => $stock['backorders'],
			'category_id'    => $category_id,
			'article_id'     => (int) ($article['id'] ?? 0),
			'unit'           => trim((string) ($article['unit'] ?? '')),
			'comment'        => trim((string) ($article['comment'] ?? '')),
		);
	}

	/**
	 * @return array{items: array<int, array<string, mixed>>, counts: array<string, int>}
	 */
	private function build_plan(): array {
		$articles = $this->client()->list_all_articles(array('status' => 'active'));
		$items    = array();
		$counts   = array(
			'linked'   => 0,
			'linkable' => 0,
			'create'   => 0,
			'skip'     => 0,
		);

		foreach ($articles as $article) {
			$article_id = (int) ($article['id'] ?? 0);
			$code       = trim((string) ($article['code'] ?? ''));
			$row        = array(
				'article_id' => $article_id,
				'name'       => (string) ($article['name'] ?? ''),
				'code'       => $code,
			);

			$linked_id = $this->catalog->find_product_id_by_article_id($article_id);
			if ($linked_id > 0) {
				$row['action']     = 'linked';
				$row['product_id'] = $linked_id;
				++$counts['linked'];
			} elseif ('' !== $code && $this->catalog->find_product_id_by_sku($code) > 0) {
				$sku_id   = $this->catalog->find_product_id_by_sku($code);
				$snapshot = $this->catalog->get_product_snapshot($sku_id);
				$existing = (int) ($snapshot['article_id'] ?? 0);
				if ($existing > 0 && $existing !== $article_id) {
					$row['action'] = 'skip';
					++$counts['skip'];
				} else {
					$row['action']     = 'linkable';
					$row['product_id'] = $sku_id;
					++$counts['linkable'];
				}
			} else {
				$row['action'] = 'create';
				++$counts['create'];
			}

			$items[] = $row;
		}

		return array(
			'items'  => $items,
			'counts' => $counts,
		);
	}

	/**
	 * @param array<string, mixed> $article
	 */
	private function category_name(array $article): string {
		if (! empty($article['category']['name'])) {
			return trim((string) $article['category']['name']);
		}
		$category_id = (int) ($article['category_id'] ?? 0);
		if ($category_id <= 0) {
			return '';
		}
		if (! $this->category_names) {
			try {
				foreach ($this->client()->list_article_categories() as $category) {
					$this->category_names[ (int) ($category['id'] ?? 0) ] = (string) ($category['name'] ?? '');
				}
			} catch (ApiException $e) {
				$this->logger->warning('Artikelkategorien konnten nicht geladen werden', array('error' => $e->getMessage()));
			}
		}
		return trim((string) ($this->category_names[ $category_id ] ?? ''));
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
			'created'  => $job['created'] ?? array(),
			'log'      => array_slice($job['log'] ?? array(), -50),
		);
	}
}
