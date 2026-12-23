<?php
/**
 * Editor boot data and assets.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Admin;

use Nought\DolPress\Contracts\CommandRegistryInterface;
use Nought\DolPress\Rendering\Frontend;
use Nought\DolPress\Support\BinStore;
use Nought\DolPress\Support\DocumentPolicy;
use Nought\DolPress\Support\SettingsRepository;

final class EditorScreen {
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly SafeMode $safe_mode,
		private readonly CommandRegistryInterface $commands
	) {}

	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function enqueue( string $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}

		$post = get_post();
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		$replacement = new EditorReplacement( $this->settings, $this->safe_mode );
		if ( ! $replacement->should_replace( $post ) ) {
			return;
		}

		// DolPress autosaves through REST itself; core's autosave.js would run a
		// second autosave and its own leave prompt. Heartbeat stays for post locks
		// (it was only enqueued as an autosave dependency).
		wp_dequeue_script( 'autosave' );
		wp_enqueue_script( 'heartbeat' );

		$script = DOLPRESS_PATH . 'assets/dist/editor.js';
		$style  = DOLPRESS_PATH . 'assets/dist/editor.css';
		$ver    = DOLPRESS_VERSION;
		if ( is_readable( $script ) ) {
			// Only apiFetch is used; wp-data/wp-element pulled React onto the screen for nothing.
			wp_enqueue_script( 'dolpress-editor', DOLPRESS_URL . 'assets/dist/editor.js', array( 'wp-api-fetch' ), $ver, true );
			wp_script_add_data( 'dolpress-editor', 'strategy', 'defer' );
		}

		if ( is_readable( $style ) ) {
			// The preview shows the document with the same styles visitors get.
			wp_enqueue_style( 'dolpress-frontend', DOLPRESS_URL . 'assets/dist/frontend.css', array(), $ver );
			wp_enqueue_style( 'dolpress-editor', DOLPRESS_URL . 'assets/dist/editor.css', array( 'dolpress-frontend' ), $ver );
		}

		wp_add_inline_script(
			'dolpress-editor',
			// HEX_TAG/AMP keep author-controlled post_content (e.g. "<!--<script>") from
			// changing how the browser tokenises the inline script.
			'window.dolpressEditor = ' . wp_json_encode( $this->boot_data( $post ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';',
			'before'
		);
	}

	/**
	 * As the REST API reports it. New posts have no GMT time yet; REST derives
	 * one, and a different answer here reads as someone else's edit.
	 */
	private static function modified_gmt( \WP_Post $post ): string {
		$gmt = '0000-00-00 00:00:00' === $post->post_modified_gmt
			? gmdate( 'Y-m-d H:i:s', (int) strtotime( $post->post_modified ) - (int) ( (float) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) )
			: $post->post_modified_gmt;

		return (string) mysql_to_rfc3339( $gmt );
	}

	/**
	 * @return array<string, mixed>
	 */
	public function boot_data( \WP_Post $post ): array {
		$user_mode = get_user_meta( get_current_user_id(), 'dolpress_editor_mode', true );
		$mode      = in_array( $user_mode, array( 'source', 'rendered', 'split' ), true )
			? $user_mode
			: (string) $this->settings->get( 'default_mode', 'source' );

		// The REST autosave endpoint updates the post itself only for the
		// author's own drafts; otherwise it writes an autosave revision.
		$autosave_updates_post = in_array( $post->post_status, array( 'draft', 'auto-draft' ), true )
			&& get_current_user_id() === (int) $post->post_author;

		return array(
			'version'        => DOLPRESS_VERSION,
			'grammar'        => DOLPRESS_GRAMMAR_VERSION,
			'postId'         => $post->ID,
			'source'         => $post->post_content,
			'modifiedGmt'    => self::modified_gmt( $post ),
			'autoDraft'      => 'auto-draft' === $post->post_status,
			'mode'           => $mode,
			'binNums'        => ( new BinStore() )->numbers( $post->ID ),
			'autosavePost'   => $autosave_updates_post,
			// In the HTML of $HC$ an encoded tag is something else.
			'encoded'        => ! current_user_can( 'unfiltered_html' ) && false === stripos( $post->post_content, '$HC' ),
			'settings'       => array(
				'strictDiagnostics' => (bool) $this->settings->get( 'strict_diagnostics', false ),
				'maxSourceBytes'    => (int) $this->settings->get( 'max_source_bytes', 102400 ),
				'maxTokenCount'     => (int) $this->settings->get( 'max_token_count', 20000 ),
				'maxCommandCount'   => (int) $this->settings->get( 'max_command_count', 200 ),
				'maxNestingDepth'   => (int) $this->settings->get( 'max_nesting_depth', 8 ),
			),
			'commands'       => $this->commands->schemas(),
			'rest'           => array(
				'root'     => esc_url_raw( rest_url() ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'preview'  => rest_url( 'dolpress/v1/preview' ),
				'schema'   => rest_url( 'dolpress/v1/commands' ),
				'post'     => add_query_arg( DocumentPolicy::SAVE_QUERY, $post->ID, rest_url( $this->rest_route( $post ) ) ),
				'autosave' => add_query_arg( DocumentPolicy::SAVE_QUERY, $post->ID, rest_url( $this->rest_route( $post ) . '/autosaves' ) ),
				'current'  => add_query_arg( 'context', 'edit', rest_url( $this->rest_route( $post ) ) ),
				'form'     => rest_url( 'dolpress/v1/form' ),
				'bins'     => rest_url( 'dolpress/v1/bins' ),
				'macro'    => rest_url( 'dolpress/v1/macro' ),
			),
			'capabilities'   => array(
				'edit'    => current_user_can( 'edit_post', $post->ID ),
				'publish' => current_user_can( 'publish_post', $post->ID ),
			),
			// Safe mode is honoured for administrators only (SafeMode::is_request_safe),
			// so nobody else is shown a link that would do nothing.
			'safeModeUrl'    => current_user_can( 'manage_options' ) ? $this->safe_mode->bypass_url( $post->ID ) : '',
			'previewUrl'     => get_preview_post_link( $post ),
			'workerUrl'      => DOLPRESS_URL . 'assets/dist/parser-worker.js',
			'strings'        => $this->strings(),
			// The preview shares its buttons, songs and forms with public pages.
			'runtimeStrings' => Frontend::strings(),
		);
	}

	/**
	 * Every user-visible string in the editor UI. Placeholders use sprintf
	 * syntax and are filled in by the editor script.
	 *
	 * @return array<string, string>
	 */
	public function strings(): array {
		return array(
			'source'             => __( 'Source', 'dolpress' ),
			'rendered'           => __( 'Rendered', 'dolpress' ),
			'split'              => __( 'Split', 'dolpress' ),
			'editorView'         => __( 'Editor view', 'dolpress' ),
			'palette'            => __( 'Insert command', 'dolpress' ),
			'recovery'           => __( 'Open native editor (safe mode)', 'dolpress' ),
			'tree'               => __( 'Tree', 'dolpress' ),
			'field'              => __( 'Field', 'dolpress' ),
			'sprite'             => __( 'Sprite', 'dolpress' ),
			'searchCommands'     => __( 'Search commands', 'dolpress' ),
			'commands'           => __( 'Commands', 'dolpress' ),
			'noMatches'          => __( 'No command matches this search.', 'dolpress' ),
			'flags'              => __( 'Flags', 'dolpress' ),
			'required'           => __( 'required', 'dolpress' ),
			'insert'             => __( 'Insert', 'dolpress' ),
			'cancel'             => __( 'Cancel', 'dolpress' ),
			'diagnostics'        => __( 'Diagnostics', 'dolpress' ),
			'status'             => __( 'Editor status', 'dolpress' ),
			/* translators: 1: line number, 2: column number. */
			'cursor'             => __( 'Line %1$d, column %2$d', 'dolpress' ),
			/* translators: %d: document size in bytes. */
			'size'               => __( '%d bytes', 'dolpress' ),
			/* translators: 1: severity (error, warning), 2: diagnostic code, 3: line number, 4: column number, 5: message. */
			'diagnostic'         => __( '%1$s %2$s at line %3$d, column %4$d: %5$s', 'dolpress' ),
			'error'              => __( 'error', 'dolpress' ),
			'warning'            => __( 'warning', 'dolpress' ),
			'info'               => __( 'info', 'dolpress' ),
			'saved'              => __( 'Saved', 'dolpress' ),
			'unsaved'            => __( 'Unsaved changes', 'dolpress' ),
			'autosaved'          => __( 'Autosaved', 'dolpress' ),
			'saving'             => __( 'Saving…', 'dolpress' ),
			'conflict'           => __( 'Save blocked: changed elsewhere', 'dolpress' ),
			'saveError'          => __( 'Save failed, trying again', 'dolpress' ),
			'parseOk'            => __( 'No errors', 'dolpress' ),
			'parseErrors'        => __( 'Has errors', 'dolpress' ),
			/* translators: %d: number of errors. */
			'errorCount'         => __( 'Errors in this document: %d', 'dolpress' ),
			'previewUpdated'     => __( 'Preview updated.', 'dolpress' ),
			'previewFailed'      => __( 'Preview failed.', 'dolpress' ),
			'previewHelp'        => __( 'Preview failed. Use safe mode if the editor cannot recover.', 'dolpress' ),
			'previewHelpNoAdmin' => __( 'Preview failed. Ask an administrator if the editor cannot recover.', 'dolpress' ),
			/* translators: %d: number of structural errors in the document. */
			'strictConfirm'      => __( 'This document has %d structural error(s). Publish anyway?', 'dolpress' ),
			'saveFailed'         => __( 'Save failed. DolPress keeps trying.', 'dolpress' ),
			'savedNotice'        => __( 'Saved.', 'dolpress' ),
			'conflictNotice'     => __( 'This document was changed somewhere else since you opened it. Saving is paused so neither version is lost.', 'dolpress' ),
			'loadLatest'         => __( 'Load the latest version', 'dolpress' ),
			'saveMine'           => __( 'Save mine anyway', 'dolpress' ),
			'recoveryText'       => __( 'Your text before loading the latest version', 'dolpress' ),
			'copyText'           => __( 'Copy my text', 'dolpress' ),
			'copied'             => __( 'Your text was copied to the clipboard.', 'dolpress' ),
			'copyFailed'         => __( 'Copy failed. Select the text in the box and copy it manually.', 'dolpress' ),
			'dismiss'            => __( 'Dismiss', 'dolpress' ),
			'loadedLatest'       => __( 'Latest version loaded. Your previous text is kept below.', 'dolpress' ),
			'loadFailed'         => __( 'Could not load the latest version.', 'dolpress' ),
			'spriteAdded'        => __( 'Sprite inserted. It is stored when you save the post.', 'dolpress' ),
			'binsFull'           => __( 'No free sprite slots are left in this document.', 'dolpress' ),
		);
	}

	private function rest_route( \WP_Post $post ): string {
		// Core resolves rest_base/rest_namespace (falling back to the post type
		// name, not name + "s"), so custom post types get the right endpoint.
		$route = rest_get_route_for_post( $post );
		if ( '' !== $route ) {
			return ltrim( $route, '/' );
		}

		return 'wp/v2/' . $post->post_type . '/' . $post->ID;
	}
}
