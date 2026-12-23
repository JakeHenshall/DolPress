<?php
/**
 * Sprite, song, and optional HTML-code commands.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Commands;

use Nought\DolPress\Rendering\Html;
use Nought\DolPress\Rendering\RenderContext;
use Nought\DolPress\Sprites\Decoder;
use Nought\DolPress\Support\BinStore;
use Nought\DolPress\Support\SettingsRepository;

final class SpriteCommand extends AbstractCommand {
	/** Largest attachment read as a sprite. */
	private const MAX_FILE_BYTES = 262144;

	public function __construct(
		private readonly BinStore $bins,
		private readonly Decoder $decoder
	) {}

	public function code(): string {
		return 'SP';
	}

	public function definition(): array {
		return array(
			'code'      => 'SP',
			'label'     => 'Sprite',
			'help'      => 'Embedded sprite from a document bin, rendered as SVG. The tag (TEXT, else the bin tag) is a caption; natively the sprite is drawn after its tag, so the caption comes first. +FST draws the sprite from the start of the tag, so the caption overlays its top-left corner. -T hides the caption; +DD (do not draw) hides the sprite.',
			'group'     => 'media',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$SP,BI=1$' ),
			'schema'    => array(
				'flags'      => array( 'T', 'DD', 'FST', '-T' ),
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
						'min'  => 1,
						'max'  => 999,
					),
					array(
						'name' => 'BP',
						'type' => 'string',
					),
					array(
						'name' => 'TAG',
						'type' => 'string',
					),
				),
			),
		);
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		if ( in_array( 'DD', $flags, true ) ) {
			return '';
		}

		$bin = null;
		if ( ! empty( $arguments['BI'] ) ) {
			$bin = $this->bins->get( $context->post_id, (int) $arguments['BI'] );
		} elseif ( ! empty( $arguments['TAG'] ) ) {
			$bin = $this->bins->get_by_tag( $context->post_id, (string) $arguments['TAG'] );
		} elseif ( ! empty( $arguments['BP'] ) ) {
			$bin = $this->import_ptr( (string) $arguments['BP'], $context );
		}

		if ( ! is_array( $bin ) ) {
			return '';
		}

		$context->note_dependency( 'bin', (int) $bin['num'] );
		$name = trim( (string) ( $arguments['TEXT'] ?? $bin['tag'] ) );
		$tag  = in_array( '-T', $flags, true ) ? '' : Html::text( $name );
		$svg  = str_replace(
			' role="img" aria-label="Sprite"',
			' role="img" aria-label="' . esc_attr( '' === $name ? __( 'Sprite', 'dolpress' ) : $name ) . '"',
			$this->decoder->to_svg( (string) $bin['data'] )
		);
		if ( '' === $tag ) {
			return $svg;
		}

		return in_array( 'FST', $flags, true )
			? '<figure class="dolpress-sp-figure dolpress-sp-figure--fst">' . $svg . '<figcaption>' . $tag . '</figcaption></figure>'
			: '<figure class="dolpress-sp-figure"><figcaption>' . $tag . '</figcaption>' . $svg . '</figure>';
	}

	/**
	 * @return array{num: int, tag: string, data: string}|null
	 */
	private function import_ptr( string $ptr, RenderContext $context ): ?array {
		$parts = array_map( 'trim', explode( ',', $ptr ) );
		$id    = is_numeric( $parts[0] ) ? (int) $parts[0] : 0;
		if ( $id < 1 || ! $context->can_view_attachment( $id ) || ! $context->consume_media() ) {
			return null;
		}

		$path = function_exists( 'get_attached_file' ) ? get_attached_file( $id ) : false;
		if ( ! is_string( $path ) || ! is_readable( $path ) || (int) filesize( $path ) > self::MAX_FILE_BYTES ) {
			return null;
		}

		$data = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local attachment path from get_attached_file(), not a remote URL.
		if ( ! is_string( $data ) || strlen( $data ) > self::MAX_FILE_BYTES ) {
			return null;
		}

		$context->note_dependency( 'attachment', $id );

		return array(
			'num'  => $id,
			'tag'  => (string) ( $parts[1] ?? '' ),
			'data' => $data,
		);
	}
}

final class SongCommand extends AbstractCommand {
	/** Longest note string kept. */
	public const MAX_LENGTH = 2000;

	public function code(): string {
		return 'SO';
	}

	public function definition(): array {
		return array(
			'code'      => 'SO',
			'label'     => 'Song',
			'help'      => 'TempleOS Play() note string played in the browser. Notes A-G with b (flat) or # (sharp); a digit sets the octave (middle C is 4); w h q e s set whole to sixteenth durations, t makes it a triplet (2/3) and . dotted (1.5x), all persistent; ( ties into the next note; M3/4 sets the meter; other letters are rests. Tempo is 2.5 quarter notes a second. With A= the quoted text is the button label (natively the tag); without it the quoted text is the notes. -T uses the generic label.',
			'group'     => 'media',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$SO,"Scale",A="4qCDEFGAB5C"$', '$SO,A="5eDC4BA5qD4G"$' ),
			'schema'    => array(
				'flags'      => array( 'T', '-T' ),
				'positional' => array(
					array(
						'name' => 'NOTES',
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
		$aux   = trim( (string) ( $arguments['A'] ?? '' ) );
		$tag   = trim( (string) ( $arguments['NOTES'] ?? '' ) );
		$notes = self::clean( '' !== $aux ? $aux : $tag );
		if ( '' === $notes ) {
			return '';
		}

		$label = '' !== $aux && '' !== $tag && ! in_array( '-T', $flags, true ) ? $tag : __( 'Play song', 'dolpress' );

		return sprintf(
			'<button type="button" class="dolpress-so" aria-pressed="false" data-dolpress-song="%s">%s</button>',
			esc_attr( $notes ),
			esc_html( $label )
		);
	}

	/**
	 * Keeps the characters Play() understands: note and rest letters, octave
	 * digits, b and #, duration letters, ( ties, meter slashes and spaces.
	 */
	public static function clean( string $notes ): string {
		$notes = preg_replace( '/[^A-Z0-9#b(\/.whqest ]/', '', $notes ) ?? '';

		return substr( trim( $notes ), 0, self::MAX_LENGTH );
	}
}

final class HtmlCodeCommand extends AbstractCommand {
	public function __construct( private readonly SettingsRepository $settings ) {}

	public function code(): string {
		return 'HC';
	}

	public function definition(): array {
		return array(
			'code'      => 'HC',
			'label'     => 'HTML code',
			'help'      => 'Kses-filtered HTML. Disabled until enabled in settings.',
			'group'     => 'layout',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$HC,"<strong>Note</strong>"$' ),
			'schema'    => array(
				'flags'      => array( 'T' ),
				'positional' => array(
					array(
						'name' => 'HTML',
						'type' => 'string',
					),
				),
				'named'      => array(
					array(
						'name' => 'HTML',
						'type' => 'string',
					),
				),
			),
		);
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		if ( ! $this->settings->html_code_enabled() ) {
			return '';
		}

		$html = (string) ( $arguments['HTML'] ?? '' );

		// The document allowlist also permits forms and inputs, for DolPress's own
		// fields. Authors get what WordPress lets them put in a post.
		return '<div class="dolpress-hc">' . wp_kses_post( $html ) . '</div>';
	}
}
