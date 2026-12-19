<?php
/**
 * Frontend the_content integration.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Rendering;

use Nought\DolPress\Admin\SafeMode;
use Nought\DolPress\Contracts\RendererInterface;
use Nought\DolPress\Support\SettingsRepository;

final class Frontend {
	private bool $rendering = false;

	private bool $enqueued = false;

	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly RendererInterface $renderer,
		private readonly SafeMode $safe_mode,
		private readonly Cache $cache
	) {}

	public function register(): void {
		add_filter( 'the_content', array( $this, 'filter_content' ), 20 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function filter_content( string $content ): string {
		// Renders on singular views, archives, the blog index, search, feeds and
		// REST `content.rendered`: anywhere the_content runs for a DolPress post.
		// Restricting this to is_singular() printed raw `$...$` source elsewhere.
		if ( $this->rendering || is_admin() ) {
			return $content;
		}

		$post = get_post();
		if ( ! $post instanceof \WP_Post || ! $this->settings->is_enabled_post_type( $post->post_type ) || '' === trim( $post->post_content ) ) {
			return $content;
		}

		if ( $this->safe_mode->is_globally_disabled() ) {
			return $this->fallback( $content, $post->ID );
		}

		$this->rendering = true;
		try {
			$context = RenderContext::for_post( $post->ID, is_preview(), false );
			$context = apply_filters( 'dolpress/render_context', $context, $post );
			$cached  = $this->cache->get( $post->ID, $post->post_content, $context );
			if ( is_string( $cached ) ) {
				$this->enqueue_late();
				return $cached;
			}

			$result = $this->renderer->render( $post->post_content, $context );
			if ( '' === trim( $result->html ) ) {
				return $this->fallback( $content, $post->ID );
			}

			// Commands whose output dependency tracking cannot cover (breadcrumbs,
			// third-party commands) mark the result uncacheable.
			if ( $result->cacheable ) {
				$this->cache->put( $post->ID, $post->post_content, $context, $result->html, $result->dependencies );
			}
			$this->enqueue_late();

			return $result->html;
		} catch ( \Throwable $exception ) {
			return $this->fallback( $content, $post->ID );
		} finally {
			$this->rendering = false;
		}
	}

	public function enqueue(): void {
		if ( is_admin() || $this->safe_mode->is_globally_disabled() || ! $this->page_has_documents() ) {
			return;
		}

		$this->enqueue_assets();
	}

	/**
	 * Whether the main query will show at least one DolPress document: the
	 * singular post itself, or any post on an archive, blog index or search page.
	 */
	private function page_has_documents(): bool {
		if ( is_singular() ) {
			$post = get_queried_object();

			return $post instanceof \WP_Post && $this->settings->is_enabled_post_type( $post->post_type );
		}

		global $wp_query;
		if ( ! $wp_query instanceof \WP_Query ) {
			return false;
		}

		foreach ( $wp_query->posts as $post ) {
			if ( $post instanceof \WP_Post && $this->settings->is_enabled_post_type( $post->post_type ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Documents can also appear outside the main query (block-theme Query Loop
	 * blocks, widgets). Enqueue when one actually renders; WordPress prints
	 * late-enqueued footer scripts and late styles itself.
	 */
	private function enqueue_late(): void {
		if ( ! $this->enqueued && did_action( 'wp_enqueue_scripts' ) && ! is_feed() && ! wp_is_serving_rest_request() ) {
			$this->enqueue_assets();
		}
	}

	private function enqueue_assets(): void {
		if ( $this->enqueued ) {
			return;
		}
		$this->enqueued = true;

		$style = DOLPRESS_PATH . 'assets/dist/frontend.css';
		if ( is_readable( $style ) ) {
			wp_enqueue_style(
				'dolpress-frontend',
				DOLPRESS_URL . 'assets/dist/frontend.css',
				array(),
				DOLPRESS_VERSION
			);
		}

		$script = DOLPRESS_PATH . 'assets/dist/frontend.js';
		if ( is_readable( $script ) ) {
			wp_enqueue_script(
				'dolpress-frontend',
				DOLPRESS_URL . 'assets/dist/frontend.js',
				array(),
				DOLPRESS_VERSION,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
			wp_localize_script(
				'dolpress-frontend',
				'dolpressFront',
				array(
					'rest'    => esc_url_raw( rest_url( 'dolpress/v1/' ) ),
					'nonce'   => wp_create_nonce( 'wp_rest' ),
					'strings' => self::strings(),
				)
			);
		}
	}

	/**
	 * Messages the frontend runtime announces to screen readers.
	 *
	 * @return array<string, string>
	 */
	public static function strings(): array {
		return array(
			/* translators: Announced after document fields were saved. */
			'saved'        => __( 'Saved.', 'dolpress' ),
			/* translators: Announced when saving document fields failed. */
			'saveFailed'   => __( 'Save failed.', 'dolpress' ),
			/* translators: Announced after a document macro ran. */
			'done'         => __( 'Done.', 'dolpress' ),
			/* translators: Announced when a document macro failed. */
			'actionFailed' => __( 'Action failed.', 'dolpress' ),
			/* translators: Confirmation prompt for a pop-up macro button that has no label. */
			'confirm'      => __( 'Continue?', 'dolpress' ),
			/* translators: Announced when a song starts playing. */
			'playing'      => __( 'Playing song.', 'dolpress' ),
			/* translators: Announced when a song string has no notes to play. */
			'noNotes'      => __( 'Song has no playable notes.', 'dolpress' ),
		);
	}

	private function fallback( string $source, int $post_id ): string {
		$behaviour = (string) $this->settings->get( 'fallback_behaviour', 'escaped' );
		if ( 'snapshot' === $behaviour ) {
			$snapshot = get_post_meta( $post_id, Cache::SNAP_KEY, true );
			if ( is_string( $snapshot ) && '' !== $snapshot ) {
				return Html::kses( $snapshot );
			}
		}

		$notice = '';
		if ( current_user_can( 'edit_post', $post_id ) ) {
			$notice = '<p class="dolpress-fallback-notice">' . esc_html__( 'DolPress is showing escaped source because rendering is unavailable.', 'dolpress' ) . '</p>';
		}

		return $notice . '<pre class="dolpress-fallback">' . esc_html( $source ) . '</pre>';
	}
}
