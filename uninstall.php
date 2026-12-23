<?php
/**
 * Uninstall handler. Deletes plugin data only on sites where the
 * "delete data on uninstall" setting is enabled; on multisite each site is
 * checked and cleaned separately.
 *
 * @package DolPress
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Cleans the current site when its own setting allows it.
 *
 * @return bool Whether the site was cleaned.
 */
function dolpress_uninstall_site(): bool {
	$settings = get_option( 'dolpress_settings', array() );
	if ( ! is_array( $settings ) || empty( $settings['uninstall_delete_data'] ) ) {
		return false;
	}

	delete_option( 'dolpress_settings' );
	delete_option( 'dolpress_version' );
	foreach ( array( 'attachment', 'bin', 'comment', 'menu', 'meta', 'option', 'post', 'term', 'user' ) as $dependency_type ) {
		delete_option( 'dolpress_cache_version_' . $dependency_type );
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
	delete_post_meta_by_key( '_dolpress_render_cache' );
	delete_post_meta_by_key( '_dolpress_render_hash' );
	delete_post_meta_by_key( '_dolpress_snapshot' );
	delete_post_meta_by_key( '_dolpress_bins' );
	delete_post_meta_by_key( '_dolpress_document' );

	return true;
}

$dolpress_all_cleaned = true;

if ( is_multisite() ) {
	$dolpress_offset = 0;
	do {
		$dolpress_site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $dolpress_offset,
			)
		);
		foreach ( $dolpress_site_ids as $dolpress_site_id ) {
			switch_to_blog( (int) $dolpress_site_id );
			$dolpress_all_cleaned = dolpress_uninstall_site() && $dolpress_all_cleaned;
			restore_current_blog();
		}
		$dolpress_offset += 100;
		$dolpress_more    = count( $dolpress_site_ids ) === 100;
	} while ( $dolpress_more );
} else {
	$dolpress_all_cleaned = dolpress_uninstall_site();
}

// User meta is shared by every site on a network: remove it only when every
// site opted in to data deletion.
if ( $dolpress_all_cleaned ) {
	delete_metadata( 'user', 0, 'dolpress_editor_mode', '', true );
}
