<?php
/**
 * Tells DolPress documents apart from ordinary WordPress content.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Support;

use Nought\DolPress\Parser\Codes;
use Nought\DolPress\Plugin;

/**
 * Posts and pages are enabled as soon as the plugin is active, but most sites
 * already have block or classic content in them. Reading that as DolDoc source
 * printed its HTML as text, so only content that uses DolPress is claimed.
 */
final class DocumentPolicy {
	/**
	 * Fingerprint of the content DolPress last saved, or "1" for a post that was
	 * only started here. Content may hold no command yet, so it cannot tell.
	 * Revisions have their own, for previews and restores.
	 */
	public const META_KEY = '_dolpress_document';

	/** Edit-screen query argument: open this post in DolPress anyway. */
	public const OPEN_QUERY = 'dolpress_open';

	/** Query argument on the editor's own REST saves: the post being saved. */
	public const SAVE_QUERY = 'dolpress_save';

	/** HTML tags or comments, but not <!--more-->, <me@example.org> or <Enter>. */
	private const HTML = '#</?(?:a|abbr|address|article|aside|audio|b|big|blockquote|br|button|canvas|caption|center|cite|code|col|colgroup|dd|del|details|dfn|div|dl|dt|em|embed|fieldset|figcaption|figure|font|footer|form|h[1-6]|header|hr|i|iframe|img|input|ins|kbd|label|legend|li|link|main|map|mark|nav|noscript|object|ol|optgroup|option|p|param|picture|pre|q|s|samp|script|section|select|small|source|span|strike|strong|style|sub|summary|sup|svg|table|tbody|td|textarea|tfoot|th|thead|time|tr|track|tt|u|ul|var|video|wbr|[a-z][a-z0-9]*-[a-z0-9-]*)(?:\s[^>]*)?/?>|<!--(?!more|nextpage|noteaser)#i';

	/**
	 * Whether DolPress renders this post.
	 */
	public static function is_document( \WP_Post $post ): bool {
		$content = $post->post_content;
		if ( self::has_command( $content ) ) {
			$is_document = true;
		} elseif ( self::has_blocks( $content ) ) {
			$is_document = false;
		} else {
			$marker = (string) get_post_meta( $post->ID, self::META_KEY, true );
			$marked = '' !== $marker;
			$bare   = 1 === preg_match( '#' . self::command_pattern( '$' ) . '#i', $content );
			if ( self::is_unchanged( $post, $marker ) ) {
				$is_document = true;
			} elseif ( 1 === preg_match( self::HTML, $content ) ) {
				// Old HTML can hold keywords such as "$Id$", and a page builder can
				// fill a post that was started here: neither is enough alone.
				$is_document = $marked && $bare;
			} else {
				$is_document = $bare || ( $marked && ! self::needs_wordpress( $content ) );
			}
		}

		/**
		 * Filters whether DolPress renders a post of an enabled type.
		 *
		 * @param bool     $is_document
		 * @param \WP_Post $post
		 */
		return (bool) apply_filters( 'dolpress/is_document', $is_document, $post );
	}

	/**
	 * Whether a post should keep its native editor: it holds blocks, HTML or
	 * shortcodes that DolPress would show as text, or line breaks or an embed
	 * address that it would run together. A line of prose is safe in both.
	 */
	public static function is_native( \WP_Post $post ): bool {
		$content = $post->post_content;
		if ( '' === trim( $content ) || self::is_document( $post ) ) {
			return false;
		}

		return self::has_blocks( $content )
			|| 1 === preg_match( self::HTML, $content )
			|| self::needs_wordpress( $content );
	}

	/**
	 * Whether the content holds a whole command with arguments. Code samples are
	 * full of "$id, $name" and "id=$id,name=$name", so what follows has to look right.
	 * A failed match goes on after what it read, or hostile text takes minutes.
	 */
	public static function has_command( string $content ): bool {
		$arguments = '(?=\s*[^\s$])(?:[^$"\'`;(){}<>]|"(?:[^"\\\\]|\\\\.)*+(?:"(?:\s*+,?+\s*+\$(*ACCEPT))?|\z))*+(?:(?<![\s,=:.&?+*|\-\[])\$|(*SKIP)(*FAIL))';

		return ! self::has_blocks( $content ) && 1 === preg_match( '#' . self::command_pattern( ',' ) . $arguments . '#is', $content );
	}

	/**
	 * Writes "<" as "&lt;", which reads the same in a document, where the HTML
	 * filter of WordPress would change or drop text. Tags it leaves alone stay
	 * as typed, and so does the argument of $HC$, which is HTML.
	 */
	public static function encode_text( string $source ): string {
		return preg_replace_callback(
			'#\$HC(?:[+-]\w+)*[ \t]*,[^"$]*+"(?:[^"\\\\]|\\\\.)*+(?:"[^$]*+)?(*SKIP)(*FAIL)|<(?=([^<>]*>?))#is',
			static function ( array $tag ): string {
				static $kept = array();
				$html        = '<' . $tag[1];
				if ( ! str_ends_with( $html, '>' ) ) {
					return '&lt;';
				}
				$kept[ $html ] ??= wp_kses( $html, 'post' ) === $html;

				return $kept[ $html ] ? '<' : '&lt;';
			},
			$source
		) ?? $source;
	}

	/**
	 * Records that a post or revision was written in DolPress. Prose without a
	 * command is otherwise ordinary text, and "$$" would show as typed.
	 *
	 * @param string $content As stored; empty for a post that was only opened.
	 */
	public static function mark( int $post_id, string $content = '' ): void {
		// update_post_meta() would write a revision's marker to its post.
		update_metadata( 'post', $post_id, self::META_KEY, '' === $content ? '1' : self::fingerprint( $content ) );
	}

	/**
	 * Exports and some databases change line endings, which mean the same.
	 */
	public static function fingerprint( string $content ): string {
		// WordPress encodes these characters when someone who may not write HTML saves.
		return md5( str_replace( array( "\r\n", "\r", '&lt;', '&gt;', '&amp;' ), array( "\n", "\n", '<', '>', '&' ), $content ) );
	}

	/**
	 * Whether the content is still what DolPress saved.
	 */
	private static function is_unchanged( \WP_Post $post, string $marker ): bool {
		$fingerprint = self::fingerprint( $post->post_content );
		if ( $fingerprint === $marker ) {
			return true;
		}
		if ( ! is_preview() ) {
			return false;
		}

		// A preview shows the content of the author's autosave.
		$autosave = wp_get_post_autosave( $post->ID );
		return $autosave instanceof \WP_Post && get_metadata( 'post', $autosave->ID, self::META_KEY, true ) === $fingerprint;
	}

	/**
	 * Shortcodes, paragraphs and lone embed addresses, which only WordPress
	 * turns into what the author meant.
	 */
	private static function needs_wordpress( string $content ): bool {
		return 1 === preg_match( '#\S\s*\R\s*\S|^\s*https?://\S+\s*$#', $content )
			|| ( str_contains( $content, '[' ) && 1 === preg_match( '/' . get_shortcode_regex() . '/', $content ) );
	}

	public static function has_blocks( string $content ): bool {
		return str_contains( $content, '<!-- wp:' );
	}

	/**
	 * Only known codes count, so prices such as "$US, " stay ordinary text.
	 *
	 * @param string $end What follows the code: "," before arguments, or "$".
	 */
	private static function command_pattern( string $end ): string {
		$codes = array_merge( Codes::CORE, Plugin::instance()?->commands()->codes() ?? array() );

		return '\$/?(?:' . implode( '|', array_map( 'preg_quote', array_unique( $codes ) ) ) . ')(?:[+-]\w+)*[ \t]*' . preg_quote( $end, '#' );
	}
}
