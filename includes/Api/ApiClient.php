<?php
/**
 * helloCash REST API v2 Client.
 *
 * Basis: https://myhellocash.com/api/v2
 * Auth:  Authorization: Bearer <token>
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Api;

use HelloCashWooSync\Logging\Logger;

if (! defined('ABSPATH')) {
	exit;
}

final class ApiClient {

	public const DEFAULT_BASE_URL = 'https://myhellocash.com/api/v2';

	private string $token;
	private string $base_url;
	private HttpTransport $transport;
	private Logger $logger;
	private int $max_retries;

	public function __construct(
		string $token,
		?HttpTransport $transport = null,
		?Logger $logger = null,
		string $base_url = self::DEFAULT_BASE_URL,
		int $max_retries = 3
	) {
		$this->token       = trim($token);
		$this->transport   = $transport ?? new WpHttpTransport();
		$this->logger      = $logger ?? new Logger();
		$this->base_url    = untrailingslashit($base_url);
		$this->max_retries = max(0, $max_retries);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function get_company(): array {
		return $this->data($this->request('GET', '/company'));
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function list_employees(): array {
		return $this->list_all('/employees');
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function list_payment_methods(): array {
		return $this->list_all('/payment-methods', array('status' => 'active'));
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function list_tax_rates(): array {
		return $this->list_all('/tax-rates', array('status' => 'active'));
	}

	/**
	 * @param array<string, mixed> $query
	 * @return array{data: array<int, array<string, mixed>>, pagination: array<string, mixed>}
	 */
	public function list_articles(array $query = array()): array {
		$response = $this->request('GET', '/articles', $query);
		return array(
			'data'       => isset($response['data']) && is_array($response['data']) ? $response['data'] : array(),
			'pagination' => isset($response['pagination']) && is_array($response['pagination']) ? $response['pagination'] : array(),
		);
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function list_all_articles(array $query = array()): array {
		return $this->list_all('/articles', $query);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function get_article(int $id): array {
		return $this->data($this->request('GET', '/articles/' . $id));
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function create_article(array $payload): array {
		return $this->data($this->request('POST', '/articles', array(), $payload));
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function update_article(int $id, array $payload): array {
		return $this->data($this->request('PUT', '/articles/' . $id, array(), $payload));
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function list_article_categories(): array {
		return $this->list_all('/article-categories', array('status' => 'all'));
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function create_article_category(array $payload): array {
		return $this->data($this->request('POST', '/article-categories', array(), $payload));
	}

	/**
	 * @return array<string, mixed>
	 */
	public function change_stock(int $article_id, float $delta, string $description = ''): array {
		$payload = array('stock_change' => $delta);
		if ('' !== $description) {
			$payload['description'] = $description;
		}
		return $this->data($this->request('POST', '/articles/' . $article_id . '/change-stock', array(), $payload));
	}

	/**
	 * @param array<string, mixed> $query
	 * @return array<int, array<string, mixed>>
	 */
	public function search_customers(array $query = array()): array {
		$response = $this->request('GET', '/customers', $query);
		return isset($response['data']) && is_array($response['data']) ? $response['data'] : array();
	}

	/**
	 * @return array<string, mixed>
	 */
	public function get_customer(int $id): array {
		return $this->data($this->request('GET', '/customers/' . $id));
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function create_customer(array $payload): array {
		return $this->data($this->request('POST', '/customers', array(), $payload));
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function update_customer(int $id, array $payload): array {
		return $this->data($this->request('PUT', '/customers/' . $id, array(), $payload));
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function create_invoice(array $payload): array {
		$response = $this->request('POST', '/invoices', array(), $payload);
		return $this->data($response);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function get_invoice(int $id): array {
		return $this->data($this->request('GET', '/invoices/' . $id));
	}

	public function get_invoice_pdf(int $id, string $locale = '', bool $cancellation = false): string {
		$query = array();
		if ('' !== $locale) {
			$query['locale'] = $locale;
		}
		if ($cancellation) {
			$query['cancellation'] = 'true';
		}
		return $this->request_raw('GET', '/invoices/' . $id . '/pdf', $query);
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function cancel_invoice(int $id, array $payload = array()): array {
		return $this->data($this->request('POST', '/invoices/' . $id . '/cancellation', array(), $payload));
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function create_delivery_note(array $payload): array {
		return $this->data($this->request('POST', '/delivery-notes', array(), $payload));
	}

	/**
	 * @return array<string, mixed>
	 */
	public function get_delivery_note(int $id): array {
		return $this->data($this->request('GET', '/delivery-notes/' . $id));
	}

	public function get_delivery_note_pdf(int $id, string $locale = ''): string {
		$query = array();
		if ('' !== $locale) {
			$query['locale'] = $locale;
		}
		return $this->request_raw('GET', '/delivery-notes/' . $id . '/pdf', $query);
	}

	/**
	 * @param array<string, mixed> $query
	 * @return array<int, array<string, mixed>>
	 */
	public function list_all(string $path, array $query = array()): array {
		$limit  = 250;
		$offset = 0;
		$all    = array();

		do {
			$query['limit']  = $limit;
			$query['offset'] = $offset;
			$response        = $this->request('GET', $path, $query);
			$page            = isset($response['data']) && is_array($response['data']) ? $response['data'] : array();
			foreach ($page as $row) {
				if (is_array($row)) {
					$all[] = $row;
				}
			}
			$has_more = ! empty($response['pagination']['has_more']);
			$offset  += $limit;
		} while ($has_more && $offset < 100000);

		return $all;
	}

	/**
	 * @param array<string, mixed> $query
	 * @param array<string, mixed>|null $payload
	 * @return array<string, mixed>
	 */
	public function request(string $method, string $path, array $query = array(), ?array $payload = null): array {
		$raw  = $this->request_raw($method, $path, $query, $payload, 'application/json');
		$data = json_decode($raw, true);
		if (! is_array($data)) {
			throw new ApiException('Ungültige JSON-Antwort der helloCash API.', 0, 'invalid_json');
		}
		return $data;
	}

	/**
	 * @param array<string, mixed> $query
	 * @param array<string, mixed>|null $payload
	 */
	public function request_raw(string $method, string $path, array $query = array(), ?array $payload = null, string $accept = 'application/pdf'): string {
		if ('' === $this->token) {
			throw new ApiException('Es ist kein helloCash API-Token hinterlegt.', 401, 'missing_token');
		}

		$url = $this->base_url . '/' . ltrim($path, '/');
		if ($query) {
			$url .= '?' . http_build_query($query);
		}

		$headers = array(
			'Authorization' => 'Bearer ' . $this->token,
			'Accept'        => $accept,
		);

		$body = null;
		if (null !== $payload) {
			$headers['Content-Type'] = 'application/json';
			$encoded                 = wp_json_encode($payload, JSON_UNESCAPED_UNICODE);
			if (false === $encoded) {
				throw new ApiException('Die Anfrage konnte nicht als JSON kodiert werden.', 0, 'json_encode_failed');
			}
			$body = $encoded;
		}

		$attempt = 0;
		while (true) {
			++$attempt;
			$this->logger->debug(
				'helloCash API request',
				array(
					'method' => strtoupper($method),
					'path'   => $path,
					'query'  => $query,
				)
			);

			try {
				$response = $this->transport->request($method, $url, $headers, $body);
			} catch (ApiException $e) {
				$this->logger->error('helloCash Transportfehler', array('message' => $e->getMessage(), 'path' => $path));
				throw $e;
			}

			$status = (int) $response['status'];
			if ($status >= 200 && $status < 300) {
				$this->logger->debug('helloCash API response', array('path' => $path, 'status' => $status));
				return (string) $response['body'];
			}

			$exception = $this->exception_from_response($status, (string) $response['body']);
			$retry     = $exception->is_retryable() && $attempt <= $this->max_retries;
			$this->logger->warning(
				'helloCash API error',
				array(
					'path'    => $path,
					'status'  => $status,
					'code'    => $exception->get_error_code(),
					'message' => $exception->getMessage(),
					'retry'   => $retry,
				)
			);

			if (! $retry) {
				throw $exception;
			}

			$retry_after = isset($response['headers']['retry-after']) ? (int) $response['headers']['retry-after'] : 0;
			$sleep       = $retry_after > 0 ? min($retry_after, 10) : min(2 ** $attempt, 8);
			if ($sleep > 0 && ! defined('HELLOCASH_WOO_SYNC_TESTING')) {
				sleep($sleep);
			}
		}
	}

	/**
	 * @param array<string, mixed> $response
	 * @return array<string, mixed>
	 */
	private function data(array $response): array {
		if (isset($response['data']) && is_array($response['data'])) {
			return $response['data'];
		}
		return $response;
	}

	private function exception_from_response(int $status, string $body): ApiException {
		$decoded = json_decode($body, true);
		$code    = 'http_' . $status;
		$message = 'helloCash API-Fehler (HTTP ' . $status . ').';
		$payload = is_array($decoded) ? $decoded : array();

		if (is_array($decoded) && isset($decoded['error']) && is_array($decoded['error'])) {
			$code    = isset($decoded['error']['code']) ? (string) $decoded['error']['code'] : $code;
			$message = isset($decoded['error']['message']) ? (string) $decoded['error']['message'] : $message;
		} elseif (is_array($decoded) && isset($decoded['error']) && is_string($decoded['error'])) {
			$message = $decoded['error'];
		} elseif (is_array($decoded) && isset($decoded['message']) && is_string($decoded['message'])) {
			$message = $decoded['message'];
		}

		return new ApiException(Logger::redact($message), $status, $code, Logger::redact_context($payload));
	}
}
