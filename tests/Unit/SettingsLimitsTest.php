<?php
/**
 * Limit settings survive a form save that omits them.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Nought\DolPress\Support\SettingsRepository;
use Nought\DolPress\Support\SettingsSanitizer;
use PHPUnit\Framework\TestCase;

final class SettingsLimitsTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_omitted_limits_keep_stored_values(): void {
		Functions\when( 'get_option' )->justReturn(
			array_merge(
				SettingsSanitizer::defaults(),
				array(
					'max_source_bytes' => 204800,
					'max_render_ms'    => 3000,
				)
			)
		);

		$clean = ( new SettingsRepository() )->sanitise_from_request( array( 'max_loop_count' => 5 ) );

		$this->assertSame( 204800, $clean['max_source_bytes'] );
		$this->assertSame( 3000, $clean['max_render_ms'] );
		$this->assertSame( 5, $clean['max_loop_count'] );
	}

	public function test_submitted_limits_are_clamped(): void {
		Functions\when( 'get_option' )->justReturn( SettingsSanitizer::defaults() );

		$clean = ( new SettingsRepository() )->sanitise_from_request(
			array(
				'max_source_bytes'  => '99999999',
				'max_nesting_depth' => '0',
			)
		);

		$this->assertSame( SettingsSanitizer::LIMITS['max_source_bytes']['max'], $clean['max_source_bytes'] );
		$this->assertSame( SettingsSanitizer::LIMITS['max_nesting_depth']['min'], $clean['max_nesting_depth'] );
	}
}
