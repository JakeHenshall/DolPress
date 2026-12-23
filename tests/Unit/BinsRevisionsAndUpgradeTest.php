<?php
/**
 * Sprite bins (pending, merge, revisions, form save), preview overrides, and
 * the version upgrade routine.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace {
	if ( ! class_exists( 'WP_Post' ) ) {
		// Minimal stand-ins for core classes the code under test type-checks.
		// phpcs:disable
		final class WP_Post {
			public int $ID = 0;
			public string $post_type = 'post';
			public string $post_content = '';
		}
		// phpcs:enable
	}
	if ( ! class_exists( 'WP_Site' ) ) {
		// phpcs:disable
		final class WP_Site {
			public string $blog_id = '0';
		}
		// phpcs:enable
	}
	if ( ! class_exists( 'WP_REST_Request' ) ) {
		// phpcs:disable
		class WP_REST_Request {
			/** @param array<string, mixed> $params */
			public function __construct( private array $params = array() ) {}
			public function get_param( string $key ): mixed {
				return $this->params[ $key ] ?? null;
			}
		}
		class WP_REST_Response {
			/** @param mixed $data */
			public function __construct( public mixed $data = null, public int $status = 200 ) {}
		}
		// phpcs:enable
	}
}

namespace Nought\DolPress\Tests\Unit {
	use Brain\Monkey;
	use Brain\Monkey\Functions;
	use Nought\DolPress\Activator;
	use Nought\DolPress\Commands\ActionRegistry;
	use Nought\DolPress\Contracts\RendererInterface;
	use Nought\DolPress\Rendering\RenderContext;
	use Nought\DolPress\Rendering\RenderResult;
	use Nought\DolPress\Rest\DocumentController;
	use Nought\DolPress\Rest\PreviewController;
	use Nought\DolPress\Support\BinStore;
	use Nought\DolPress\Support\SettingsRepository;
	use Nought\DolPress\Support\SettingsSanitizer;
	use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
	use PHPUnit\Framework\TestCase;

	#[RunTestsInSeparateProcesses]
	final class BinsRevisionsAndUpgradeTest extends TestCase {
		/** @var array<int, array<string, mixed>> In-memory post meta: [post_id][key] => value. */
		private array $meta = array();

		/** @var array<string, mixed> In-memory options. */
		private array $options = array();

		/** @var array<string, bool> */
		private array $autoload = array();

		protected function setUp(): void {
			parent::setUp();
			Monkey\setUp();
			$this->meta    = array();
			$this->options = array();

			Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( strip_tags( (string) $v ) ) );
			Functions\when( 'wp_slash' )->alias(
				static function ( $v ) {
					return is_array( $v ) ? array_map( static fn( $i ) => is_array( $i ) ? array_map( static fn( $s ) => is_string( $s ) ? addslashes( $s ) : $s, $i ) : $i, $v ) : addslashes( (string) $v );
				}
			);
			Functions\when( 'get_post_meta' )->alias(
				fn( $id, $key, $single = false ) => $this->meta[ (int) $id ][ $key ] ?? ( $single ? '' : array() )
			);
			Functions\when( 'update_post_meta' )->alias(
				function ( $id, $key, $value ) {
					// Core unslashes meta values before storing them.
					$this->meta[ (int) $id ][ $key ] = is_array( $value )
						? array_map( static fn( $i ) => is_array( $i ) ? array_map( static fn( $s ) => is_string( $s ) ? stripslashes( $s ) : $s, $i ) : $i, $value )
						: stripslashes( (string) $value );
					return true;
				}
			);
			Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => array_key_exists( $key, $this->options ) ? $this->options[ $key ] : $default );
			Functions\when( 'update_option' )->alias(
				function ( $key, $value ) {
					$this->options[ $key ] = $value;
					return true;
				}
			);
			Functions\when( 'wp_set_option_autoload' )->alias(
				function ( $key, $autoload ) {
					$this->autoload[ $key ] = $autoload;
					return true;
				}
			);
			Functions\when( 'add_option' )->alias(
				function ( $key, $value ) {
					$this->options[ $key ] = $value;
					return true;
				}
			);
		}

		protected function tearDown(): void {
			Monkey\tearDown();
			parent::tearDown();
		}

		private function bin( int $num, string $payload, string $tag = 'line' ): array {
			return array(
				'num'  => $num,
				'tag'  => $tag,
				'data' => base64_encode( $payload ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			);
		}

		private function documents(): DocumentController {
			return new DocumentController( new SettingsRepository(), new BinStore(), new ActionRegistry( new SettingsRepository() ) );
		}

		public function test_from_transport_decodes_and_filters(): void {
			$clean = BinStore::from_transport(
				array(
					$this->bin( 1, '{"ops":[]}' ),
					array(
						'num'  => 0,
						'data' => 'eA==',
					),
					array(
						'num'  => 1000,
						'data' => 'eA==',
					),
					array(
						'num'  => 2,
						'data' => '',
					),
					'junk',
					$this->bin( 1, 'second wins', '<b>t</b>' ),
				)
			);

			$this->assertSame(
				array(
					array(
						'num'  => 1,
						'tag'  => 't',
						'data' => 'second wins',
					),
				),
				$clean
			);
			$this->assertSame( array(), BinStore::from_transport( 'nope' ) );
			$this->assertCount( 2, BinStore::from_transport( array( $this->bin( 1, 'a' ), $this->bin( 2, 'b' ), $this->bin( 3, 'c' ) ), 2 ) );
		}

		public function test_merge_keeps_other_bins_and_survives_backslashes(): void {
			$store = new BinStore();
			$store->put( 5, BinStore::from_transport( array( $this->bin( 1, 'one' ), $this->bin( 2, 'two' ) ) ) );
			$store->merge( 5, BinStore::from_transport( array( $this->bin( 2, 'TWO\\x' ), $this->bin( 3, 'three' ) ) ) );

			$this->assertSame( array( 1, 2, 3 ), $store->numbers( 5 ) );
			$this->assertSame( 'TWO\\x', $store->get( 5, 2 )['data'] ?? null );
			$this->assertSame( 'one', $store->get( 5, 1 )['data'] ?? null );
		}

		public function test_pending_bins_are_visible_only_inside_with_pending(): void {
			$store = new BinStore();
			$store->put( 9, BinStore::from_transport( array( $this->bin( 1, 'stored' ) ) ) );
			$pending = BinStore::from_transport( array( $this->bin( 1, 'override' ), $this->bin( 2, 'new' ) ) );

			$seen = BinStore::with_pending(
				9,
				$pending,
				static fn() => array( ( new BinStore() )->get( 9, 1 )['data'] ?? null, ( new BinStore() )->get( 9, 2 )['data'] ?? null )
			);

			$this->assertSame( array( 'override', 'new' ), $seen );
			$this->assertNull( $store->get( 9, 2 ) );
			$this->assertSame( 'stored', $store->get( 9, 1 )['data'] ?? null );
			$this->assertSame( array( 1 ), $store->numbers( 9 ), 'pending bins are never written' );

			try {
				BinStore::with_pending(
					9,
					$pending,
					static function (): void {
						throw new \RuntimeException( 'boom' );
					}
				);
			} catch ( \RuntimeException $e ) {
				unset( $e );
			}
			$this->assertNull( $store->get( 9, 2 ), 'override is cleared after an exception' );
		}

		public function test_preview_renders_with_pending_bins_without_storing(): void {
			Functions\when( 'get_current_user_id' )->justReturn( 3 );
			Functions\when( 'get_transient' )->justReturn( false );
			Functions\when( 'set_transient' )->justReturn( true );

			$renderer = new class() implements RendererInterface {
				public function render( string $source, RenderContext $context ): RenderResult {
					$bin = ( new BinStore() )->get( $context->post_id, 4 );
					return new RenderResult( $source . ':' . ( $bin['data'] ?? 'none' ), array() );
				}
			};
			$controller = new PreviewController( new SettingsRepository(), $renderer );

			$response = $controller->preview(
				new \WP_REST_Request(
					array(
						'postId' => 12,
						'source' => 'src',
						'bins'   => array( $this->bin( 4, 'pending-sprite' ) ),
					)
				)
			);

			$this->assertInstanceOf( \WP_REST_Response::class, $response );
			$this->assertSame( 'src:pending-sprite', $response->data['html'] );
			$this->assertSame( array(), ( new BinStore() )->numbers( 12 ) );
		}

		public function test_bins_are_revisioned_once(): void {
			$keys = $this->documents()->revision_meta_keys( array( 'footnotes' ), 'post' );
			$this->assertSame( array( 'footnotes', BinStore::META_KEY ), $keys );
			$this->assertSame( $keys, $this->documents()->revision_meta_keys( $keys, 'post' ) );
		}

		public function test_restoring_a_pre_revisioning_revision_keeps_current_bins(): void {
			Functions\when( 'metadata_exists' )->alias( fn( $type, $id, $key ) => isset( $this->meta[ (int) $id ][ $key ] ) );
			$docs  = $this->documents();
			$store = new BinStore();
			$store->put( 20, BinStore::from_transport( array( $this->bin( 1, 'current' ) ) ) );

			// Revision 21 has no bins row: simulate core deleting then copying nothing.
			$docs->before_restore( 20, 21 );
			unset( $this->meta[20][ BinStore::META_KEY ] );
			$docs->after_restore( 20, 21 );
			$this->assertSame( 'current', $store->get( 20, 1 )['data'] ?? null );

			// Revision 22 has bins: core's copy wins, nothing is re-applied.
			$this->meta[22][ BinStore::META_KEY ] = array(
				array(
					'num'  => 1,
					'tag'  => '',
					'data' => 'old',
				),
			);
			$docs->before_restore( 20, 22 );
			$this->meta[20][ BinStore::META_KEY ] = $this->meta[22][ BinStore::META_KEY ];
			$docs->after_restore( 20, 22 );
			$this->assertSame( 'old', $store->get( 20, 1 )['data'] ?? null );
		}

		public function test_native_submit_persists_pending_bins_only_for_real_saves(): void {
			Functions\when( 'wp_unslash' )->alias( static fn( $v ) => is_string( $v ) ? stripslashes( $v ) : $v );
			Functions\when( 'wp_verify_nonce' )->alias( static fn( $nonce, $action ) => 'good' === $nonce && 'dolpress_bins_30' === $action ? 1 : false );
			Functions\when( 'current_user_can' )->justReturn( true );
			$revision = false;
			Functions\when( 'wp_is_post_revision' )->alias( static function () use ( &$revision ) {
				return $revision;
			} );
			Functions\when( 'wp_is_post_autosave' )->justReturn( false );
			$post = new \WP_Post();

			$_POST = array(
				DocumentController::FORM_FIELD => addslashes( (string) wp_json_encode_fallback( array( $this->bin( 7, 'sprite' ) ) ) ),
				DocumentController::FORM_NONCE => 'bad',
			);
			$this->documents()->persist_submitted_bins( 30, $post );
			$this->assertSame( array(), ( new BinStore() )->numbers( 30 ), 'bad nonce' );

			$_POST[ DocumentController::FORM_NONCE ] = 'good';
			$revision                                = 31;
			$this->documents()->persist_submitted_bins( 30, $post );
			$this->assertSame( array(), ( new BinStore() )->numbers( 30 ), 'revisions/autosave previews are skipped' );

			$revision = false;
			$this->documents()->persist_submitted_bins( 30, $post );
			$this->assertSame( 'sprite', ( new BinStore() )->get( 30, 7 )['data'] ?? null );
			$_POST = array();
		}

		public function test_rest_field_merges_bins(): void {
			Functions\when( 'current_user_can' )->justReturn( true );
			$post     = new \WP_Post();
			$post->ID = 40;
			( new BinStore() )->put( 40, BinStore::from_transport( array( $this->bin( 1, 'keep' ) ) ) );

			$this->assertTrue( $this->documents()->update_bins_field( array( $this->bin( 2, 'added' ) ), $post ) );
			$this->assertSame( array( 1, 2 ), ( new BinStore() )->numbers( 40 ) );
		}

		public function test_upgrade_runs_once_per_version_and_merges_defaults(): void {
			$this->options['dolpress_settings'] = array(
				'default_mode'          => 'split',
				'uninstall_delete_data' => true,
			);

			$this->assertTrue( Activator::maybe_upgrade() );
			$this->assertSame( DOLPRESS_VERSION, $this->options[ Activator::VERSION_OPTION ] );
			$settings = $this->options['dolpress_settings'];
			$this->assertSame( 'split', $settings['default_mode'], 'existing values kept' );
			$this->assertTrue( $settings['uninstall_delete_data'] );
			$this->assertSame( array_keys( SettingsSanitizer::defaults() ), array_values( array_intersect( array_keys( SettingsSanitizer::defaults() ), array_keys( $settings ) ) ), 'missing keys added' );
			$this->assertSame( 2, $this->options['dolpress_cache_version_post'], 'render cache invalidated' );

			$this->assertTrue( $this->autoload['dolpress_settings'] ?? null, 'loaded with the other options instead of in its own query' );

			$this->assertFalse( Activator::maybe_upgrade(), 'no-op when the version matches' );
			$this->assertSame( 2, $this->options['dolpress_cache_version_post'] );

			// Re-running is harmless.
			Activator::upgrade();
			$this->assertSame( $settings, $this->options['dolpress_settings'] );
		}

		public function test_upgrade_creates_settings_on_fresh_site(): void {
			$this->options[ Activator::VERSION_OPTION ] = '0.0.1';
			Activator::maybe_upgrade();
			$this->assertSame( SettingsSanitizer::defaults(), $this->options['dolpress_settings'] );
			$this->assertSame( DOLPRESS_VERSION, $this->options[ Activator::VERSION_OPTION ] );
		}

		public function test_new_site_gets_defaults_only_when_network_active(): void {
			Functions\when( 'is_multisite' )->justReturn( true );
			$active = array();
			Functions\when( 'get_site_option' )->alias( static function () use ( &$active ) {
				return $active;
			} );
			$switched = array();
			Functions\when( 'switch_to_blog' )->alias( static function ( $id ) use ( &$switched ) {
				$switched[] = $id;
				return true;
			} );
			Functions\when( 'restore_current_blog' )->justReturn( true );
			$site          = new \WP_Site();
			$site->blog_id = '8';

			Activator::initialize_site( $site );
			$this->assertSame( array(), $switched );

			$active = array( DOLPRESS_BASENAME => time() );
			Activator::initialize_site( $site );
			$this->assertSame( array( 8 ), $switched );
			$this->assertSame( DOLPRESS_VERSION, $this->options[ Activator::VERSION_OPTION ] );
		}
	}

	/**
	 * JSON helper that does not depend on WordPress being loaded.
	 *
	 * @param mixed $value
	 */
	function wp_json_encode_fallback( $value ): string {
		return (string) json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}
}
