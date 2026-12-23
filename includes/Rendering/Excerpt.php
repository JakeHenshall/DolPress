<?php
/**
 * Plain-text excerpts for DolPress documents.
 *
 * WordPress builds automatic excerpts by running the_content and stripping
 * tags. Frontend skips nested renders and posts other than the global one, so
 * core ended up stripping tags from raw DolDoc source and printing
 * `$TX,"..."$`. This builds the excerpt from the parsed document's readable
 * text instead: no rendering, no queries, no recursion.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Rendering;

use Nought\DolPress\Contracts\ParserInterface;
use Nought\DolPress\Parser\CommandNode;
use Nought\DolPress\Parser\Node;
use Nought\DolPress\Parser\TextNode;
use Nought\DolPress\Support\DocumentPolicy;
use Nought\DolPress\Support\SettingsRepository;

final class Excerpt {
	/**
	 * Commands whose argument is reader-visible prose, mapped to that argument.
	 */
	private const TEXT_ARGUMENTS = array(
		'TX' => 'TEXT',
		'LK' => 'TEXT',
		'TR' => 'TITLE',
	);

	/**
	 * Documents found to have no readable text, by post ID.
	 *
	 * @var array<int, true>
	 */
	private array $textless = array();

	/**
	 * The description of the document this page is about, by post ID.
	 *
	 * @var array<int, string>
	 */
	private array $prepared = array();

	/**
	 * The posts that have a borrowed excerpt while the page head is printed.
	 *
	 * @var list<\WP_Post>
	 */
	private array $described = array();

	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly ParserInterface $parser,
		private readonly Frontend $frontend
	) {}

	public function register(): void {
		// Before core's wp_trim_excerpt (priority 10), which only acts on an
		// empty excerpt and so leaves ours alone.
		add_filter( 'get_the_excerpt', array( $this, 'filter_excerpt' ), 9, 2 );
		add_filter( 'get_the_excerpt', array( $this, 'discard_source' ), 11, 2 );
		add_action( 'template_redirect', array( $this, 'prepare_description' ), PHP_INT_MAX );
		add_action( 'wp_head', array( $this, 'lend_description' ), PHP_INT_MIN );
		add_action( 'wp_head', array( $this, 'forget_description' ), PHP_INT_MAX );
		add_filter( 'rank_math/replacements', array( $this, 'describe_in_template' ), 10, 2 );
		add_filter( 'wpseo_replacements', array( $this, 'describe_in_template' ), 10, 2 );
	}

	/**
	 * Asking what a visitor may read runs the_content. Do so before the template
	 * starts, as page builders and themes do not expect it inside wp_head.
	 */
	public function prepare_description(): void {
		$post = is_singular() && ! is_feed() && ! is_embed() ? get_queried_object() : null;
		if ( $post instanceof \WP_Post && '' === $post->post_excerpt && $this->is_open_document( $post ) ) {
			$level = ob_get_level();
			ob_start(); // Some filters print, which would come before the page.
			try {
				$this->prepared = array( $post->ID => $this->description( $post ) );
			} finally {
				// A filter may also have closed this buffer, or left its own open.
				while ( ob_get_level() > $level && ob_end_clean() ) {
					continue;
				}
			}
		}
	}

	/**
	 * SEO and sharing plugins describe a page by its excerpt or, without one, by
	 * the stored content: raw DolDoc source in search results. Lend them the
	 * readable text while they print the page head.
	 */
	public function lend_description(): void {
		// Usually one object, but two for a page address like /about/.
		foreach ( array( get_queried_object(), $GLOBALS['post'] ?? null ) as $post ) {
			if ( $post instanceof \WP_Post && isset( $this->prepared[ $post->ID ] ) && '' === $post->post_excerpt ) {
				$post->post_excerpt = $this->prepared[ $post->ID ];
				$this->described[]  = $post;
			}
		}
	}

	public function forget_description(): void {
		foreach ( $this->described as $post ) {
			$post->post_excerpt = '';
		}
		$this->described = array();
	}

	/**
	 * Rank Math and Yoast fill description templates from their own copy of the
	 * post. Rank Math does so for locked posts too.
	 *
	 * @param mixed $replacements Text by variable.
	 * @param mixed $args         The post's fields, on a post.
	 * @return mixed
	 */
	public function describe_in_template( $replacements, $args = null ) {
		$id   = is_object( $args ) && isset( $args->ID ) ? (int) $args->ID : 0;
		$used = is_array( $replacements ) ? array_intersect( array( '%excerpt%', '%%excerpt%%', '%%post_content%%' ), array_keys( $replacements ) ) : array();
		$post = $id > 0 && array() !== $used ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || ! $this->is_shown_document( $post ) ) {
			return $replacements;
		}

		foreach ( $used as $variable ) {
			if ( '' === $post->post_excerpt || '%%post_content%%' === $variable ) {
				$replacements[ $variable ] = $this->description( $post );
			}
		}

		return $replacements;
	}

	/**
	 * A sentence or two about a document. Its title, or else the site's, if there
	 * is nothing to quote or visitors may not read it.
	 */
	private function description( \WP_Post $post ): string {
		if ( isset( $this->prepared[ $post->ID ] ) ) {
			return $this->prepared[ $post->ID ];
		}

		// The beginning of a long document will do.
		$text = post_password_required( $post ) ? '' : esc_html( $this->plain_text( mb_substr( $post->post_content, 0, 8192 ) ) );
		if ( '' === $text || $this->frontend->as_shown( $post, $text ) !== $text ) {
			$title = trim( wp_strip_all_tags( $post->post_title ) );
			$text  = esc_html( '' === $title ? get_bloginfo( 'name' ) : $title );
		}

		return wp_trim_words( $text, 55, '…' );
	}

	private function is_open_document( \WP_Post $post ): bool {
		return ! post_password_required( $post ) && $this->is_shown_document( $post );
	}

	private function is_shown_document( \WP_Post $post ): bool {
		return $this->settings->is_enabled_post_type( $post->post_type )
			&& ! $this->settings->is_globally_disabled()
			&& DocumentPolicy::is_document( $post );
	}

	/**
	 * @param mixed                 $excerpt
	 * @param \WP_Post|int|null|mixed $post
	 */
	public function filter_excerpt( $excerpt, $post = null ): string {
		$excerpt = is_string( $excerpt ) ? $excerpt : '';
		if ( '' !== trim( $excerpt ) ) {
			return $excerpt; // A hand-written excerpt always wins.
		}

		$post = get_post( $post instanceof \WP_Post || is_int( $post ) ? $post : null );
		if ( ! $post instanceof \WP_Post || ! $this->is_open_document( $post ) ) {
			return $excerpt;
		}

		$html = $this->frontend->as_shown( $post, esc_html( $this->plain_text( $post->post_content ) ) );
		if ( '' === trim( wp_strip_all_tags( $html ) ) ) {
			$this->textless[ $post->ID ] = true;
			return '';
		}

		// Mirror wp_trim_excerpt() so themes' length/more filters still apply.
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core excerpt hooks, applied for compatibility.
		$length  = (int) apply_filters( 'excerpt_length', 55 );
		$more    = (string) apply_filters( 'excerpt_more', ' [&hellip;]' );
		$trimmed = wp_trim_words( $html, $length, $more );

		return (string) apply_filters( 'wp_trim_excerpt', $trimmed, '' );
		// phpcs:enable
	}

	/**
	 * A document made only of fields, buttons or widgets has no text to quote.
	 * Core then builds an excerpt from the raw source; drop it.
	 *
	 * @param mixed                   $excerpt
	 * @param \WP_Post|int|null|mixed $post
	 */
	public function discard_source( $excerpt, $post = null ): string {
		$post = get_post( $post instanceof \WP_Post || is_int( $post ) ? $post : null );
		if ( $post instanceof \WP_Post && isset( $this->textless[ $post->ID ] ) ) {
			unset( $this->textless[ $post->ID ] );
			return '';
		}

		return is_string( $excerpt ) ? $excerpt : '';
	}

	/**
	 * Readable text of a DolPress document with all command syntax removed.
	 */
	public function plain_text( string $source ): string {
		if ( '' === trim( $source ) ) {
			return '';
		}

		$parts = array();
		$this->collect( $this->parser->parse( $source )->document->children, $parts );

		$text = preg_replace( '/\s+/u', ' ', implode( ' ', $parts ) );

		return trim( is_string( $text ) ? $text : '' );
	}

	/**
	 * @param list<Node>   $nodes
	 * @param list<string> $parts
	 */
	private function collect( array $nodes, array &$parts ): void {
		$after_text = false;
		foreach ( $nodes as $node ) {
			if ( $node instanceof TextNode ) {
				// "$$5" is two pieces of text that belong together.
				if ( $after_text ) {
					$parts[] = array_pop( $parts ) . $node->value;
				} else {
					$parts[] = $node->value;
				}
				$after_text = true;
				continue;
			}
			$after_text = false;

			if ( ! $node instanceof CommandNode || $node->unknown || $node->malformed ) {
				continue;
			}

			$code = strtoupper( $node->code );
			if ( isset( self::TEXT_ARGUMENTS[ $code ] ) ) {
				$named = $node->named_arguments();
				$value = $named[ self::TEXT_ARGUMENTS[ $code ] ] ?? $named['_0'] ?? null;
				if ( is_string( $value ) && '' !== trim( $value ) ) {
					$parts[] = $value;
				}
			}

			if ( array() !== $node->children ) {
				$this->collect( $node->children, $parts );
			}
		}
	}
}
