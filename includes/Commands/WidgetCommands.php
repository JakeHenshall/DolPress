<?php
/**
 * DolDoc form and data widgets bound to allowlisted post meta.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Commands;

use Nought\DolPress\Rendering\Html;
use Nought\DolPress\Rendering\RenderContext;
use Nought\DolPress\Support\BinStore;
use Nought\DolPress\Support\SettingsRepository;

/**
 * Helpers shared by the field widgets ($DA$, $CB$, $LS$).
 */
final class FieldForm {
	/**
	 * Id of the form that saves a document's fields. Fields carry a matching
	 * form="" attribute so they need not be nested inside that form, which
	 * lets other forms (such as $WC,MODE=form$) sit between them.
	 */
	public static function id( int $post_id ): string {
		return 'dolpress-form-' . $post_id;
	}

	/**
	 * form="" and disabled attributes for a field control (leading spaces).
	 */
	public static function control_attrs( RenderContext $context ): string {
		if ( ! $context->can_edit() ) {
			return ' disabled';
		}

		return $context->post_id > 0 ? ' form="' . esc_attr( self::id( $context->post_id ) ) . '"' : '';
	}

	/**
	 * Visible label when there is one, otherwise a screen-reader label.
	 */
	public static function label( string $visible, string $fallback, string $class ): string {
		if ( '' !== $visible ) {
			return '<span class="' . $class . '__label">' . Html::text( $visible ) . '</span> ';
		}

		return '<span class="screen-reader-text">' . Html::text( $fallback ) . '</span>';
	}

	/**
	 * Tells the author why a field shows nothing.
	 *
	 * @param array{ok: bool, arguments: array<string, mixed>, diagnostics: list<array<string, mixed>>} $result
	 * @return array{ok: bool, arguments: array<string, mixed>, diagnostics: list<array<string, mixed>>}
	 */
	public static function check_key( array $result, SettingsRepository $settings ): array {
		$key = (string) ( $result['arguments']['KEY'] ?? '' );
		if ( '' !== $key && empty( $result['arguments']['BI'] ) && ! $settings->is_meta_key_allowed( $key ) ) {
			$result['diagnostics'][] = array(
				'severity' => 'warning',
				'code'     => 'W_META_KEY',
				'message'  => sprintf( 'Nothing is shown because "%s" is not an allowed meta key. An administrator can add it in Settings > DolPress.', $key ),
			);
		}

		return $result;
	}

	/**
	 * Stored meta value; '' when unset or there is no post.
	 */
	public static function stored( RenderContext $context, string $key ): mixed {
		if ( $context->post_id < 1 || ! function_exists( 'get_post_meta' ) ) {
			return '';
		}

		return get_post_meta( $context->post_id, $key, true );
	}
}

final class DataCommand extends AbstractCommand {
	/** Native default field length (LEN=64). */
	public const DEFAULT_LEN = 64;

	/** Widest the input is drawn, in characters; LEN still caps the value. */
	private const MAX_SIZE = 64;

	public function __construct( private readonly SettingsRepository $settings ) {}

	public function code(): string {
		return 'DA';
	}

	public function definition(): array {
		return array(
			'code'      => 'DA',
			'label'     => 'Data field',
			'help'      => 'Form field bound to an allowlisted public meta key. A= is the native print/scan format: text before the first % conversion is the visible label (TEXT overrides it), text after it a suffix, and %d/%i/%u make a number field. LEN= caps the length (native default 64). Flags +P, +TRM, +DL, +DRT describe HolyC memory layout and +RD/+UD live refresh of a variable; they are accepted and have no web effect (the field always shows the stored value and edits as you type).',
			'group'     => 'widget',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$DA,KEY="subtitle",A="Subtitle:%s"$', '$DA,KEY="year",A="Year:%d",LEN=4$' ),
			'schema'    => array(
				'flags'      => array( 'TRM', 'P', 'RD', 'UD', 'DL', 'DRT', 'T', '-TRM', '-P', '-DL', '-DRT', '-T' ),
				'positional' => array(
					array(
						'name' => 'TEXT',
						'type' => 'string',
					),
				),
				'named'      => array(
					array(
						'name'     => 'KEY',
						'type'     => 'string',
						'required' => true,
					),
					array(
						'name'    => 'A',
						'type'    => 'string',
						'default' => '%s',
					),
					array(
						'name'    => 'LEN',
						'type'    => 'int',
						'min'     => 1,
						'max'     => 500,
						'default' => self::DEFAULT_LEN,
					),
				),
			),
		);
	}

	/**
	 * Splits a native format string into label, conversion and suffix.
	 *
	 * @return array{label: string, conversion: string, suffix: string}
	 */
	public static function parse_format( string $format ): array {
		if ( ! preg_match( '/^(.*?)%[-+ 0#]*\d*(?:\.\d+)?(?:h[\d*]*)?([a-zA-Z])(.*)$/s', $format, $m ) ) {
			return array(
				'label'      => trim( $format ),
				'conversion' => 's',
				'suffix'     => '',
			);
		}

		return array(
			'label'      => trim( $m[1] ),
			'conversion' => $m[2],
			'suffix'     => trim( $m[3] ),
		);
	}

	public function validate( array $arguments, array $flags, RenderContext $context ): array {
		return FieldForm::check_key( parent::validate( $arguments, $flags, $context ), $this->settings );
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		$key = (string) ( $arguments['KEY'] ?? '' );
		if ( ! $this->settings->is_meta_key_allowed( $key ) ) {
			return '';
		}

		$raw   = FieldForm::stored( $context, $key );
		$value = is_scalar( $raw ) ? (string) $raw : '';
		$context->note_dependency( 'meta', $key );

		$len    = (int) ( $arguments['LEN'] ?? self::DEFAULT_LEN );
		$format = self::parse_format( (string) ( $arguments['A'] ?? '%s' ) );
		$text   = trim( (string) ( $arguments['TEXT'] ?? '' ) );
		$label  = in_array( '-T', $flags, true ) ? '' : ( '' !== $text ? $text : $format['label'] );

		// Integer conversions map to a number field, unless the stored value
		// is not a number (a number field would show it blank and save it lost).
		$number = in_array( $format['conversion'], array( 'd', 'i', 'u' ), true ) && ( '' === $value || is_numeric( $value ) );
		$sizing = $number ? '' : sprintf( ' maxlength="%d" size="%d"', $len, min( $len, self::MAX_SIZE ) );

		return sprintf(
			'<label class="dolpress-da">%s<input type="%s" name="%s" value="%s"%s class="dolpress-da__input"%s />%s</label>',
			FieldForm::label( $label, $key, 'dolpress-da' ),
			$number ? 'number' : 'text',
			esc_attr( $key ),
			esc_attr( $value ),
			$sizing,
			FieldForm::control_attrs( $context ),
			'' === $format['suffix'] ? '' : ' <span class="dolpress-da__suffix">' . Html::text( $format['suffix'] ) . '</span>'
		);
	}
}

final class CheckBoxCommand extends AbstractCommand {
	public function __construct( private readonly SettingsRepository $settings ) {}

	public function code(): string {
		return 'CB';
	}

	public function definition(): array {
		return array(
			'code'      => 'CB',
			'label'     => 'Checkbox',
			'help'      => 'Boolean field bound to an allowlisted public meta key. +C starts it checked until a value is saved. -T hides the visible label (it stays for screen readers). +CA (it is a check box), +P and +DRT (HolyC memory layout) and +RD/+UD (live refresh) are native defaults accepted with no web effect.',
			'group'     => 'widget',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$CB,"Agree",KEY="agree"$', '$CB+C,"Subscribe",KEY="subscribe"$' ),
			'schema'    => array(
				'flags'      => array( 'CA', 'P', 'T', 'DRT', 'C', 'RD', 'UD', '-CA', '-P', '-T', '-DRT', '-C' ),
				'positional' => array(
					array(
						'name'    => 'TEXT',
						'type'    => 'string',
						'default' => '',
					),
				),
				'named'      => array(
					array(
						'name'     => 'KEY',
						'type'     => 'string',
						'required' => true,
					),
				),
			),
		);
	}

	public function validate( array $arguments, array $flags, RenderContext $context ): array {
		return FieldForm::check_key( parent::validate( $arguments, $flags, $context ), $this->settings );
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		$key = (string) ( $arguments['KEY'] ?? '' );
		if ( ! $this->settings->is_meta_key_allowed( $key ) ) {
			return '';
		}

		$raw     = FieldForm::stored( $context, $key );
		$checked = '' === $raw || null === $raw || false === $raw
			? in_array( 'C', $flags, true )
			: in_array( strtolower( (string) ( is_scalar( $raw ) ? $raw : '' ) ), array( '1', 'true', 'yes', 'on' ), true );

		$context->note_dependency( 'meta', $key );
		$text  = (string) ( $arguments['TEXT'] ?? '' );
		$label = '' === $text ? $key : $text;
		$label = in_array( '-T', $flags, true )
			? '<span class="screen-reader-text">' . Html::text( $label ) . '</span>'
			: Html::text( $label );

		return sprintf(
			'<label class="dolpress-cb"><input type="checkbox" name="%s" value="1"%s%s /> %s</label>',
			esc_attr( $key ),
			$checked ? ' checked' : '',
			FieldForm::control_attrs( $context ),
			$label
		);
	}
}

final class ListCommand extends AbstractCommand {
	public function __construct( private readonly SettingsRepository $settings ) {}

	public function code(): string {
		return 'LS';
	}

	public function definition(): array {
		return array(
			'code'      => 'LS',
			'label'     => 'List picker',
			'help'      => 'Select from a comma-separated define list into allowlisted meta. TEXT gives it a visible label; -T keeps the label for screen readers only. +LS (it is a list), +P and +DRT (HolyC memory layout) are native defaults accepted with no web effect.',
			'group'     => 'widget',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$LS,"Size",KEY="size",D="S,M,L"$' ),
			'schema'    => array(
				'flags'      => array( 'LS', 'P', 'T', 'DRT', '-LS', '-P', '-T', '-DRT' ),
				'positional' => array(
					array(
						'name' => 'TEXT',
						'type' => 'string',
					),
				),
				'named'      => array(
					array(
						'name'     => 'KEY',
						'type'     => 'string',
						'required' => true,
					),
					array(
						'name'     => 'D',
						'type'     => 'string',
						'required' => true,
					),
				),
			),
		);
	}

	public function validate( array $arguments, array $flags, RenderContext $context ): array {
		return FieldForm::check_key( parent::validate( $arguments, $flags, $context ), $this->settings );
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		$key = (string) ( $arguments['KEY'] ?? '' );
		if ( ! $this->settings->is_meta_key_allowed( $key ) ) {
			return '';
		}

		$choices = array_filter( array_map( 'trim', explode( ',', (string) ( $arguments['D'] ?? '' ) ) ), static fn( string $choice ): bool => '' !== $choice );
		if ( array() === $choices ) {
			return '';
		}

		$raw     = FieldForm::stored( $context, $key );
		$current = is_scalar( $raw ) ? (string) $raw : '';
		if ( '' !== $current && ! in_array( $current, $choices, true ) ) {
			// Otherwise the browser selects the first choice, and saving any
			// other field would overwrite the stored value with it.
			array_unshift( $choices, $current );
		}

		$context->note_dependency( 'meta', $key );
		$opts = '';
		foreach ( $choices as $choice ) {
			$sel   = $choice === $current ? ' selected' : '';
			$opts .= '<option value="' . esc_attr( $choice ) . '"' . $sel . '>' . Html::text( $choice ) . '</option>';
		}

		$text  = trim( (string) ( $arguments['TEXT'] ?? '' ) );
		$label = FieldForm::label( in_array( '-T', $flags, true ) ? '' : $text, '' === $text ? $key : $text, 'dolpress-ls' );

		return '<label class="dolpress-ls">' . $label . '<select name="' . esc_attr( $key ) . '"' . FieldForm::control_attrs( $context ) . '>' . $opts . '</select></label>';
	}
}

final class MenuValCommand extends AbstractCommand {
	public function __construct( private readonly ActionRegistry $actions ) {}

	public function code(): string {
		return 'MU';
	}

	public function definition(): array {
		return array(
			'code'      => 'MU',
			'label'     => 'Menu value',
			'help'      => 'Clickable menu item mapped to an allowlisted action. LE= is the value the item returns natively; it is sent to plugin macros as payload.value. Flags as $MA$: +X/+Q close the enclosing dialog, popover or tree, -UL drops the underline, +PU opens a url in a new window or confirms other actions. toggle-source and preview only work in the editor.',
			'group'     => 'widget',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$MU,"Top",ACTION="top"$', '$MU,"Large",ACTION="pick-size",LE="3"$' ),
			'schema'    => array(
				'flags'      => array( 'X', 'UL', 'T', 'PU', 'Q', '-X', '-UL', '-T' ),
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

		return $this->actions->check_action( $result, (string) ( $result['arguments']['ACTION'] ?? 'top' ) );
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		$action = ActionRegistry::sanitise_name( (string) ( $arguments['ACTION'] ?? 'top' ) );
		if ( '' === $action || ! $this->actions->is_live( $action, $context ) ) {
			return Html::text( (string) ( $arguments['TEXT'] ?? '' ) );
		}

		$attrs = ActionRegistry::button_attrs( $action, 'dolpress-mu', $arguments, $flags );
		if ( ! $this->actions->is_builtin( $action ) && isset( $arguments['LE'] ) && '' !== (string) $arguments['LE'] ) {
			$attrs['data-dolpress-le'] = (string) $arguments['LE'];
		}

		return $this->el( 'button', Html::text( (string) ( $arguments['TEXT'] ?? '' ) ), $attrs );
	}
}

final class HexCommand extends AbstractCommand {
	/** Most bytes shown; the rest is summarised in a trailing line. */
	public const MAX_BYTES = 1024;

	private const ROW = 16;

	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly BinStore $bins
	) {}

	public function code(): string {
		return 'HX';
	}

	public function definition(): array {
		return array(
			'code'      => 'HX',
			'label'     => 'Hex viewer',
			'help'      => sprintf( 'Read-only hex and ASCII view of an allowlisted meta blob or document bin, 16 bytes a row. Shows at most %d bytes. Offsets always start at zero (native +Z); -Z would show memory addresses, which a web page has none of, and +P (dereference) has no web meaning, so both are accepted and ignored.', self::MAX_BYTES ),
			'group'     => 'widget',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$HX,BI=1$', '$HX,KEY="payload"$' ),
			'schema'    => array(
				'flags'      => array( 'P', 'Z', '-P', '-Z' ),
				'positional' => array(),
				'named'      => array(
					array(
						'name' => 'KEY',
						'type' => 'string',
					),
					array(
						'name' => 'BI',
						'type' => 'int',
						'min'  => 1,
						'max'  => 999,
					),
				),
			),
		);
	}

	public function validate( array $arguments, array $flags, RenderContext $context ): array {
		return FieldForm::check_key( parent::validate( $arguments, $flags, $context ), $this->settings );
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		$data = '';
		if ( ! empty( $arguments['BI'] ) ) {
			$bin  = $this->bins->get( $context->post_id, (int) $arguments['BI'] );
			$data = is_array( $bin ) ? (string) $bin['data'] : '';
			$context->note_dependency( 'bin', (int) $arguments['BI'] );
		} elseif ( ! empty( $arguments['KEY'] ) ) {
			$key = (string) $arguments['KEY'];
			if ( ! $this->settings->is_meta_key_allowed( $key ) ) {
				return '';
			}
			$raw  = $context->post_id > 0 && function_exists( 'get_post_meta' ) ? get_post_meta( $context->post_id, $key, true ) : '';
			$data = is_scalar( $raw ) ? (string) $raw : '';
			$context->note_dependency( 'meta', $key );
		}

		if ( '' === $data ) {
			return '';
		}

		return '<pre class="dolpress-hx" tabindex="0">' . Html::text( self::dump( $data ) ) . '</pre>';
	}

	/**
	 * Classic offset / hex / ASCII dump, capped at MAX_BYTES.
	 */
	public static function dump( string $data ): string {
		$total = strlen( $data );
		$bytes = substr( $data, 0, self::MAX_BYTES );
		$rows  = array();
		foreach ( str_split( $bytes, self::ROW ) as $index => $chunk ) {
			$hex    = str_pad( implode( ' ', str_split( strtoupper( bin2hex( $chunk ) ), 2 ) ), self::ROW * 3 - 1 );
			$ascii  = preg_replace( '/[^\x20-\x7E]/', '.', $chunk ) ?? '';
			$rows[] = sprintf( '%04X: %s  %s', $index * self::ROW, $hex, $ascii );
		}
		if ( $total > self::MAX_BYTES ) {
			$rows[] = sprintf( '… %d more bytes not shown', $total - self::MAX_BYTES );
		}

		return implode( "\n", $rows );
	}
}
