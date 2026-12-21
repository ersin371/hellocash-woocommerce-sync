<?php
/**
 * Tests für den GitHub-Releases-Updater.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

use HelloCashWooSync\Admin\Settings;
use HelloCashWooSync\Updater\GitHubUpdater;
use PHPUnit\Framework\TestCase;

final class GitHubUpdaterTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['hellocash_test_options']    = array();
		$GLOBALS['hellocash_test_transients'] = array();
		$GLOBALS['hellocash_test_filters']    = array();
		$GLOBALS['hellocash_test_transient_ttls'] = array();
	}

	public function test_normalize_and_compare_versions(): void {
		$this->assertSame('1.2.0', GitHubUpdater::normalize_version('v1.2.0'));
		$this->assertSame('1.2.0', GitHubUpdater::normalize_version('V1.2.0'));
		$this->assertSame('1.3.0', GitHubUpdater::normalize_version('1.3.0'));
		$this->assertTrue(GitHubUpdater::is_newer('v1.2.1', '1.2.0'));
		$this->assertFalse(GitHubUpdater::is_newer('v1.2.0', '1.2.0'));
		$this->assertFalse(GitHubUpdater::is_newer('v1.1.9', '1.2.0'));
	}

	public function test_selects_named_asset_over_zipball(): void {
		$updater = new GitHubUpdater();
		$release = array(
			'zipball_url' => 'https://api.github.com/repos/ersin371/hellocash-woocommerce-sync/zipball/v1.3.0',
			'assets'      => array(
				array(
					'name'                 => 'notes.txt',
					'browser_download_url' => 'https://github.com/ersin371/hellocash-woocommerce-sync/releases/download/v1.3.0/notes.txt',
					'url'                  => 'https://api.github.com/repos/ersin371/hellocash-woocommerce-sync/releases/assets/1',
				),
				array(
					'name'                 => 'hellocash-woocommerce-sync.zip',
					'browser_download_url' => 'https://github.com/ersin371/hellocash-woocommerce-sync/releases/download/v1.3.0/hellocash-woocommerce-sync.zip',
					'url'                  => 'https://api.github.com/repos/ersin371/hellocash-woocommerce-sync/releases/assets/99',
				),
			),
		);

		$this->assertSame(
			'https://github.com/ersin371/hellocash-woocommerce-sync/releases/download/v1.3.0/hellocash-woocommerce-sync.zip',
			$updater->select_package($release)
		);
	}

	public function test_falls_back_to_zipball_when_asset_missing(): void {
		$updater = new GitHubUpdater();
		$release = array(
			'zipball_url' => 'https://api.github.com/repos/ersin371/hellocash-woocommerce-sync/zipball/v1.3.0',
			'assets'      => array(),
		);

		$this->assertSame($release['zipball_url'], $updater->select_package($release));
	}

	public function test_private_repo_prefers_asset_api_url(): void {
		update_option(
			Settings::OPTION,
			array(
				'github_token' => 'ghp_secret_token',
			)
		);
		$updater = new GitHubUpdater();
		$release = array(
			'zipball_url' => 'https://api.github.com/repos/ersin371/hellocash-woocommerce-sync/zipball/v1.3.0',
			'assets'      => array(
				array(
					'name'                 => 'hellocash-woocommerce-sync.zip',
					'browser_download_url' => 'https://github.com/ersin371/hellocash-woocommerce-sync/releases/download/v1.3.0/hellocash-woocommerce-sync.zip',
					'url'                  => 'https://api.github.com/repos/ersin371/hellocash-woocommerce-sync/releases/assets/99',
				),
			),
		);

		$this->assertSame(
			'https://api.github.com/repos/ersin371/hellocash-woocommerce-sync/releases/assets/99',
			$updater->select_package($release)
		);
	}

	public function test_upgrader_source_selection_renames_zipball_folder(): void {
		$remote = sys_get_temp_dir() . '/hellocash-upgrade-' . uniqid('', true);
		$source = $remote . '/ersin371-hellocash-woocommerce-sync-abc123';
		mkdir($source, 0777, true);
		file_put_contents($source . '/hellocash-woocommerce-sync.php', '<?php');

		$updater = new GitHubUpdater();
		$result  = $updater->rename_source(
			trailingslashit($source),
			trailingslashit($remote),
			null,
			array('plugin' => HELLOCASH_WOO_SYNC_BASENAME)
		);

		$this->assertSame(trailingslashit($remote . '/hellocash-woocommerce-sync'), $result);
		$this->assertDirectoryExists($remote . '/hellocash-woocommerce-sync');
		$this->assertFileExists($remote . '/hellocash-woocommerce-sync/hellocash-woocommerce-sync.php');
		$this->assertDirectoryDoesNotExist($source);

		$this->remove_dir($remote);
	}

	public function test_upgrader_source_selection_keeps_correct_folder(): void {
		$remote = sys_get_temp_dir() . '/hellocash-upgrade-ok-' . uniqid('', true);
		$source = $remote . '/hellocash-woocommerce-sync';
		mkdir($source, 0777, true);
		file_put_contents($source . '/hellocash-woocommerce-sync.php', '<?php');

		$updater = new GitHubUpdater();
		$result  = $updater->rename_source(
			trailingslashit($source),
			trailingslashit($remote),
			null,
			array('plugin' => HELLOCASH_WOO_SYNC_BASENAME)
		);

		$this->assertSame(trailingslashit($source), $result);
		$this->assertDirectoryExists($source);
		$this->remove_dir($remote);
	}

	public function test_http_request_args_adds_authorization_for_private_repo(): void {
		update_option(
			Settings::OPTION,
			array(
				'github_token' => 'ghp_private',
			)
		);
		$updater = new GitHubUpdater();

		$api = $updater->filter_http_request_args(
			array('headers' => array()),
			'https://api.github.com/repos/ersin371/hellocash-woocommerce-sync/releases/latest'
		);
		$this->assertSame('hellocash-woocommerce-sync', $api['headers']['User-Agent']);
		$this->assertSame('Bearer ghp_private', $api['headers']['Authorization']);

		$asset = $updater->filter_http_request_args(
			array('headers' => array()),
			'https://api.github.com/repos/ersin371/hellocash-woocommerce-sync/releases/assets/99'
		);
		$this->assertSame('application/octet-stream', $asset['headers']['Accept']);
		$this->assertSame('Bearer ghp_private', $asset['headers']['Authorization']);
	}

	public function test_http_request_args_skips_non_github_and_public_auth(): void {
		$updater = new GitHubUpdater();
		$plain   = $updater->filter_http_request_args(
			array('headers' => array('Accept' => 'application/json')),
			'https://myhellocash.com/api/v2/company'
		);
		$this->assertArrayNotHasKey('Authorization', $plain['headers']);
		$this->assertSame('application/json', $plain['headers']['Accept']);

		$public = $updater->filter_http_request_args(
			array('headers' => array()),
			'https://api.github.com/repos/ersin371/hellocash-woocommerce-sync/releases/latest'
		);
		$this->assertSame('hellocash-woocommerce-sync', $public['headers']['User-Agent']);
		$this->assertArrayNotHasKey('Authorization', $public['headers']);
	}

	public function test_transient_caching_and_refresh(): void {
		$calls   = 0;
		$payload = json_encode(
			array(
				'tag_name'    => 'v1.3.0',
				'html_url'    => 'https://github.com/ersin371/hellocash-woocommerce-sync/releases/tag/v1.3.0',
				'zipball_url' => 'https://api.github.com/repos/ersin371/hellocash-woocommerce-sync/zipball/v1.3.0',
				'body'        => 'Fixes',
				'assets'      => array(),
			)
		);

		$updater = new GitHubUpdater(
			new Settings(),
			static function (string $url, array $args) use (&$calls, $payload): array {
				++$calls;
				return array(
					'code' => 200,
					'body' => (string) $payload,
				);
			}
		);

		$first = $updater->get_release();
		$this->assertSame('v1.3.0', $first['tag_name'] ?? null);
		$this->assertSame(1, $calls);
		$this->assertSame(6 * HOUR_IN_SECONDS, $GLOBALS['hellocash_test_transient_ttls'][ GitHubUpdater::TRANSIENT ] ?? null);

		$second = $updater->get_release();
		$this->assertSame('v1.3.0', $second['tag_name'] ?? null);
		$this->assertSame(1, $calls);

		$updater->clear_cache();
		$third = $updater->get_release(true);
		$this->assertSame('v1.3.0', $third['tag_name'] ?? null);
		$this->assertSame(2, $calls);
	}

	public function test_inject_update_sets_response_when_newer(): void {
		$updater = new GitHubUpdater(
			new Settings(),
			static function (): array {
				return array(
					'code' => 200,
					'body' => json_encode(
						array(
							'tag_name'    => 'v1.3.0',
							'html_url'    => 'https://github.com/ersin371/hellocash-woocommerce-sync/releases/tag/v1.3.0',
							'zipball_url' => 'https://api.github.com/repos/ersin371/hellocash-woocommerce-sync/zipball/v1.3.0',
							'assets'      => array(
								array(
									'name'                 => 'hellocash-woocommerce-sync.zip',
									'browser_download_url' => 'https://example.test/hellocash-woocommerce-sync.zip',
								),
							),
						)
					),
				);
			}
		);

		$transient           = new stdClass();
		$transient->response = array();
		$result              = $updater->inject_update($transient);
		$basename            = HELLOCASH_WOO_SYNC_BASENAME;

		$this->assertArrayHasKey($basename, $result->response);
		$this->assertSame('hellocash-woocommerce-sync', $result->response[ $basename ]->slug);
		$this->assertSame($basename, $result->response[ $basename ]->plugin);
		$this->assertSame('1.3.0', $result->response[ $basename ]->new_version);
		$this->assertSame('https://example.test/hellocash-woocommerce-sync.zip', $result->response[ $basename ]->package);
		$this->assertSame('8.0', $result->response[ $basename ]->requires_php);
	}

	public function test_plugin_info_returns_changelog(): void {
		$updater = new GitHubUpdater(
			new Settings(),
			static function (): array {
				return array(
					'code' => 200,
					'body' => json_encode(
						array(
							'tag_name'    => 'v1.3.0',
							'body'        => "1-Klick-Updates\nGitHub Releases",
							'zipball_url' => 'https://api.github.com/repos/ersin371/hellocash-woocommerce-sync/zipball/v1.3.0',
							'assets'      => array(),
						)
					),
				);
			}
		);

		$args       = new stdClass();
		$args->slug = 'hellocash-woocommerce-sync';
		$info       = $updater->plugin_info(false, 'plugin_information', $args);

		$this->assertSame('helloCash WooCommerce Sync', $info->name);
		$this->assertSame('1.3.0', $info->version);
		$this->assertStringContainsString('1-Klick-Updates', $info->sections['changelog']);
		$this->assertNotEmpty($info->download_link);
	}

	public function test_check_now_messages(): void {
		$updater = new GitHubUpdater(
			new Settings(),
			static function (): array {
				return array(
					'code' => 200,
					'body' => json_encode(
						array(
							'tag_name'    => 'v1.2.0',
							'zipball_url' => 'https://example.test/zip',
							'assets'      => array(),
						)
					),
				);
			}
		);
		$current = $updater->check_now();
		$this->assertTrue($current['ok']);
		$this->assertSame('Aktuelle Version 1.2.0 ist installiert', $current['message']);

		$newer = new GitHubUpdater(
			new Settings(),
			static function (): array {
				return array(
					'code' => 200,
					'body' => json_encode(
						array(
							'tag_name'    => 'v1.4.0',
							'zipball_url' => 'https://example.test/zip',
							'assets'      => array(),
						)
					),
				);
			}
		);
		$result = $newer->check_now();
		$this->assertTrue($result['update_available']);
		$this->assertSame('Neue Version 1.4.0 verfügbar – unter Plugins aktualisieren', $result['message']);
	}

	public function test_repo_filter(): void {
		$GLOBALS['hellocash_test_filters']['hellocash_woo_sync_github_repo'][] = static function (): string {
			return 'other/repo';
		};
		$updater = new GitHubUpdater();
		$this->assertSame('other/repo', $updater->repo());
	}

	private function remove_dir(string $dir): void {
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
				$this->remove_dir($path);
			} else {
				unlink($path);
			}
		}
		rmdir($dir);
	}
}
