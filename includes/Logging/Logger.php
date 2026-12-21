<?php
/**
 * Strukturiertes Logging mit Token-Schwärzung.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Logging;

if (! defined('ABSPATH')) {
	exit;
}

final class Logger {

	public const SOURCE = 'hellocash-woocommerce-sync';

	/** @var callable|null */
	private $sink;

	public function __construct(?callable $sink = null) {
		$this->sink = $sink;
	}

	/**
	 * @param array<string, mixed> $context
	 */
	public function debug(string $message, array $context = array()): void {
		$this->log('debug', $message, $context);
	}

	/**
	 * @param array<string, mixed> $context
	 */
	public function info(string $message, array $context = array()): void {
		$this->log('info', $message, $context);
	}

	/**
	 * @param array<string, mixed> $context
	 */
	public function warning(string $message, array $context = array()): void {
		$this->log('warning', $message, $context);
	}

	/**
	 * @param array<string, mixed> $context
	 */
	public function error(string $message, array $context = array()): void {
		$this->log('error', $message, $context);
	}

	/**
	 * @param array<string, mixed> $context
	 */
	public function log(string $level, string $message, array $context = array()): void {
		$message = self::redact($message);
		$context = self::redact_context($context);
		$line    = sprintf(
			'[%s] %s: %s %s',
			gmdate('c'),
			strtoupper($level),
			$message,
			$context ? wp_json_encode($context, JSON_UNESCAPED_UNICODE) : ''
		);
		$line = self::redact($line);

		if (is_callable($this->sink)) {
			call_user_func($this->sink, $level, $message, $context, $line);
			return;
		}

		if (function_exists('wc_get_logger')) {
			wc_get_logger()->log($level, trim($message . ' ' . ($context ? wp_json_encode($context, JSON_UNESCAPED_UNICODE) : '')), array('source' => self::SOURCE));
		}

		$this->write_file($line);
	}

	public static function redact(string $value): string {
		$value = preg_replace('/Bearer\s+[A-Za-z0-9\-._~+\/=]+/i', 'Bearer [REDACTED]', $value) ?? $value;
		$value = preg_replace('/("?(?:api[_-]?token|access[_-]?token|authorization)"?\s*[:=]\s*"?)([^"\s,}]+)/i', '$1[REDACTED]', $value) ?? $value;
		$value = preg_replace('/eyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}/', '[REDACTED_JWT]', $value) ?? $value;
		return $value;
	}

	/**
	 * @param array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	public static function redact_context(array $context): array {
		$redacted = array();
		foreach ($context as $key => $value) {
			$key_string = (string) $key;
			if (preg_match('/token|authorization|password|secret|bearer/i', $key_string)) {
				$redacted[ $key ] = '[REDACTED]';
				continue;
			}
			if (is_array($value)) {
				$redacted[ $key ] = self::redact_context($value);
				continue;
			}
			if (is_string($value)) {
				$redacted[ $key ] = self::redact($value);
				continue;
			}
			$redacted[ $key ] = $value;
		}
		return $redacted;
	}

	public function log_path(): string {
		$upload = wp_upload_dir();
		$dir    = trailingslashit($upload['basedir']) . 'hellocash-woocommerce-sync';
		if (! is_dir($dir)) {
			wp_mkdir_p($dir);
		}
		$htaccess = $dir . '/.htaccess';
		if (! file_exists($htaccess)) {
			file_put_contents($htaccess, "Deny from all\n");
		}
		$index = $dir . '/index.php';
		if (! file_exists($index)) {
			file_put_contents($index, "<?php\n// Silence is golden.\n");
		}
		return $dir . '/debug.log';
	}

	public function read_tail(int $lines = 200): string {
		$path = $this->log_path();
		if (! file_exists($path)) {
			return '';
		}
		$content = (string) file_get_contents($path);
		$parts   = preg_split("/\r\n|\n|\r/", $content) ?: array();
		$tail    = array_slice($parts, -1 * max(1, $lines));
		return self::redact(implode("\n", $tail));
	}

	private function write_file(string $line): void {
		if (! function_exists('wp_upload_dir')) {
			return;
		}
		$path = $this->log_path();
		file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX);
	}
}
