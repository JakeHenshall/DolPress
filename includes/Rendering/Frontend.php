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
use Nought\DolPress\Support\DocumentPolicy;
use Nought\DolPress\Support\SettingsRepository;

final class Frontend {
	/**
	 * Stands in for a document while core and other plugins filter the_content.
	 * An element, because some plugins strip HTML comments from content.
	 */
	private const PLACEHOLDER = '<div data-dolpress-document></div>';

	/** The placeholder, also as HTML and XML parsers write it back. */
	private const PLACEHOLDER_PATTERN = '#(?:<p>\s*)?<div data-dolpress-document(?:="")?\s*(?:/>|>\s*</div>)(?:\s*</p>)?#';

	private bool $rendering = false;

	/**
	 * One entry per the_content call in progress: the document claimed, or null.
	 *
	 * @var list<\WP_Post|null>
	 */
	private array $claims = array();

	/** The document that as_shown() is asking about, and its text. */
	private ?\WP_Post $asked = null;

	private string $asked_text = '';

	private bool $needs_style = false;

	private bool $needs_script = false;

	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly RendererInterface $renderer,
		private readonly SafeMode $safe_mode,
		private readonly Cache $cache
	) {}

	public function register(): void {
		add_filter( 'the_content', array( $this, 'claim_content' ), PHP_INT_MIN );
		add_filter( 'the_content', array( $this, 'filter_content' ), 20 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Runs before every other the_content filter and swaps a document's source
	 * for a placeholder. Otherwise core runs shortcodes and oEmbed requests on
	 * the source, only for the result to be thrown away.
	 *
	 * @param mixed $content Usually a string; themes also pass null here.
	 */
	public function claim_content( mixed $content ): mixed {
		$post           = is_string( $content ) ? $this->document_for( $content ) : null;
		$post           = null !== $this->asked && $content === $this->asked->post_content ? $this->asked : $post;
		$this->claims[] = $post;

		return null === $post ? $content : self::PLACEHOLDER;
	}

	/**
	 * Puts the rendered document where claim_content() left the placeholder,
	 * keeping anything other plugins added around it.
	 */
	public function filter_content( mixed $content ): mixed {
		$post = array_pop( $this->claims );
		if ( null === $post || ! is_string( $content ) ) {
			return $content;
		}

		// Without the placeholder another plugin replaced the content, for
		// example with a members-only notice. Never undo that.
		$parts = preg_split( self::PLACEHOLDER_PATTERN, $content, 2 );
		if ( ! is_array( $parts ) || 2 !== count( $parts ) ) {
			return $content;
		}

		return $parts[0] . ( $post === $this->asked ? '<div data-dolpress-document>' . $this->asked_text . '</div>' : $this->render_post( $post ) ) . $parts[1];
	}

	/**
	 * A document's text as its page would show it: $text itself, or what a
	 * membership plugin shows in its place, such as a notice or the first words.
	 * Plugins decide that while they filter the_content, so ask them.
	 *
	 * @param string $text Readable text, as HTML.
	 */
	public function as_shown( \WP_Post $document, string $text ): string {
		if ( null !== $this->asked ) {
			return ''; // A plugin wants an excerpt while it decides.
		}

		$query   = $GLOBALS['wp_query'] ?? null;
		$in_loop = is_object( $query ) && $query->in_the_loop;
		$post    = $GLOBALS['post'] ?? null;
		$filters = $GLOBALS['wp_current_filter'] ?? array();
		$hook    = $GLOBALS['wp_filter']['the_content'] ?? null;
		$claims  = $this->claims;

		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- what plugins look at to decide; all restored below.
		$this->asked                    = $document;
		$this->asked_text               = $text;
		$GLOBALS['post']                = $document;
		$GLOBALS['wp_current_filter'][] = 'get_the_excerpt';
		if ( is_object( $query ) ) {
			$query->in_the_loop = true;
		}
		if ( is_object( $hook ) ) {
			// Some filters remove themselves after one use; the page needs them.
			$GLOBALS['wp_filter']['the_content'] = clone $hook;
			// As in wp_trim_excerpt(): these images are not the first on the page.
			remove_filter( 'the_content', 'wp_filter_content_tags', 12 );
		}
		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, applied for compatibility.
			$shown = apply_filters( 'the_content', $document->post_content );
		} finally {
			if ( is_object( $hook ) ) {
				$GLOBALS['wp_filter']['the_content'] = $hook;
			}
			if ( is_object( $query ) ) {
				$query->in_the_loop = $in_loop;
			}
			$GLOBALS['wp_current_filter'] = $filters;
			$GLOBALS['post']              = $post;
			$this->asked                  = null;
			$this->claims                 = $claims;
		}
		// phpcs:enable

		if ( ! is_string( $shown ) ) {
			return '';
		}

		// Links and the like added to the text do not matter; missing words do.
		$words  = static fn( string $html ): string => html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$intact = 1 === preg_match( '#<div data-dolpress-document[^>]*>(.*?)</div>#s', $shown, $found ) && $words( $found[1] ) === $words( $text );

		return $intact || $shown === $document->post_content ? $text : $shown;
	}

	/**
	 * The current post when $content is its DolPress source, or null.
	 *
	 * Applies on singular views, archives, the blog index, search, feeds, REST
	 * `content.rendered` and admin-ajax "load more" requests: anywhere
	 * the_content runs for a DolPress post.
	 */
	private function document_for( string $content ): ?\WP_Post {
		if ( $this->rendering || ( is_admin() && ! wp_doing_ajax() ) ) {
			return null;
		}

		$post = get_post();
		if ( ! $post instanceof \WP_Post
			|| ! $this->settings->is_enabled_post_type( $post->post_type )
			|| '' === trim( $post->post_content )
			|| post_password_required( $post )
			|| ! self::is_source_of( $content, $post )
			|| ! DocumentPolicy::is_document( $post )
		) {
			return null;
		}

		return $post;
	}

	/**
	 * Whether $content came from this post. Widgets, page builders and the
	 * password form also go through the_content while a post is current.
	 */
	private static function is_source_of( string $content, \WP_Post $post ): bool {
		$source = $post->post_content;
		if ( str_contains( $source, '<!--more' ) || str_contains( $source, '<!--nextpage' ) ) {
			return true; // Core passes only a part of these.
		}

		// The Post Content block escapes "]]>" before filtering.
		return str_contains( str_replace( ']]>', ']]&gt;', $content ), str_replace( ']]>', ']]&gt;', trim( $source ) ) );
	}

	private function render_post( \WP_Post $post ): string {
		if ( $this->safe_mode->is_globally_disabled() ) {
			return $this->fallback( $post );
		}

		$this->rendering = true;
		try {
			$context = RenderContext::for_post( $post->ID, is_preview(), false );
			$context = apply_filters( 'dolpress/render_context', $context, $post );
			// The cache holds the visitor's version, which has no save button.
			$cached = $context->can_edit() ? null : $this->cache->get( $post->ID, $post->post_content, $context );
			if ( is_string( $cached ) ) {
				$this->enqueue_for( $cached );
				return $cached;
			}

			$result = $this->renderer->render( $post->post_content, $context );
			if ( '' === trim( $result->html ) ) {
				return $this->fallback( $post );
			}

			// Commands whose output dependency tracking cannot cover (breadcrumbs,
			// third-party commands) mark the result uncacheable.
			// Excerpts are left out while as_shown() is asking.
			if ( $result->cacheable && null === $this->asked ) {
				$this->cache->put( $post->ID, $post->post_content, $context, $result->html, $result->dependencies );
			}
			$this->enqueue_for( $result->html );

			return $result->html;
		} catch ( \Throwable $exception ) {
			return $this->fallback( $post );
		} finally {
			$this->rendering = false;
		}
	}

	public function enqueue(): void {
		if ( is_admin() || $this->safe_mode->is_globally_disabled() ) {
			return;
		}

		if ( $this->needs_style || $this->page_has_documents() ) {
			$this->enqueue_style();
		}
		// Block themes render the content before this hook.
		if ( $this->needs_script ) {
			$this->enqueue_script();
		}
	}

	/**
	 * Whether the main query will show at least one DolPress document: the
	 * singular post itself, or any post on an archive, blog index or search page.
	 */
	private function page_has_documents(): bool {
		if ( is_singular() ) {
			return $this->is_document( get_queried_object() );
		}

		global $wp_query;
		if ( ! $wp_query instanceof \WP_Query ) {
			return false;
		}

		foreach ( $wp_query->posts as $post ) {
			if ( $this->is_document( $post ) ) {
				return true;
			}
		}

		return false;
	}

	private function is_document( mixed $post ): bool {
		return $post instanceof \WP_Post && $this->settings->is_enabled_post_type( $post->post_type ) && DocumentPolicy::is_document( $post );
	}

	/**
	 * Loads what this document needs. Documents can also appear outside the
	 * main query (Query Loop blocks, widgets); WordPress prints late-enqueued
	 * footer scripts and late styles itself.
	 */
	private function enqueue_for( string $html ): void {
		if ( is_feed() || wp_is_serving_rest_request() ) {
			return;
		}

		$this->needs_style  = true;
		$this->needs_script = $this->needs_script || self::needs_script( $html );
		if ( did_action( 'wp_enqueue_scripts' ) ) {
			$this->enqueue();
		}
	}

	/**
	 * Most documents are only text and need no JavaScript at all.
	 */
	public static function needs_script( string $html ): bool {
		return 1 === preg_match( '/<[a-z][^>]*\s(?:data-dolpress-(?:action|song)=|class="[^"]*\bdolpress-form\b)/i', $html );
	}

	private function enqueue_style(): void {
		if ( is_readable( DOLPRESS_PATH . 'assets/dist/frontend.css' ) ) {
			wp_enqueue_style(
				'dolpress-frontend',
				DOLPRESS_URL . 'assets/dist/frontend.css',
				array(),
				DOLPRESS_VERSION
			);
		}
	}

	private function enqueue_script(): void {
		if ( wp_script_is( 'dolpress-frontend', 'enqueued' ) || ! is_readable( DOLPRESS_PATH . 'assets/dist/frontend.js' ) ) {
			return;
		}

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

	/**
	 * Messages the frontend runtime shows next to a control.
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
			/* translators: Announced when the reader stops a song. */
			'stopped'      => __( 'Song stopped.', 'dolpress' ),
			/* translators: Announced when a song string has no notes to play. */
			'noNotes'      => __( 'Song has no playable notes.', 'dolpress' ),
		);
	}

	private function fallback( \WP_Post $post ): string {
		$behaviour = (string) $this->settings->get( 'fallback_behaviour', 'escaped' );
		if ( 'snapshot' === $behaviour ) {
			$snapshot = get_post_meta( $post->ID, Cache::SNAP_KEY, true );
			if ( is_string( $snapshot ) && '' !== $snapshot ) {
				return Html::kses( $snapshot );
			}
		}

		$notice = '';
		if ( current_user_can( 'edit_post', $post->ID ) ) {
			$notice = '<p class="dolpress-fallback-notice">' . esc_html__( 'DolPress is showing escaped source because rendering is unavailable.', 'dolpress' ) . '</p>';
		}

		return $notice . '<pre class="dolpress-fallback">' . esc_html( $post->post_content ) . '</pre>';
	}
}
