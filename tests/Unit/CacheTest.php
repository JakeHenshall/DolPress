<?php
/**
 * Render cache invalidation tests.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Nought\DolPress\Rendering\Cache;
use Nought\DolPress\Support\SettingsRepository;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
final class CacheTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		require_once dirname( __DIR__ ) . '/stubs/WP_Post.php';
		Functions\when( 'wp_prime_option_caches' )->justReturn( null );
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'sanitize_key' )->alias(
			static fn( string $key ): string => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) ?? ''
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_internal_cache_meta_does_not_invalidate_itself(): void {
		Functions\expect( 'update_option' )->never();
		$cache = new Cache( new SettingsRepository() );
		$cache->on_post_meta( 1, 42, Cache::META_KEY, array() );
		$this->addToAssertionCount( 1 );
	}

	public function test_public_meta_change_bumps_per_key_counter(): void {
		Functions\when( 'get_option' )->justReturn( 4 );
		Functions\expect( 'update_option' )
			->once()
			->with( 'dolpress_cache_version_meta:subtitle', 5, false )
			->andReturn( true );

		$cache = new Cache( new SettingsRepository() );
		$cache->on_post_meta( 1, 42, 'subtitle', 'New value' );
		$this->addToAssertionCount( 1 );
	}

	public function test_unrelated_meta_key_does_not_flush_cached_documents(): void {
		// analytics_counter gets its own per-key counter; no global meta bump.
		Functions\when( 'get_option' )->justReturn( 4 );
		Functions\expect( 'update_option' )
			->once()
			->with( 'dolpress_cache_version_meta:analytics_counter', 5, false )
			->andReturn( true );

		$cache = new Cache( new SettingsRepository() );
		$cache->on_post_meta( 1, 42, 'analytics_counter', '7' );
		$this->addToAssertionCount( 1 );
	}

	public function test_private_meta_change_is_ignored(): void {
		Functions\expect( 'update_option' )->never();

		$cache = new Cache( new SettingsRepository() );
		$cache->on_post_meta( 1, 42, '_some_plugin_private', 'x' );
		$this->addToAssertionCount( 1 );
	}

	public function test_cache_entries_carry_schema_version(): void {
		Functions\when( 'get_option' )->justReturn( 1 );
		Functions\when( 'wp_json_encode' )->alias( static fn( mixed $data ): string => (string) json_encode( $data ) );

		$captured = null;
		Functions\expect( 'update_post_meta' )
			->once()
			->andReturnUsing(
				static function ( int $post_id, string $meta_key, mixed $value ) use ( &$captured ): bool {
					if ( Cache::META_KEY === $meta_key ) {
						$captured = $value;
					}

					return true;
				}
			);

		$cache   = new Cache( new SettingsRepository() );
		$context = new \Nought\DolPress\Rendering\RenderContext( 42, false, false, 0 );
		$cache->put( 42, '$TX$', $context, '<div></div>', array( 'meta' => array( 'subtitle' ) ) );

		$this->assertIsArray( $captured );
		$this->assertSame( Cache::SCHEMA, $captured['v'] ?? null );
	}

	public function test_flush_all_still_invalidates_keyed_documents(): void {
		// version('meta:subtitle') must include the global meta counter so a
		// legacy flush_all() bump still invalidates per-key cached documents.
		$versions = array(
			'dolpress_cache_version_meta'          => 3,
			'dolpress_cache_version_meta:subtitle' => 5,
		);
		Functions\when( 'get_option' )->alias(
			static fn( string $name, mixed $default = false ): mixed => $versions[ $name ] ?? ( is_int( $default ) ? $default : 1 )
		);

		$method = new \ReflectionMethod( Cache::class, 'version' );
		$cache  = new Cache( new SettingsRepository() );

		$this->assertSame( 8, $method->invoke( $cache, 'meta:subtitle' ) );
		$this->assertSame( 3, $method->invoke( $cache, 'meta' ) );
		$this->assertSame( 1, $method->invoke( $cache, 'post' ) );
	}

	public function test_saving_a_post_only_deletes_its_own_cached_render(): void {
		Functions\when( 'wp_is_post_revision' )->justReturn( false );
		Functions\when( 'wp_is_post_autosave' )->justReturn( false );
		Functions\expect( 'delete_post_meta' )->once()->with( 42, Cache::META_KEY )->andReturn( true );
		Functions\expect( 'delete_post_meta_by_key' )->never();
		Functions\expect( 'update_option' )->never();

		( new Cache( new SettingsRepository() ) )->invalidate_post( 42 );
		$this->addToAssertionCount( 1 );
	}

	public function test_published_changes_invalidate_documents_that_list_posts(): void {
		Functions\when( 'get_option' )->justReturn( 1 );
		Functions\expect( 'update_option' )->once()->with( 'dolpress_cache_version_post', 2, false );

		( new Cache( new SettingsRepository() ) )->on_post_status( 'private', 'publish' );
		$this->addToAssertionCount( 1 );
	}

	public function test_deleting_unpublished_posts_and_revisions_does_not_flush_the_site(): void {
		Functions\expect( 'update_option' )->never();
		$cache = new Cache( new SettingsRepository() );
		foreach ( array( array( 'post', 'trash' ), array( 'revision', 'inherit' ) ) as [ $type, $status ] ) {
			$post              = new \WP_Post();
			$post->post_type   = $type;
			$post->post_status = $status;
			$cache->on_deleted_post( 42, $post );
		}
		$this->addToAssertionCount( 1 );
	}

	public function test_draft_saves_do_not_flush_the_site(): void {
		Functions\expect( 'update_option' )->never();
		$cache = new Cache( new SettingsRepository() );
		$cache->on_post_status( 'auto-draft', 'new' );
		$cache->on_post_status( 'draft', 'draft' );
		$this->addToAssertionCount( 1 );
	}

	public function test_changes_later_in_a_request_are_counted_again_at_shutdown(): void {
		// An importer saves many posts in one request; a visitor may cache a
		// page between the first save and the last.
		$value = 1;
		Functions\when( 'get_option' )->alias( static function () use ( &$value ): int {
			return $value;
		} );
		Functions\when( 'update_option' )->alias( static function ( string $name, int $next ) use ( &$value ): bool {
			$value = $next;
			return true;
		} );
		$cache = new Cache( new SettingsRepository() );
		$cache->on_post_status( 'publish', 'draft' );
		$cache->on_post_status( 'publish', 'draft' );
		$cache->on_post_status( 'publish', 'draft' );
		$this->assertSame( 2, $value );
		$cache->flush_repeats();
		$this->assertSame( 3, $value );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function url_and_date_options(): array {
		return array(
			'permalinks'   => array( 'permalink_structure' ),
			'date format'  => array( 'date_format' ),
			'theme switch' => array( 'stylesheet' ),
			'timezone'     => array( 'timezone_string' ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'url_and_date_options' )]
	public function test_options_that_change_rendered_urls_and_dates_invalidate( string $option ): void {
		Functions\when( 'get_option' )->justReturn( 1 );
		Functions\expect( 'update_option' )->once()->with( 'dolpress_cache_version_option', 2, false );

		( new Cache( new SettingsRepository() ) )->on_option( $option );
		$this->addToAssertionCount( 1 );
	}

	public function test_version_counters_load_in_one_query(): void {
		Functions\when( 'get_option' )->alias( static fn( string $name, mixed $default = false ): mixed => $default );
		Functions\when( 'wp_json_encode' )->alias( static fn( mixed $data ): string => (string) json_encode( $data ) );
		Functions\when( 'get_post_meta' )->justReturn(
			array(
				'v'            => Cache::SCHEMA,
				'hash'         => 'x',
				'html'         => '',
				'dependencies' => array( 'meta:subtitle', 'option', 'post' ),
			)
		);
		$primed = array();
		Functions\when( 'wp_prime_option_caches' )->alias( static function ( array $names ) use ( &$primed ): void {
			$primed[] = $names;
		} );

		( new Cache( new SettingsRepository() ) )->get( 42, '$TX$', new \Nought\DolPress\Rendering\RenderContext( 42, false, false, 0 ) );

		$this->assertSame(
			array( array( 'dolpress_cache_version_meta:subtitle', 'dolpress_cache_version_option', 'dolpress_cache_version_post', 'dolpress_cache_version_meta' ) ),
			$primed
		);
	}

	public function test_autosaves_do_not_invalidate_public_render_caches(): void {
		Functions\when( 'wp_is_post_revision' )->justReturn( true );
		Functions\expect( 'delete_post_meta' )->never();
		Functions\expect( 'update_option' )->never();

		$cache = new Cache( new SettingsRepository() );
		$cache->invalidate_post( 42 );
		$this->addToAssertionCount( 1 );
	}

	public function test_cached_pages_keep_their_backslashes(): void {
		Functions\when( 'get_option' )->justReturn( array( 'fallback_behaviour' => 'snapshot' ) );
		Functions\when( 'wp_json_encode' )->alias( static fn( mixed $data ): string => (string) json_encode( $data ) );
		$slash = static fn( mixed $value ): mixed => is_array( $value ) ? array_map( static fn( $v ) => is_string( $v ) ? addslashes( $v ) : $v, $value ) : addslashes( $value );
		Functions\when( 'wp_slash' )->alias( $slash );
		$meta = array();
		// WordPress removes one level of slashes from everything it stores.
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $id, string $key, mixed $value ) use ( &$meta ): bool {
				$meta[ $key ] = is_array( $value ) ? array_map( static fn( $v ) => is_string( $v ) ? stripslashes( $v ) : $v, $value ) : stripslashes( $value );
				return true;
			}
		);
		Functions\when( 'get_post_meta' )->alias( static function ( int $id, string $key ) use ( &$meta ): mixed {
			return $meta[ $key ] ?? '';
		} );

		$cache   = new Cache( new SettingsRepository() );
		$context = new \Nought\DolPress\Rendering\RenderContext( 42, false, false, 0 );
		$cache->put( 42, 'x', $context, '<p>C:\\temp \\d+</p>' );

		$this->assertSame( '<p>C:\\temp \\d+</p>', $cache->get( 42, 'x', $context ) );
		$this->assertSame( '<p>C:\\temp \\d+</p>', $cache->snapshot( 42 ) );
		// Membership plugins show members more than the visitor it was made for.
		$this->assertNull( $cache->get( 42, 'x', new \Nought\DolPress\Rendering\RenderContext( 42, false, false, 7 ) ) );
	}

	public function test_cropping_an_image_refreshes_pages_that_show_it(): void {
		// The media editor changes these keys without firing edit_attachment.
		foreach ( array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_image_alt' ) as $key ) {
			$this->assertSame( array( 'dolpress_cache_version_attachment' ), $this->raised( static fn( Cache $cache ) => $cache->on_post_meta( 1, 42, $key, 'x' ) ) );
		}
	}

	public function test_a_new_featured_image_refreshes_lists_only_when_the_post_is_public(): void {
		$change = static fn( Cache $cache ) => $cache->on_post_meta( 1, 42, '_thumbnail_id', '9' );
		Functions\when( 'get_post_status' )->justReturn( 'draft' );
		$this->assertSame( array(), $this->raised( $change ) );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
		$this->assertSame( array( 'dolpress_cache_version_post' ), $this->raised( $change ) );
	}

	public function test_saving_a_post_with_the_same_terms_flushes_nothing(): void {
		$this->assertSame( array(), $this->raised( static fn( Cache $cache ) => $cache->on_object_terms( 42, array(), array( 3, 4 ), 'category', false, array( '4', '3' ) ) ) );
		$this->assertSame( array( 'dolpress_cache_version_term' ), $this->raised( static fn( Cache $cache ) => $cache->on_object_terms( 42, array(), array( 3 ), 'category', false, array( 3, 4 ) ) ) );
	}

	/**
	 * Names of the counters a change raises.
	 *
	 * @return list<string>
	 */
	private function raised( callable $change ): array {
		$names = array();
		Functions\when( 'get_option' )->justReturn( 1 );
		Functions\when( 'update_option' )->alias( static function ( string $name ) use ( &$names ): bool {
			$names[] = $name;
			return true;
		} );
		$change( new Cache( new SettingsRepository() ) );

		return $names;
	}

	/**
	 * Jetpack says so for readers it recognises by a cookie. WordPress sees them
	 * as anonymous, and what they may read is not for everyone.
	 */
	public function test_nothing_is_stored_or_reused_when_a_plugin_forbids_caching_the_page(): void {
		Functions\when( 'get_option' )->justReturn( array( 'cache_enabled' => true ) );
		Functions\expect( 'update_post_meta' )->never();
		Functions\expect( 'get_post_meta' )->never();
		define( 'DONOTCACHEPAGE', true );

		$cache   = new Cache( new SettingsRepository() );
		$context = new \Nought\DolPress\Rendering\RenderContext( 42, false, false, 0 );
		$cache->put( 42, '$TX,"Paid"$', $context, 'Paid text' );
		$this->assertNull( $cache->get( 42, '$TX,"Paid"$', $context ) );
	}
}
