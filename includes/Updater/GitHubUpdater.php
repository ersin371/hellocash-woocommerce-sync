<?php
/**
 * GitHub-Releases-Updater für 1-Klick-Updates in WordPress.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Updater;

use HelloCashWooSync\Admin\Settings;

if (! defined('ABSPATH')) {
	exit;
}

final class GitHubUpdater {

	public const SLUG            = 'hellocash-woocommerce-sync';
	public const DEFAULT_REPO    = 'ersin371/hellocash-woocommerce-sync';
	public const TRANSIENT       = 'hellocash_woo_sync_github_release';
	public const ASSET_NAME      = 'hellocash-woocommerce-sync.zip';
	public const USER_AGENT      = 'hellocash-woocommerce-sync';
	public const NOTICE_TRANSIENT = 'hellocash_woo_sync_update_notice';

	private Settings $settings;

	/** @var callable|null */
	private $http_get;

	/**
	 * @param callable|null $http_get Optional: function(string $url, array $args): array{code:int, body:string}|null
	 */
	public function __construct(?Settings $settings = null, ?callable $http_get = null) {
		$this->settings = $settings ?? new Settings();
		$this->http_get = $http_get;
	}

	public function register(): void {
		add_filter('pre_set_site_transient_update_plugins', array($this, 'inject_update'));
		add_filter('plugins_api', array($this, 'plugin_info'), 10, 3);
		add_filter('upgrader_source_selection', array($this, 'rename_source'), 10, 4);
		add_filter('http_request_args', array($this, 'filter_http_request_args'), 10, 2);
		add_filter('plugin_action_links_' . $this->plugin_basename(), array($this, 'plugin_action_links'));
		add_action('admin_init', array($this, 'handle_plugins_page_check'));
		add_action('admin_notices', array($this, 'render_update_notice'));
		add_action('wp_ajax_hellocash_woo_sync_check_updates', array($this, 'ajax_check_updates'));
	}

	public function repo(): string {
		$repo = self::DEFAULT_REPO;
		if (function_exists('apply_filters')) {
			/**
			 * Filtert das GitHub-Repository für Plugin-Updates.
			 *
			 * @param string $repo owner/name.
			 */
			$repo = (string) apply_filters('hellocash_woo_sync_github_repo', $repo);
		}
		$repo = trim($repo);
		return '' !== $repo ? $repo : self::DEFAULT_REPO;
	}

	public static function normalize_version(string $tag): string {
		return ltrim(trim($tag), 'vV');
	}

	public static function is_newer(string $remote, string $current): bool {
		$remote  = self::normalize_version($remote);
		$current = self::normalize_version($current);
		if ('' === $remote || '' === $current) {
			return false;
		}
		return version_compare($remote, $current, '>');
	}

	/**
	 * Wählt das Release-Asset hellocash-woocommerce-sync.zip, sonst zipball_url.
	 *
	 * @param array<string, mixed> $release
	 */
	public function select_package(array $release): string {
		$assets = isset($release['assets']) && is_array($release['assets']) ? $release['assets'] : array();
		foreach ($assets as $asset) {
			if (! is_array($asset)) {
				continue;
			}
			if (self::ASSET_NAME !== (string) ($asset['name'] ?? '')) {
				continue;
			}
			$token = $this->github_token();
			if ('' !== $token && ! empty($asset['url'])) {
				return (string) $asset['url'];
			}
			if (! empty($asset['browser_download_url'])) {
				return (string) $asset['browser_download_url'];
			}
			if (! empty($asset['url'])) {
				return (string) $asset['url'];
			}
		}

		return (string) ($release['zipball_url'] ?? '');
	}

	/**
	 * @param mixed $transient
	 * @return mixed
	 */
	public function inject_update($transient) {
		if (! is_object($transient)) {
			return $transient;
		}

		$release = $this->get_release();
		if (! is_array($release)) {
			return $transient;
		}

		$remote  = self::normalize_version((string) ($release['tag_name'] ?? ''));
		$current = $this->current_version();
		if ('' === $remote) {
			return $transient;
		}

		$basename = $this->plugin_basename();
		$item     = (object) array(
			'id'           => $basename,
			'slug'         => self::SLUG,
			'plugin'       => $basename,
			'new_version'  => $remote,
			'url'          => (string) ($release['html_url'] ?? ('https://github.com/' . $this->repo())),
			'package'      => $this->select_package($release),
			'tested'       => '6.7',
			'requires'     => '6.4',
			'requires_php' => '8.0',
			'icons'        => array(),
			'banners'      => array(),
		);

		if (! isset($transient->response) || ! is_array($transient->response)) {
			$transient->response = array();
		}
		if (! isset($transient->no_update) || ! is_array($transient->no_update)) {
			$transient->no_update = array();
		}

		if (self::is_newer($remote, $current)) {
			$transient->response[ $basename ] = $item;
			unset($transient->no_update[ $basename ]);
		} else {
			$transient->no_update[ $basename ] = $item;
			unset($transient->response[ $basename ]);
		}

		return $transient;
	}

	/**
	 * @param mixed  $result
	 * @param string $action
	 * @param object $args
	 * @return mixed
	 */
	public function plugin_info($result, $action, $args) {
		if ('plugin_information' !== $action) {
			return $result;
		}
		$slug = is_object($args) ? (string) ($args->slug ?? '') : '';
		if (self::SLUG !== $slug) {
			return $result;
		}

		$release = $this->get_release();
		if (! is_array($release)) {
			return $result;
		}

		$version   = self::normalize_version((string) ($release['tag_name'] ?? $this->current_version()));
		$changelog = (string) ($release['body'] ?? '');
		if ('' === trim($changelog)) {
			$changelog = __('Keine Changelog-Einträge für dieses Release.', 'hellocash-woocommerce-sync');
		}

		$info                 = new \stdClass();
		$info->name           = 'helloCash WooCommerce Sync';
		$info->slug           = self::SLUG;
		$info->version        = $version;
		$info->author         = 'Laminat & Co / MFA Böden & Co GmbH';
		$info->homepage       = 'https://github.com/' . $this->repo();
		$info->requires       = '6.4';
		$info->tested         = '6.7';
		$info->requires_php   = '8.0';
		$info->download_link  = $this->select_package($release);
		$info->trunk          = $info->download_link;
		$info->last_updated   = (string) ($release['published_at'] ?? '');
		$info->sections       = array(
			'description' => __('Synchronisiert WooCommerce mit helloCash: Rechnungen, Lieferscheine, Kunden, Lager, Preise, Artikel-Export und Artikel-Import.', 'hellocash-woocommerce-sync'),
			'changelog'   => $this->format_changelog($changelog),
		);

		return $info;
	}

	/**
	 * Benennt entpackte GitHub-Zipballs auf hellocash-woocommerce-sync um.
	 *
	 * @param string               $source
	 * @param string               $remote_source
	 * @param mixed                $upgrader
	 * @param array<string, mixed> $hook_extra
	 * @return string|\WP_Error
	 */
	public function rename_source($source, $remote_source, $upgrader = null, $hook_extra = array()) {
		if (! $this->is_our_upgrade($source, $hook_extra)) {
			return $source;
		}

		$source         = (string) $source;
		$remote_source  = (string) $remote_source;
		$current_folder = basename(untrailingslashit($source));
		if (self::SLUG === $current_folder) {
			return trailingslashit($source);
		}

		$destination = trailingslashit($remote_source) . self::SLUG;
		$moved       = $this->move_directory(untrailingslashit($source), $destination);
		if (! $moved) {
			return $source;
		}

		return trailingslashit($destination);
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>
	 */
	public function filter_http_request_args(array $args, string $url): array {
		if (! $this->is_github_url($url)) {
			return $args;
		}

		if (! isset($args['headers']) || ! is_array($args['headers'])) {
			$args['headers'] = array();
		}

		$args['headers']['User-Agent'] = self::USER_AGENT;

		$token = $this->github_token();
		if ('' !== $token) {
			$args['headers']['Authorization'] = 'Bearer ' . $token;
			if ($this->is_github_asset_api_url($url) || $this->is_github_zipball_url($url)) {
				$args['headers']['Accept'] = 'application/octet-stream';
			}
		}

		return $args;
	}

	/**
	 * @param array<int, string> $links
	 * @return array<int, string>
	 */
	public function plugin_action_links(array $links): array {
		if (! current_user_can('update_plugins') && ! current_user_can('manage_woocommerce')) {
			return $links;
		}

		$url = wp_nonce_url(
			add_query_arg('hellocash_woo_sync_check_updates', '1', admin_url('plugins.php')),
			'hellocash_woo_sync_check_updates'
		);
		$links[] = '<a href="' . esc_url($url) . '">' . esc_html__('Nach Updates suchen', 'hellocash-woocommerce-sync') . '</a>';
		return $links;
	}

	public function handle_plugins_page_check(): void {
		if (empty($_GET['hellocash_woo_sync_check_updates'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if (! current_user_can('update_plugins') && ! current_user_can('manage_woocommerce')) {
			wp_die(esc_html__('Keine Berechtigung.', 'hellocash-woocommerce-sync'));
		}
		check_admin_referer('hellocash_woo_sync_check_updates');

		$result = $this->check_now();
		set_transient(self::NOTICE_TRANSIENT . '_' . get_current_user_id(), $result, MINUTE_IN_SECONDS);
		wp_safe_redirect(admin_url('plugins.php'));
		exit;
	}

	public function render_update_notice(): void {
		if (! current_user_can('update_plugins') && ! current_user_can('manage_woocommerce')) {
			return;
		}
		$key    = self::NOTICE_TRANSIENT . '_' . get_current_user_id();
		$result = get_transient($key);
		if (! is_array($result) || empty($result['message'])) {
			return;
		}
		delete_transient($key);
		$class = ! empty($result['ok']) ? 'notice-success' : 'notice-error';
		echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html((string) $result['message']) . '</p></div>';
	}

	public function ajax_check_updates(): void {
		check_ajax_referer('hellocash_woo_sync_admin', 'nonce');
		if (! current_user_can('update_plugins') && ! current_user_can('manage_woocommerce')) {
			wp_send_json_error(array('message' => __('Keine Berechtigung.', 'hellocash-woocommerce-sync')), 403);
		}

		$result = $this->check_now();
		if (! empty($result['ok'])) {
			wp_send_json_success($result);
		}
		wp_send_json_error($result, 400);
	}

	/**
	 * @return array{ok:bool, message:string, current:string, latest:string, update_available:bool}
	 */
	public function check_now(): array {
		$this->clear_cache();
		$release = $this->get_release(true);
		if (function_exists('wp_update_plugins')) {
			wp_update_plugins();
		}

		$current = $this->current_version();
		if (! is_array($release)) {
			return array(
				'ok'               => false,
				'message'          => __('Updates konnten nicht geprüft werden. Bitte später erneut versuchen.', 'hellocash-woocommerce-sync'),
				'current'          => $current,
				'latest'           => '',
				'update_available' => false,
			);
		}

		$latest = self::normalize_version((string) ($release['tag_name'] ?? ''));
		if (self::is_newer($latest, $current)) {
			return array(
				'ok'               => true,
				'message'          => sprintf(
					/* translators: %s: remote plugin version */
					__('Neue Version %s verfügbar – unter Plugins aktualisieren', 'hellocash-woocommerce-sync'),
					$latest
				),
				'current'          => $current,
				'latest'           => $latest,
				'update_available' => true,
			);
		}

		return array(
			'ok'               => true,
			'message'          => sprintf(
				/* translators: %s: installed plugin version */
				__('Aktuelle Version %s ist installiert', 'hellocash-woocommerce-sync'),
				$current
			),
			'current'          => $current,
			'latest'           => $latest,
			'update_available' => false,
		);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function get_release(bool $force = false): ?array {
		if (! $force && function_exists('get_transient')) {
			$cached = get_transient(self::TRANSIENT);
			if (is_array($cached) && ! empty($cached['tag_name'])) {
				return $cached;
			}
		}

		$release = $this->fetch_latest_release();
		if (is_array($release) && ! empty($release['tag_name']) && function_exists('set_transient')) {
			$ttl = defined('HOUR_IN_SECONDS') ? 6 * HOUR_IN_SECONDS : 21600;
			set_transient(self::TRANSIENT, $release, $ttl);
		}

		return $release;
	}

	public function clear_cache(): void {
		if (function_exists('delete_transient')) {
			delete_transient(self::TRANSIENT);
		}
	}

	public function github_token(): string {
		return trim((string) $this->settings->get('github_token', ''));
	}

	public function is_github_url(string $url): bool {
		$host = strtolower((string) (wp_parse_url($url, PHP_URL_HOST) ?? ''));
		if ('' === $host) {
			$parts = parse_url($url);
			$host  = strtolower((string) ($parts['host'] ?? ''));
		}
		if ('' === $host) {
			return false;
		}
		return 'github.com' === $host
			|| 'api.github.com' === $host
			|| str_ends_with($host, '.github.com')
			|| str_ends_with($host, '.githubusercontent.com');
	}

	public function is_github_asset_api_url(string $url): bool {
		if (! $this->is_github_url($url)) {
			return false;
		}
		$path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
		return false !== strpos($path, '/releases/assets/');
	}

	public function is_github_zipball_url(string $url): bool {
		$path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
		return false !== strpos($path, '/zipball/') || false !== strpos($url, 'codeload.github.com');
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function fetch_latest_release(): ?array {
		$url  = 'https://api.github.com/repos/' . $this->repo() . '/releases/latest';
		$args = $this->filter_http_request_args(
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept' => 'application/vnd.github+json',
				),
			),
			$url
		);

		$response = $this->http_get($url, $args);
		if (! is_array($response)) {
			return null;
		}
		$code = (int) ($response['code'] ?? 0);
		$body = (string) ($response['body'] ?? '');
		if ($code < 200 || $code >= 300 || '' === $body) {
			return null;
		}

		$decoded = json_decode($body, true);
		return is_array($decoded) ? $decoded : null;
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array{code:int, body:string}|null
	 */
	private function http_get(string $url, array $args): ?array {
		if (null !== $this->http_get) {
			$result = call_user_func($this->http_get, $url, $args);
			return is_array($result) ? $result : null;
		}

		if (! function_exists('wp_remote_get')) {
			return null;
		}

		$response = wp_remote_get($url, $args);
		if (is_wp_error($response)) {
			return null;
		}

		return array(
			'code' => (int) wp_remote_retrieve_response_code($response),
			'body' => (string) wp_remote_retrieve_body($response),
		);
	}

	private function current_version(): string {
		return defined('HELLOCASH_WOO_SYNC_VERSION') ? (string) HELLOCASH_WOO_SYNC_VERSION : '0.0.0';
	}

	private function plugin_basename(): string {
		if (defined('HELLOCASH_WOO_SYNC_BASENAME')) {
			return (string) HELLOCASH_WOO_SYNC_BASENAME;
		}
		return self::SLUG . '/' . self::SLUG . '.php';
	}

	/**
	 * @param mixed $hook_extra
	 */
	private function is_our_upgrade(string $source, $hook_extra): bool {
		$plugin = '';
		if (is_array($hook_extra) && isset($hook_extra['plugin'])) {
			$plugin = (string) $hook_extra['plugin'];
		}
		if ('' !== $plugin) {
			return $plugin === $this->plugin_basename() || false !== strpos($plugin, self::SLUG);
		}

		$marker = trailingslashit($source) . self::SLUG . '.php';
		return file_exists($marker);
	}

	private function move_directory(string $from, string $to): bool {
		global $wp_filesystem;

		if (is_object($wp_filesystem) && method_exists($wp_filesystem, 'move')) {
			return (bool) $wp_filesystem->move($from, $to, true);
		}

		if (is_dir($to)) {
			$this->remove_directory($to);
		}

		return @rename($from, $to); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	private function remove_directory(string $dir): void {
		if (! is_dir($dir)) {
			return;
		}
		$items = scandir($dir);
		if (! is_array($items)) {
			return;
		}
		foreach ($items as $item) {
			if ('.' === $item || '..' === $item) {
				continue;
			}
			$path = $dir . '/' . $item;
			if (is_dir($path)) {
				$this->remove_directory($path);
			} else {
				unlink($path);
			}
		}
		rmdir($dir);
	}

	private function format_changelog(string $body): string {
		$escaped = esc_html($body);
		if (function_exists('wpautop')) {
			return wpautop($escaped);
		}
		return nl2br($escaped);
	}
}
