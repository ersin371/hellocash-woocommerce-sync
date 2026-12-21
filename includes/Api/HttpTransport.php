<?php
/**
 * HTTP-Transport für den API-Client.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Api;

if (! defined('ABSPATH')) {
	exit;
}

interface HttpTransport {

	/**
	 * @param array<string, string> $headers
	 * @return array{status:int, headers:array<string, string>, body:string}
	 */
	public function request(string $method, string $url, array $headers, ?string $body = null): array;
}
