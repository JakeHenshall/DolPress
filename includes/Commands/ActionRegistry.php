<?php
/**
 * Allowlisted document actions. Never evaluates HolyC or free-form code.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Commands;

use Nought\DolPress\Rendering\RenderContext;
use Nought\DolPress\Support\SettingsRepository;

final class ActionRegistry {
	public const BUILTINS = array(
		'top',
		'print',
		'toggle-source',
		'preview',
		'jump',
		'url',
		'toggle-tree',
		'submit-form',
	);

	/**
	 * Built-in actions that only mean something inside the DolPress editor:
	 * toggle-source flips the editor between source and rendered view, and
	 * preview opens the post being edited. Elsewhere they render as text.
	 */
	public const EDITOR_ONLY = array( 'toggle-source', 'preview' );

	/** Saves the document's fields, which only people who can edit it may do. */
	private const SAVE = 'submit-form';

	/**
	 * @var array<string, callable>
	 */
	private static array $hooks = array();

	/**
	 * Tag callbacks (native +TC): return the label a macro shows.
	 *
	 * @var array<string, callable>
	 */
	private static array $tag_hooks = array();

	public static function sanitise_name( string $name ): string {
		$name = strtolower( trim( $name ) );
		if ( ! preg_match( '/^[a-z0-9_-]{1,64}$/', $name ) ) {
			return '';
		}

		return $name;
	}

	public static function register( string $name, callable $callback ): void {
		$name = self::sanitise_name( $name );
		if ( '' === $name ) {
			return;
		}

		self::$hooks[ $name ] = $callback;
	}

	/**
	 * Registers a tag callback, the web form of native +TC (doc_e->tag_cb):
	 * `$MA,"Fallback",ACTION="top",TC="name"$` shows the callback's string.
	 * It runs at render time, so the text is cached with the document. The
	 * name must also be listed in the allowed macros setting.
	 *
	 * @param callable(int): string $callback Receives the post id.
	 */
	public static function register_tag( string $name, callable $callback ): void {
		$name = self::sanitise_name( $name );
		if ( '' !== $name ) {
			self::$tag_hooks[ $name ] = $callback;
		}
	}

	/**
	 * @return array<string, callable>
	 */
	public static function hooks(): array {
		return self::$hooks;
	}

	public function __construct( private readonly SettingsRepository $settings ) {}

	public function is_builtin( string $name ): bool {
		return in_array( strtolower( $name ), self::BUILTINS, true );
	}

	public function is_allowed( string $name ): bool {
		$name = self::sanitise_name( $name );
		if ( '' === $name ) {
			return false;
		}
		if ( $this->is_builtin( $name ) ) {
			return true;
		}

		$allowed = $this->settings->allowed_macros();

		return in_array( $name, $allowed, true ) && isset( self::$hooks[ $name ] );
	}

	/**
	 * Label from an allowlisted tag callback, or null when there is none.
	 */
	public function tag( string $name, int $post_id ): ?string {
		$name = self::sanitise_name( $name );
		if ( '' === $name || ! isset( self::$tag_hooks[ $name ] ) || ! in_array( $name, $this->settings->allowed_macros(), true ) ) {
			return null;
		}

		$label = ( self::$tag_hooks[ $name ] )( $post_id );

		return is_scalar( $label ) ? (string) $label : null;
	}

	/**
	 * Whether an action renders as a live control in this context. Plugin
	 * macros post to an editor-only endpoint and editor-only built-ins act on
	 * the editor, so both fall back to text elsewhere.
	 */
	public function is_live( string $name, RenderContext $context ): bool {
		if ( ! $this->is_allowed( $name ) ) {
			return false;
		}
		if ( ! $this->is_builtin( $name ) || self::SAVE === strtolower( $name ) ) {
			return $context->can_edit();
		}

		return $context->is_editor || ! in_array( strtolower( $name ), self::EDITOR_ONLY, true );
	}

	/**
	 * Button attributes shared by $MA$ and $MU$.
	 *
	 * Native flags: +X/+Q send <ESC>/<SHIFT-ESC> to leave the menu before the
	 * macro runs (+X is on by default because macros live in PersonalMenu).
	 * A web page is not a modal menu, so only an explicit +X or +Q closes the
	 * enclosing dialog, popover or tree. +UL (underline) is on by default;
	 * -UL turns it off. +PU runs natively in a pop-up task: a url opens in a
	 * new window, other actions ask for confirmation first.
	 *
	 * @param array<string, mixed> $arguments
	 * @param list<string>         $flags
	 * @return array<string, string>
	 */
	public static function button_attrs( string $action, string $class, array $arguments, array $flags ): array {
		$attrs = array(
			'type'                 => 'button',
			'class'                => $class . ( in_array( '-UL', $flags, true ) ? ' ' . $class . '--plain' : '' ),
			'data-dolpress-action' => $action,
		);
		if ( in_array( 'PU', $flags, true ) ) {
			$attrs['data-dolpress-confirm'] = '1';
		}
		if ( in_array( 'X', $flags, true ) || in_array( 'Q', $flags, true ) ) {
			$attrs['data-dolpress-close'] = '1';
		}
		if ( 'url' === $action && ! empty( $arguments['URL'] ) ) {
			$attrs['data-dolpress-url'] = (string) $arguments['URL'];
		}
		if ( 'jump' === $action && ! empty( $arguments['AN'] ) ) {
			$attrs['data-dolpress-target'] = AnchorCommand::id_for( (string) $arguments['AN'] );
		}

		return $attrs;
	}

	/**
	 * E_BAD_ACTION diagnostic shared by $MA$ and $MU$.
	 *
	 * @param array{ok: bool, arguments: array<string, mixed>, diagnostics: list<array<string, mixed>>} $result
	 * @return array{ok: bool, arguments: array<string, mixed>, diagnostics: list<array<string, mixed>>}
	 */
	public function check_action( array $result, string $action ): array {
		$action = self::sanitise_name( $action );
		if ( '' === $action || ! $this->is_allowed( $action ) ) {
			$result['ok']            = false;
			$result['diagnostics'][] = array(
				'severity' => 'error',
				'code'     => 'E_BAD_ACTION',
				'message'  => 'Macro action is not allowlisted.',
			);
		}

		return $result;
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	public function dispatch( string $name, array $payload = array() ): bool {
		$name = self::sanitise_name( $name );
		if ( ! $this->is_allowed( $name ) || $this->is_builtin( $name ) ) {
			return false;
		}

		$callback = self::$hooks[ $name ] ?? null;
		if ( ! is_callable( $callback ) ) {
			return false;
		}

		$callback( $payload );
		do_action( 'dolpress/macro/' . $name, $payload );

		return true;
	}
}
