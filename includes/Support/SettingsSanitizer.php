<?php
/**
 * Settings sanitisation without WordPress side effects.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Support;

final class SettingsSanitizer {
	public const MODES = array( 'source', 'rendered', 'split' );

	public const INVALID_COMMAND_BEHAVIOURS = array( 'hide', 'escape' );

	public const FALLBACKS = array( 'escaped', 'snapshot' );

	/**
	 * Numeric limits: the bounds the server clamps to and the settings form uses.
	 *
	 * @var array<string, array{min:int, max:int}>
	 */
	public const LIMITS = array(
		'max_loop_count'    => array(
			'min' => 1,
			'max' => 20,
		),
		'max_command_count' => array(
			'min' => 10,
			'max' => 1000,
		),
		'max_source_bytes'  => array(
			'min' => 1024,
			'max' => 1048576,
		),
		'max_token_count'   => array(
			'min' => 100,
			'max' => 100000,
		),
		'max_nesting_depth' => array(
			'min' => 1,
			'max' => 16,
		),
		'max_media_count'   => array(
			'min' => 1,
			'max' => 100,
		),
		'max_query_count'   => array(
			'min' => 1,
			'max' => 20,
		),
		'max_render_ms'     => array(
			'min' => 100,
			'max' => 10000,
		),
	);

	/**
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'enabled_post_types'     => PostTypePolicy::DEFAULT_ENABLED,
			'default_mode'           => 'source',
			'strict_diagnostics'     => false,
			'public_invalid_command' => 'hide',
			'allowed_meta_keys'      => array(),
			'max_loop_count'         => 10,
			'max_command_count'      => 200,
			'max_source_bytes'       => 102400,
			'max_token_count'        => 20000,
			'max_nesting_depth'      => 8,
			'max_media_count'        => 40,
			'max_query_count'        => 10,
			'max_render_ms'          => 1500,
			'cache_enabled'          => true,
			'fallback_behaviour'     => 'escaped',
			'html_code_enabled'      => false,
			'allowed_macros'         => array(),
			'uninstall_delete_data'  => false,
			'global_disable'         => false,
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string, mixed>
	 */
	public static function sanitise( $input, ?callable $is_public_post_type = null ): array {
		$defaults = self::defaults();
		$raw      = is_array( $input ) ? $input : array();

		$types = $raw['enabled_post_types'] ?? $defaults['enabled_post_types'];
		if ( ! is_array( $types ) ) {
			$types = $defaults['enabled_post_types'];
		}

		$mode = isset( $raw['default_mode'] ) && is_string( $raw['default_mode'] )
			? strtolower( $raw['default_mode'] )
			: $defaults['default_mode'];

		$invalid = isset( $raw['public_invalid_command'] ) && is_string( $raw['public_invalid_command'] )
			? strtolower( $raw['public_invalid_command'] )
			: $defaults['public_invalid_command'];

		$fallback = isset( $raw['fallback_behaviour'] ) && is_string( $raw['fallback_behaviour'] )
			? strtolower( $raw['fallback_behaviour'] )
			: $defaults['fallback_behaviour'];

		$meta_keys = $raw['allowed_meta_keys'] ?? array();
		if ( is_string( $meta_keys ) ) {
			$split     = preg_split( '/[\s,]+/', $meta_keys );
			$meta_keys = is_array( $split ) ? $split : array();
		}

		$macros = $raw['allowed_macros'] ?? array();
		if ( is_string( $macros ) ) {
			$split  = preg_split( '/[\s,]+/', $macros );
			$macros = is_array( $split ) ? $split : array();
		}

		$limits = array();
		foreach ( self::LIMITS as $key => $range ) {
			$limits[ $key ] = self::clamp_int( $raw[ $key ] ?? $defaults[ $key ], $range['min'], $range['max'], (int) $defaults[ $key ] );
		}

		return array(
			'enabled_post_types'     => PostTypePolicy::sanitise_enabled( array_values( $types ), $is_public_post_type ),
			'default_mode'           => in_array( $mode, self::MODES, true ) ? $mode : $defaults['default_mode'],
			'strict_diagnostics'     => self::to_bool( $raw['strict_diagnostics'] ?? false ),
			'public_invalid_command' => in_array( $invalid, self::INVALID_COMMAND_BEHAVIOURS, true ) ? $invalid : $defaults['public_invalid_command'],
			'allowed_meta_keys'      => self::sanitise_meta_keys( is_array( $meta_keys ) ? $meta_keys : array() ),
			'allowed_macros'         => self::sanitise_macro_names( is_array( $macros ) ? $macros : array() ),
			'html_code_enabled'      => self::to_bool( $raw['html_code_enabled'] ?? false ),
			'max_loop_count'         => $limits['max_loop_count'],
			'max_command_count'      => $limits['max_command_count'],
			'max_source_bytes'       => $limits['max_source_bytes'],
			'max_token_count'        => $limits['max_token_count'],
			'max_nesting_depth'      => $limits['max_nesting_depth'],
			'max_media_count'        => $limits['max_media_count'],
			'max_query_count'        => $limits['max_query_count'],
			'max_render_ms'          => $limits['max_render_ms'],
			'cache_enabled'          => self::to_bool( $raw['cache_enabled'] ?? true ),
			'fallback_behaviour'     => in_array( $fallback, self::FALLBACKS, true ) ? $fallback : $defaults['fallback_behaviour'],
			'uninstall_delete_data'  => self::to_bool( $raw['uninstall_delete_data'] ?? false ),
			'global_disable'         => self::to_bool( $raw['global_disable'] ?? false ),
		);
	}

	/**
	 * @param list<mixed> $keys
	 * @return list<string>
	 */
	public static function sanitise_meta_keys( array $keys ): array {
		$clean = array();

		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) ) {
				continue;
			}

			$slug = trim( $key );
			if ( '' === $slug || str_starts_with( $slug, '_' ) ) {
				continue;
			}

			if ( ! preg_match( '/^[a-zA-Z0-9_-]{1,64}$/', $slug ) ) {
				continue;
			}

			$clean[] = $slug;
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * @param list<mixed> $names
	 * @return list<string>
	 */
	public static function sanitise_macro_names( array $names ): array {
		$clean = array();
		foreach ( $names as $name ) {
			if ( ! is_string( $name ) ) {
				continue;
			}
			$slug = strtolower( trim( $name ) );
			if ( ! preg_match( '/^[a-z0-9_-]{1,64}$/', $slug ) ) {
				continue;
			}
			$clean[] = $slug;
		}

		return array_values( array_unique( $clean ) );
	}

	public static function to_bool( mixed $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return 0 !== (int) $value;
		}

		if ( is_string( $value ) ) {
			return in_array( strtolower( $value ), array( '1', 'true', 'yes', 'on' ), true );
		}

		return false;
	}

	public static function clamp_int( mixed $value, int $min, int $max, int $default ): int {
		if ( is_string( $value ) && is_numeric( $value ) ) {
			$value = (int) $value;
		}

		if ( ! is_int( $value ) && ! is_float( $value ) ) {
			return $default;
		}

		$int = (int) $value;

		return max( $min, min( $max, $int ) );
	}
}
