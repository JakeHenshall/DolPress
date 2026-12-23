<?php
/**
 * Minimal REST request/response stand-ins for unit tests without WordPress.
 *
 * @package DolPress
 */

declare(strict_types=1);

if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		/** @param array<string, mixed> $params */
		public function __construct( private array $params = array() ) {}

		public function get_param( string $key ): mixed {
			return $this->params[ $key ] ?? null;
		}
	}

	class WP_REST_Response {
		public function __construct( public mixed $data = null, public int $status = 200 ) {}
	}
}
