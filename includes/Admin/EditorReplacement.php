<?php
/**
 * Supported WordPress editor replacement.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Admin;

use Nought\DolPress\Rest\DocumentController;
use Nought\DolPress\Support\DocumentPolicy;
use Nought\DolPress\Support\PostTypePolicy;
use Nought\DolPress\Support\SettingsRepository;

final class EditorReplacement {
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly SafeMode $safe_mode
	) {}

	public function register(): void {
		add_filter( 'use_block_editor_for_post_type', array( $this, 'disable_block_editor_type' ), 100, 2 );
		add_filter( 'use_block_editor_for_post', array( $this, 'disable_block_editor_post' ), 100, 2 );
		add_filter( 'replace_editor', array( $this, 'replace_editor' ), 10, 2 );
		add_filter( 'post_row_actions', array( $this, 'row_actions' ), 10, 2 );
		add_filter( 'page_row_actions', array( $this, 'row_actions' ), 10, 2 );
		// First: it starts from the original, and what plugins change comes after.
		add_filter( 'wp_insert_post_data', array( $this, 'keep_text' ), PHP_INT_MIN, 3 );
		// After WordPress renewed its own, at 10.
		add_filter( 'wp_refresh_nonces', array( $this, 'refresh_nonce' ), 20, 2 );
		add_action( 'save_post', array( $this, 'track_save' ), 10, 2 );
		add_action( 'wp_restore_post_revision', array( $this, 'track_restore' ), 10, 2 );
		foreach ( (array) $this->settings->get( 'enabled_post_types', array() ) as $type ) {
			add_filter( 'rest_pre_insert_' . $type, array( $this, 'start_draft' ) );
		}
	}

	/**
	 * WordPress filters the HTML of users who may not write it, and to that
	 * filter "a<b" starts a tag: it drops the text that follows. This filters
	 * the text again, with the characters encoded that are not HTML in DolPress.
	 *
	 * @param array<string, mixed> $data     Slashed, and filtered.
	 * @param mixed                $postarr
	 * @param mixed                $original Slashed, as it came in: an array, an object or a query string.
	 * @return array<string, mixed>
	 */
	public function keep_text( array $data, mixed $postarr = array(), mixed $original = array() ): array {
		$postarr = (array) $postarr;
		$typed   = wp_parse_args( $original )['post_content'] ?? '';
		if ( ! is_string( $typed ) || ! str_contains( $typed, '<' ) || false === has_filter( 'content_save_pre', 'wp_filter_post_kses' ) ) {
			return $data;
		}

		$source  = stripslashes( $typed );
		$post_id = (int) ( 'revision' === ( $postarr['post_type'] ?? '' ) ? $postarr['post_parent'] ?? 0 : $postarr['ID'] ?? 0 );
		if ( ! $this->is_text( $post_id, $source ) ) {
			return $data;
		}

		$content = sanitize_post_field( 'post_content', addslashes( DocumentPolicy::encode_text( $source ) ), $post_id, 'db' );
		// As WordPress did before this filter.
		if ( 'utf8' === $GLOBALS['wpdb']->get_col_charset( $GLOBALS['wpdb']->posts, 'post_content' ) ) {
			$content = wp_encode_emoji( $content );
		}
		$data['post_content'] = $content;

		return $data;
	}

	/**
	 * Whether HTML in the new content of a post is only text: it was written in
	 * DolPress, or Quick Edit or a plugin saves a document again.
	 */
	private function is_text( int $post_id, string $source ): bool {
		if ( $post_id < 1 || DocumentPolicy::has_blocks( $source ) ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- only tells which editor the text comes from.
		if ( self::is_rest_save_of( $post_id ) || ( isset( $_POST[ DocumentController::FORM_NONCE ] ) && absint( $_POST['post_ID'] ?? 0 ) === $post_id ) ) {
			return true;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || $this->safe_mode->is_globally_disabled() || ! $this->settings->is_enabled_post_type( $post->post_type ) ) {
			return false;
		}
		$post               = clone $post;
		$post->post_content = $source;

		return DocumentPolicy::is_document( $post );
	}

	/**
	 * After signing in again, or a day later, WordPress puts new tokens in the
	 * open edit form. The one for sprites has to follow.
	 *
	 * @param array<string, mixed> $response
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	public function refresh_nonce( array $response, array $data ): array {
		$post_id = absint( $data['wp-refresh-post-nonces']['post_id'] ?? 0 );
		// Only there when WordPress found that the user may edit the post.
		if ( $post_id > 0 && isset( $response['wp-refresh-post-nonces']['replace'] ) ) {
			$response['wp-refresh-post-nonces']['replace'][ DocumentController::FORM_NONCE ] = wp_create_nonce( DocumentController::form_nonce_action( $post_id ) );
		}

		return $response;
	}

	public function should_replace( \WP_Post $post ): bool {
		if ( $this->safe_mode->is_globally_disabled() || $this->safe_mode->is_request_safe() ) {
			return false;
		}

		if ( PostTypePolicy::is_blocked( $post->post_type ) ) {
			return false;
		}

		if ( ! $this->settings->is_enabled_post_type( $post->post_type ) ) {
			return false;
		}

		// Blocks, HTML and shortcodes from before DolPress stay in the editor
		// they were written in, unless the author asks for this one.
		if ( DocumentPolicy::is_native( $post ) && ! self::is_open_request() ) {
			return false;
		}

		return current_user_can( 'edit_post', $post->ID );
	}

	private static function is_open_request(): bool {
		return isset( $_GET[ DocumentPolicy::OPEN_QUERY ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which editor is shown.
	}

	/**
	 * @param mixed    $actions
	 * @param \WP_Post $post
	 * @return array<string, string>
	 */
	public function row_actions( $actions, \WP_Post $post ): array {
		$actions = is_array( $actions ) ? $actions : array();
		if ( $this->safe_mode->is_globally_disabled()
			|| 'trash' === $post->post_status
			|| ! $this->settings->is_enabled_post_type( $post->post_type )
			|| ! DocumentPolicy::is_native( $post )
			|| ! current_user_can( 'edit_post', $post->ID )
		) {
			return $actions;
		}

		$actions['dolpress'] = sprintf(
			'<a href="%s" aria-label="%s">%s</a>',
			esc_url( add_query_arg( DocumentPolicy::OPEN_QUERY, '1', (string) get_edit_post_link( $post, 'raw' ) ) ),
			/* translators: %s: post title. */
			esc_attr( sprintf( __( 'Edit “%s” in DolPress', 'dolpress' ), get_the_title( $post ) ) ),
			esc_html( __( 'Edit in DolPress', 'dolpress' ) )
		);

		return $actions;
	}

	/**
	 * Remembers which editor a post, or a revision of it, was last saved in. One
	 * saved from the classic editor holds HTML again, even if it was started in
	 * DolPress. Other posts that plugins update in the same request are left out.
	 */
	public function track_save( int $post_id, \WP_Post $post ): void {
		$parent = wp_is_post_revision( $post_id );
		$target = false === $parent ? $post_id : $parent;
		if ( self::is_rest_save_of( $target ) ) {
			DocumentPolicy::mark( $post_id, $post->post_content );
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- core verified this request before saving; only which post and editor it names is read.
		if ( 'editpost' !== ( $_POST['action'] ?? '' ) || ! isset( $_POST['content'] ) || absint( $_POST['post_ID'] ?? 0 ) !== $target ) {
			return;
		}

		if ( isset( $_POST[ DocumentController::FORM_NONCE ] ) ) {
			DocumentPolicy::mark( $post_id, $post->post_content );
		} else {
			delete_metadata( 'post', $post_id, DocumentPolicy::META_KEY );
		}
		// phpcs:enable
	}

	/**
	 * A restored revision is what it was when it was saved, before or after the
	 * post was converted. Quick Edit and restoring make revisions without a
	 * marker, so an older one with the same content counts as well. A newer one
	 * or an autosave does not: it can come from the conversion being undone.
	 */
	public function track_restore( int $post_id, int $revision_id ): void {
		$marker = get_metadata( 'post', $revision_id, DocumentPolicy::META_KEY, true );
		$post   = get_post( $post_id );
		if ( '' === $marker && $post instanceof \WP_Post ) {
			$fingerprint = DocumentPolicy::fingerprint( $post->post_content );
			foreach ( wp_get_post_revisions( $post_id ) as $revision ) {
				if ( $revision->ID < $revision_id
					&& ! wp_is_post_autosave( $revision )
					&& get_metadata( 'post', $revision->ID, DocumentPolicy::META_KEY, true ) === $fingerprint
				) {
					$marker = $fingerprint;
					break;
				}
			}
		}

		if ( is_string( $marker ) && '' !== $marker ) {
			update_metadata( 'post', $post_id, DocumentPolicy::META_KEY, $marker );
		} else {
			delete_metadata( 'post', $post_id, DocumentPolicy::META_KEY );
		}
	}

	/**
	 * WordPress hides auto-drafts and deletes them after a week, so the first
	 * save from the editor turns one into a draft. Decided here, because a save
	 * that arrives after Publish must not undo it.
	 *
	 * @param mixed $prepared Post fields about to be saved, or an error.
	 */
	public function start_draft( mixed $prepared ): mixed {
		if ( $prepared instanceof \stdClass
			&& isset( $prepared->ID )
			&& self::is_rest_save_of( (int) $prepared->ID )
			&& 'auto-draft' === get_post_status( (int) $prepared->ID )
		) {
			$prepared->post_status = 'draft';
		}

		return $prepared;
	}

	private static function is_rest_save_of( int $post_id ): bool {
		return absint( $_GET[ DocumentPolicy::SAVE_QUERY ] ?? 0 ) === $post_id; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the REST API checked the nonce and permissions; this only says which editor sent it.
	}

	/**
	 * @param mixed $use
	 * @param mixed $post_type
	 */
	public function disable_block_editor_type( $use, $post_type ): bool {
		if ( $this->safe_mode->is_globally_disabled() || $this->safe_mode->is_request_safe() ) {
			return (bool) $use;
		}

		// For an existing post disable_block_editor_post() decides. Answering no
		// here as well would hide what other plugins chose for a native post.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check.
		if ( 'post.php' === ( $GLOBALS['pagenow'] ?? '' ) && isset( $_GET['post'] ) ) {
			return (bool) $use;
		}

		if ( is_string( $post_type ) && $this->settings->is_enabled_post_type( $post_type ) ) {
			return false;
		}

		return (bool) $use;
	}

	/**
	 * @param bool              $use
	 * @param \WP_Post|int|null $post
	 */
	public function disable_block_editor_post( $use, $post ): bool {
		$resolved = $post instanceof \WP_Post ? $post : get_post( $post );
		if ( $resolved instanceof \WP_Post && $this->should_replace( $resolved ) ) {
			return false;
		}

		return (bool) $use;
	}

	/**
	 * @param mixed $replace
	 * @param mixed $post
	 */
	public function replace_editor( $replace, $post ): bool {
		if ( ! $post instanceof \WP_Post || ! $this->should_replace( $post ) ) {
			return (bool) $replace;
		}

		add_action( 'edit_form_after_title', array( $this, 'mount' ) );
		add_action(
			'add_meta_boxes',
			function () use ( $post ): void {
				remove_post_type_support( $post->post_type, 'editor' );
			},
			0
		);

		return false;
	}

	public function mount( \WP_Post $post ): void {
		// Core escapes the content of the post it passes here for users who
		// turned off the visual editor.
		$raw  = get_post( $post->ID );
		$post = $raw instanceof \WP_Post ? $raw : $post;
		if ( ! $this->should_replace( $post ) ) {
			return;
		}

		if ( DocumentPolicy::is_native( $post ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This post was written in another editor. Once you save it here, HTML, shortcodes and line breaks in it can show as plain text.', 'dolpress' ) . '</p></div>';
		}

		if ( '' === trim( $post->post_content ) ) {
			DocumentPolicy::mark( $post->ID );
		}

		echo '<div id="dolpress-editor-root" class="dolpress-editor-root" data-post-id="' . esc_attr( (string) $post->ID ) . '">';
		echo '<noscript><p>' . esc_html__( 'DolPress requires JavaScript. Use safe mode to restore the native editor.', 'dolpress' ) . '</p></noscript>';
		echo '</div>';
		// Kept for form submission only; `hidden` stops screen readers reaching a
		// second, unlabeled copy of the source (hidden controls still submit).
		echo '<textarea id="content" name="content" class="dolpress-source-fallback" hidden>' . esc_textarea( $post->post_content ) . '</textarea>';
		// Sprite bins inserted in the editor stay pending until a real save; the
		// native submit carries them here (see DocumentController::persist_submitted_bins()).
		echo '<input type="hidden" id="dolpress-pending-bins" name="' . esc_attr( DocumentController::FORM_FIELD ) . '" value="" />';
		wp_nonce_field( DocumentController::form_nonce_action( $post->ID ), DocumentController::FORM_NONCE, false );
	}
}
