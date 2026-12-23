<?php
/**
 * Form field persistence and document bins / named macros.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Rest;

use Nought\DolPress\Commands\ActionRegistry;
use Nought\DolPress\Support\BinStore;
use Nought\DolPress\Support\SettingsRepository;

final class DocumentController {
	/** REST field on enabled post types: bins saved atomically with a post update. */
	public const REST_FIELD = 'dolpress_bins';

	/** Hidden classic-form field (JSON) carrying the editor's unsaved bins. */
	public const FORM_FIELD = 'dolpress_pending_bins';

	public const FORM_NONCE = 'dolpress_bins_nonce';

	/**
	 * Bins captured before a revision restore, for revisions that predate bin revisioning.
	 *
	 * @var array<int, list<array{num: int, tag: string, data: string}>>
	 */
	private array $restore_keep = array();

	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly BinStore $bins,
		private readonly ActionRegistry $actions
	) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_action( 'save_post', array( $this, 'persist_submitted_bins' ), 10, 2 );
		add_filter( 'wp_post_revision_meta_keys', array( $this, 'revision_meta_keys' ), 10, 2 );
		add_action( 'wp_restore_post_revision', array( $this, 'before_restore' ), 9, 2 );
		add_action( 'wp_restore_post_revision', array( $this, 'after_restore' ), 11, 2 );
	}

	public static function form_nonce_action( int $post_id ): string {
		return 'dolpress_bins_' . $post_id;
	}

	/**
	 * Revision sprite bins with the post (WP 6.4+), so restoring a revision
	 * restores the sprites its source refers to.
	 *
	 * @param mixed $keys
	 * @param mixed $post_type
	 * @return array<mixed>
	 */
	public function revision_meta_keys( $keys, $post_type = '' ): array {
		unset( $post_type );
		$keys = is_array( $keys ) ? $keys : array();
		if ( ! in_array( BinStore::META_KEY, $keys, true ) ) {
			$keys[] = BinStore::META_KEY;
		}

		return $keys;
	}

	/**
	 * Core deletes revisioned meta before copying it from the revision. A
	 * revision saved before bins were revisioned has no bins row; restoring it
	 * would wipe every sprite, so remember the current bins and put them back.
	 */
	public function before_restore( int $post_id, int $revision_id ): void {
		if ( function_exists( 'metadata_exists' ) && metadata_exists( 'post', $revision_id, BinStore::META_KEY ) ) {
			return;
		}

		$this->restore_keep[ $post_id ] = $this->bins->stored( $post_id );
	}

	public function after_restore( int $post_id, int $revision_id ): void {
		unset( $revision_id );
		if ( ! isset( $this->restore_keep[ $post_id ] ) ) {
			return;
		}

		$keep = $this->restore_keep[ $post_id ];
		unset( $this->restore_keep[ $post_id ] );
		if ( array() !== $keep ) {
			$this->bins->put( $post_id, $keep );
		}
	}

	/**
	 * Native Publish / Update / Save Draft submit: store bins the editor kept
	 * pending. Runs on save_post, before core saves the revision on
	 * wp_after_insert_post, so the new revision includes them. Revisions and
	 * autosaves (including a published post's preview) are skipped, so live
	 * meta never changes without a real save.
	 */
	public function persist_submitted_bins( int $post_id, \WP_Post $post ): void {
		unset( $post );
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified below.
		if ( empty( $_POST[ self::FORM_FIELD ] ) || empty( $_POST[ self::FORM_NONCE ] )
			|| ! is_string( $_POST[ self::FORM_FIELD ] ) || ! is_string( $_POST[ self::FORM_NONCE ] )
		) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST[ self::FORM_NONCE ] ) );
		if ( ! wp_verify_nonce( $nonce, self::form_nonce_action( $post_id ) ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// JSON of {num, tag, base64 data}; decoded and size-checked by BinStore::from_transport().
		$raw = json_decode( wp_unslash( $_POST[ self::FORM_FIELD ] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$this->bins->merge( $post_id, BinStore::from_transport( $raw, $this->max_bins() ) );
	}

	/**
	 * REST field update callback (wp/v2 posts update). Core runs it before
	 * wp_after_insert_post, so the revision for this save includes the bins.
	 *
	 * @param mixed $value
	 * @param mixed $post
	 */
	public function update_bins_field( $value, $post ): bool {
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return false;
		}

		return $this->bins->merge( $post->ID, BinStore::from_transport( $value, $this->max_bins() ) );
	}

	private function max_bins(): int {
		return (int) $this->settings->get( 'max_media_count', 40 );
	}

	public function routes(): void {
		$types = array_values(
			array_filter(
				(array) $this->settings->get( 'enabled_post_types', array() ),
				static fn( $type ): bool => is_string( $type ) && post_type_exists( $type )
			)
		);
		if ( array() !== $types ) {
			register_rest_field(
				$types,
				self::REST_FIELD,
				array(
					'get_callback'    => null,
					'update_callback' => array( $this, 'update_bins_field' ),
					'schema'          => array(
						'description' => 'DolPress sprite bins to add or replace (base64 data).',
						'type'        => 'array',
						'context'     => array( 'edit' ),
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'num'  => array( 'type' => 'integer' ),
								'tag'  => array( 'type' => 'string' ),
								'data' => array( 'type' => 'string' ),
							),
						),
					),
				)
			);
		}

		register_rest_route(
			'dolpress/v1',
			'/form',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'save_form' ),
				'permission_callback' => array( $this, 'can_edit' ),
			)
		);
		register_rest_route(
			'dolpress/v1',
			'/bins',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_bins' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save_bins' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);
		register_rest_route(
			'dolpress/v1',
			'/macro',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'run_macro' ),
				'permission_callback' => array( $this, 'can_edit' ),
				'args'                => array(
					'name'   => array(
						'type'     => 'string',
						'required' => true,
					),
					'postId' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);
	}

	public function can_edit( \WP_REST_Request $request ): bool {
		$post_id = (int) $request->get_param( 'postId' );
		return $post_id > 0 && current_user_can( 'edit_post', $post_id );
	}

	public function save_form( \WP_REST_Request $request ): \WP_REST_Response {
		$post_id = (int) $request->get_param( 'postId' );
		$values  = $request->get_param( 'values' );
		if ( ! is_array( $values ) ) {
			return new \WP_REST_Response( array( 'ok' => false ), 400 );
		}

		$saved = array();
		foreach ( array_slice( $values, 0, 100, true ) as $key => $value ) {
			$key = is_string( $key ) ? $key : (string) $key;
			if ( ! $this->settings->is_meta_key_allowed( $key ) || str_starts_with( $key, '_' ) ) {
				continue;
			}
			if ( is_array( $value ) || is_object( $value ) ) {
				continue;
			}
			// Another plugin may restrict a key further with register_meta().
			if ( ! current_user_can( 'edit_post_meta', $post_id, $key ) ) {
				continue;
			}
			$clean = sanitize_text_field( mb_substr( (string) $value, 0, 4096 ) );
			// update_post_meta() unslashes, which would eat backslashes.
			update_post_meta( $post_id, $key, wp_slash( $clean ) );
			$saved[] = $key;
		}

		return new \WP_REST_Response(
			array(
				'ok'    => true,
				'saved' => $saved,
			)
		);
	}

	public function get_bins( \WP_REST_Request $request ): \WP_REST_Response {
		$post_id = (int) $request->get_param( 'postId' );
		$bins    = array();
		foreach ( $this->bins->all( $post_id ) as $item ) {
			$bins[] = array(
				'num'  => $item['num'],
				'tag'  => $item['tag'],
				'data' => base64_encode( $item['data'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary sprite transport.
			);
		}

		return new \WP_REST_Response( array( 'bins' => $bins ) );
	}

	public function save_bins( \WP_REST_Request $request ): \WP_REST_Response {
		$post_id = (int) $request->get_param( 'postId' );
		$raw     = $request->get_param( 'bins' );
		if ( ! is_array( $raw ) ) {
			return new \WP_REST_Response( array( 'ok' => false ), 400 );
		}

		// merge=true adds/replaces by number; the default replaces the whole set.
		$bins = BinStore::from_transport( $raw, $this->max_bins() );
		$ok   = true === rest_sanitize_boolean( (string) $request->get_param( 'merge' ) )
			? $this->bins->merge( $post_id, $bins )
			: $this->bins->put( $post_id, $bins );

		return new \WP_REST_Response( array( 'ok' => $ok ) );
	}

	public function run_macro( \WP_REST_Request $request ): \WP_REST_Response {
		$name = ActionRegistry::sanitise_name( (string) $request->get_param( 'name' ) );

		// Payload values are untrusted request input; extension callbacks must
		// treat them as such. Keys are normalised to scalar-only, depth-limited
		// string/int/bool leaves before they reach third-party code.
		$payload = $this->sanitise_payload( $request->get_param( 'payload' ) );
		if ( null === $payload ) {
			return new \WP_REST_Response( array( 'ok' => false ), 400 );
		}
		$payload['postId'] = (int) $request->get_param( 'postId' );

		if ( $this->actions->is_builtin( $name ) ) {
			return new \WP_REST_Response(
				array(
					'ok'      => true,
					'builtin' => true,
				)
			);
		}

		$ok = $this->actions->dispatch( $name, $payload );

		return new \WP_REST_Response(
			array(
				'ok' => $ok,
			),
			$ok ? 200 : 403
		);
	}

	/**
	 * Normalises a macro payload to scalar leaves (string/int/float/bool) with a
	 * bounded key count, entry size, and depth. Returns null for unusable input.
	 *
	 * @return array<string, mixed>|null
	 */
	private function sanitise_payload( mixed $payload ): ?array {
		if ( null === $payload ) {
			return array();
		}

		if ( ! is_array( $payload ) || count( $payload ) > 20 ) {
			return null;
		}

		$clean = array();
		foreach ( $payload as $raw_key => $value ) {
			$key = sanitize_key( (string) $raw_key );
			if ( '' === $key || isset( $clean[ $key ] ) ) {
				continue;
			}

			if ( is_scalar( $value ) ) {
				$clean[ $key ] = is_string( $value ) ? mb_substr( sanitize_text_field( $value ), 0, 1000 ) : $value;
				continue;
			}

			if ( is_array( $value ) && 1 === count( $value ) ) {
				$only = array_values( $value )[0];
				if ( is_scalar( $only ) ) {
					$clean[ $key ] = is_string( $only ) ? mb_substr( sanitize_text_field( (string) $only ), 0, 1000 ) : $only;
				}
			}
		}

		return $clean;
	}
}
