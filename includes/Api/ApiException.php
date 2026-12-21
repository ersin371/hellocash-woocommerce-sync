<?php
/**
 * API-Fehler der helloCash-Schnittstelle.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Api;

if (! defined('ABSPATH')) {
	exit;
}

final class ApiException extends \RuntimeException {

	private string $error_code;

	/** @var array<string, mixed> */
	private array $payload;

	/**
	 * @param array<string, mixed> $payload
	 */
	public function __construct(string $message, int $status = 0, string $error_code = 'api_error', array $payload = array()) {
		parent::__construct($message, $status);
		$this->error_code = $error_code;
		$this->payload    = $payload;
	}

	public function get_error_code(): string {
		return $this->error_code;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function get_payload(): array {
		return $this->payload;
	}

	public function is_retryable(): bool {
		return in_array($this->getCode(), array(429, 503), true);
	}
}
