<?php
/**
 * Minimal WP_Post stand-in for unit tests that run without WordPress.
 *
 * @package DolPress
 */

declare(strict_types=1);

if ( ! class_exists( 'WP_Post' ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	final class WP_Post {
		public int $ID              = 0;
		public string $post_type    = 'post';
		public string $post_content = '';

		public function __construct( ?object $post = null ) {
			foreach ( get_object_vars( $post ?? new stdClass() ) as $key => $value ) {
				$this->$key = $value;
			}
		}
	}
}
