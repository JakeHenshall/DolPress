<?php
/**
 * Presentation command handlers.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Commands;

use Nought\DolPress\Rendering\Html;
use Nought\DolPress\Rendering\RenderContext;

final class TextCommand extends AbstractCommand {
	private const ATTR_FLAGS = array(
		'UL' => 'dolpress-ul',
		'IV' => 'dolpress-iv',
		'BK' => 'dolpress-bk',
		'HL' => 'dolpress-hl',
	);

	public function code(): string {
		return 'TX';
	}

	public function definition(): array {
		return array(
			'code'      => 'TX',
			'label'     => 'Text span',
			'help'      => 'Styled text span. H=2 to H=6 makes it a heading, which screen readers use to move around the page. +CX centres, +LX/+L and +RX/+R justify left or right (block). +UL, +IV, +BK and +HL set underline, invert, blink and highlight on this span only. SX=/SY= shift it by up to 7 pixels. Accepted without web effect: +T (it always has a tag), +L/+TR/+LS (native widget behaviours; use $LK$, $TR$ or $LS$), D= (define-string indirection) and SCX= (marquee scrolling, not animated for accessibility).',
			'group'     => 'presentation',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$TX+CX,"WELCOME TO THE TEMPLE"$', '$TX,"Opening hours",H=2$', '$TX+UL,"underlined"$' ),
			'schema'    => array(
				'flags'      => array( 'CX', 'L', 'R', 'LX', 'RX', 'CLASS', 'UL', 'IV', 'BK', 'HL', 'T', 'TR', 'LS', 'H' ),
				'positional' => array(
					array(
						'name'     => 'TEXT',
						'type'     => 'string',
						'required' => true,
					),
				),
				'named'      => array(
					array(
						'name' => 'H',
						'type' => 'int',
						'min'  => 2,
						'max'  => 6,
					),
					array(
						'name' => 'CLASS',
						'type' => 'string',
					),
					array(
						'name' => 'T',
						'type' => 'string',
					),
					array(
						'name' => 'SX',
						'type' => 'int',
						'min'  => -7,
						'max'  => 7,
					),
					array(
						'name' => 'SY',
						'type' => 'int',
						'min'  => -7,
						'max'  => 7,
					),
					array(
						'name' => 'SCX',
						'type' => 'int',
						'min'  => 0,
						'max'  => 255,
					),
					array(
						'name' => 'D',
						'type' => 'string',
					),
				),
			),
		);
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		$text  = Html::text( (string) ( $arguments['TEXT'] ?? $arguments['T'] ?? '' ) );
		$class = 'dolpress-tx';
		if ( self::flag( $flags, 'CX' ) ) {
			$class .= ' dolpress-tx--center';
		}
		if ( self::flag( $flags, 'L' ) || self::flag( $flags, 'LX' ) ) {
			$class .= ' dolpress-tx--left';
		}
		if ( self::flag( $flags, 'R' ) || self::flag( $flags, 'RX' ) ) {
			$class .= ' dolpress-tx--right';
		}
		foreach ( self::ATTR_FLAGS as $flag => $attr_class ) {
			if ( self::flag( $flags, $flag ) ) {
				$class .= ' ' . $attr_class;
			}
		}
		if ( ! empty( $arguments['CLASS'] ) && preg_match( '/^[a-zA-Z0-9_-]+$/', (string) $arguments['CLASS'] ) ) {
			$class .= ' ' . $arguments['CLASS'];
		}

		$sx    = (int) ( $arguments['SX'] ?? 0 );
		$sy    = (int) ( $arguments['SY'] ?? 0 );
		$style = 0 !== $sx || 0 !== $sy ? 'position:relative;left:' . $sx . 'px;top:' . $sy . 'px' : '';

		$aligned = self::flag( $flags, 'CX' ) || self::flag( $flags, 'L' ) || self::flag( $flags, 'R' ) || self::flag( $flags, 'LX' ) || self::flag( $flags, 'RX' );

		$level = (int) ( $arguments['H'] ?? 0 );
		$tag   = $aligned ? 'p' : 'span';
		if ( $level > 0 && '' === trim( $text ) ) {
			return ''; // Screen readers would announce a heading with no name.
		}

		return $this->el(
			$level > 0 ? 'h' . $level : $tag,
			$text,
			array(
				'class' => $class,
				'style' => $style,
			)
		);
	}
}

final class BreakCommand extends AbstractCommand {
	public function code(): string {
		return 'CR';
	}

	public function definition(): array {
		return array(
			'code'      => 'CR',
			'label'     => 'Line break',
			'help'      => 'Insert a hard line break.',
			'group'     => 'presentation',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$CR$' ),
			'schema'    => array(
				'flags'      => array(),
				'positional' => array(),
				'named'      => array(),
			),
		);
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		return '<br class="dolpress-cr" />';
	}
}

final class ColourCommand extends AbstractCommand {
	private const LABELS = array(
		'FG' => 'Foreground colour',
		'BG' => 'Background colour',
		'FD' => 'Default foreground colour',
		'BD' => 'Default background colour',
	);

	private const HELP = array(
		'FG' => 'Foreground colour for following text: a palette name or native number 0-15. $FG$ with no colour reverts to the default set by $FD$.',
		'BG' => 'Background colour for following text: a palette name or native number 0-15. $BG$ with no colour reverts to the default set by $BD$.',
		'FD' => 'Sets the default foreground colour (what $FG$ with no colour reverts to) and switches to it. $FD$ with no colour restores the theme colour.',
		'BD' => 'Sets the default background colour (what $BG$ with no colour reverts to) and switches to it. $BD$ with no colour restores the theme background.',
	);

	public function __construct( private readonly string $which ) {}

	public function code(): string {
		return $this->which;
	}

	public function definition(): array {
		return array(
			'code'      => $this->which,
			'label'     => self::LABELS[ $this->which ] ?? 'Colour',
			'help'      => ( self::HELP[ $this->which ] ?? 'Apply an allowlisted 16-colour palette value.' ) . ' +H holds it through $CL$.',
			'group'     => 'presentation',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$' . $this->which . ',YELLOW$', '$' . $this->which . '$' ),
			'schema'    => array(
				'flags'      => array( 'H' ),
				'positional' => array(
					array(
						'name'    => 'COLOR',
						'type'    => 'enum',
						'choices' => Html::COLOURS,
					),
				),
				'named'      => array(
					array(
						'name'    => 'COLOR',
						'type'    => 'enum',
						'choices' => Html::COLOURS,
					),
				),
			),
		);
	}

	/**
	 * Native documents write colours as numbers ($FG,5$); map 0-15 onto the
	 * palette before schema validation.
	 */
	public function validate( array $arguments, array $flags, RenderContext $context ): array {
		foreach ( array( '_0', 'COLOR' ) as $key ) {
			if ( isset( $arguments[ $key ] ) && is_numeric( $arguments[ $key ] ) ) {
				$index = (int) $arguments[ $key ];
				if ( isset( Html::COLOURS[ $index ] ) ) {
					$arguments[ $key ] = Html::COLOURS[ $index ];
				}
			}
		}

		return parent::validate( $arguments, $flags, $context );
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		$colour = strtolower( (string) ( $arguments['COLOR'] ?? 'black' ) );
		$fg     = in_array( $this->which, array( 'FG', 'FD' ), true );
		$attr   = $fg ? 'data-dolpress-fg' : 'data-dolpress-bg';

		return sprintf(
			'<span class="dolpress-%s dolpress-colour-%s" %s="%s"></span>',
			strtolower( $this->which ),
			esc_attr( $colour ),
			$attr,
			esc_attr( $colour )
		);
	}
}

final class ToggleCommand extends AbstractCommand {
	public function __construct( private readonly string $code, private readonly string $label, private readonly string $class ) {}

	public function code(): string {
		return $this->code;
	}

	public function definition(): array {
		return array(
			'code'      => $this->code,
			'label'     => $this->label,
			'help'      => ucfirst( strtolower( $this->label ) ) . ' for following text: $' . $this->code . ',1$ turns it on, $' . $this->code . ',0$ off, and $' . $this->code . '$ with no value flips it. +H holds it through $CL$.',
			'group'     => 'presentation',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$' . $this->code . ',1$', '$' . $this->code . ',0$' ),
			'schema'    => array(
				'flags'      => array( 'H' ),
				'positional' => array(
					array(
						'name' => 'ON',
						'type' => 'int',
						'min'  => 0,
						'max'  => 1,
					),
				),
				'named'      => array(),
			),
		);
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		return sprintf( '<span class="%s" data-dolpress-toggle="%s"></span>', esc_attr( $this->class ), esc_attr( strtolower( $this->code ) ) );
	}
}

final class LinkCommand extends AbstractCommand {
	public function code(): string {
		return 'LK';
	}

	public function definition(): array {
		return array(
			'code'      => 'LK',
			'label'     => 'Link',
			'help'      => 'Safe internal or external hyperlink. A= link types: AN:/MN: (and a bare name) link to an $AN$ or $MK$ in this document; FI:/FA:/FF:/FL:/PI:/PF:/PL: resolve a post ID or slug; a bare name with no matching target is looked up as a slug; with no URL= or A= the text is the target, as natively. AD: is rejected. Flags follow native defaults (+L +UL +T): -UL drops the underline, -L renders plain text, +T is accepted (the text is always the tag). HTML= is used as the URL when URL= is absent.',
			'group'     => 'presentation',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array(
				'$LK,"Nought",URL="https://nought.digital"$',
				'$LK,"Intro",A="FA:home,intro"$',
				'$LK-UL,"Colours",A="MN:colours"$',
			),
			'schema'    => array(
				'flags'      => array( 'L', 'UL', 'T' ),
				'positional' => array(
					array(
						'name'     => 'TEXT',
						'type'     => 'string',
						'required' => true,
					),
				),
				'named'      => array(
					array(
						'name' => 'URL',
						'type' => 'url',
					),
					array(
						'name' => 'HTML',
						'type' => 'url',
					),
					array(
						'name' => 'A',
						'type' => 'string',
					),
					array(
						'name' => 'TITLE',
						'type' => 'string',
					),
				),
			),
		);
	}

	public function validate( array $arguments, array $flags, RenderContext $context ): array {
		$result = parent::validate( $arguments, $flags, $context );
		$aux    = (string) ( $result['arguments']['A'] ?? $arguments['A'] ?? '' );
		if ( str_starts_with( strtoupper( $aux ), 'AD:' ) ) {
			$result['ok']            = false;
			$result['diagnostics'][] = array(
				'severity' => 'error',
				'code'     => 'E_UNSAFE_LINK',
				'message'  => 'Address-eval links (AD:) are not executed.',
			);
		}

		$anchors = $arguments['_anchors'] ?? null;
		if ( is_array( $anchors ) && preg_match( '/^(AN|MN):(.*)$/i', trim( $aux ), $match ) ) {
			$id = Html::anchor_id( trim( $match[2] ) );
			if ( ! isset( $anchors[ $id ] ) ) {
				$result['diagnostics'][] = array(
					'severity' => 'warning',
					'code'     => 'W_MISSING_TARGET',
					'message'  => sprintf( 'No $AN$ or $MK$ named "%s" in this document; the link renders as plain text.', trim( $match[2] ) ),
				);
			}
		}

		return $result;
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		$label   = (string) ( $arguments['TEXT'] ?? '' );
		$text    = Html::text( $label );
		$url     = (string) ( $arguments['URL'] ?? '' );
		$aux     = (string) ( $arguments['A'] ?? '' );
		$anchors = is_array( $arguments['_anchors'] ?? null ) ? $arguments['_anchors'] : null;
		$class   = self::flag( $flags, 'UL', true ) ? 'dolpress-lk' : 'dolpress-lk dolpress-lk--no-ul';

		if ( '' === $url ) {
			$url = (string) ( $arguments['HTML'] ?? '' );
		}

		// Natively a link with no A= uses its tag as the target.
		if ( '' === $url && '' === $aux && '' !== trim( $label ) && $this->could_be_target( $label, $anchors ) ) {
			$aux = $label;
		}

		if ( '' === $url && '' !== $aux ) {
			$url = $this->resolve_aux( $aux, $context, $anchors );
		}

		// In-page fragments are built from Html::anchor_id() and already safe;
		// everything else (including dolpress/resolve_link results) is escaped
		// as a URL, which also drops disallowed protocols.
		if ( '' !== $url && ! str_starts_with( $url, '#' ) ) {
			$url = esc_url( $url );
		}

		// -L: the entry does not behave as a link.
		if ( '' === $url || ! self::flag( $flags, 'L', true ) ) {
			return $this->el( 'span', $text, array( 'class' => $class . ' dolpress-lk--plain' ) );
		}

		$plain = str_starts_with( strtoupper( $aux ), 'PI:' )
			|| str_starts_with( strtoupper( $aux ), 'PF:' )
			|| str_starts_with( strtoupper( $aux ), 'PL:' );

		return $this->el(
			'a',
			$text,
			array(
				'class' => $plain ? $class . ' dolpress-lk--plain' : $class,
				'href'  => $url,
				'title' => (string) ( $arguments['TITLE'] ?? '' ),
				'rel'   => str_starts_with( $url, '#' ) || ( function_exists( 'home_url' ) && str_starts_with( $url, home_url() ) )
					? ''
					: 'noopener noreferrer nofollow',
			)
		);
	}

	/**
	 * A tag-only link is only resolved when it names an in-document target or
	 * looks like a slug/path, so prose such as "Read more" costs no query.
	 *
	 * @param array<string, true>|null $anchors
	 */
	private function could_be_target( string $label, ?array $anchors ): bool {
		if ( null !== $anchors && isset( $anchors[ Html::anchor_id( $label ) ] ) ) {
			return true;
		}

		return 1 === preg_match( '/^[A-Za-z]{2}:\S|^[a-z0-9][a-z0-9_\/-]*$/', trim( $label ) );
	}

	/**
	 * @param array<string, true>|null $anchors Base ids of in-document targets,
	 *                                          or null when unknown.
	 */
	private function resolve_aux( string $aux, RenderContext $context, ?array $anchors ): string {
		$aux    = trim( $aux );
		$type   = '';
		$rest   = $aux;
		$prefix = preg_match( '/^([A-Za-z]{2}):(.*)$/', $aux, $match );
		if ( $prefix ) {
			$type = strtoupper( $match[1] );
			$rest = $match[2];
		}

		$filtered = apply_filters( 'dolpress/resolve_link', null, '' === $type ? 'FI' : $type, $rest, $context );
		if ( is_string( $filtered ) && '' !== $filtered ) {
			return $filtered;
		}

		if ( in_array( $type, array( 'BF', 'DN', 'HI' ), true ) ) {
			return '';
		}

		// AN: names an anchor; MN: (natively a manual page for a symbol) names
		// an $AN$ or $MK$ in this document. A missing target renders as text.
		if ( 'AN' === $type || 'MN' === $type ) {
			$id = Html::anchor_id( trim( $rest ) );
			if ( null !== $anchors && ! isset( $anchors[ $id ] ) ) {
				return '';
			}
			return '#' . $id;
		}

		// A bare name that matches an in-document target links to it before
		// it is tried as a post slug.
		if ( '' === $type && '' !== $rest && null !== $anchors && isset( $anchors[ Html::anchor_id( $rest ) ] ) ) {
			return '#' . Html::anchor_id( $rest );
		}

		if ( '' === $type ) {
			$type = 'FI';
		}

		$parts  = array_map( 'trim', explode( ',', $rest ) );
		$target = $parts[0];
		$extra  = $parts[1] ?? '';

		if ( in_array( $type, array( 'FI', 'FA', 'FF', 'FL', 'PI', 'PF', 'PL' ), true ) ) {
			$url = $this->url_for_target( $target, $context );
			if ( '' === $url ) {
				return '';
			}
			if ( 'FA' === $type ) {
				$url .= '#' . Html::anchor_id( $extra );
			} elseif ( 'FL' === $type || 'PL' === $type ) {
				$url .= '#L' . preg_replace( '/[^0-9]/', '', $extra );
			} elseif ( ( 'FF' === $type || 'PF' === $type ) && '' !== $extra ) {
				$url .= '#:~:text=' . rawurlencode( $extra );
			}

			return $url;
		}

		return '';
	}

	private function url_for_target( string $target, RenderContext $context ): string {
		$target = trim( $target );
		if ( '' === $target ) {
			return '';
		}

		if ( is_numeric( $target ) ) {
			$id = (int) $target;
			if ( $context->can_view_post( $id ) ) {
				return (string) get_permalink( $id );
			}
			if ( $context->can_view_attachment( $id ) ) {
				return (string) wp_get_attachment_url( $id );
			}

			return '';
		}

		// Slug lookups hit the database; spend the document query budget.
		if ( ! $context->consume_query() ) {
			return '';
		}
		// A post with this slug may be published later.
		$context->note_dependency( 'post', 0 );

		if ( function_exists( 'get_page_by_path' ) ) {
			$page = get_page_by_path( sanitize_title( $target ) );
			if ( $page instanceof \WP_Post && $context->can_view_post( $page->ID ) ) {
				return (string) get_permalink( $page );
			}
		}

		if ( function_exists( 'get_posts' ) ) {
			$found = get_posts(
				array(
					'name'           => sanitize_title( $target ),
					'post_type'      => 'any',
					'post_status'    => 'publish',
					'posts_per_page' => 1,
					'no_found_rows'  => true,
				)
			);
			$match = $found[0] ?? null;
			if ( $match instanceof \WP_Post && $context->can_view_post( $match->ID ) ) {
				return (string) get_permalink( $match );
			}
		}

		return '';
	}
}

final class ButtonCommand extends AbstractCommand {
	public function __construct( private readonly ActionRegistry $actions ) {}

	public function code(): string {
		return 'BT';
	}

	public function definition(): array {
		return array(
			'code'      => 'BT',
			'label'     => 'Button',
			'help'      => 'Button mapped to an allowlisted action. Native default flags are +X +B +T: -B drops the border; +X (send <ESC> to leave the menu) and +T (has a tag) are accepted without web effect.',
			'group'     => 'presentation',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$BT,"Back to top",ACTION="top"$' ),
			'schema'    => array(
				'flags'      => array( 'X', 'B', 'T' ),
				'positional' => array(
					array(
						'name'     => 'TEXT',
						'type'     => 'string',
						'required' => true,
					),
				),
				'named'      => array(
					array(
						'name'    => 'ACTION',
						'type'    => 'string',
						'default' => 'top',
					),
					array(
						'name' => 'LE',
						'type' => 'string',
					),
					array(
						'name' => 'URL',
						'type' => 'url',
					),
					array(
						'name' => 'AN',
						'type' => 'string',
					),
				),
			),
		);
	}

	public function validate( array $arguments, array $flags, RenderContext $context ): array {
		$result = parent::validate( $arguments, $flags, $context );
		$action = ActionRegistry::sanitise_name( (string) ( $result['arguments']['ACTION'] ?? 'top' ) );
		if ( '' === $action || ! $this->actions->is_allowed( $action ) ) {
			$result['ok']            = false;
			$result['diagnostics'][] = array(
				'severity' => 'error',
				'code'     => 'E_BAD_ACTION',
				'message'  => 'Action is not allowlisted.',
			);
		}

		return $result;
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		$action = ActionRegistry::sanitise_name( (string) ( $arguments['ACTION'] ?? 'top' ) );
		if ( '' === $action || ! $this->actions->is_live( $action, $context ) ) {
			return Html::text( (string) ( $arguments['TEXT'] ?? 'Button' ) );
		}

		$attrs = array(
			'type'                 => 'button',
			'class'                => self::flag( $flags, 'B', true ) ? 'dolpress-bt' : 'dolpress-bt dolpress-bt--borderless',
			'data-dolpress-action' => $action,
		);
		if ( 'url' === $action && ! empty( $arguments['URL'] ) ) {
			$attrs['data-dolpress-url'] = (string) $arguments['URL'];
		}
		if ( 'jump' === $action && ! empty( $arguments['AN'] ) ) {
			$attrs['data-dolpress-target'] = Html::anchor_id( (string) $arguments['AN'] );
		}
		if ( ! empty( $arguments['LE'] ) ) {
			$attrs['data-dolpress-le'] = (string) $arguments['LE'];
		}

		return $this->el( 'button', Html::text( (string) ( $arguments['TEXT'] ?? 'Button' ) ), $attrs );
	}
}

final class TreeCommand extends AbstractCommand {
	public function code(): string {
		return 'TR';
	}

	public function definition(): array {
		return array(
			'code'      => 'TR',
			'label'     => 'Tree section',
			'help'      => 'Collapsible tree branch. Close with $/TR$ or native $ID$ indent scope. Native default flags are +TR +C +CA +UL +T: trees start collapsed (-C or OPEN=1 starts open), the title is underlined (-UL drops it), and -CA or -TR makes a fixed, always-open section. +T is accepted (the title is the tag).',
			'group'     => 'presentation',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'paired'    => true,
			'examples'  => array( '$TR,TITLE="Details"$Hidden$/TR$', '$TR,"Branch"$ $ID,2$Body$ID,-2$', '$TR-C,"Open branch"$$ID,2$Body$ID,-2$' ),
			'schema'    => array(
				'flags'      => array( 'OPEN', 'C', 'CA', 'TR', 'UL', 'T' ),
				'positional' => array(
					array(
						'name'    => 'TITLE',
						'type'    => 'string',
						'default' => 'Section',
					),
				),
				'named'      => array(
					array(
						'name'    => 'TITLE',
						'type'    => 'string',
						'default' => 'Section',
					),
					array(
						'name'    => 'OPEN',
						'type'    => 'bool',
						'default' => false,
					),
				),
			),
		);
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		// Native trees start collapsed (+C by default); -C or OPEN starts open,
		// an explicit +C wins over OPEN.
		$open = ! empty( $arguments['OPEN'] ) || in_array( 'OPEN', $flags, true ) || in_array( '-C', $flags, true );
		if ( in_array( 'C', $flags, true ) || in_array( '+C', $flags, true ) ) {
			$open = false;
		}

		$title_class = self::flag( $flags, 'UL', true ) ? 'dolpress-tr__title' : 'dolpress-tr__title dolpress-tr__title--no-ul';
		$title       = Html::text( (string) ( $arguments['TITLE'] ?? 'Section' ) );
		$inner       = (string) ( $arguments['_children'] ?? '' );
		$body_class  = empty( $arguments['_indented'] ) ? 'dolpress-tr__body' : 'dolpress-tr__body dolpress-tr__body--id';

		// -CA (not collapsable) or -TR (not a tree): a fixed section.
		if ( ! self::flag( $flags, 'CA', true ) || ! self::flag( $flags, 'TR', true ) ) {
			return sprintf(
				'<div class="dolpress-tr dolpress-tr--static"><div class="%s">%s</div><div class="%s">%s</div></div>',
				esc_attr( $title_class ),
				$title,
				esc_attr( $body_class ),
				$inner
			);
		}

		return sprintf(
			'<details class="dolpress-tr"%s><summary class="%s">%s</summary><div class="%s">%s</div></details>',
			$open ? ' open' : '',
			esc_attr( $title_class ),
			$title,
			esc_attr( $body_class ),
			$inner
		);
	}
}

final class ImageCommand extends AbstractCommand {
	public function code(): string {
		return 'IM';
	}

	public function definition(): array {
		return array(
			'code'      => 'IM',
			'label'     => 'Image',
			'help'      => 'WordPress attachment image.',
			'group'     => 'media',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$IM,ID=12,SIZE="large",ALT="Logo"$' ),
			'schema'    => array(
				'flags'      => array(),
				'positional' => array(),
				'named'      => array(
					array(
						'name'     => 'ID',
						'type'     => 'int',
						'required' => true,
						'min'      => 1,
					),
					array(
						'name'    => 'SIZE',
						'type'    => 'enum',
						'choices' => array( 'thumbnail', 'medium', 'large', 'full' ),
						'default' => 'large',
					),
					array(
						'name' => 'ALT',
						'type' => 'string',
					),
					array(
						'name' => 'CAPTION',
						'type' => 'string',
					),
					array(
						'name'    => 'LINK',
						'type'    => 'enum',
						'choices' => array( 'none', 'file', 'attachment' ),
						'default' => 'none',
					),
					array(
						'name' => 'CLASS',
						'type' => 'string',
					),
					array(
						'name'    => 'DECORATIVE',
						'type'    => 'bool',
						'default' => false,
					),
				),
			),
		);
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		$id = (int) ( $arguments['ID'] ?? 0 );
		if ( $id < 1 || ! $context->can_view_attachment( $id ) || ! $context->consume_media() ) {
			return '';
		}

		$context->note_dependency( 'attachment', $id );
		$size = (string) ( $arguments['SIZE'] ?? 'large' );
		$html = wp_get_attachment_image(
			$id,
			$size,
			false,
			array(
				'class' => 'dolpress-im' . ( ! empty( $arguments['CLASS'] ) && preg_match( '/^[a-zA-Z0-9_-]+$/', (string) $arguments['CLASS'] ) ? ' ' . $arguments['CLASS'] : '' ),
				'alt'   => ! empty( $arguments['DECORATIVE'] ) ? '' : (string) ( $arguments['ALT'] ?? get_post_meta( $id, '_wp_attachment_image_alt', true ) ),
			)
		);

		if ( '' === $html ) {
			return '';
		}

		$link = (string) ( $arguments['LINK'] ?? 'none' );
		if ( 'file' === $link ) {
			$url  = wp_get_attachment_url( $id );
			$html = $url ? '<a class="dolpress-im-link" href="' . esc_url( $url ) . '">' . $html . '</a>' : $html;
		} elseif ( 'attachment' === $link ) {
			$url  = get_attachment_link( $id );
			$html = $url ? '<a class="dolpress-im-link" href="' . esc_url( $url ) . '">' . $html . '</a>' : $html;
		}

		$caption = (string) ( $arguments['CAPTION'] ?? '' );
		if ( '' !== $caption ) {
			$html = '<figure class="dolpress-im-figure">' . $html . '<figcaption>' . Html::text( $caption ) . '</figcaption></figure>';
		}

		return $html;
	}
}

final class RuleCommand extends AbstractCommand {
	public function code(): string {
		return 'HR';
	}

	public function definition(): array {
		return array(
			'code'      => 'HR',
			'label'     => 'Horizontal rule',
			'help'      => 'Thematic break.',
			'group'     => 'presentation',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$HR$' ),
			'schema'    => array(
				'flags'      => array(),
				'positional' => array(),
				'named'      => array(),
			),
		);
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		return '<hr class="dolpress-hr" />';
	}
}
