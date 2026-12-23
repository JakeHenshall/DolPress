<?php
/**
 * Activation guards, per-site install, multisite provisioning and upgrades.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress;

use Nought\DolPress\Rendering\Cache;
use Nought\DolPress\Support\Requirements;
use Nought\DolPress\Support\SettingsRepository;
use Nought\DolPress\Support\SettingsSanitizer;

final class Activator {
	/** Stored plugin version for the current site; drives upgrade(). */
	public const VERSION_OPTION = 'dolpress_version';

	public static function activate( bool $network_wide = false ): void {
		$php_version = PHP_VERSION;
		$wp_version  = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '0';
		$result      = Requirements::check( $php_version, $wp_version );

		if ( ! $result['ok'] ) {
			if ( function_exists( 'deactivate_plugins' ) ) {
				deactivate_plugins( DOLPRESS_BASENAME );
			}

			$message = implode( ' ', $result['messages'] );
			if ( function_exists( 'wp_die' ) ) {
				wp_die(
					esc_html( $message ),
					esc_html__( 'DolPress activation failed', 'dolpress' ),
					array( 'back_link' => true )
				);
			}

			throw new \RuntimeException( esc_html( $message ) );
		}

		if ( $network_wide && function_exists( 'is_multisite' ) && is_multisite() ) {
			self::for_each_site( array( self::class, 'install_site' ) );
			return;
		}

		self::install_site();
	}

	/**
	 * Defaults and version for the current site. Idempotent.
	 */
	public static function install_site(): void {
		self::upgrade();
	}

	/**
	 * New site on a network where DolPress is network-active (wp_initialize_site).
	 *
	 * @param mixed $site
	 */
	public static function initialize_site( $site ): void {
		if ( ! $site instanceof \WP_Site || ! self::is_network_active() ) {
			return;
		}

		switch_to_blog( (int) $site->blog_id );
		try {
			self::install_site();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Runs upgrade() once when the stored version differs from the code.
	 */
	public static function maybe_upgrade(): bool {
		if ( ! function_exists( 'get_option' ) ) {
			return false;
		}

		if ( DOLPRESS_VERSION === get_option( self::VERSION_OPTION ) ) {
			return false;
		}

		self::upgrade();
		return true;
	}

	/**
	 * Idempotent upgrade for the current site: create or complete the settings
	 * option with defaults for keys added since it was saved, invalidate cached
	 * renders (renderer output may change between versions), store the version.
	 */
	public static function upgrade(): void {
		$stored = get_option( SettingsRepository::OPTION_KEY, null );
		if ( ! is_array( $stored ) ) {
			( new SettingsRepository() )->ensure_defaults();
		} else {
			$merged = $stored + SettingsSanitizer::defaults();
			if ( $merged !== $stored ) {
				update_option( SettingsRepository::OPTION_KEY, $merged, true );
			}
			// Earlier versions stored it unloaded, costing one query on every page.
			wp_set_option_autoload( SettingsRepository::OPTION_KEY, true );
		}

		( new Cache( new SettingsRepository() ) )->flush_all();

		update_option( self::VERSION_OPTION, DOLPRESS_VERSION, true );
	}

	/**
	 * @param callable(): void $callback Runs once per site with that site switched in.
	 */
	public static function for_each_site( callable $callback ): void {
		$offset = 0;
		do {
			$ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 100,
					'offset' => $offset,
				)
			);
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				try {
					$callback();
				} finally {
					restore_current_blog();
				}
			}
			$offset += 100;
			$more    = count( $ids ) === 100;
		} while ( $more );
	}

	private static function is_network_active(): bool {
		if ( ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
			return false;
		}

		$active = get_site_option( 'active_sitewide_plugins', array() );
		return is_array( $active ) && isset( $active[ DOLPRESS_BASENAME ] );
	}
}
