<?php
/**
 * Sprite element types decode and draw as TempleOS draws them.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Nought\DolPress\Rendering\Html;
use Nought\DolPress\Sprites\Decoder;
use PHPUnit\Framework\TestCase;

final class SpriteDecoderTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubEscapeFunctions();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function svg( string $bin ): string {
		$svg = ( new Decoder() )->to_svg( $bin . pack( 'C', Decoder::SPT_END ) );
		$this->assertOnlyAllowedMarkup( $svg );

		return $svg;
	}

	/**
	 * Every tag and attribute must survive the kses allowlist.
	 */
	private function assertOnlyAllowedMarkup( string $svg ): void {
		$allowed = Html::allowed_tags();
		preg_match_all( '/<([a-z]+)([^>]*)>/', $svg, $tags, PREG_SET_ORDER );
		foreach ( $tags as $tag ) {
			$this->assertArrayHasKey( $tag[1], $allowed, 'Tag not allowed: ' . $tag[1] );
			preg_match_all( '/([a-zA-Z-]+)="/', $tag[2], $attrs );
			foreach ( $attrs[1] as $attr ) {
				$this->assertArrayHasKey( strtolower( $attr ), $allowed[ $tag[1] ], 'Attribute not allowed: ' . $tag[1] . ' ' . $attr );
			}
		}
	}

	/**
	 * @return list<list<float>>
	 */
	private function points_of( string $tag, string $svg ): array {
		$this->assertSame( 1, preg_match( '/<' . $tag . ' points="([^"]+)"/', $svg, $m ), $svg );

		return array_map( static fn( string $p ): array => array_map( 'floatval', explode( ',', $p ) ), explode( ' ', $m[1] ) );
	}

	public function test_polygon_is_a_regular_polygon(): void {
		$svg = $this->svg( pack( 'CxxxVVVVxxxxeV', Decoder::SPT_POLYGON, 50, 50, 10, 10, 0.0, 4 ) );
		$this->assertStringNotContainsString( '<circle', $svg );
		$this->assertSame( array( array( 60.0, 50.0 ), array( 50.0, 40.0 ), array( 40.0, 50.0 ), array( 50.0, 60.0 ) ), $this->points_of( 'polygon', $svg ) );
	}

	public function test_polygon_angle_rotates_vertices(): void {
		$svg = $this->svg( pack( 'CxxxVVVVxxxxeV', Decoder::SPT_POLYGON, 0, 0, 10, 10, M_PI / 2, 4 ) );
		$pts = $this->points_of( 'polygon', $svg );
		$this->assertEqualsWithDelta( 0.0, $pts[0][0], 0.01 );
		$this->assertEqualsWithDelta( -10.0, $pts[0][1], 0.01 );
	}

	public function test_rotated_rect_keeps_its_rotation(): void {
		$svg = $this->svg( pack( 'CxxxVVVVxxxxe', Decoder::SPT_ROTATED_RECT, 10, 10, 30, 20, M_PI / 2 ) );
		$pts = $this->points_of( 'polygon', $svg );
		// Width 20 along x rotated by RotZ(-90deg) runs up the screen.
		$this->assertSame( array( 10.0, 10.0 ), $pts[0] );
		$this->assertEqualsWithDelta( 10.0, $pts[1][0], 0.01 );
		$this->assertEqualsWithDelta( -10.0, $pts[1][1], 0.01 );
		$this->assertEqualsWithDelta( 20.0, $pts[2][0], 0.01 );
		$this->assertEqualsWithDelta( -10.0, $pts[2][1], 0.01 );
	}

	private function spline( int $type, array $pts ): string {
		$bin = pack( 'CxxxV', $type, count( $pts ) );
		foreach ( $pts as $p ) {
			$bin .= pack( 'VVV', $p[0], $p[1], 0 );
		}

		return $bin;
	}

	public function test_open_bspline_is_a_curve_through_its_end_points(): void {
		foreach ( array( Decoder::SPT_BSPLINE2, Decoder::SPT_BSPLINE3 ) as $type ) {
			$svg = $this->svg( $this->spline( $type, array( array( 0, 0 ), array( 40, 40 ), array( 80, 0 ) ) ) );
			$pts = $this->points_of( 'polyline', $svg );
			$this->assertSame( array( 0.0, 0.0 ), $pts[0] );
			$this->assertSame( array( 80.0, 0.0 ), $pts[ count( $pts ) - 1 ] );
			$this->assertGreaterThan( 3, count( $pts ), 'Sampled, not straight segments.' );
			$this->assertStringContainsString( 'fill="none"', $svg );
			foreach ( $pts as $p ) {
				$this->assertLessThan( 40.0, $p[1], 'A B-spline stays inside its control hull, below the control point.' );
			}
		}
	}

	public function test_closed_bspline_is_a_closed_outline(): void {
		foreach ( array( Decoder::SPT_BSPLINE2_CLOSED, Decoder::SPT_BSPLINE3_CLOSED ) as $type ) {
			$svg = $this->svg( $this->spline( $type, array( array( 0, 0 ), array( 40, 0 ), array( 40, 40 ), array( 0, 40 ) ) ) );
			$pts = $this->points_of( 'polygon', $svg );
			$this->assertGreaterThan( 8, count( $pts ) );
			$this->assertStringContainsString( 'fill="none"', $svg );
			$this->assertStringNotContainsString( '<polyline', $svg );
		}
	}

	public function test_bspline_needs_three_points(): void {
		$svg = $this->svg( $this->spline( Decoder::SPT_BSPLINE3, array( array( 0, 0 ), array( 9, 9 ) ) ) );
		$this->assertStringNotContainsString( 'points=', $svg );
	}

	public function test_text_box_draws_box_around_text(): void {
		$svg = $this->svg( pack( 'CxxxVV', Decoder::SPT_TEXT_BOX, 10, 20 ) . "Hi\0" );
		$this->assertStringContainsString( '<text x="10" y="28" fill="#AAAAAA" font-size="8">Hi</text>', $svg );
		// Two 8 px characters plus a 2 px border on each side.
		$this->assertStringContainsString( '<rect x="8" y="18" width="20" height="12" fill="none"', $svg );
	}

	public function test_text_diamond_draws_diamond_around_text(): void {
		$svg = $this->svg( pack( 'CxxxVV', Decoder::SPT_TEXT_DIAMOND, 50, 50 ) . "Hello\0" );
		$this->assertStringContainsString( '>Hello</text>', $svg );
		$pts = $this->points_of( 'polygon', $svg );
		$this->assertCount( 4, $pts );
		$this->assertSame( 50.0, $pts[0][0] );
		$this->assertLessThan( 50.0, $pts[0][1] );
		$this->assertGreaterThan( 50.0 + 20, $pts[1][0], 'Diamond is wider than half the text.' );
		$this->assertSame( 50.0, $pts[1][1] );
	}

	public function test_plain_text_has_no_frame(): void {
		$svg = $this->svg( pack( 'CxxxVV', Decoder::SPT_TEXT, 0, 0 ) . "A\0" );
		$this->assertStringNotContainsString( '<rect', $svg );
		$this->assertStringNotContainsString( '<polygon', $svg );
	}

	public function test_planar_symmetry_mirrors_later_elements_and_is_not_drawn(): void {
		$axis = pack( 'CxxxVVVV', Decoder::SPT_PLANAR_SYMMETRY, 0, 0, 0, 10 );
		$line = pack( 'CxxxVVVV', Decoder::SPT_LINE, 5, 1, 9, 2 );
		$svg  = $this->svg( $line . $axis . $line );

		$this->assertSame( 3, substr_count( $svg, '<line x1="5" y1="1" x2="9" y2="2"' ), 'Before, plus original and mirror after.' );
		$this->assertStringContainsString( '<g transform="matrix(-1 0 0 1 0 0)"><line x1="5"', $svg );
		$this->assertStringNotContainsString( 'x2="0" y2="10"', $svg, 'The axis itself is not drawn.' );
		// Mirrored line reaches x = -9, so the viewBox must include it.
		$this->assertMatchesRegularExpression( '/viewBox="-1[3-9] /', $svg );
	}

	public function test_planar_symmetry_with_one_point_turns_mirroring_off(): void {
		$on   = pack( 'CxxxVVVV', Decoder::SPT_PLANAR_SYMMETRY, 0, 0, 0, 10 );
		$off  = pack( 'CxxxVVVV', Decoder::SPT_PLANAR_SYMMETRY, 3, 3, 3, 3 );
		$line = pack( 'CxxxVVVV', Decoder::SPT_LINE, 5, 1, 9, 2 );
		$svg  = $this->svg( $on . $off . $line );
		$this->assertStringNotContainsString( '<g transform', $svg );
	}

	public function test_text_ignores_symmetry_as_natively(): void {
		$axis = pack( 'CxxxVVVV', Decoder::SPT_PLANAR_SYMMETRY, 0, 0, 0, 10 );
		$svg  = $this->svg( $axis . pack( 'CxxxVV', Decoder::SPT_TEXT, 4, 4 ) . "A\0" );
		$this->assertSame( 1, substr_count( $svg, '<text' ) );
		$this->assertStringNotContainsString( '<g transform', $svg );
	}

	public function test_bitmap_draws_pixels_with_runs_and_transparency(): void {
		// 3x2 bitmap, rows padded to 8 bytes.
		$rows = "\x04\x04\xFF" . str_repeat( "\0", 5 ) . "\x0E\xFF\x01" . str_repeat( "\0", 5 );
		$svg  = $this->svg( pack( 'CxxxVVVV', Decoder::SPT_BITMAP, 10, 20, 3, 2 ) . $rows . pack( 'CxxxVVVV', Decoder::SPT_LINE, 0, 0, 1, 1 ) );

		$this->assertStringNotContainsString( 'dolpress-sp-placeholder', $svg );
		$this->assertStringContainsString( '<rect x="10" y="20" width="2" height="1" fill="#AA0000" />', $svg );
		$this->assertStringContainsString( '<rect x="10" y="21" width="1" height="1" fill="#FFFF55" />', $svg );
		$this->assertStringContainsString( '<rect x="12" y="21" width="1" height="1" fill="#0000AA" />', $svg );
		$this->assertSame( 3, substr_count( $svg, 'height="1"' ), 'Transparent pixels are skipped.' );
		$this->assertStringContainsString( '<line x1="0" y1="0" x2="1" y2="1"', $svg, 'Element after the bitmap still decodes.' );
	}

	public function test_huge_bitmap_falls_back_to_placeholder(): void {
		// 128x128 checkerboard: 16384 single-pixel runs, over the rect budget.
		$body = '';
		for ( $y = 0; $y < 128; $y++ ) {
			for ( $x = 0; $x < 128; $x++ ) {
				$body .= chr( ( $x + $y ) % 2 ? 1 : 2 );
			}
		}
		$svg = $this->svg( pack( 'CxxxVVVV', Decoder::SPT_BITMAP, 0, 0, 128, 128 ) . $body );
		$this->assertStringContainsString( 'dolpress-sp-placeholder', $svg );
		$this->assertLessThan( 4096, substr_count( $svg, '<rect' ) );
	}

	public function test_truncated_bitmap_stops_safely(): void {
		$svg = $this->svg( pack( 'CxxxVVVV', Decoder::SPT_BITMAP, 0, 0, 1000, 1000 ) . 'abc' );
		$this->assertStringContainsString( '<svg', $svg );
	}

	public function test_flood_fill_draws_nothing(): void {
		$svg = $this->svg( pack( 'CxxxVV', Decoder::SPT_FLOOD_FILL, 5, 5 ) . pack( 'CxxxVV', Decoder::SPT_FLOOD_FILL_NOT, 5, 5 ) . pack( 'CxxxVVVV', Decoder::SPT_LINE, 0, 0, 3, 3 ) );
		$this->assertStringNotContainsString( 'dolpress-sp-placeholder', $svg );
		$this->assertStringNotContainsString( '<rect', $svg );
		$this->assertStringContainsString( '<line', $svg );
	}

	public function test_dither_color_uses_first_colour(): void {
		$svg = $this->svg( pack( 'CxCC', Decoder::SPT_DITHER_COLOR, 12, 1 ) . pack( 'CxxxVVVV', Decoder::SPT_LINE, 0, 0, 3, 3 ) );
		$this->assertStringContainsString( 'stroke="#FF5555"', $svg );
	}

	public function test_transform_elements_are_skipped(): void {
		$svg = $this->svg( pack( 'C', Decoder::SPT_TRANSFORM_ON ) . pack( 'CxxxVVVV', Decoder::SPT_LINE, 0, 0, 3, 3 ) . pack( 'C', Decoder::SPT_TRANSFORM_OFF ) . pack( 'CxxxVVVV', Decoder::SPT_LINE, 4, 4, 7, 7 ) );
		$this->assertSame( 2, substr_count( $svg, '<line' ) );
	}

	public function test_polypt_follows_packed_directions(): void {
		// Directions 4 (right), 4 (right), 6 (down): 3 bits each, LSB first.
		$bits = 4 | ( 4 << 3 ) | ( 6 << 6 );
		$bin  = pack( 'CxxxVVV', Decoder::SPT_POLYPT, 3, 10, 10 ) . pack( 'v', $bits );
		$svg  = $this->svg( $bin . pack( 'CxxxVVVV', Decoder::SPT_LINE, 0, 0, 1, 1 ) );
		$this->assertStringContainsString( 'points="10,10 11,10 12,10 12,11"', $svg );
		$this->assertStringContainsString( '<line x1="0" y1="0"', $svg );
	}

	public function test_sprites_have_no_shared_ids_or_unused_defs(): void {
		$plain = $this->svg( pack( 'CxxxVVVV', Decoder::SPT_LINE, 0, 0, 3, 3 ) );
		$arrow = $this->svg( pack( 'CxxxVVVV', Decoder::SPT_ARROW, 0, 0, 30, 0 ) );
		foreach ( array( $plain, $arrow ) as $svg ) {
			$this->assertStringNotContainsString( 'id=', $svg );
			$this->assertStringNotContainsString( '<defs', $svg );
		}
	}

	public function test_arrowhead_uses_line_colour(): void {
		$svg = $this->svg( pack( 'CC', Decoder::SPT_COLOR, 2 ) . pack( 'CxxxVVVV', Decoder::SPT_ARROW, 0, 0, 30, 0 ) );
		$this->assertStringNotContainsString( 'currentColor', $svg );
		$this->assertStringContainsString( '<polyline points="27,-3 30,0 27,3" fill="none" stroke="#00AA00"', $svg );
	}

	public function test_json_ops_for_new_types(): void {
		$svg = ( new Decoder() )->to_svg( '{"ops":[{"t":"polygon","x":0,"y":0,"w":5,"h":5,"sides":3},{"t":"bspline","order":3,"pts":[[0,0],[5,5],[10,0]]},{"t":"symmetry","x1":0,"y1":0,"x2":1,"y2":0},{"t":"pt","x":2,"y":2}]}' );
		$this->assertOnlyAllowedMarkup( $svg );
		$this->assertStringContainsString( '<polygon', $svg );
		$this->assertStringContainsString( '<polyline', $svg );
		$this->assertStringContainsString( 'matrix(1 0 0 -1 0 0)', $svg );
	}

	public function test_hostile_counts_stay_bounded(): void {
		$bin = '';
		for ( $n = 0; $n < 600; $n++ ) {
			$bin .= pack( 'CxxxVVV', Decoder::SPT_POLYPT, 0x7FFFFFFF, 0, 0 );
		}
		$this->svg( $bin );
		$bin = '';
		for ( $n = 0; $n < 600; $n++ ) {
			$bin .= $this->spline( Decoder::SPT_BSPLINE3, array_map( static fn( int $k ): array => array( $k * 10, ( $k % 2 ) * 100 ), range( 0, 255 ) ) );
		}
		$svg = $this->svg( $bin );
		$this->assertLessThan( 1024 * 1024, strlen( $svg ) );
	}
}
