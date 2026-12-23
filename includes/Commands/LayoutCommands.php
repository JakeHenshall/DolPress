<?php
/**
 * DolDoc layout and document-chrome commands.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Commands;

use Nought\DolPress\Rendering\Html;
use Nought\DolPress\Rendering\RenderContext;
use Nought\DolPress\Rendering\StyleState;

final class LayoutCommand extends AbstractCommand {
	/**
	 * @param list<string>             $flags
	 * @param list<array<string, mixed>> $positional
	 * @param list<array<string, mixed>> $named
	 * @param list<string>             $examples
	 */
	public function __construct(
		private readonly string $code,
		private readonly string $label,
		private readonly string $help,
		private readonly array $flags = array(),
		private readonly array $positional = array(),
		private readonly array $named = array(),
		private readonly array $examples = array(),
		private readonly string $markup = ''
	) {}

	public function code(): string {
		return $this->code;
	}

	public function definition(): array {
		return array(
			'code'      => $this->code,
			'label'     => $this->label,
			'help'      => $this->help,
			'group'     => 'layout',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => $this->examples,
			'schema'    => array(
				'flags'      => $this->flags,
				'positional' => $this->positional,
				'named'      => $this->named,
			),
		);
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		return $this->markup;
	}
}

final class AnchorCommand extends AbstractCommand {
	public function code(): string {
		return 'AN';
	}

	public function definition(): array {
		return array(
			'code'      => 'AN',
			'label'     => 'Anchor',
			'help'      => 'Named in-document target for links.',
			'group'     => 'layout',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$AN,A="intro"$' ),
			'schema'    => array(
				'flags'      => array( 'T' ),
				'positional' => array(
					array(
						'name' => 'LABEL',
						'type' => 'string',
					),
				),
				'named'      => array(
					array(
						'name' => 'A',
						'type' => 'string',
					),
				),
			),
		);
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		$label = (string) ( $arguments['A'] ?? $arguments['LABEL'] ?? '' );
		$id    = self::allocate( $label, $context );

		return $this->el(
			'span',
			'',
			array(
				'id'    => $id,
				'class' => 'dolpress-an',
			)
		);
	}

	/**
	 * Allocates a document-unique id for an anchor or marker element. The
	 * first target with a given label keeps the base slug; repeats are
	 * suffixed so the DOM never contains duplicate ids. Links and jump
	 * buttons intentionally keep resolving to the base slug, i.e. the first
	 * target with that label.
	 */
	public static function allocate( string $label, RenderContext $context ): string {
		$base = self::id_for( $label );
		if ( ! isset( $context->anchor_ids[ $base ] ) ) {
			$context->anchor_ids[ $base ] = 1;
			return $base;
		}

		$n  = ++$context->anchor_ids[ $base ];
		$id = $base . '-' . $n;
		while ( isset( $context->anchor_ids[ $id ] ) ) {
			$id = $base . '-' . ( ++$context->anchor_ids[ $base ] );
		}
		$context->anchor_ids[ $id ] = 1;

		return $id;
	}

	public static function id_for( string $label ): string {
		return Html::anchor_id( $label );
	}
}

/**
 * $MK$: a named, visible marker. Natively MK is the editor's internal
 * find/replace position marker; on the web it is a link target that can
 * carry a label. It shares the anchor id scheme, so A="MN:name",
 * A="AN:name" and a bare A="name" all link to it.
 */
final class MarkerCommand extends AbstractCommand {
	public function code(): string {
		return 'MK';
	}

	public function definition(): array {
		return array(
			'code'      => 'MK',
			'label'     => 'Marker',
			'help'      => 'Named marker: renders its text with a stable id (the same scheme as $AN$) so $LK$ links with A="MN:name", A="AN:name" or a bare A="name" jump to it. A= names it; otherwise the text does.',
			'group'     => 'layout',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$MK,"Colours"$', '$MK,"See below",A="colours"$' ),
			'schema'    => array(
				'flags'      => array( 'T' ),
				'positional' => array(
					array(
						'name' => 'TEXT',
						'type' => 'string',
					),
				),
				'named'      => array(
					array(
						'name' => 'A',
						'type' => 'string',
					),
				),
			),
		);
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		$text  = (string) ( $arguments['TEXT'] ?? '' );
		$label = (string) ( $arguments['A'] ?? '' );
		if ( '' === trim( $label ) ) {
			$label = '' !== trim( $text ) ? $text : 'marker';
		}

		return $this->el(
			'span',
			Html::text( $text ),
			array(
				'id'    => AnchorCommand::allocate( $label, $context ),
				'class' => 'dolpress-mk',
			)
		);
	}
}

/**
 * $CM$: cursor movement. Natively it moves the text cursor LE columns and
 * RE rows (DocRecalc.HC). In flowing HTML a downward move becomes line
 * breaks and a sideways move becomes horizontal space (negative overlaps,
 * as natively); +LX makes the column absolute from the left margin after
 * a downward move.
 */
final class CursorMoveCommand extends AbstractCommand {
	private const MAX_ROWS = 20;

	public function code(): string {
		return 'CM';
	}

	public function definition(): array {
		return array(
			'code'      => 'CM',
			'label'     => 'Cursor movement',
			'help'      => 'Moves the following text LE columns right (negative: left) and RE rows down. -LE or -RE drops that part. +LX counts the column from the left margin. Moves up (negative RE) and the native +CX/+RX/+MRX/+TY/+CY/+BY/+PRY anchors have no flowing-HTML equivalent: upward moves are ignored and the anchors are treated as relative.',
			'group'     => 'layout',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$CM,4,0$', '$CM+LX,LE=3,RE=2$' ),
			'schema'    => array(
				'flags'      => array( 'LE', 'RE', 'LX', 'CX', 'RX', 'MRX', 'TY', 'CY', 'BY', 'PRY' ),
				'positional' => array(
					array(
						'name'    => 'LE',
						'type'    => 'int',
						'min'     => -200,
						'max'     => 200,
						'default' => 0,
					),
					array(
						'name'    => 'RE',
						'type'    => 'int',
						'min'     => -200,
						'max'     => 200,
						'default' => 0,
					),
				),
				'named'      => array(
					array(
						'name' => 'LE',
						'type' => 'int',
						'min'  => -200,
						'max'  => 200,
					),
					array(
						'name' => 'RE',
						'type' => 'int',
						'min'  => -200,
						'max'  => 200,
					),
				),
			),
		);
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		$x    = self::flag( $flags, 'LE', true ) ? (int) ( $arguments['LE'] ?? 0 ) : 0;
		$y    = self::flag( $flags, 'RE', true ) ? (int) ( $arguments['RE'] ?? 0 ) : 0;
		$rows = min( self::MAX_ROWS, max( 0, $y ) );
		$html = str_repeat( '<br class="dolpress-cm-br" />', $rows );

		if ( 0 !== $x ) {
			$html .= $this->el(
				'span',
				'',
				array(
					'class' => 'dolpress-cm',
					'style' => 'margin-inline-start:' . StyleState::columns( $x ),
				)
			);
		}

		return $html;
	}
}

/**
 * $HD$/$FO$: natively the page header (top margin) and footer (bottom
 * margin), in lines. A web document is one page, so the renderer hoists the
 * band to the top or bottom of the document; an optional tag is shown in it.
 */
final class BandCommand extends AbstractCommand {
	public function __construct( private readonly string $which ) {}

	public function code(): string {
		return $this->which;
	}

	public function definition(): array {
		$header = 'HD' === $this->which;

		return array(
			'code'      => $this->which,
			'label'     => $header ? 'Header' : 'Footer',
			'help'      => $header
				? 'Header band: N blank lines reserved at the top of the document (native top margin), optionally holding text. Placed at the top wherever it appears.'
				: 'Footer band: N blank lines reserved at the bottom of the document (native bottom margin), optionally holding text. Placed at the bottom wherever it appears.',
			'group'     => 'layout',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$' . $this->which . ',2$', '$' . $this->which . ',1,"' . ( $header ? 'The Temple Times' : 'Written in HolyC' ) . '"$' ),
			'schema'    => array(
				'flags'      => array( 'H', 'T' ),
				'positional' => array(
					array(
						'name'    => 'N',
						'type'    => 'int',
						'min'     => 0,
						'max'     => 20,
						'default' => 1,
					),
					array(
						'name' => 'TEXT',
						'type' => 'string',
					),
				),
				'named'      => array(
					array(
						'name' => 'N',
						'type' => 'int',
						'min'  => 0,
						'max'  => 20,
					),
					array(
						'name' => 'T',
						'type' => 'string',
					),
				),
			),
		);
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		$lines = (int) ( $arguments['N'] ?? 1 );
		$text  = (string) ( $arguments['TEXT'] ?? $arguments['T'] ?? '' );
		if ( 0 === $lines && '' === trim( $text ) ) {
			return '';
		}

		$tag = 'HD' === $this->which ? 'header' : 'footer';

		return $this->el(
			$tag,
			Html::text( $text ),
			array(
				'class' => 'dolpress-' . strtolower( $this->which ),
				'style' => $lines > 0 ? 'min-height:' . $lines . 'lh' : '',
			)
		);
	}
}

/**
 * $IB$/$IS$: natively tell the HolyC compiler to insert a pointer to (IB)
 * or the size of (IS) a binary item stored with the document. Nothing is
 * compiled on the web, so only the optional tag is shown; a "<1>" style tag
 * shows the BI= number, as the native editor keeps it in step.
 */
final class BinRefCommand extends AbstractCommand {
	public function __construct( private readonly string $which ) {}

	public function code(): string {
		return $this->which;
	}

	public function definition(): array {
		$size = 'IS' === $this->which;

		return array(
			'code'      => $this->which,
			'label'     => $size ? 'Insert binary size' : 'Insert binary',
			'help'      => ( $size
				? 'Natively inserts the size of bin BI= into compiled HolyC.'
				: 'Natively inserts a pointer to bin BI= (usually a sprite) into compiled HolyC.' )
				. ' Nothing is compiled on the web: only the tag text is shown, with "<N>" replaced by the BI= number.',
			'group'     => 'media',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$' . $this->which . ',"<1>",BI=1$' ),
			'schema'    => array(
				'flags'      => array( 'T' ),
				'positional' => array(
					array(
						'name' => 'TEXT',
						'type' => 'string',
					),
				),
				'named'      => array(
					array(
						'name' => 'BI',
						'type' => 'int',
						'min'  => 0,
						'max'  => 65535,
					),
					array(
						'name' => 'BP',
						'type' => 'string',
					),
					array(
						'name' => 'T',
						'type' => 'string',
					),
				),
			),
		);
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		$text = (string) ( $arguments['TEXT'] ?? $arguments['T'] ?? '' );
		if ( '' === $text ) {
			return '';
		}

		if ( isset( $arguments['BI'] ) ) {
			$text = (string) preg_replace( '/^<\d*>$/', '<' . (int) $arguments['BI'] . '>', $text );
		}

		return $this->el( 'span', Html::text( $text ), array( 'class' => 'dolpress-' . strtolower( $this->which ) ) );
	}
}

/**
 * $ER$: natively generated in place of a command that failed to parse. The
 * author sees it in the editor and preview; visitors see nothing.
 */
final class ErrorCommand extends AbstractCommand {
	public function code(): string {
		return 'ER';
	}

	public function definition(): array {
		return array(
			'code'      => 'ER',
			'label'     => 'Error',
			'help'      => 'Error marker (natively generated for a broken command). Shown error-styled in the editor and preview only; hidden from visitors.',
			'group'     => 'layout',
			'cacheable' => true,
			'public'    => false,
			'preview'   => true,
			'examples'  => array( '$ER,"Bad command"$' ),
			'schema'    => array(
				'flags'      => array( 'T' ),
				'positional' => array(
					array(
						'name' => 'TEXT',
						'type' => 'string',
					),
				),
				'named'      => array(
					array(
						'name' => 'T',
						'type' => 'string',
					),
				),
			),
		);
	}

	public function validate( array $arguments, array $flags, RenderContext $context ): array {
		$result                  = parent::validate( $arguments, $flags, $context );
		$result['diagnostics'][] = array(
			'severity' => 'warning',
			'code'     => 'W_ERROR_MARKER',
			'message'  => 'The document contains an $ER$ error marker; visitors do not see it.',
		);

		return $result;
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		if ( ! $context->is_editor && ! $context->is_preview ) {
			return '';
		}

		$text = (string) ( $arguments['TEXT'] ?? $arguments['T'] ?? '' );

		return $this->el(
			'span',
			Html::text( '' !== $text ? $text : 'Error' ),
			array(
				'class' => 'dolpress-er',
				'role'  => 'note',
			)
		);
	}
}

final class IndentCommand extends AbstractCommand {
	public function code(): string {
		return 'ID';
	}

	public function definition(): array {
		return array(
			'code'      => 'ID',
			'label'     => 'Indent',
			'help'      => 'Indent following lines by DELTA columns (negative: back out). +LX sets an absolute indent. A positive indent right after $TR$ opens the tree body and the matching negative one closes it. +H holds it through $CL$.',
			'group'     => 'layout',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$ID,2$', '$ID,-2$' ),
			'schema'    => array(
				'flags'      => array( 'LX', 'H' ),
				'positional' => array(
					array(
						'name'    => 'DELTA',
						'type'    => 'int',
						'min'     => -16,
						'max'     => 16,
						'default' => 0,
					),
				),
				'named'      => array(
					array(
						'name' => 'DELTA',
						'type' => 'int',
						'min'  => -16,
						'max'  => 16,
					),
				),
			),
		);
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		return '';
	}
}
