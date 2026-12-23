<?php
/**
 * Settings form: what it submits and how its fields are described.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Nought\DolPress\Admin\SettingsPage;
use Nought\DolPress\Support\SettingsRepository;
use Nought\DolPress\Support\SettingsSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
final class SettingsPageTest extends TestCase {
	/** @var array<string, array{callable, array<string, mixed>, string}> */
	private array $fields = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubEscapeFunctions();
		Functions\stubTranslationFunctions();
		Functions\when( 'get_option' )->justReturn( SettingsSanitizer::defaults() );
		Functions\when( 'register_setting' )->justReturn( null );
		Functions\when( 'add_settings_section' )->justReturn( null );
		Functions\when( 'number_format_i18n' )->alias( static fn( float $n ): string => number_format( $n ) );
		Functions\when( 'checked' )->alias( static fn( bool $on ): string => $on ? "checked='checked'" : '' );
		Functions\when( 'selected' )->alias( static fn( string $a, string $b ): string => $a === $b ? "selected='selected'" : '' );
		Functions\when( 'get_post_types' )->justReturn( array( (object) array( 'name' => 'post', 'label' => 'Posts' ) ) );
		Functions\when( 'add_settings_field' )->alias( function ( string $id, string $title, callable $callback, string $page, string $section, array $args ): void {
			$this->fields[ $id ] = array( $callback, $args, $section );
		} );
		( new SettingsPage( new SettingsRepository() ) )->register_settings();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function field( string $id ): string {
		ob_start();
		( $this->fields[ $id ][0] )( $this->fields[ $id ][1] );

		return (string) ob_get_clean();
	}

	/**
	 * What a browser submits when every box is unticked.
	 *
	 * @return array<string, mixed>
	 */
	private function submit_unticked( string $id ): array {
		preg_match_all( '/<input type="hidden" name="([^"]+)" value="([^"]*)"/', $this->field( $id ), $found, PREG_SET_ORDER );
		$query = implode( '&', array_map( static fn( array $m ): string => urlencode( $m[1] ) . '=' . urlencode( $m[2] ), $found ) );
		parse_str( $query, $data );

		return $data[ SettingsRepository::OPTION_KEY ] ?? array();
	}

	public function test_render_cache_can_be_switched_off(): void {
		$clean = SettingsSanitizer::sanitise( $this->submit_unticked( 'cache_enabled' ) );

		$this->assertFalse( $clean['cache_enabled'] );
	}

	public function test_every_post_type_can_be_switched_off(): void {
		$clean = SettingsSanitizer::sanitise( $this->submit_unticked( 'enabled_post_types' ) );

		$this->assertSame( array(), $clean['enabled_post_types'] );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function limits(): array {
		return array_map( static fn( string $key ): array => array( $key ), array_combine( array_keys( SettingsSanitizer::LIMITS ), array_keys( SettingsSanitizer::LIMITS ) ) );
	}

	#[DataProvider( 'limits' )]
	public function test_limits_state_their_range( string $key ): void {
		$html = $this->field( $key );

		$this->assertStringContainsString( number_format( SettingsSanitizer::LIMITS[ $key ]['max'] ), $html );
		$this->assertStringNotContainsString( 'small-text', $html ); // 65px wide: clips "102400".
	}

	public function test_every_described_field_points_to_its_description(): void {
		foreach ( array_keys( $this->fields ) as $id ) {
			$html = $this->field( $id );
			if ( ! str_contains( $html, 'class="description"' ) ) {
				continue;
			}
			$this->assertStringContainsString( 'aria-describedby="dolpress_' . $id . '_description"', $html, $id );
			$this->assertStringContainsString( 'id="dolpress_' . $id . '_description"', $html, $id );
		}
	}

	public function test_every_checkbox_has_a_visible_label(): void {
		foreach ( array_keys( $this->fields ) as $id ) {
			$html = $this->field( $id );
			if ( 'enabled_post_types' !== $id && str_contains( $html, 'type="checkbox"' ) ) {
				$this->assertMatchesRegularExpression( '#/>\s*\S[^<]+</label>#', $html, $id );
			}
		}
	}

	public function test_fields_are_grouped_into_sections(): void {
		$this->assertGreaterThan( 3, count( array_unique( array_column( $this->fields, 2 ) ) ) );
	}
}
