<?php
/**
 * TempleOS CSprite stream to SVG. JSON ops are also accepted.
 *
 * Drawing follows ::/Adam/Gr/GrSpritePlot.HC (Sprite3) as closely as SVG
 * and the kses allowlist in Rendering\Html allow.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Sprites;

use Nought\DolPress\Rendering\Html;

final class Decoder {
	public const SPT_END             = 0;
	public const SPT_COLOR           = 1;
	public const SPT_DITHER_COLOR    = 2;
	public const SPT_THICK           = 3;
	public const SPT_PLANAR_SYMMETRY = 4;
	public const SPT_TRANSFORM_ON    = 5;
	public const SPT_TRANSFORM_OFF   = 6;
	public const SPT_SHIFT           = 7;
	public const SPT_PT              = 8;
	public const SPT_POLYPT          = 9;
	public const SPT_LINE            = 10;
	public const SPT_POLYLINE        = 11;
	public const SPT_RECT            = 12;
	public const SPT_ROTATED_RECT    = 13;
	public const SPT_CIRCLE          = 14;
	public const SPT_ELLIPSE         = 15;
	public const SPT_POLYGON         = 16;
	public const SPT_BSPLINE2        = 17;
	public const SPT_BSPLINE2_CLOSED = 18;
	public const SPT_BSPLINE3        = 19;
	public const SPT_BSPLINE3_CLOSED = 20;
	public const SPT_FLOOD_FILL      = 21;
	public const SPT_FLOOD_FILL_NOT  = 22;
	public const SPT_BITMAP          = 23;
	public const SPT_MESH            = 24;
	public const SPT_SHIFTABLE_MESH  = 25;
	public const SPT_ARROW           = 26;
	public const SPT_TEXT            = 27;
	public const SPT_TEXT_BOX        = 28;
	public const SPT_TEXT_DIAMOND    = 29;

	/** Rects one SVG may spend on bitmap pixels before bitmaps fall back to a placeholder. */
	public const MAX_BITMAP_RECTS = 4096;

	/** Points one SVG may emit (spline samples, polypt steps, ...) before drawing stops. */
	public const MAX_POINTS = 65536;

	/** Samples per Bezier segment of a B-spline. */
	private const SPLINE_STEPS = 8;

	/** Native font cell (FONT_WIDTH x FONT_HEIGHT). */
	private const FONT = 8;

	/** Native TRANSPARENT colour in bitmap bodies. */
	private const TRANSPARENT = 0xFF;

	/** Native gr_x_offsets / gr_y_offsets (::/Adam/Gr/GrMath.HC) for SPT_POLYPT. */
	private const DIR_X = array( -1, 0, 1, -1, 1, -1, 0, 1 );
	private const DIR_Y = array( -1, -1, -1, 0, 0, 1, 1, 1 );

	private const PALETTE = array(
		'#000000',
		'#0000AA',
		'#00AA00',
		'#00AAAA',
		'#AA0000',
		'#AA00AA',
		'#AA5500',
		'#AAAAAA',
		'#555555',
		'#5555FF',
		'#55FF55',
		'#55FFFF',
		'#FF5555',
		'#FF55FF',
		'#FFFF55',
		'#FFFFFF',
	);

	/** @var array{0: int, 1: int, 2: int, 3: int} min x, min y, max x, max y. */
	private array $bounds = array( 0, 0, 16, 16 );

	/** @var array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}|null Mirror applied to the element being drawn. */
	private ?array $active_mirror = null;

	private int $points_left = self::MAX_POINTS;

	private int $rects_left = self::MAX_BITMAP_RECTS;

	public function to_svg( string $data ): string {
		$trim = ltrim( $data );
		$ops  = str_starts_with( $trim, '{' ) || str_starts_with( $trim, '[' )
			? $this->ops_from_json( $trim )
			: $this->ops_from_binary( $this->binary( $data ) );

		if ( array() === $ops ) {
			return '<svg class="dolpress-sp" viewBox="0 0 16 16" width="16" height="16" role="img" aria-label="Sprite"></svg>';
		}

		$this->bounds        = array( 0, 0, 16, 16 );
		$this->active_mirror = null;
		$this->points_left   = self::MAX_POINTS;
		$this->rects_left    = self::MAX_BITMAP_RECTS;

		$parts  = array();
		$color  = self::PALETTE[7];
		$thick  = 1;
		$shiftx = 0;
		$shifty = 0;
		$mirror = null;

		foreach ( $ops as $op ) {
			$type = (string) ( $op['t'] ?? '' );
			if ( 'color' === $type ) {
				$idx   = max( 0, min( 15, (int) ( $op['c'] ?? 7 ) ) );
				$color = self::PALETTE[ $idx ];
				continue;
			}
			if ( 'thick' === $type ) {
				$thick = max( 1, min( 16, (int) ( $op['n'] ?? 1 ) ) );
				continue;
			}
			if ( 'shift' === $type ) {
				$shiftx += (int) ( $op['x'] ?? 0 );
				$shifty += (int) ( $op['y'] ?? 0 );
				continue;
			}
			if ( 'symmetry' === $type ) {
				// SPT_PLANAR_SYMMETRY draws nothing: it sets (or, when its two
				// points coincide, clears) the mirror line for what follows.
				$mirror = $this->reflection(
					(int) ( $op['x1'] ?? 0 ) + $shiftx,
					(int) ( $op['y1'] ?? 0 ) + $shifty,
					(int) ( $op['x2'] ?? 0 ) + $shiftx,
					(int) ( $op['y2'] ?? 0 ) + $shifty
				);
				continue;
			}

			// Native text helpers ignore DCF_SYMMETRY ("DCF_SYMMETRY is silly").
			$is_text             = str_starts_with( $type, 'text' );
			$this->active_mirror = $is_text ? null : $mirror;

			$svg = $this->shape( $type, $op, $color, $thick, $shiftx, $shifty );
			if ( '' !== $svg ) {
				$parts[] = $svg;
				if ( null !== $this->active_mirror ) {
					$parts[] = sprintf( '<g transform="matrix(%s)">%s</g>', implode( ' ', array_map( array( $this, 'num' ), $this->active_mirror ) ), $svg );
				}
			}
			if ( $this->points_left <= 0 ) {
				break; // Output budget spent: stop rather than grow without bound.
			}
		}
		$this->active_mirror = null;

		$pad  = 4;
		$minx = $this->bounds[0] - $pad;
		$miny = $this->bounds[1] - $pad;
		$w    = max( 16, $this->bounds[2] - $minx + $pad );
		$h    = max( 16, $this->bounds[3] - $miny + $pad );

		return sprintf(
			'<svg class="dolpress-sp" viewBox="%d %d %d %d" width="%d" height="%d" role="img" aria-label="Sprite">%s</svg>',
			$minx,
			$miny,
			$w,
			$h,
			min( 640, $w ),
			min( 640, $h ),
			implode( '', $parts )
		);
	}

	/**
	 * SVG for one drawing element, or '' when it draws nothing. Grows the
	 * viewBox and spends the output budgets as it goes.
	 *
	 * @phpstan-impure
	 *
	 * @param array<string, mixed> $op Element.
	 */
	private function shape( string $type, array $op, string $color, int $thick, int $shiftx, int $shifty ): string {
		$x1 = (int) ( $op['x1'] ?? $op['x'] ?? 0 ) + $shiftx;
		$y1 = (int) ( $op['y1'] ?? $op['y'] ?? 0 ) + $shifty;
		$x2 = (int) ( $op['x2'] ?? $x1 - $shiftx ) + $shiftx;
		$y2 = (int) ( $op['y2'] ?? $y1 - $shifty ) + $shifty;

		switch ( $type ) {
			case 'pt':
				$this->track( $x1, $y1 );
				return sprintf( '<circle cx="%d" cy="%d" r="%d" fill="%s" />', $x1, $y1, $thick, $color );

			case 'line':
				$this->track( $x1, $y1 );
				$this->track( $x2, $y2 );
				return sprintf( '<line x1="%d" y1="%d" x2="%d" y2="%d" stroke="%s" stroke-width="%d" />', $x1, $y1, $x2, $y2, $color, $thick );

			case 'rect':
				// GrRect3 is GrFillPoly3: native rects are filled.
				$this->track( $x1, $y1 );
				$this->track( $x2, $y2 );
				return sprintf(
					'<rect x="%d" y="%d" width="%d" height="%d" fill="%s" stroke="%s" stroke-width="%d" />',
					min( $x1, $x2 ),
					min( $y1, $y2 ),
					abs( $x2 - $x1 ),
					abs( $y2 - $y1 ),
					$color,
					$color,
					$thick
				);

			case 'rotated-rect':
				// Sprite3: GrRect3(0, 0, w, h) under RotZ(-angle) translated to (x1, y1).
				$w   = $x2 - $x1;
				$h   = $y2 - $y1;
				$a   = $this->angle( $op['a'] ?? 0 );
				$pts = array();
				foreach ( array( array( 0, 0 ), array( $w, 0 ), array( $w, $h ), array( 0, $h ) ) as $corner ) {
					$pts[] = $this->rotate( $x1, $y1, $corner[0], $corner[1], $a );
				}
				return $this->poly( 'polygon', $pts, $color, $color, $thick );

			case 'circle':
				$r = max( 1, (int) ( $op['r'] ?? 1 ) );
				$this->track( $x1 - $r, $y1 - $r );
				$this->track( $x1 + $r, $y1 + $r );
				return sprintf( '<circle cx="%d" cy="%d" r="%d" fill="none" stroke="%s" stroke-width="%d" />', $x1, $y1, $r, $color, $thick );

			case 'ellipse':
				$w = max( 1, (int) ( $op['w'] ?? 1 ) );
				$h = max( 1, (int) ( $op['h'] ?? 1 ) );
				$this->track( $x1 - $w, $y1 - $h );
				$this->track( $x1 + $w, $y1 + $h );
				return sprintf( '<ellipse cx="%d" cy="%d" rx="%d" ry="%d" fill="none" stroke="%s" stroke-width="%d" />', $x1, $y1, $w, $h, $color, $thick );

			case 'polygon':
				return $this->polygon( $x1, $y1, (int) ( $op['w'] ?? 0 ), (int) ( $op['h'] ?? 0 ), (int) ( $op['sides'] ?? 0 ), $this->angle( $op['a'] ?? 0 ), $color, $thick );

			case 'arrow':
				return $this->arrow( $x1, $y1, $x2, $y2, $color, $thick );

			case 'polyline':
			case 'spline':
			case 'polypt':
				$pts = $this->points( $op['pts'] ?? array(), $shiftx, $shifty );
				if ( array() === $pts ) {
					return '';
				}
				if ( 'polypt' === $type && 1 === count( $pts ) ) {
					return sprintf( '<circle cx="%d" cy="%d" r="%d" fill="%s" />', $pts[0][0], $pts[0][1], $thick, $color );
				}
				// Closed polylines only come from mesh triangles, which are filled.
				return $this->poly( 'polyline', $pts, ! empty( $op['closed'] ) ? $color : 'none', $color, $thick );

			case 'bspline':
				$pts = $this->bspline( $this->points( $op['pts'] ?? array(), $shiftx, $shifty, false ), 2 === (int) ( $op['order'] ?? 3 ) ? 2 : 3, ! empty( $op['closed'] ) );
				if ( array() === $pts ) {
					return '';
				}
				// Gr2BSpline3 / Gr3BSpline3 only plot the curve: closed splines are outlines.
				return $this->poly( ! empty( $op['closed'] ) ? 'polygon' : 'polyline', $pts, 'none', $color, $thick );

			case 'text':
			case 'text-box':
			case 'text-diamond':
				return $this->text( $type, $x1, $y1, (string) ( $op['s'] ?? '' ), $color, $thick );

			case 'bitmap':
				return $this->bitmap( $x1, $y1, $op, $color );

			case 'mesh':
				return $this->placeholder( $x1, $y1, $op, $color );

			case 'flood':
				// GrFloodFill3 fills the raster region under a point. SVG has no
				// raster to fill and recovering the enclosed region from vector
				// shapes is not cheap or faithful, so flood fills draw nothing
				// (an old placeholder box here only obscured the drawing).
				return '';
		}

		return '';
	}

	/**
	 * Regular polygon as RegPoly (::/Adam/Gr/GrMath.HC) traces it.
	 */
	private function polygon( int $cx, int $cy, int $xr, int $yr, int $sides, float $a, string $color, int $thick ): string {
		if ( $sides <= 0 || $xr <= 0 || $yr <= 0 ) {
			return ''; // RegPoly plots nothing for these.
		}
		$sides = min( 360, $sides );
		$step  = 2 * M_PI / $sides;
		$pts   = array();
		for ( $k = 0; $k < $sides; $k++ ) {
			$pts[] = $this->rotate( $cx, $cy, $xr * cos( $k * $step ), -$yr * sin( $k * $step ), $a );
		}

		return $this->poly( 'polygon', $pts, 'none', $color, $thick );
	}

	/**
	 * GrArrow3: the shaft plus two barbs in the line's own colour. Drawn as
	 * plain shapes rather than a marker, so no ids are needed and the head
	 * always matches the line colour.
	 */
	private function arrow( int $x1, int $y1, int $x2, int $y2, string $color, int $thick ): string {
		$this->track( $x1, $y1 );
		$this->track( $x2, $y2 );
		$svg = sprintf( '<line x1="%d" y1="%d" x2="%d" y2="%d" stroke="%s" stroke-width="%d" />', $x1, $y1, $x2, $y2, $color, $thick );
		$dx  = $x2 - $x1;
		$dy  = $y2 - $y1;
		$len = sqrt( $dx * $dx + $dy * $dy );
		if ( $len > 0 ) {
			$d    = 2.75 * $thick / $len;
			$svg .= $this->poly(
				'polyline',
				array(
					array( (int) floor( $x2 - $dx * $d + $dy * $d + 0.5 ), (int) floor( $y2 - $dy * $d - $dx * $d + 0.5 ) ),
					array( $x2, $y2 ),
					array( (int) floor( $x2 - $dx * $d - $dy * $d + 0.5 ), (int) floor( $y2 - $dy * $d + $dx * $d + 0.5 ) ),
				),
				'none',
				$color,
				$thick
			);
		}

		return $svg;
	}

	/**
	 * SPT_TEXT, SPT_TEXT_BOX (GrTextBox3) and SPT_TEXT_DIAMOND (GrTextDiamond3),
	 * laid out on the native 8x8 font cell with (x, y) as the text's top left.
	 */
	private function text( string $type, int $x, int $y, string $s, string $color, int $thick ): string {
		$s     = str_replace( "\r", '', $s );
		$lines = array_slice( explode( "\n", $s ), 0, 64 );
		$font  = self::FONT;
		$out   = '';

		if ( 'text-diamond' === $type ) {
			$border = 2;
			$h      = $font * count( $lines );
			$ty     = $y - ( $h >> 1 );
			$dx     = $font + $border;
			$dy     = $font + $border + ( $h >> 1 );
			$slope  = 2.75;
			foreach ( $lines as $line ) {
				$line = trim( str_replace( "\t", ' ', $line ) );
				$w    = ( strlen( $line ) * $font ) >> 1;
				$out .= $this->text_line( $x - $w, $ty, $line, $color );
				if ( $w > 0 ) {
					$w    += $border;
					$guard = 0;
					do {
						$dx_old = $dx;
						$dy_old = $dy;
						$m      = $dx / $dy;
						if ( $m < 1 / $slope ) {
							$dy = max( $dy, (int) ceil( $slope * $dx ) );
							$m  = 1 / $slope;
						} elseif ( $m > $slope ) {
							$dy = max( $dy, (int) ceil( $dx / $slope ) );
							$m  = $slope;
						}
						$dx = max( $dx, $w + (int) ceil( $m * abs( $ty - $y ) ) );
						$dx = max( $dx, $w + (int) ceil( $m * abs( $ty + $font - $y ) ) );
					} while ( ( $dx !== $dx_old || $dy !== $dy_old ) && ++$guard < 64 );
				}
				$ty += $font;
			}
			$pts = array( array( $x, $y - $dy ), array( $x + $dx, $y ), array( $x, $y + $dy ), array( $x - $dx, $y ) );

			return $out . $this->poly( 'polygon', $pts, 'none', $color, $thick );
		}

		$w_max = 0;
		foreach ( $lines as $k => $line ) {
			$out  .= $this->text_line( $x, $y + ( $k * $font ), $line, $color );
			$w_max = max( $w_max, $this->text_width( $line ) );
		}
		$this->track( $x, $y );
		$this->track( $x + $w_max, $y + ( $font * count( $lines ) ) );
		if ( 'text-box' !== $type ) {
			return $out;
		}

		$border = 2;
		$h      = $font * count( $lines );

		return $out . sprintf(
			'<rect x="%d" y="%d" width="%d" height="%d" fill="none" stroke="%s" stroke-width="%d" />',
			$x - $border,
			$y - $border,
			$w_max + ( 2 * $border ),
			$h + ( 2 * $border ),
			$color,
			$thick
		) . $this->track_box( $x - $border, $y - $border, $x + $w_max + $border, $y + $h + $border );
	}

	/** One line of text in the 8x8 cell whose top left is (x, y). */
	private function text_line( int $x, int $y, string $line, string $color ): string {
		$this->track( $x, $y );
		$this->track( $x + ( strlen( $line ) * self::FONT ), $y + self::FONT );
		if ( '' === $line ) {
			return '';
		}

		return sprintf( '<text x="%d" y="%d" fill="%s" font-size="%d">%s</text>', $x, $y + self::FONT, $color, self::FONT, Html::text( $line ) );
	}

	/** GrTextBox3 width: 8 px per character, tabs to the next 64 px stop. */
	private function text_width( string $line ): int {
		$w   = 0;
		$len = strlen( $line );
		for ( $i = 0; $i < $len; $i++ ) {
			$w = "\t" === $line[ $i ] ? (int) ( ceil( ( $w + self::FONT ) / ( self::FONT * 8 ) ) * self::FONT * 8 ) : $w + self::FONT;
		}

		return $w;
	}

	/** Track a box's corners; returns '' so it can be appended to markup. */
	private function track_box( int $x1, int $y1, int $x2, int $y2 ): string {
		$this->track( $x1, $y1 );
		$this->track( $x2, $y2 );

		return '';
	}

	/**
	 * SPT_BITMAP via GrBlot3: one U8 colour per pixel, rows padded to a
	 * multiple of 8, TRANSPARENT (0xFF) skipped. Runs of one colour in a row
	 * merge into one rect; past the per-SVG rect budget the bitmap falls back
	 * to a placeholder so output stays bounded.
	 *
	 * @param array<string, mixed> $op Element.
	 */
	private function bitmap( int $x, int $y, array $op, string $color ): string {
		$w      = (int) ( $op['w'] ?? 0 );
		$h      = (int) ( $op['h'] ?? 0 );
		$px     = $op['px'] ?? null;
		$stride = ( $w + 7 ) & ~7;
		if ( ! is_string( $px ) || $w <= 0 || $h <= 0 || $w * $h > 1048576 || strlen( $px ) < $stride * $h ) {
			return $this->placeholder( $x, $y, $op, $color );
		}

		$rects = array();
		for ( $row = 0; $row < $h; $row++ ) {
			$base = $row * $stride;
			$col  = 0;
			while ( $col < $w ) {
				$c   = ord( $px[ $base + $col ] );
				$run = 1;
				while ( $col + $run < $w && ord( $px[ $base + $col + $run ] ) === $c ) {
					++$run;
				}
				if ( self::TRANSPARENT !== $c ) {
					if ( count( $rects ) >= $this->rects_left ) {
						return $this->placeholder( $x, $y, $op, $color );
					}
					$rects[] = sprintf( '<rect x="%d" y="%d" width="%d" height="1" fill="%s" />', $x + $col, $y + $row, $run, self::PALETTE[ $c & 0xF ] );
				}
				$col += $run;
			}
		}
		$this->rects_left -= count( $rects );
		$this->track( $x, $y );
		$this->track( $x + $w, $y + $h );

		return array() === $rects ? '' : '<g class="dolpress-sp-bitmap">' . implode( '', $rects ) . '</g>';
	}

	/**
	 * @param array<string, mixed> $op Element.
	 */
	private function placeholder( int $x, int $y, array $op, string $color ): string {
		$w = max( 8, min( 4096, (int) ( $op['w'] ?? 16 ) ) );
		$h = max( 8, min( 4096, (int) ( $op['h'] ?? 16 ) ) );
		$this->track( $x, $y );
		$this->track( $x + $w, $y + $h );

		return sprintf( '<rect x="%d" y="%d" width="%d" height="%d" class="dolpress-sp-placeholder" fill="%s" fill-opacity="0.2" />', $x, $y, $w, $h, $color );
	}

	/**
	 * Normalise a point list, applying the shift.
	 *
	 * @param mixed $raw Points as [[x, y], ...].
	 * @return list<array{0: int, 1: int}>
	 */
	private function points( $raw, int $shiftx, int $shifty, bool $track = true ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$pts = array();
		foreach ( array_slice( $raw, 0, 4096 ) as $pt ) {
			if ( ! is_array( $pt ) ) {
				continue;
			}
			$px = (int) ( $pt[0] ?? 0 ) + $shiftx;
			$py = (int) ( $pt[1] ?? 0 ) + $shifty;
			if ( $track ) {
				$this->track( $px, $py );
			}
			$pts[] = array( $px, $py );
		}

		return $pts;
	}

	/**
	 * Sample a B-spline the way BSpline2 / BSpline3 (::/Adam/Gr/GrMath.HC)
	 * build it: control points become a chain of Bezier segments, closed
	 * variants wrap back to their start. Segments use the standard Bernstein
	 * weights (2t(1-t), 3t(1-t)^2, ...): the native Bezier2 / Bezier3 drop
	 * those binomial factors, which kinks every joint, so this draws the
	 * smooth curve the construction intends. Fewer than 3 points draw
	 * nothing, as natively.
	 *
	 * @param list<array{0: int, 1: int}> $p Control points.
	 * @return list<array{0: int, 1: int}>
	 */
	private function bspline( array $p, int $order, bool $closed ): array {
		$n = count( $p );
		if ( $n < 3 ) {
			return array();
		}
		$mid   = static fn( array $a, array $b ): array => array( ( $a[0] + $b[0] ) / 2.0, ( $a[1] + $b[1] ) / 2.0 );
		$third = static fn( array $a, array $b, float $f ): array => array( ( $b[0] - $a[0] ) * $f + $a[0], ( $b[1] - $a[1] ) * $f + $a[1] );
		$c     = array();

		if ( 2 === $order ) {
			if ( $closed ) {
				$j = 1;
				for ( $i = 0; $i < $n - 1; $i++, $j += 2 ) {
					$c[ $j ] = $mid( $p[ $i ], $p[ $i + 1 ] );
				}
				$c[ $j ] = $mid( $p[0], $p[ $n - 1 ] );
				$c[0]    = $mid( $c[1], $c[ $j ] );
				for ( $j = 2, $i = 0; $i < $n - 1; $i++, $j += 2 ) {
					$c[ $j ] = $mid( $c[ $j - 1 ], $c[ $j + 1 ] );
				}
				$c[ $j ] = $c[0];
				$segs    = $n;
			} else {
				$c[0]            = $p[0];
				$c[ 2 * $n - 2 ] = $p[ $n - 1 ];
				for ( $j = 1, $i = 0; $i < $n - 1; $i++, $j += 2 ) {
					$c[ $j ] = $mid( $p[ $i ], $p[ $i + 1 ] );
				}
				for ( $j = 2, $i = 0; $i < $n - 2; $i++, $j += 2 ) {
					$c[ $j ] = $mid( $c[ $j - 1 ], $c[ $j + 1 ] );
				}
				$segs = $n - 1;
			}
		} elseif ( $closed ) {
			$j = 1;
			for ( $i = 0; $i < $n - 1; $i++, $j += 2 ) {
				$c[ $j ]   = $third( $p[ $i ], $p[ $i + 1 ], 1 / 3 );
				$c[ ++$j ] = $third( $p[ $i ], $p[ $i + 1 ], 2 / 3 );
			}
			$c[ $j ]   = $third( $p[ $n - 1 ], $p[0], 1 / 3 );
			$c[ ++$j ] = $third( $p[ $n - 1 ], $p[0], 2 / 3 );
			$c[0]      = $mid( $c[1], $c[ $j ] );
			for ( $j = 3, $i = 0; $i < $n - 1; $i++, $j += 3 ) {
				$c[ $j ] = $mid( $c[ $j - 1 ], $c[ $j + 1 ] );
			}
			$c[ $j ] = $c[0];
			$segs    = $n;
		} else {
			$c[0]            = $p[0];
			$c[ 3 * $n - 3 ] = $p[ $n - 1 ];
			for ( $j = 1, $i = 0; $i < $n - 1; $i++, $j += 2 ) {
				$c[ $j ]   = $third( $p[ $i ], $p[ $i + 1 ], 1 / 3 );
				$c[ ++$j ] = $third( $p[ $i ], $p[ $i + 1 ], 2 / 3 );
			}
			for ( $j = 3, $i = 0; $i < $n - 2; $i++, $j += 3 ) {
				$c[ $j ] = $mid( $c[ $j - 1 ], $c[ $j + 1 ] );
			}
			$segs = $n - 1;
		}

		$out  = array();
		$last = null;
		$emit = function ( float $x, float $y ) use ( &$out, &$last ): void {
			$pt = array( (int) round( $x ), (int) round( $y ) );
			if ( $pt !== $last ) {
				$this->track( $pt[0], $pt[1] );
				$out[] = $pt;
				$last  = $pt;
			}
		};
		$emit( (float) $c[0][0], (float) $c[0][1] );
		for ( $s = 0; $s < $segs; $s++ ) {
			$b  = $s * $order;
			$p0 = $c[ $b ];
			for ( $k = 1; $k <= self::SPLINE_STEPS; $k++ ) {
				$t  = $k / self::SPLINE_STEPS;
				$nt = 1.0 - $t;
				if ( 2 === $order ) {
					$w = array( 2 * $t * $nt, $t * $t );
				} else {
					$w = array( 3 * $t * $nt * $nt, 3 * $t * $t * $nt, $t * $t * $t );
				}
				$x = (float) $p0[0];
				$y = (float) $p0[1];
				foreach ( $w as $q => $weight ) {
					$x += ( $c[ $b + $q + 1 ][0] - $p0[0] ) * $weight;
					$y += ( $c[ $b + $q + 1 ][1] - $p0[1] ) * $weight;
				}
				$emit( $x, $y );
			}
		}

		return $out;
	}

	/**
	 * @param list<array{0: int|float, 1: int|float}> $pts Points.
	 */
	private function poly( string $tag, array $pts, string $fill, string $stroke, int $thick ): string {
		$d = array();
		foreach ( $pts as $pt ) {
			$this->track( (int) floor( $pt[0] ), (int) floor( $pt[1] ) );
			$this->track( (int) ceil( $pt[0] ), (int) ceil( $pt[1] ) );
			$d[] = $this->num( $pt[0] ) . ',' . $this->num( $pt[1] );
		}

		return sprintf( '<%s points="%s" fill="%s" stroke="%s" stroke-width="%d" />', $tag, esc_attr( implode( ' ', $d ) ), $fill, $stroke, $thick );
	}

	/**
	 * Offset (u, v) rotated as Mat4x4RotZ(-angle) does, about (x, y).
	 *
	 * @return array{0: float, 1: float}
	 */
	private function rotate( int $x, int $y, float $u, float $v, float $a ): array {
		$c = cos( $a );
		$s = sin( $a );

		return array( round( $x + ( $c * $u ) + ( $s * $v ), 2 ), round( $y - ( $s * $u ) + ( $c * $v ), 2 ) );
	}

	/**
	 * SVG matrix reflecting across the line through two points, or null to
	 * clear symmetry (DCSymmetry3Set fails when the points coincide).
	 *
	 * @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}|null
	 */
	private function reflection( int $x1, int $y1, int $x2, int $y2 ): ?array {
		$dx  = $x2 - $x1;
		$dy  = $y2 - $y1;
		$len = $dx * $dx + $dy * $dy;
		if ( 0 === $len ) {
			return null;
		}
		$a = ( $dx * $dx - $dy * $dy ) / $len;
		$b = ( 2 * $dx * $dy ) / $len;
		$d = -$a;

		return array( $a, $b, $b, $d, $x1 - ( $a * $x1 + $b * $y1 ), $y1 - ( $b * $x1 + $d * $y1 ) );
	}

	/**
	 * Angle in radians from an op value; non-finite values become 0.
	 *
	 * @param mixed $value Angle.
	 */
	private function angle( $value ): float {
		$a = is_numeric( $value ) ? (float) $value : 0.0;

		return is_finite( $a ) ? fmod( $a, 2 * M_PI ) : 0.0;
	}

	/**
	 * Compact number for SVG attributes.
	 *
	 * @param int|float $n Number.
	 */
	private function num( $n ): string {
		if ( is_int( $n ) ) {
			return (string) $n;
		}
		$s = rtrim( rtrim( sprintf( '%.4F', $n ), '0' ), '.' );

		return '-0' === $s ? '0' : $s;
	}

	/**
	 * Grow the viewBox to include a point (and its mirror image when
	 * symmetry applies), spending one unit of the point budget.
	 */
	private function track( int $x, int $y ): void {
		--$this->points_left;
		$this->bounds = array(
			min( $this->bounds[0], $x ),
			min( $this->bounds[1], $y ),
			max( $this->bounds[2], $x ),
			max( $this->bounds[3], $y ),
		);
		if ( null !== $this->active_mirror ) {
			$m            = $this->active_mirror;
			$rx           = $m[0] * $x + $m[2] * $y + $m[4];
			$ry           = $m[1] * $x + $m[3] * $y + $m[5];
			$this->bounds = array(
				min( $this->bounds[0], (int) floor( $rx ) ),
				min( $this->bounds[1], (int) floor( $ry ) ),
				max( $this->bounds[2], (int) ceil( $rx ) ),
				max( $this->bounds[3], (int) ceil( $ry ) ),
			);
		}
	}

	/**
	 * Packed little-endian line sprite for tests and the editor insert helper.
	 */
	public static function encode_line( int $x1, int $y1, int $x2, int $y2, int $color = 4, int $thick = 1 ): string {
		$bin  = self::pack_color( $color );
		$bin .= self::pack_thick( $thick );
		$bin .= pack( 'CxxxVVVV', self::SPT_LINE, $x1, $y1, $x2, $y2 );
		$bin .= pack( 'C', self::SPT_END );

		return $bin;
	}

	private static function pack_color( int $color ): string {
		return pack( 'CC', self::SPT_COLOR, max( 0, min( 15, $color ) ) );
	}

	private static function pack_thick( int $thick ): string {
		return pack( 'CxxxV', self::SPT_THICK, max( 1, $thick ) );
	}

	private function binary( string $data ): string {
		if ( '' === $data ) {
			return '';
		}
		$first = ord( $data[0] );
		if ( $first < 30 ) {
			return $data;
		}
		$decoded = base64_decode( $data, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- sprite bin payload.

		return is_string( $decoded ) && '' !== $decoded ? $decoded : $data;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function ops_from_json( string $json ): array {
		$decoded = json_decode( $json, true );
		if ( isset( $decoded['ops'] ) && is_array( $decoded['ops'] ) ) {
			$decoded = $decoded['ops'];
		}
		if ( ! is_array( $decoded ) ) {
			return array();
		}

		$out = array();
		foreach ( $decoded as $item ) {
			if ( is_array( $item ) && isset( $item['t'] ) ) {
				$out[] = $item;
			}
		}

		return $out;
	}

	/**
	 * Element layout: COLOR is 2 bytes; every other element has a 4-byte
	 * header (type plus padding) and then little-endian I32 fields, with
	 * F64 angles 8-byte aligned. Variable parts are sized per SpriteElemSize
	 * (::/Adam/Gr/SpriteNew.HC).
	 *
	 * @return list<array<string, mixed>>
	 */
	private function ops_from_binary( string $bin ): array {
		$ops   = array();
		$len   = strlen( $bin );
		$i     = 0;
		$guard = 0;
		$color = 7;

		while ( $i < $len && $guard < 512 ) {
			++$guard;
			$type = ord( $bin[ $i ] ) & 0x7F;
			if ( self::SPT_END === $type ) {
				break;
			}

			if ( self::SPT_COLOR === $type ) {
				$color = $i + 1 < $len ? ord( $bin[ $i + 1 ] ) : 7;
				$ops[] = array(
					't' => 'color',
					'c' => $color,
				);
				$i    += 2;
				continue;
			}

			if ( self::SPT_DITHER_COLOR === $type ) {
				// CSpriteDitherColor: U16 of two colours dithered together. SVG
				// gets the first (u8[0]) as a solid colour.
				$color = $i + 2 < $len ? ord( $bin[ $i + 2 ] ) & 0xF : 7;
				$ops[] = array(
					't' => 'color',
					'c' => $color,
				);
				$i    += 4;
				continue;
			}

			if ( self::SPT_THICK === $type ) {
				$thick = $this->u32( $bin, $i + 4 );
				$ops[] = array(
					't' => 'thick',
					'n' => $thick,
				);
				$i    += 8;
				continue;
			}

			if ( in_array( $type, array( self::SPT_TRANSFORM_ON, self::SPT_TRANSFORM_OFF ), true ) ) {
				// CSpriteBase (1 byte). These toggle the CDC's 3D matrix, which a
				// static SVG does not have, so they are skipped.
				++$i;
				continue;
			}

			if ( self::SPT_SHIFT === $type || self::SPT_PT === $type || self::SPT_FLOOD_FILL === $type || self::SPT_FLOOD_FILL_NOT === $type ) {
				$x     = $this->i32( $bin, $i + 4 );
				$y     = $this->i32( $bin, $i + 8 );
				$label = self::SPT_SHIFT === $type ? 'shift' : ( self::SPT_PT === $type ? 'pt' : 'flood' );
				$ops[] = array(
					't' => $label,
					'x' => $x,
					'y' => $y,
				);
				$i    += 12;
				continue;
			}

			if ( self::SPT_LINE === $type || self::SPT_RECT === $type || self::SPT_ARROW === $type || self::SPT_PLANAR_SYMMETRY === $type ) {
				$map   = array(
					self::SPT_LINE            => 'line',
					self::SPT_RECT            => 'rect',
					self::SPT_ARROW           => 'arrow',
					self::SPT_PLANAR_SYMMETRY => 'symmetry',
				);
				$ops[] = array(
					't'  => $map[ $type ],
					'x1' => $this->i32( $bin, $i + 4 ),
					'y1' => $this->i32( $bin, $i + 8 ),
					'x2' => $this->i32( $bin, $i + 12 ),
					'y2' => $this->i32( $bin, $i + 16 ),
				);
				$i    += 20;
				continue;
			}

			if ( self::SPT_CIRCLE === $type ) {
				$ops[] = array(
					't' => 'circle',
					'x' => $this->i32( $bin, $i + 4 ),
					'y' => $this->i32( $bin, $i + 8 ),
					'r' => $this->i32( $bin, $i + 12 ),
				);
				$i    += 16;
				continue;
			}

			if ( self::SPT_ELLIPSE === $type ) {
				$ops[] = array(
					't' => 'ellipse',
					'x' => $this->i32( $bin, $i + 4 ),
					'y' => $this->i32( $bin, $i + 8 ),
					'w' => $this->i32( $bin, $i + 12 ),
					'h' => $this->i32( $bin, $i + 16 ),
				);
				$i    += 32;
				continue;
			}

			if ( self::SPT_ROTATED_RECT === $type ) {
				// CSpritePtPtAng: x1, y1, x2, y2, then the F64 angle at +24.
				$ops[] = array(
					't'  => 'rotated-rect',
					'x1' => $this->i32( $bin, $i + 4 ),
					'y1' => $this->i32( $bin, $i + 8 ),
					'x2' => $this->i32( $bin, $i + 12 ),
					'y2' => $this->i32( $bin, $i + 16 ),
					'a'  => $this->f64( $bin, $i + 24 ),
				);
				$i    += 32;
				continue;
			}

			if ( self::SPT_POLYGON === $type ) {
				// CSpritePtWHAngSides: centre, x/y radius, F64 angle at +24, sides at +32.
				$ops[] = array(
					't'     => 'polygon',
					'x'     => $this->i32( $bin, $i + 4 ),
					'y'     => $this->i32( $bin, $i + 8 ),
					'w'     => $this->i32( $bin, $i + 12 ),
					'h'     => $this->i32( $bin, $i + 16 ),
					'a'     => $this->f64( $bin, $i + 24 ),
					'sides' => $this->i32( $bin, $i + 32 ),
				);
				$i    += 36;
				continue;
			}

			if ( self::SPT_POLYLINE === $type || self::SPT_BSPLINE2 === $type || self::SPT_BSPLINE3 === $type || self::SPT_BSPLINE2_CLOSED === $type || self::SPT_BSPLINE3_CLOSED === $type ) {
				// CSpriteNumU8s: num, then CD2I32 (polyline) or CD3I32 (splines).
				$num  = $this->i32( $bin, $i + 4 );
				$i   += 8;
				$pts  = array();
				$step = ( self::SPT_POLYLINE === $type ) ? 8 : 12;
				$num  = max( 0, min( 256, $num ) );
				for ( $n = 0; $n < $num; $n++ ) {
					$pts[] = array( $this->i32( $bin, $i ), $this->i32( $bin, $i + 4 ) );
					$i    += $step;
				}
				if ( self::SPT_POLYLINE === $type ) {
					$ops[] = array(
						't'   => 'polyline',
						'pts' => $pts,
					);
				} else {
					$ops[] = array(
						't'      => 'bspline',
						'pts'    => $pts,
						'order'  => in_array( $type, array( self::SPT_BSPLINE2, self::SPT_BSPLINE2_CLOSED ), true ) ? 2 : 3,
						'closed' => in_array( $type, array( self::SPT_BSPLINE2_CLOSED, self::SPT_BSPLINE3_CLOSED ), true ),
					);
				}
				continue;
			}

			if ( in_array( $type, array( self::SPT_TEXT, self::SPT_TEXT_BOX, self::SPT_TEXT_DIAMOND ), true ) ) {
				$x     = $this->i32( $bin, $i + 4 );
				$y     = $this->i32( $bin, $i + 8 );
				$i    += 12;
				$end   = strpos( $bin, "\0", $i );
				$text  = false === $end ? substr( $bin, $i ) : substr( $bin, $i, $end - $i );
				$i     = false === $end ? $len : $end + 1;
				$names = array(
					self::SPT_TEXT         => 'text',
					self::SPT_TEXT_BOX     => 'text-box',
					self::SPT_TEXT_DIAMOND => 'text-diamond',
				);
				$ops[] = array(
					't' => $names[ $type ],
					'x' => $x,
					'y' => $y,
					's' => $text,
				);
				continue;
			}

			if ( self::SPT_BITMAP === $type ) {
				// CSpritePtWHU8s: x, y, width, height, then U8 pixels with
				// rows padded to a multiple of 8.
				$w = $this->i32( $bin, $i + 12 );
				$h = $this->i32( $bin, $i + 16 );
				if ( $w < 0 || $h < 0 ) {
					break; // Corrupt size: nothing after it can be located.
				}
				$body = ( ( $w + 7 ) & ~7 ) * $h;
				if ( $i + 20 + $body > $len ) {
					break; // Truncated element.
				}
				$ops[] = array(
					't'  => 'bitmap',
					'x'  => $this->i32( $bin, $i + 4 ),
					'y'  => $this->i32( $bin, $i + 8 ),
					'w'  => $w,
					'h'  => $h,
					'px' => substr( $bin, $i + 20, $body ),
				);
				$i    += 20 + $body;
				continue;
			}

			if ( self::SPT_MESH === $type || self::SPT_SHIFTABLE_MESH === $type ) {
				// CSpriteMeshU8s: vertex_cnt, tri_cnt, then CD3I32 vertices (12
				// bytes) and CMeshTri triangles (colour + 3 vertex numbers, 16
				// bytes). The shiftable form adds an x, y, z offset first.
				$shiftable = self::SPT_SHIFTABLE_MESH === $type;
				$head      = $shiftable ? 24 : 12;
				$vcount    = max( 0, $this->i32( $bin, $i + ( $shiftable ? 16 : 4 ) ) );
				$tcount    = max( 0, $this->i32( $bin, $i + ( $shiftable ? 20 : 8 ) ) );
				$size      = $head + ( $vcount * 12 ) + ( $tcount * 16 );
				if ( $i + $size > $len ) {
					break; // Truncated element: nothing after it can be trusted.
				}

				$dx    = $shiftable ? $this->i32( $bin, $i + 4 ) : 0;
				$dy    = $shiftable ? $this->i32( $bin, $i + 8 ) : 0;
				$verts = $i + $head;
				$tris  = $verts + ( $vcount * 12 );
				// Flat projection (x, y); z only orders depth natively.
				$limit = min( $tcount, 256 );
				for ( $t = 0; $t < $limit; $t++ ) {
					$at  = $tris + ( $t * 16 );
					$pts = array();
					foreach ( array( 4, 8, 12 ) as $slot ) {
						$num = $this->i32( $bin, $at + $slot );
						if ( $num < 0 || $num >= $vcount ) {
							continue 2;
						}
						$pts[] = array( $this->i32( $bin, $verts + ( $num * 12 ) ) + $dx, $this->i32( $bin, $verts + ( $num * 12 ) + 4 ) + $dy );
					}
					$ops[] = array(
						't' => 'color',
						'c' => $this->i32( $bin, $at ) & 0xF,
					);
					$ops[] = array(
						't'      => 'polyline',
						'pts'    => array( $pts[0], $pts[1], $pts[2], $pts[0] ),
						'closed' => true,
					);
				}
				// Triangle colours are local to the mesh.
				$ops[] = array(
					't' => 'color',
					'c' => $color,
				);
				$i    += $size;
				continue;
			}

			if ( self::SPT_POLYPT === $type ) {
				// CSpriteNumPtU8s: num, start x, y, then num 3-bit direction
				// codes packed LSB first (BFieldExtU32), each one step to a
				// neighbouring pixel.
				$num  = $this->i32( $bin, $i + 4 );
				$size = 16 + ( ( max( 0, $num ) * 3 + 7 ) >> 3 );
				if ( $num < 0 || $i + $size > $len ) {
					break; // Corrupt or truncated element.
				}
				$x     = $this->i32( $bin, $i + 8 );
				$y     = $this->i32( $bin, $i + 12 );
				$pts   = array( array( $x, $y ) );
				$limit = min( $num, 4096 );
				for ( $n = 0; $n < $limit; $n++ ) {
					$bit   = $n * 3;
					$pair  = ord( $bin[ $i + 16 + ( $bit >> 3 ) ] ) | ( ( $i + 17 + ( $bit >> 3 ) < $len ? ord( $bin[ $i + 17 + ( $bit >> 3 ) ] ) : 0 ) << 8 );
					$dir   = ( $pair >> ( $bit & 7 ) ) & 7;
					$x    += self::DIR_X[ $dir ];
					$y    += self::DIR_Y[ $dir ];
					$pts[] = array( $x, $y );
				}
				$ops[] = array(
					't'   => 'polypt',
					'pts' => $pts,
				);
				$i    += $size;
				continue;
			}

			++$i;
		}

		return $ops;
	}

	private function i32( string $bin, int $offset ): int {
		if ( $offset + 4 > strlen( $bin ) ) {
			return 0;
		}
		$unpacked = unpack( 'V', substr( $bin, $offset, 4 ) );
		$n        = is_array( $unpacked ) ? (int) $unpacked[1] : 0;
		if ( $n >= 0x80000000 ) {
			$n -= 0x100000000;
		}

		return $n;
	}

	private function u32( string $bin, int $offset ): int {
		if ( $offset + 4 > strlen( $bin ) ) {
			return 0;
		}
		$unpacked = unpack( 'V', substr( $bin, $offset, 4 ) );

		return is_array( $unpacked ) ? (int) $unpacked[1] : 0;
	}

	private function f64( string $bin, int $offset ): float {
		if ( $offset + 8 > strlen( $bin ) ) {
			return 0.0;
		}
		$unpacked = unpack( 'e', substr( $bin, $offset, 8 ) );
		$n        = is_array( $unpacked ) ? (float) $unpacked[1] : 0.0;

		return is_finite( $n ) ? $n : 0.0;
	}
}
