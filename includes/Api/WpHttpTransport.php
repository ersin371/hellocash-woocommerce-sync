<?php
/**
 * WordPress-HTTP-Transport.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Api;

if (! defined('ABSPATH')) {
	exit;
}

final class WpHttpTransport implements HttpTransport {

	/**
	 * @param array<string, string> $headers
	 * @return array{status:int, headers:array<string, string>, body:string}
	 */
	public function request(string $method, string $url, array $headers, ?string $body = null): array {
		$args = array(
			'method'  => strtoupper($method),
			'timeout' => 45,
			'headers' => $headers,
		);
		if (null !== $body) {
			$args['body'] = $body;
		}

		$response = wp_remote_request($url, $args);
		if (is_wp_error($response)) {
			throw new ApiException($response->get_error_message(), 0, 'http_transport_error');
		}

		$raw_headers = wp_remote_retrieve_headers($response);
		$headers_out = array();
		if (is_object($raw_headers) && method_exists($raw_headers, 'getAll')) {
			foreach ($raw_headers->getAll() as $key => $value) {
				$headers_out[ strtolower((string) $key) ] = is_array($value) ? implode(', ', $value) : (string) $value;
			}
		} elseif (is_array($raw_headers)) {
			foreach ($raw_headers as $key => $value) {
				$headers_out[ strtolower((string) $key) ] = is_array($value) ? implode(', ', $value) : (string) $value;
			}
		}

		return array(
			'status'  => (int) wp_remote_retrieve_response_code($response),
			'headers' => $headers_out,
			'body'    => (string) wp_remote_retrieve_body($response),
		);
	}
}
