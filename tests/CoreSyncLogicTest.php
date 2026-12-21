<?php
/**
 * Kernlogik der Synchronisierung ohne WooCommerce-Laufzeit.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

use HelloCashWooSync\Admin\Settings;
use HelloCashWooSync\Domain\AddressSplitter;
use HelloCashWooSync\Domain\TaxMapper;
use HelloCashWooSync\Domain\VatHelper;
use PHPUnit\Framework\TestCase;

final class CoreSyncLogicTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['hellocash_test_options']   = array();
		$GLOBALS['hellocash_test_filters']   = array();
		$GLOBALS['hellocash_test_transients'] = array();
	}

	public function test_address_splitter_extracts_house_number(): void {
		$split = AddressSplitter::split('Hauptstraße 12a', 'Top 3');
		$this->assertSame('Hauptstraße, Top 3', $split['street']);
		$this->assertSame('12a', $split['house_number']);
	}

	public function test_tax_mapper_picks_closest_rate(): void {
		$rates = array(
			array('tax_rate' => 20),
			array('tax_rate' => 10),
			array('tax_rate' => 0),
		);
		$this->assertSame(20.0, TaxMapper::closest(19.0, $rates));
		$this->assertSame(10.0, TaxMapper::closest(10.0, $rates));
		$this->assertSame(20.0, TaxMapper::from_amounts(100.0, 20.0));
	}

	public function test_vat_helper_reverse_charge_and_country(): void {
		$this->assertTrue(VatHelper::looks_valid('ATU12345678'));
		$this->assertTrue(VatHelper::is_reverse_charge('AT', 'DE', 'DE123456789'));
		$this->assertFalse(VatHelper::is_reverse_charge('AT', 'AT', 'ATU12345678'));
		$this->assertSame('de', VatHelper::normalize_country('DEU'));
		$this->assertSame('at', VatHelper::normalize_country('US', 'at'));
	}

	public function test_settings_preserve_masked_tokens(): void {
		update_option(
			Settings::OPTION,
			array(
				'api_token'    => 'hc_live_token_1234',
				'github_token' => 'ghp_saved_token',
			)
		);

		$settings = new Settings();
		$clean    = $settings->sanitize(
			array(
				'api_token'    => Settings::mask_token('hc_live_token_1234'),
				'github_token' => '',
			)
		);

		$this->assertSame('hc_live_token_1234', $clean['api_token']);
		$this->assertSame('ghp_saved_token', $clean['github_token']);

		$updated = $settings->sanitize(
			array(
				'api_token'    => '',
				'github_token' => 'ghp_new_token',
			)
		);
		$this->assertSame('hc_live_token_1234', $updated['api_token']);
		$this->assertSame('ghp_new_token', $updated['github_token']);
	}
}
