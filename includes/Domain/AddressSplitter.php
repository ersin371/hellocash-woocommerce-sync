<?php
/**
 * Trennt Straße und Hausnummer.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Domain;

if (! defined('ABSPATH')) {
	exit;
}

final class AddressSplitter {

	/**
	 * @return array{street:string, house_number:string}
	 */
	public static function split(string $address_1, string $address_2 = ''): array {
		$line = trim($address_1);
		$street = $line;
		$house  = '';

		if (preg_match('/^(.*?)[\s,]+(\d+\s*[a-zA-Z]?(?:\s*[\/\-]\s*\d+\s*[a-zA-Z]?)?)$/u', $line, $matches)) {
			$street = trim($matches[1]);
			$house  = preg_replace('/\s+/', '', $matches[2]) ?? $matches[2];
		}

		$address_2 = trim($address_2);
		if ('' !== $address_2) {
			$street = trim($street . ', ' . $address_2);
		}

		return array(
			'street'       => self::clip($street, 100),
			'house_number' => self::clip($house, 20),
		);
	}

	private static function clip(string $value, int $max): string {
		if (function_exists('mb_substr')) {
			return mb_substr($value, 0, $max);
		}
		return substr($value, 0, $max);
	}
}
