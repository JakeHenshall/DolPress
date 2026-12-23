<?php
/**
 * Rendered output cache.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Rendering;

use Nought\DolPress\Support\SettingsRepository;

final class Cache {
	public const META_KEY          = '_dolpress_render_cache';
	public const SNAP_KEY          = '_dolpress_snapshot';
	private const VERSION_PREFIX   = 'dolpress_cache_version_';
	private const DEPENDENCY_TYPES = array( 'attachment', 'bin', 'comment', 'menu', 'meta', 'option', 'post', 'term', 'user' );

	/** Shape of a stored render. Change it to drop every older entry. */
	public const SCHEMA = 'slashed-1';

	/**
	 * Site settings that change URLs, dates or identity in rendered output.
	 * custom_logo lives in theme_mods_<stylesheet>.
	 */
	private const OPTIONS = array(
		'blogname',
		'blogdescription',
		'site_icon',
		'site_logo',
		'home',
		'siteurl',
		'permalink_structure',
		'category_base',
		'tag_base',
		'show_on_front',
		'page_on_front',
		'page_for_posts',
		'date_format',
		'time_format',
		'timezone_string',
		'gmt_offset',
		'stylesheet',
		'template',
		'show_avatars',
		'avatar_default',
		'avatar_rating',
	);

	/**
	 * Counters raised in this request; true when they must be raised again.
	 *
	 * @var array<string, bool>
	 */
	private array $bumped = array();

	public function __construct( private readonly SettingsRepository $settings ) {}

	public function register(): void {
		add_action( 'save_post', array( $this, 'invalidate_post' ) );
		add_action( 'transition_post_status', array( $this, 'on_post_status' ), 10, 2 );
		add_action( 'deleted_post', array( $this, 'on_deleted_post' ), 10, 2 );
		// Attachments never fire save_post; alt text and files change here.
		add_action( 'edit_attachment', fn() => $this->bump( 'attachment' ) );
		add_action( 'delete_attachment', fn() => $this->bump( 'attachment' ) );
		add_action( 'edited_term', fn() => $this->bump( 'term' ) );
		add_action( 'created_term', fn() => $this->bump( 'term' ) );
		add_action( 'delete_term', fn() => $this->bump( 'term' ) );
		add_action( 'set_object_terms', array( $this, 'on_object_terms' ), 10, 6 );
		add_action( 'wp_update_nav_menu', fn() => $this->bump( 'menu' ) );
		add_action( 'comment_post', fn() => $this->bump( 'comment' ) );
		add_action( 'edit_comment', fn() => $this->bump( 'comment' ) );
		add_action( 'deleted_comment', fn() => $this->bump( 'comment' ) );
		// Approving or unapproving from moderation does not fire edit_comment.
		add_action( 'transition_comment_status', fn() => $this->bump( 'comment' ) );
		add_action( 'profile_update', fn() => $this->bump( 'user' ) );
		add_action( 'deleted_user', fn() => $this->bump( 'user' ) );
		add_action( 'added_post_meta', array( $this, 'on_post_meta' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'on_post_meta' ), 10, 4 );
		add_action( 'deleted_post_meta', array( $this, 'on_post_meta' ), 10, 4 );
		add_action( 'added_option', array( $this, 'on_option' ) );
		add_action( 'updated_option', array( $this, 'on_option' ) );
		add_action( 'shutdown', array( $this, 'flush_repeats' ) );
	}

	public function enabled(): bool {
		return (bool) $this->settings->get( 'cache_enabled', true );
	}

	/**
	 * Plugins set this for a page that is not for everyone, for example when a
	 * paying reader without a WordPress account is recognised by a cookie.
	 */
	private static function is_forbidden(): bool {
		return defined( 'DONOTCACHEPAGE' ) && (bool) constant( 'DONOTCACHEPAGE' );
	}

	public function get( int $post_id, string $source, RenderContext $context ): ?string {
		// Membership plugins may show someone who is signed in more, or less.
		if ( ! $this->enabled() || self::is_forbidden() || $context->is_preview || $context->user_id > 0 ) {
			return null;
		}

		$stored = get_post_meta( $post_id, self::META_KEY, true );
		if ( ! is_array( $stored ) || ! isset( $stored['dependencies'] ) || ! is_array( $stored['dependencies'] ) ) {
			return null;
		}

		if ( ! isset( $stored['v'] ) || self::SCHEMA !== $stored['v'] ) {
			return null; // Stored by an older version of the plugin.
		}

		$hash = $this->hash( $source, $context, $stored['dependencies'] );
		if ( ( $stored['hash'] ?? '' ) !== $hash ) {
			return null;
		}

		return is_string( $stored['html'] ?? null ) ? $stored['html'] : null;
	}

	/**
	 * @param array<string, mixed> $dependencies
	 */
	public function put( int $post_id, string $source, RenderContext $context, string $html, array $dependencies = array() ): void {
		if ( ! $this->enabled() || self::is_forbidden() || $context->is_preview || $context->user_id > 0 ) {
			return;
		}

		$types = $this->dependency_types( $dependencies );
		$hash  = $this->hash( $source, $context, $types );
		// update_post_meta() unslashes, which would eat backslashes.
		update_post_meta(
			$post_id,
			self::META_KEY,
			wp_slash(
				array(
					'v'            => self::SCHEMA,
					'hash'         => $hash,
					'html'         => $html,
					'dependencies' => $types,
				)
			)
		);
		if ( 'snapshot' === $this->settings->get( 'fallback_behaviour', 'escaped' ) ) {
			update_post_meta( $post_id, self::SNAP_KEY, wp_slash( $html ) );
		}
	}

	/**
	 * Drops one post's own render. Pages that show other posts depend on the
	 * "post" counter, which on_post_status() raises when visitors can tell.
	 */
	public function invalidate_post( int $post_id ): void {
		if ( ( function_exists( 'wp_is_post_revision' ) && wp_is_post_revision( $post_id ) ) || ( function_exists( 'wp_is_post_autosave' ) && wp_is_post_autosave( $post_id ) ) ) {
			return;
		}

		delete_post_meta( $post_id, self::META_KEY );
	}

	/**
	 * WordPress also fires this when a published post is updated without a
	 * status change. Drafts are invisible, so saving one flushes nothing.
	 */
	public function on_post_status( string $new_status, string $old_status ): void {
		if ( 'publish' === $new_status || 'publish' === $old_status ) {
			$this->bump( 'post' );
		}
	}

	public function on_deleted_post( int $post_id, ?\WP_Post $post = null ): void {
		unset( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		if ( 'attachment' === $post->post_type ) {
			$this->bump( 'attachment' );
		} elseif ( 'publish' === $post->post_status ) {
			$this->bump( 'post' );
		}
	}

	public function flush_all(): void {
		foreach ( self::DEPENDENCY_TYPES as $type ) {
			$this->bump( $type );
		}
	}

	public function on_option( string $option ): void {
		if ( SettingsRepository::OPTION_KEY === $option ) {
			$this->settings->flush_cache();
			$this->flush_all();
			return;
		}

		if ( in_array( $option, self::OPTIONS, true ) || str_starts_with( $option, 'theme_mods_' ) ) {
			$this->bump( 'option' );
		}
	}

	/**
	 * Core fires this on every save, usually with the terms the post already had.
	 *
	 * @param array<mixed> $terms
	 * @param array<mixed> $tt_ids
	 * @param array<mixed> $old_tt_ids
	 */
	public function on_object_terms( int $object_id, array $terms, array $tt_ids, string $taxonomy, bool $append, array $old_tt_ids ): void {
		unset( $object_id, $terms, $taxonomy, $append );
		if ( array() !== array_diff( $tt_ids, $old_tt_ids ) || array() !== array_diff( $old_tt_ids, $tt_ids ) ) {
			$this->bump( 'term' );
		}
	}

	public function on_post_meta( mixed $meta_id, int $post_id, string $meta_key, mixed $meta_value = null ): void {
		unset( $meta_id, $meta_value );
		if ( in_array( $meta_key, array( self::META_KEY, self::SNAP_KEY ), true ) ) {
			return;
		}

		if ( '_dolpress_bins' === $meta_key ) {
			$this->bump( 'bin' );
			return;
		}

		// Cropping, and plugins that write alt text, change only these.
		if ( in_array( $meta_key, array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_image_alt' ), true ) ) {
			$this->bump( 'attachment' );
			return;
		}

		if ( '_thumbnail_id' === $meta_key ) {
			if ( 'publish' === get_post_status( $post_id ) ) {
				$this->bump( 'post' );
			}
			return;
		}

		if ( str_starts_with( $meta_key, '_' ) ) {
			return; // Other private meta never appears in public render output.
		}

		// Public keys invalidate per key; unrelated keys no longer flush every cached document.
		$key = sanitize_key( $meta_key );
		if ( '' === $key || strlen( $key ) > 64 ) {
			$this->bump( 'meta' );
			return;
		}
		$this->bump( 'meta:' . $key );
	}

	public function snapshot( int $post_id ): string {
		$value = get_post_meta( $post_id, self::SNAP_KEY, true );
		return is_string( $value ) ? $value : '';
	}

	/**
	 * @param list<string> $dependencies
	 */
	private function hash( string $source, RenderContext $context, array $dependencies ): string {
		// One query for every counter instead of one each.
		$names = array_map( static fn( string $type ): string => self::VERSION_PREFIX . $type, $dependencies );
		if ( str_contains( implode( '|', $dependencies ), 'meta:' ) ) {
			$names[] = self::VERSION_PREFIX . 'meta';
		}
		wp_prime_option_caches( $names );

		$versions = array();
		foreach ( $dependencies as $type ) {
			$versions[ $type ] = $this->version( $type );
		}

		return hash( 'sha256', DOLPRESS_VERSION . '|html-flow|' . $source . '|' . wp_json_encode( $context->cache_key_parts() ) . '|' . wp_json_encode( $versions ) );
	}

	/**
	 * @param array<string, mixed> $dependencies
	 * @return list<string>
	 */
	private function dependency_types( array $dependencies ): array {
		$types = array_values( array_intersect( array_keys( $dependencies ), self::DEPENDENCY_TYPES ) );

		// Meta dependencies are tracked per key: on_post_meta() bumps
		// "meta:<key>", so the hash must include those counters or edits to a
		// public field (e.g. via the /form endpoint) never invalidate the cache.
		if ( isset( $dependencies['meta'] ) && is_array( $dependencies['meta'] ) ) {
			$types = array_values( array_diff( $types, array( 'meta' ) ) );
			foreach ( $dependencies['meta'] as $meta_key ) {
				$key     = sanitize_key( (string) $meta_key );
				$types[] = ( '' === $key || strlen( $key ) > 64 ) ? 'meta' : 'meta:' . $key;
			}
		}

		$types[] = 'option';
		$types   = array_values( array_unique( $types ) );
		sort( $types );
		return $types;
	}

	private function version( string $type ): int {
		if ( ! str_starts_with( $type, 'meta:' ) ) {
			if ( ! in_array( $type, self::DEPENDENCY_TYPES, true ) ) {
				return 1;
			}

			return max( 1, (int) get_option( self::VERSION_PREFIX . $type, 1 ) );
		}

		// Per-meta-key counters fall back to the global meta counter so legacy
		// flush_all() invalidation still takes effect for keyed documents.
		$local = (int) get_option( self::VERSION_PREFIX . $type, 1 );
		$base  = (int) get_option( self::VERSION_PREFIX . 'meta', 1 );

		return max( 1, $local + $base );
	}

	/**
	 * Raises counters that changed more than once in this request. Without it,
	 * a page cached halfway through an import would keep that half.
	 */
	public function flush_repeats(): void {
		foreach ( array_keys( array_filter( $this->bumped ) ) as $type ) {
			$this->bumped[ $type ] = false;
			$this->increment( $type );
		}
	}

	private function bump( string $type ): void {
		if ( ! in_array( $type, self::DEPENDENCY_TYPES, true ) && ! str_starts_with( $type, 'meta:' ) ) {
			return;
		}

		// The memo below belongs to the current site only.
		if ( function_exists( 'ms_is_switched' ) && ms_is_switched() ) {
			$this->increment( $type );
			return;
		}

		if ( isset( $this->bumped[ $type ] ) ) {
			$this->bumped[ $type ] = true;
			return;
		}

		$this->bumped[ $type ] = false;
		$this->increment( $type );
	}

	private function increment( string $type ): void {
		$key = self::VERSION_PREFIX . $type;
		update_option( $key, (int) get_option( $key, 1 ) + 1, false );
	}
}
