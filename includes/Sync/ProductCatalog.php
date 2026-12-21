<?php
/**
 * WooCommerce-Produktzugriff für den helloCash-Import.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Sync;

if (! defined('ABSPATH')) {
	exit;
}

interface ProductCatalog {

	public function find_product_id_by_article_id(int $article_id): int;

	public function find_product_id_by_sku(string $sku): int;

	public function sku_exists(string $sku): bool;

	/**
	 * @return array<string, mixed>|null
	 */
	public function get_product_snapshot(int $product_id): ?array;

	public function link_article(int $product_id, int $article_id): void;

	/**
	 * @param array<string, mixed> $data
	 */
	public function create_draft_product(array $data): int;

	public function ensure_category(string $name): int;

	/**
	 * @return int Attachment-ID oder 0 bei Fehler.
	 */
	public function sideload_featured_image(int $product_id, string $url): int;

	public function edit_url(int $product_id): string;
}
