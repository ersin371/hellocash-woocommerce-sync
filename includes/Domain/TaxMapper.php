<?php
/**
 * Ordnet WooCommerce-Steuersätze den helloCash-Steuersätzen zu.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Domain;

if (! defined('ABSPATH')) {
	exit;
}

final class TaxMapper {

	/**
	 * @param array<int, array<string, mixed>> $hello_cash_rates
	 */
	public static function closest(float $rate, array $hello_cash_rates, float $fallback = 20.0): float {
		$rate = round($rate, 2);
		$best = null;
		$best_delta = null;

		foreach ($hello_cash_rates as $row) {
			if (! isset($row['tax_rate'])) {
				continue;
			}
			$candidate = round((float) $row['tax_rate'], 2);
			$delta     = abs($candidate - $rate);
			if (null === $best_delta || $delta < $best_delta) {
				$best_delta = $delta;
				$best       = $candidate;
			}
			if ($delta < 0.001) {
				return $candidate;
			}
		}

		if (null !== $best && null !== $best_delta && $best_delta <= 0.6) {
			return $best;
		}

		return $fallback;
	}

	public static function from_amounts(float $net, float $tax): float {
		if (abs($net) < 0.00001) {
			return 0.0;
		}
		return round(($tax / $net) * 100, 2);
	}

	/**
	 * Ordnet einen helloCash-Steuersatz der WooCommerce-Steuerklasse zu.
	 * 20 % = Standard, 10 %/13 % = ermäßigt, 0 % = Nullsatz.
	 */
	public static function woo_tax_class(float $rate): string {
		$rate    = round($rate, 2);
		$matched = self::class_for_rate($rate);
		if (null !== $matched) {
			return $matched;
		}
		if ($rate <= 0.001) {
			return self::available_class('zero-rate');
		}
		if (abs($rate - 10.0) < 0.05 || abs($rate - 13.0) < 0.05) {
			$reduced = self::available_class('reduced-rate');
			return '' !== $reduced ? $reduced : self::available_class('ermaessigt');
		}
		return '';
	}

	/**
	 * Sucht die WooCommerce-Steuerklasse, deren Satz zum helloCash-Satz passt.
	 */
	private static function class_for_rate(float $rate): ?string {
		if (! class_exists('\WC_Tax') || ! method_exists('\WC_Tax', 'get_tax_class_slugs') || ! method_exists('\WC_Tax', 'get_rates_for_tax_class')) {
			return null;
		}

		$classes = array_merge(array(''), \WC_Tax::get_tax_class_slugs());
		foreach ($classes as $class) {
			$rates = \WC_Tax::get_rates_for_tax_class($class);
			if (! is_array($rates) && ! $rates instanceof \Traversable) {
				continue;
			}
			foreach ($rates as $row) {
				$tax_rate = is_object($row) ? (float) ($row->tax_rate ?? 0) : (float) ($row['tax_rate'] ?? 0);
				if (abs(round($tax_rate, 2) - $rate) < 0.05) {
					return (string) $class;
				}
			}
		}

		return null;
	}

	private static function available_class(string $slug): string {
		if (! class_exists('\WC_Tax') || ! method_exists('\WC_Tax', 'get_tax_class_slugs')) {
			return $slug;
		}
		$classes = \WC_Tax::get_tax_class_slugs();
		if (in_array($slug, $classes, true)) {
			return $slug;
		}
		return '';
	}
}
