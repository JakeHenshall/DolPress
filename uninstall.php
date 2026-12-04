<?php
/**
 * Uninstall handler. Deletes plugin data only when the setting is enabled.
 *
 * @package DolPress
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$dolpress_settings = get_option( 'dolpress_settings', array() );

if ( is_array( $dolpress_settings ) && ! empty( $dolpress_settings['uninstall_delete_data'] ) ) {
	delete_option( 'dolpress_settings' );
	foreach ( array( 'attachment', 'bin', 'comment', 'menu', 'meta', 'option', 'post', 'term', 'user' ) as $dolpress_dependency_type ) {
		delete_option( 'dolpress_cache_version_' . $dolpress_dependency_type );
	}
	// Per-meta-key invalidation counters are created with autoload off, so
	// they never appear in alloptions; match them by prefix instead.
	global $wpdb;
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off uninstall cleanup.
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( 'dolpress_cache_version_' ) . '%',
			$wpdb->esc_like( '_transient_dolpress_rl_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_dolpress_rl_' ) . '%'
		)
	);
	wp_cache_delete( 'alloptions', 'options' );
	delete_metadata( 'user', 0, 'dolpress_editor_mode', '', true );
	delete_post_meta_by_key( '_dolpress_render_cache' );
	delete_post_meta_by_key( '_dolpress_render_hash' );
	delete_post_meta_by_key( '_dolpress_snapshot' );
	delete_post_meta_by_key( '_dolpress_bins' );
}
