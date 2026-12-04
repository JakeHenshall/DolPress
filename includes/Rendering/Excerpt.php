<?php
/**
 * Plain-text excerpts for DolPress documents.
 *
 * WordPress builds automatic excerpts by running the_content and stripping
 * tags. Frontend::filter_content() intentionally skips non-singular views,
 * nested renders and posts other than the global one, so core ended up
 * stripping tags from raw DolDoc source and printing `$TX,"..."$`. This builds
 * the excerpt from the parsed document's readable text instead: no rendering,
 * no queries, no recursion.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Rendering;

use Nought\DolPress\Contracts\ParserInterface;
use Nought\DolPress\Parser\CommandNode;
use Nought\DolPress\Parser\Node;
use Nought\DolPress\Parser\TextNode;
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

	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly ParserInterface $parser
	) {}

	public function register(): void {
		// Before core's wp_trim_excerpt (priority 10), which only acts on an
		// empty excerpt and so leaves ours alone.
		add_filter( 'get_the_excerpt', array( $this, 'filter_excerpt' ), 9, 2 );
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
		if ( ! $post instanceof \WP_Post
			|| ! $this->settings->is_enabled_post_type( $post->post_type )
			|| $this->settings->is_globally_disabled()
			|| post_password_required( $post )
		) {
			return $excerpt;
		}

		$text = $this->plain_text( $post->post_content );
		if ( '' === $text ) {
			return $excerpt;
		}

		// Mirror wp_trim_excerpt() so themes' length/more filters still apply.
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core excerpt hooks, applied for compatibility.
		$length  = (int) apply_filters( 'excerpt_length', 55 );
		$more    = (string) apply_filters( 'excerpt_more', ' [&hellip;]' );
		$trimmed = wp_trim_words( $text, $length, $more );

		return (string) apply_filters( 'wp_trim_excerpt', $trimmed, '' );
		// phpcs:enable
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
		foreach ( $nodes as $node ) {
			if ( $node instanceof TextNode ) {
				$parts[] = $node->value;
				continue;
			}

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
