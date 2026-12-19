<?php
/**
 * Mesh sprite elements decode and do not stop the rest of the sprite.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Nought\DolPress\Sprites\Decoder;
use PHPUnit\Framework\TestCase;

final class SpriteMeshTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubEscapeFunctions();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function mesh( bool $shiftable ): string {
		$bin = $shiftable
			? pack( 'CxxxVVVVV', Decoder::SPT_SHIFTABLE_MESH, 5, 5, 0, 3, 1 )
			: pack( 'CxxxVV', Decoder::SPT_MESH, 3, 1 );
		$bin .= pack( 'VVV', 0, 0, 0 ) . pack( 'VVV', 20, 0, 0 ) . pack( 'VVV', 0, 20, 0 );
		$bin .= pack( 'VVVV', 2, 0, 1, 2 );

		return $bin;
	}

	public function test_elements_after_a_mesh_still_draw(): void {
		$line = pack( 'CxxxVVVV', Decoder::SPT_LINE, 1, 2, 30, 40 );
		$svg  = ( new Decoder() )->to_svg( $this->mesh( false ) . $line . pack( 'C', Decoder::SPT_END ) );

		$this->assertStringContainsString( '<polyline points="0,0 20,0 0,20 0,0"', $svg );
		$this->assertStringContainsString( '<line x1="1" y1="2" x2="30" y2="40"', $svg );
		$this->assertStringNotContainsString( 'dolpress-sp-placeholder', $svg );
	}

	public function test_shiftable_mesh_applies_offset(): void {
		$svg = ( new Decoder() )->to_svg( $this->mesh( true ) . pack( 'C', Decoder::SPT_END ) );
		$this->assertStringContainsString( '<polyline points="5,5 25,5 5,25 5,5"', $svg );
	}

	public function test_truncated_mesh_stops_safely(): void {
		$svg = ( new Decoder() )->to_svg( pack( 'CxxxVV', Decoder::SPT_MESH, 1000, 1000 ) );
		$this->assertStringContainsString( '<svg', $svg );
	}
}
