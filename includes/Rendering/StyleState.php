<?php
/**
 * DolDoc-like attribute stack for following text.
 *
 * Mirrors the per-entry settings DocRecalc.HC carries from one entry to the
 * next: current and default colours, attribute toggles, pixel shifts and the
 * line layout (indent, margins). Text attributes are applied to inline runs
 * by wrap()/wrap_inline(); layout is applied to whole lines and blocks by
 * block_attr()/wrap_block(), because a CSS margin on an inline span would
 * only move the first line.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Rendering;

final class StyleState {
	/**
	 * Native DOC_COLOR_PMT: the colour following a $PT$ prompt marker.
	 */
	public const PROMPT_COLOUR = 'green';

	/**
	 * Properties that $CL$ resets. Each maps to the state commands that set
	 * it, so a command carrying +H (hold) can protect its properties.
	 */
	private const CLEARABLE = array(
		'fg'     => array( 'FG', 'FD' ),
		'bg'     => array( 'BG', 'BD' ),
		'fd'     => array( 'FD' ),
		'bd'     => array( 'BD' ),
		'ul'     => array( 'UL' ),
		'iv'     => array( 'IV' ),
		'hl'     => array( 'HL' ),
		'ww'     => array( 'WW' ),
		'bk'     => array( 'BK' ),
		'pt'     => array( 'PT' ),
		'indent' => array( 'ID' ),
		'sx'     => array( 'SX' ),
		'sy'     => array( 'SY' ),
		'lm'     => array( 'LM' ),
		'rm'     => array( 'RM' ),
		'rm_wr'  => array( 'RM' ),
		'pl'     => array( 'PL' ),
	);

	public ?string $fg = null;
	public ?string $bg = null;
	/** Default foreground set by $FD$; $FG$ with no colour reverts to it. */
	public ?string $fd = null;
	/** Default background set by $BD$; $BG$ with no colour reverts to it. */
	public ?string $bd = null;
	public bool $ul    = false;
	public bool $iv    = false;
	public bool $hl    = false;
	public bool $ww    = true;
	public bool $bk    = false;
	/** Following text is user-prompt text ($PT$). */
	public bool $pt    = false;
	public int $indent = 0;
	public int $sx     = 0;
	public int $sy     = 0;
	public ?int $lm    = null;
	public ?int $rm    = null;
	/** $RM+WR$: right margin counted from the right edge instead of the left. */
	public bool $rm_wr = false;
	public ?int $pl    = null;

	/**
	 * Commands whose effect was set with +H (hold) and survives a plain $CL$.
	 *
	 * @var list<string>
	 */
	public array $held = array();

	/**
	 * Per-document state shared by every clone (tree bodies render with a
	 * cloned style, but forms, hoisted header/footer bands and cacheability
	 * belong to the whole document).
	 */
	public DocumentState $doc;

	public function __construct() {
		$this->doc = new DocumentState();
	}

	/**
	 * A copy for a nested body (tree contents): keeps text attributes but
	 * starts layout at zero, because the body's container is already placed
	 * at the parent's indent.
	 */
	public function for_child(): self {
		$child         = clone $this;
		$child->indent = 0;
		$child->lm     = null;
		$child->rm     = null;
		$child->rm_wr  = false;

		return $child;
	}

	/**
	 * Records that a state command carried +H.
	 */
	public function hold( string $code ): void {
		if ( ! in_array( $code, $this->held, true ) ) {
			$this->held[] = $code;
		}
	}

	/**
	 * $CL$: reset everything earlier commands set, except properties set by
	 * commands marked +H. $CL+H$ clears held properties too.
	 */
	public function clear( bool $clear_holds ): void {
		$fresh = new self();
		foreach ( self::CLEARABLE as $prop => $codes ) {
			if ( ! $clear_holds && array() !== array_intersect( $codes, $this->held ) ) {
				continue;
			}
			$this->{$prop} = $fresh->{$prop};
		}

		if ( $clear_holds ) {
			$this->held = array();
		}
	}

	/**
	 * Whether no text attribute is active (layout does not count).
	 */
	public function is_plain(): bool {
		return array() === $this->text_classes() && array() === $this->shift_style();
	}

	/**
	 * Wraps a text run. Always emits a run span so the editor can map runs.
	 */
	public function wrap( string $html ): string {
		if ( '' === $html ) {
			return '';
		}

		return $this->span( array_merge( array( 'dolpress-run' ), $this->text_classes() ), $this->shift_style(), $html );
	}

	/**
	 * Wraps inline command output (links, buttons, text spans, macros) so it
	 * picks up the active colour and attributes. Returns it unchanged when no
	 * attribute is active.
	 */
	public function wrap_inline( string $html ): string {
		if ( '' === $html || $this->is_plain() ) {
			return $html;
		}

		return $this->span( array_merge( array( 'dolpress-run', 'dolpress-run--cmd' ), $this->text_classes() ), $this->shift_style(), $html );
	}

	/**
	 * Wraps block command output (trees, forms, sprites, images) in a block
	 * container carrying the active colours and the line layout. Pixel shifts
	 * only move text natively, so they are not applied to blocks.
	 */
	public function wrap_block( string $html ): string {
		$classes = $this->text_classes();
		$layout  = $this->layout_style();
		if ( '' === $html || ( array() === $classes && array() === $layout ) ) {
			return $html;
		}

		$attr = ' class="' . esc_attr( implode( ' ', array_merge( array( 'dolpress-block' ), $classes ) ) ) . '"';
		if ( array() !== $layout ) {
			$attr .= ' style="' . esc_attr( implode( ';', $layout ) ) . '"';
		}

		return '<div' . $attr . '>' . $html . '</div>';
	}

	/**
	 * Attribute string for a line (paragraph) container: indent and margins.
	 */
	public function block_attr(): string {
		$layout = $this->layout_style();
		if ( array() === $layout ) {
			return '';
		}

		return ' class="dolpress-line" style="' . esc_attr( implode( ';', $layout ) ) . '"';
	}

	/**
	 * @return list<string>
	 */
	private function text_classes(): array {
		$class = array();

		if ( $this->pt ) {
			$class[] = 'dolpress-pt dolpress-fg dolpress-colour-' . self::PROMPT_COLOUR;
		} elseif ( null !== $this->fg ) {
			$class[] = 'dolpress-fg dolpress-colour-' . strtolower( $this->fg );
		}
		if ( null !== $this->bg ) {
			$class[] = 'dolpress-bg dolpress-bg-' . strtolower( $this->bg );
		}
		if ( $this->ul ) {
			$class[] = 'dolpress-ul';
		}
		if ( $this->iv ) {
			$class[] = 'dolpress-iv';
		}
		if ( $this->hl ) {
			$class[] = 'dolpress-hl';
		}
		if ( $this->bk ) {
			$class[] = 'dolpress-bk';
		}
		if ( ! $this->ww ) {
			$class[] = 'dolpress-nowrap';
		}

		return $class;
	}

	/**
	 * @return list<string>
	 */
	private function shift_style(): array {
		if ( 0 === $this->sx && 0 === $this->sy ) {
			return array();
		}

		return array( 'position:relative;left:' . $this->sx . 'px;top:' . $this->sy . 'px' );
	}

	/**
	 * A margin in character columns. Documents are written for an 80-column
	 * screen, so a deep margin always leaves room for text on a narrow one.
	 */
	public static function columns( int $columns ): string {
		return $columns > 8 ? 'clamp(0px,100% - 12rem,' . $columns . 'ch)' : $columns . 'ch';
	}

	/**
	 * Native columns map to `ch`: LM is the absolute left margin, ID adds a
	 * relative indent on top of it, RM is the column the line wraps at
	 * (counted from the left edge, or from the right with +WR). On right-to-left
	 * sites both are mirrored, like the text.
	 *
	 * @return list<string>
	 */
	private function layout_style(): array {
		$style = array();
		$start = max( 0, (int) $this->lm ) + max( 0, $this->indent );
		if ( $start > 0 ) {
			$style[] = 'padding-inline-start:' . self::columns( $start );
		}
		if ( null !== $this->rm && $this->rm > 0 ) {
			$style[] = $this->rm_wr
				? 'padding-inline-end:' . self::columns( $this->rm )
				: 'max-width:' . ( $this->rm + 1 ) . 'ch';
		}

		return $style;
	}

	/**
	 * @param list<string> $class
	 * @param list<string> $style
	 */
	private function span( array $class, array $style, string $html ): string {
		$attr = ' class="' . esc_attr( implode( ' ', $class ) ) . '"';
		if ( array() !== $style ) {
			$attr .= ' style="' . esc_attr( implode( ';', $style ) ) . '"';
		}

		return '<span' . $attr . '>' . $html . '</span>';
	}
}

/**
 * State that belongs to the whole document rather than to a style scope.
 */
final class DocumentState {
	public bool $has_form = false;

	/** False once a command whose definition says 'cacheable' => false renders. */
	public bool $cacheable = true;

	/** Hoisted $HD$ band markup (placed at the top of the document). */
	public string $header = '';

	/** Hoisted $FO$ band markup (placed at the bottom of the document). */
	public string $footer = '';

	/**
	 * Base ids of every $AN$/$MK$ target in the document, collected before
	 * rendering so links can resolve forward references.
	 *
	 * @var array<string, true>
	 */
	public array $anchors = array();

	/**
	 * Info diagnostics already emitted, so each is reported once per document.
	 *
	 * @var array<string, true>
	 */
	public array $noted = array();
}
