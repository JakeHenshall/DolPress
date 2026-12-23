<?php
/**
 * HTML helpers and the 16-colour palette.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Rendering;

final class Html {
	public const COLOURS = array(
		'BLACK',
		'BLUE',
		'GREEN',
		'CYAN',
		'RED',
		'PURPLE',
		'BROWN',
		'LTGRAY',
		'DKGRAY',
		'LTBLUE',
		'LTGREEN',
		'LTCYAN',
		'LTRED',
		'LTPURPLE',
		'YELLOW',
		'WHITE',
	);

	public static function text( string $value ): string {
		return esc_html( $value );
	}

	/**
	 * Document-level id for an $AN$/$MK$ target label. Links (A="AN:x",
	 * A="MN:x", bare A="x") and jump buttons resolve to the same id.
	 */
	public static function anchor_id( string $label ): string {
		$slug = strtolower( preg_replace( '/[^a-zA-Z0-9_-]+/', '-', $label ) ?? '' );
		$slug = trim( $slug, '-' );

		return 'dolpress-an-' . ( '' !== $slug ? $slug : 'target' );
	}

	public static function kses( string $html ): string {
		return wp_kses( $html, self::allowed_tags() );
	}

	/**
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_tags(): array {
		static $tags = null;
		if ( is_array( $tags ) ) {
			return $tags;
		}

		$common = array(
			'class' => true,
			'id'    => true,
			'lang'  => true,
		);

		$data = array(
			'data-dolpress-fg'      => true,
			'data-dolpress-bg'      => true,
			'data-dolpress-toggle'  => true,
			'data-dolpress-action'  => true,
			'data-dolpress-url'     => true,
			'data-dolpress-target'  => true,
			'data-dolpress-confirm' => true,
			'data-dolpress-close'   => true,
			'data-dolpress-song'    => true,
			'data-dolpress-le'      => true,
			'data-dolpress-lc'      => true,
			'data-dolpress-rc'      => true,
			'data-dolpress-post'    => true,
		);

		$svg = array(
			'class'        => true,
			'id'           => true,
			'viewbox'      => true,
			'width'        => true,
			'height'       => true,
			'role'         => true,
			'aria-label'   => true,
			'xmlns'        => true,
			'fill'         => true,
			'stroke'       => true,
			'stroke-width' => true,
			'cx'           => true,
			'cy'           => true,
			'r'            => true,
			'rx'           => true,
			'ry'           => true,
			'x'            => true,
			'y'            => true,
			'x1'           => true,
			'y1'           => true,
			'x2'           => true,
			'y2'           => true,
			'points'       => true,
			'transform'    => true,
			'fill-opacity' => true,
			'marker-end'   => true,
			'font-size'    => true,
			'markerwidth'  => true,
			'markerheight' => true,
			'refx'         => true,
			'refy'         => true,
			'orient'       => true,
		);

		// ARIA must survive kses or menus, breadcrumbs, comment forms and
		// sprites lose their accessible names and states.
		$aria = array(
			'role'             => true,
			'aria-label'       => true,
			'aria-labelledby'  => true,
			'aria-describedby' => true,
			'aria-current'     => true,
			'aria-hidden'      => true,
			'aria-expanded'    => true,
			'aria-pressed'     => true,
			'aria-controls'    => true,
			'aria-haspopup'    => true,
			'aria-required'    => true,
			'aria-invalid'     => true,
			'aria-live'        => true,
		);

		$common += $aria;
		$svg    += $aria;

		$tags = array(
			'div'        => $common + $data + array( 'style' => true ),
			'span'       => $common + $data + array( 'style' => true ),
			'header'     => $common + array( 'style' => true ),
			'footer'     => $common + array( 'style' => true ),
			'p'          => $common + array( 'style' => true ),
			'br'         => $common,
			'wbr'        => $common,
			'hr'         => $common,
			'a'          => $common + array(
				'href'   => true,
				'title'  => true,
				'rel'    => true,
				'target' => true,
			),
			'button'     => $common + array( 'type' => true ) + $data,
			'strong'     => $common,
			'small'      => $common,
			'em'         => $common,
			'code'       => $common,
			'pre'        => $common + array( 'tabindex' => true ),
			'ul'         => $common,
			'ol'         => $common,
			'li'         => $common,
			'nav'        => $common + array( 'aria-label' => true ),
			'img'        => $common + array(
				'src'           => true,
				'alt'           => true,
				'width'         => true,
				'height'        => true,
				'loading'       => true,
				'decoding'      => true,
				'fetchpriority' => true,
				'srcset'        => true,
				'sizes'         => true,
			),
			'figure'     => $common,
			'figcaption' => $common,
			'details'    => $common + array( 'open' => true ),
			'summary'    => $common,
			'h1'         => $common,
			'h2'         => $common + array( 'style' => true ),
			'h3'         => $common + array( 'style' => true ),
			'h4'         => $common + array( 'style' => true ),
			'h5'         => $common + array( 'style' => true ),
			'h6'         => $common + array( 'style' => true ),
			'time'       => $common + array( 'datetime' => true ),
			'form'       => $common + array(
				'action'     => true,
				'method'     => true,
				'id'         => true,
				'novalidate' => true,
			) + $data,
			'input'      => $common + array(
				'type'         => true,
				'name'         => true,
				'value'        => true,
				'id'           => true,
				'checked'      => true,
				'maxlength'    => true,
				'size'         => true,
				'required'     => true,
				'autocomplete' => true,
				'placeholder'  => true,
				'disabled'     => true,
				'form'         => true,
				'min'          => true,
				'step'         => true,
				'inputmode'    => true,
			),
			'select'     => $common + array(
				'name'     => true,
				'id'       => true,
				'disabled' => true,
				'form'     => true,
			),
			'option'     => $common + array(
				'value'    => true,
				'selected' => true,
			),
			'textarea'   => $common + array(
				'name'      => true,
				'id'        => true,
				'rows'      => true,
				'cols'      => true,
				'maxlength' => true,
				'required'  => true,
				'form'      => true,
				'disabled'  => true,
			),
			'label'      => $common + array( 'for' => true ),
			'article'    => $common,
			'section'    => $common,
			'fieldset'   => $common,
			'svg'        => $common + $svg,
			'g'          => $svg,
			'line'       => $svg,
			'circle'     => $svg,
			'rect'       => $svg,
			'ellipse'    => $svg,
			'polyline'   => $svg,
			'polygon'    => $svg,
			'text'       => $svg,
			'defs'       => $svg,
			'marker'     => $svg,
		);

		return $tags;
	}
}
