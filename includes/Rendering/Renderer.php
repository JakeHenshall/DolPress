<?php
/**
 * Authoritative frontend renderer.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Rendering;

use Nought\DolPress\Commands\FieldForm;
use Nought\DolPress\Contracts\CommandRegistryInterface;
use Nought\DolPress\Contracts\ParserInterface;
use Nought\DolPress\Contracts\RendererInterface;
use Nought\DolPress\Parser\Codes;
use Nought\DolPress\Parser\CommandNode;
use Nought\DolPress\Parser\Diagnostic;
use Nought\DolPress\Parser\Node;
use Nought\DolPress\Parser\TextNode;
use Nought\DolPress\Support\SettingsRepository;

final class Renderer implements RendererInterface {
	private const ALIGN_FLAGS = array( 'CX', 'L', 'R', 'LX', 'RX' );

	/**
	 * State commands that change line layout.
	 */
	private const LAYOUT_CODES = array( 'ID', 'LM', 'RM' );

	/**
	 * Commands that resolve in-document targets and receive the anchor list.
	 */
	private const TARGET_AWARE = array( 'LK', 'BT' );

	/**
	 * Native commands accepted as explicit no-ops on the web. Each is noted
	 * once per document in the editor and preview.
	 */
	private const NOOP_NOTES = array(
		'PL' => '$PL$ (page length) has no effect on the web: a page is not split into fixed-length printed pages.',
		'CU' => '$CU$ (saved cursor position) has no effect on the web: it only positions the TempleOS editor cursor.',
	);

	public function __construct(
		private readonly ParserInterface $parser,
		private readonly CommandRegistryInterface $commands,
		private readonly SettingsRepository $settings
	) {}

	public function render( string $source, RenderContext $context ): RenderResult {
		$started              = microtime( true );
		$context->query_limit = (int) $this->settings->get( 'max_query_count', 10 );
		$context->media_limit = (int) $this->settings->get( 'max_media_count', 40 );
		$parsed               = $this->parser->parse( $source );
		$diagnostics          = $parsed->diagnostics;
		$style                = new StyleState();
		$style->doc->anchors  = $this->collect_anchors( $parsed->document->children );
		$html                 = $this->nodes( $parsed->document->children, $context, $diagnostics, $style );
		$max_ms               = (int) $this->settings->get( 'max_render_ms', 1500 );
		if ( ( microtime( true ) - $started ) * 1000 > $max_ms ) {
			$diagnostics[] = new Diagnostic( 'warning', 'W_RENDER_SLOW', 'Render exceeded the time budget.', 1, 1, 0, 0 );
		}

		// Only people who can save the fields get a form and a Save button;
		// visitors see the stored values read-only.
		// The fields join this form through their form="" attribute instead of
		// being nested in it, so another form in the document ($WC,MODE=form$)
		// never ends up inside it.
		if ( $style->doc->has_form && $context->post_id > 0 && $context->can_edit() ) {
			$html .= sprintf(
				'<form id="%s" class="dolpress-form" method="post" data-dolpress-post="%d"><button type="submit" class="dolpress-form__submit" data-dolpress-action="submit-form">%s</button></form>',
				esc_attr( FieldForm::id( $context->post_id ) ),
				$context->post_id,
				esc_html__( 'Save fields', 'dolpress' )
			);
		}

		// $HD$/$FO$ set the page's top and bottom bands; a web document is one
		// page, so the bands are hoisted to its start and end.
		$html = $style->doc->header . $html . $style->doc->footer;

		$html = $context->post_id > 0
			? sprintf( '<div class="dolpress-document" data-dolpress-post="%d">%s</div>', $context->post_id, $html )
			: '<div class="dolpress-document">' . $html . '</div>';
		$html = $context->fill( Html::kses( $html ) );
		$html = (string) apply_filters( 'dolpress/rendered_html', $html, $context );

		if ( ! $style->doc->cacheable ) {
			$context->forbid_cache();
		}

		return new RenderResult( $html, $diagnostics, $context->dependencies, $context->is_cacheable() );
	}

	/**
	 * Collects the base ids of every $AN$ and $MK$ target so links can point
	 * at targets that appear later in the document.
	 *
	 * @param list<Node> $nodes
	 * @return array<string, true>
	 */
	private function collect_anchors( array $nodes ): array {
		$found = array();
		foreach ( $nodes as $node ) {
			if ( ! $node instanceof CommandNode ) {
				continue;
			}
			$code = strtoupper( $node->code );
			if ( 'AN' === $code || 'MK' === $code ) {
				$args  = $node->named_arguments();
				$label = (string) ( $args['A'] ?? $args['_0'] ?? '' );
				if ( '' !== trim( $label ) ) {
					$found[ Html::anchor_id( $label ) ] = true;
				}
			}
			if ( array() !== $node->children ) {
				$found += $this->collect_anchors( $node->children );
			}
		}

		return $found;
	}

	/**
	 * Renders a node list. Inline output accumulates into lines that become
	 * paragraphs at $CR$ (or at a layout change on a new source line); each
	 * line carries the indent and margins that were active when it started,
	 * so ID/LM/RM move whole lines rather than just their first character.
	 *
	 * @param list<Node> $nodes
	 * @param list<Diagnostic> $diagnostics
	 */
	private function nodes( array $nodes, RenderContext $context, array &$diagnostics, StyleState $style ): string {
		$html          = '';
		$inline        = '';
		$line_attr     = ''; // Layout of the open line, captured when it starts.
		$after_newline = true;

		$flush = static function () use ( &$html, &$inline, &$line_attr ): void {
			$trimmed   = trim( $inline );
			$attr      = $line_attr;
			$inline    = '';
			$line_attr = '';
			if ( '' === $trimmed ) {
				return;
			}
			$html .= '<p' . $attr . '>' . $trimmed . '</p>';
		};

		$append = static function ( string $chunk ) use ( &$inline, &$line_attr, $style ): void {
			if ( '' === $inline ) {
				$line_attr = $style->block_attr();
			}
			$inline .= $chunk;
		};

		foreach ( $nodes as $node ) {
			if ( $node instanceof TextNode ) {
				$text = $this->collapse_text( $node->value );
				if ( '' !== $text ) {
					$append( $style->wrap( $text ) );
				} elseif ( '' !== $node->value && '' !== $inline ) {
					// Whitespace between two inline commands still separates them.
					$inline .= ' ';
				}
				if ( '' !== $node->value ) {
					$after_newline = 1 === preg_match( '/\R[ \t]*$/', $node->value );
				}
				continue;
			}

			if ( ! $node instanceof CommandNode ) {
				continue;
			}

			$code = strtoupper( $node->code );
			if ( 'CR' === $code ) {
				$flush();
				$after_newline = true;
				continue;
			}

			// A layout change on a fresh source line starts a new line box;
			// mid-line it takes effect from the next line, as natively.
			if ( in_array( $code, self::LAYOUT_CODES, true ) && $after_newline && '' !== trim( $inline ) ) {
				$flush();
			}

			$chunk = $this->command_html( $node, $context, $diagnostics, $style );
			if ( '' === $chunk ) {
				continue;
			}
			$after_newline = false;

			if ( $this->is_block( $node ) ) {
				$flush();
				$html .= $style->wrap_block( $chunk );
				continue;
			}

			$append( $style->wrap_inline( $chunk ) );
		}

		$flush();

		return $html;
	}

	/**
	 * @param list<Diagnostic> $diagnostics
	 */
	private function command_html( CommandNode $node, RenderContext $context, array &$diagnostics, StyleState $style ): string {
		if ( $node->malformed || $node->unknown ) {
			return $this->unknown( $node, $context );
		}

		$command = $this->commands->get( $node->code );
		if ( ! $command ) {
			return $this->unknown( $node, $context );
		}

		$code  = strtoupper( $node->code );
		$named = $node->named_arguments();
		if ( in_array( $code, self::TARGET_AWARE, true ) ) {
			$named['_anchors'] = $style->doc->anchors;
		}

		$validated = $command->validate( $named, $node->flags, $context );
		foreach ( $validated['diagnostics'] as $item ) {
			$diagnostics[] = $this->diagnostic( $node, (string) $item['severity'], (string) $item['code'], (string) $item['message'] );
		}

		if ( ! $validated['ok'] ) {
			return $this->unknown( $node, $context );
		}

		$arguments = $validated['arguments'];
		if ( in_array( $code, self::TARGET_AWARE, true ) ) {
			$arguments['_anchors'] = $style->doc->anchors;
		}

		if ( in_array( $code, Codes::STATE, true ) ) {
			$this->apply_state( $code, $arguments, $node->flags, $style );
			if ( isset( self::NOOP_NOTES[ $code ] ) ) {
				$this->note_once( $node, $code, self::NOOP_NOTES[ $code ], $context, $style, $diagnostics );
			}
			return '';
		}

		if ( isset( self::NOOP_NOTES[ $code ] ) ) {
			$this->note_once( $node, $code, self::NOOP_NOTES[ $code ], $context, $style, $diagnostics );
		}

		if ( array() !== $node->children ) {
			$arguments['_children'] = $this->nodes( $node->children, $context, $diagnostics, $style->for_child() );
			$arguments['_indented'] = $this->starts_with_indent( $node->children );
		}

		$definition = $command->definition();
		if ( array_key_exists( 'cacheable', $definition ) && ! $definition['cacheable'] ) {
			$style->doc->cacheable = false;
		}

		try {
			$html = $command->render( $arguments, $node->flags, $context );
		} catch ( \Throwable $exception ) {
			$diagnostics[] = $this->diagnostic( $node, 'error', 'E_RENDER', 'Command failed to render.' );
			return $this->unknown( $node, $context );
		}

		if ( '' !== $html && in_array( $code, array( 'DA', 'CB', 'LS' ), true ) ) {
			$style->doc->has_form = true;
		}

		if ( 'HD' === $code || 'FO' === $code ) {
			if ( 'HD' === $code ) {
				$style->doc->header .= $html;
			} else {
				$style->doc->footer .= $html;
			}
			return '';
		}

		return $html;
	}

	/**
	 * @param list<Node> $children
	 */
	private function starts_with_indent( array $children ): bool {
		foreach ( $children as $child ) {
			if ( $child instanceof TextNode && '' === trim( $child->value ) ) {
				continue;
			}
			return $child instanceof CommandNode && 'ID' === strtoupper( $child->code );
		}

		return false;
	}

	/**
	 * Emits an info diagnostic once per document, in the editor and preview
	 * only, for commands that are accepted but have no web effect.
	 *
	 * @param list<Diagnostic> $diagnostics
	 */
	private function note_once( CommandNode $node, string $code, string $message, RenderContext $context, StyleState $style, array &$diagnostics ): void {
		if ( ! ( $context->is_editor || $context->is_preview ) || isset( $style->doc->noted[ $code ] ) ) {
			return;
		}

		$style->doc->noted[ $code ] = true;
		$diagnostics[]              = $this->diagnostic( $node, 'info', 'I_NO_WEB_EFFECT', $message );
	}

	private function diagnostic( CommandNode $node, string $severity, string $code, string $message ): Diagnostic {
		return new Diagnostic( $severity, $code, $message, $node->line, $node->column, $node->offset, $node->length );
	}

	/**
	 * Applies a state command, following DocRecalc.HC: FG/BG with no colour
	 * revert to the defaults FD/BD set; FD/BD set both the default and the
	 * current colour; toggles take 1/0 (no value flips); ID is relative
	 * unless +LX; +H on any of these protects it from a later $CL$.
	 *
	 * @param array<string, mixed> $arguments
	 * @param list<string>         $flags
	 */
	private function apply_state( string $code, array $arguments, array $flags, StyleState $style ): void {
		$colour = isset( $arguments['COLOR'] ) && '' !== (string) $arguments['COLOR'] ? strtolower( (string) $arguments['COLOR'] ) : null;
		$n      = (int) ( $arguments['N'] ?? $arguments['DELTA'] ?? 0 );
		$on     = isset( $arguments['ON'] ) ? (bool) $arguments['ON'] : null;

		if ( in_array( 'H', $flags, true ) && 'CL' !== $code ) {
			$style->hold( $code );
		}

		switch ( $code ) {
			case 'FG':
				$style->fg = $colour ?? $style->fd;
				$style->pt = false;
				break;
			case 'BG':
				$style->bg = $colour ?? $style->bd;
				break;
			case 'FD':
				$style->fd = $colour;
				$style->fg = $colour;
				$style->pt = false;
				break;
			case 'BD':
				$style->bd = $colour;
				$style->bg = $colour;
				break;
			case 'UL':
				$style->ul = $on ?? ! $style->ul;
				break;
			case 'IV':
				$style->iv = $on ?? ! $style->iv;
				break;
			case 'HL':
				$style->hl = $on ?? ! $style->hl;
				break;
			case 'WW':
				$style->ww = $on ?? ! $style->ww;
				break;
			case 'BK':
				$style->bk = $on ?? ! $style->bk;
				break;
			case 'PT':
				$style->pt = true;
				break;
			case 'CL':
				$style->clear( in_array( 'H', $flags, true ) );
				break;
			case 'ID':
				$style->indent = in_array( 'LX', $flags, true ) ? max( 0, $n ) : max( 0, $style->indent + $n );
				break;
			case 'LM':
				$style->lm = max( 0, $n );
				break;
			case 'RM':
				$style->rm    = $n > 0 ? $n : null;
				$style->rm_wr = in_array( 'WR', $flags, true );
				break;
			case 'PL':
				$style->pl = $n;
				break;
			case 'SX':
				$style->sx = $n;
				break;
			case 'SY':
				$style->sy = $n;
				break;
			default:
				break;
		}
	}

	private function is_block( Node $node ): bool {
		if ( ! $node instanceof CommandNode ) {
			return false;
		}

		$code = strtoupper( $node->code );
		if ( in_array( $code, Codes::BLOCK, true ) ) {
			return true;
		}

		if ( 'TX' === $code ) {
			return array() !== array_intersect( $node->flags, self::ALIGN_FLAGS )
				|| is_numeric( $node->named_arguments()['H'] ?? null );
		}

		return false;
	}

	private function collapse_text( string $value ): string {
		$collapsed = preg_replace( '/[ \t]*\R[ \t]*/', ' ', str_replace( array( "\r\n", "\r" ), "\n", $value ) );
		$collapsed = is_string( $collapsed ) ? $collapsed : $value;

		if ( '' === trim( $collapsed ) ) {
			return '';
		}

		return Html::text( $collapsed );
	}

	private function unknown( CommandNode $node, RenderContext $context ): string {
		$behaviour = (string) $this->settings->get( 'public_invalid_command', 'hide' );
		if ( $context->is_editor || $context->is_preview ) {
			return '<span class="dolpress-diagnostic" title="' . esc_attr( $node->code ) . '">' . Html::text( $node->raw ) . '</span>';
		}

		if ( 'escape' === $behaviour ) {
			return '<span class="dolpress-unknown">' . Html::text( $node->raw ) . '</span>';
		}

		return '';
	}
}
