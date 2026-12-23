<?php
/**
 * Frontend rendering outside singular views.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Nought\DolPress\Admin\SafeMode;
use Nought\DolPress\Contracts\RendererInterface;
use Nought\DolPress\Rendering\Cache;
use Nought\DolPress\Rendering\Frontend;
use Nought\DolPress\Rendering\RenderContext;
use Nought\DolPress\Rendering\RenderResult;
use Nought\DolPress\Support\SettingsRepository;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
final class FrontendTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__ ) . '/stubs/WP_Post.php';
		Monkey\setUp();
		Functions\when( 'get_option' )->justReturn( array( 'cache_enabled' => false ) );
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'is_singular' )->justReturn( false ); // Archive / blog index.
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'did_action' )->justReturn( 0 );
		Functions\when( 'post_password_required' )->justReturn( false );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'esc_html' )->alias( 'htmlspecialchars' );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( false );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function frontend( RendererInterface $renderer ): Frontend {
		$settings = new SettingsRepository();

		return new Frontend( $settings, $renderer, new SafeMode( $settings ), new Cache( $settings ) );
	}

	/**
	 * Runs both the_content callbacks the way WordPress does: the first on the
	 * raw content, the second after core's own filters.
	 */
	private function filter( Frontend $frontend, string $content ): string {
		return $frontend->filter_content( $frontend->claim_content( $content ) );
	}

	private function never_renders(): RendererInterface {
		$renderer = $this->createMock( RendererInterface::class );
		$renderer->expects( $this->never() )->method( 'render' );

		return $renderer;
	}

	private function post( string $content, string $type = 'post' ): void {
		$post               = new \WP_Post();
		$post->ID           = 12;
		$post->post_type    = $type;
		$post->post_content = $content;
		Functions\when( 'get_post' )->justReturn( $post );
	}

	public function test_archive_views_render_documents_instead_of_source(): void {
		$this->post( '$TX,"Hello"$' );
		$renderer = $this->createMock( RendererInterface::class );
		$renderer->expects( $this->once() )
			->method( 'render' )
			->with( '$TX,"Hello"$', $this->isInstanceOf( RenderContext::class ) )
			->willReturn( new RenderResult( '<div class="dolpress-document"><span>Hello</span></div>', array() ) );

		$html = $this->filter( $this->frontend( $renderer ), '$TX,"Hello"$' );

		$this->assertSame( '<div class="dolpress-document"><span>Hello</span></div>', $html );
	}

	public function test_post_types_not_enabled_are_untouched(): void {
		$this->post( '$TX,"Hello"$', 'product' );
		$renderer = $this->createMock( RendererInterface::class );
		$renderer->expects( $this->never() )->method( 'render' );

		$this->assertSame( '<p>Original</p>', $this->filter( $this->frontend( $renderer ), '<p>Original</p>' ) );
	}

	public function test_empty_documents_are_untouched(): void {
		$this->post( "  \n" );
		$renderer = $this->createMock( RendererInterface::class );
		$renderer->expects( $this->never() )->method( 'render' );

		$this->assertSame( '', $this->filter( $this->frontend( $renderer ), '' ) );
	}

	public function test_password_form_is_never_replaced_by_the_document(): void {
		$this->post( '$TX,"Secret"$' );
		Functions\when( 'post_password_required' )->justReturn( true );

		// get_the_content() hands the_content the password form, not the source.
		$this->assertSame( '<form>password</form>', $this->filter( $this->frontend( $this->never_renders() ), '<form>password</form>' ) );
	}

	public function test_posts_written_before_dolpress_are_untouched(): void {
		$this->post( '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' );

		$this->assertSame( '<p>Hi</p>', $this->filter( $this->frontend( $this->never_renders() ), '<p>Hi</p>' ) );
	}

	public function test_emergency_disable_leaves_existing_posts_alone(): void {
		Functions\when( 'get_option' )->justReturn( array( 'global_disable' => true ) );
		$this->post( 'Hello <em>world</em>' );

		$this->assertSame( 'Hello <em>world</em>', $this->filter( $this->frontend( $this->never_renders() ), 'Hello <em>world</em>' ) );
	}

	public function test_emergency_disable_shows_the_authored_source_of_documents(): void {
		Functions\when( 'get_option' )->justReturn( array( 'global_disable' => true ) );
		Functions\when( 'current_user_can' )->justReturn( false );
		$this->post( '$TX,"<Hello>"$' );

		$this->assertSame(
			'<pre class="dolpress-fallback">$TX,&quot;&lt;Hello&gt;&quot;$</pre>',
			$this->filter( $this->frontend( $this->never_renders() ), '$TX,"<Hello>"$' )
		);
	}

	public function test_other_text_run_through_the_content_is_untouched(): void {
		// Page builders and widgets filter unrelated text while a document is global.
		$this->post( '$TX,"Hello"$' );

		$this->assertSame( '<p>Sidebar text</p>', $this->filter( $this->frontend( $this->never_renders() ), '<p>Sidebar text</p>' ) );
	}

	public function test_core_filters_never_see_document_source(): void {
		// Otherwise shortcodes run and URLs trigger oEmbed requests, all discarded.
		$this->post( '$TX,"[gallery]"$' );
		$frontend = $this->frontend( $this->createMock( RendererInterface::class ) );

		$this->assertStringNotContainsString( 'gallery', $frontend->claim_content( '$TX,"[gallery]"$' ) );
	}

	public function test_text_other_plugins_add_around_the_content_is_kept(): void {
		$this->post( '$TX,"Hello"$' );
		$renderer = $this->createMock( RendererInterface::class );
		$renderer->method( 'render' )->willReturn( new RenderResult( '<div>Hello</div>', array() ) );
		$frontend = $this->frontend( $renderer );

		// wpautop wraps whatever it is given in a paragraph.
		$between = '<nav>TOC</nav><p>' . $frontend->claim_content( '$TX,"Hello"$' ) . '</p><div>Share</div>';
		$this->assertSame( '<nav>TOC</nav><div>Hello</div><div>Share</div>', $frontend->filter_content( $between ) );
	}

	public function test_load_more_requests_through_admin_ajax_are_rendered(): void {
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_doing_ajax' )->justReturn( true );
		$this->post( '$TX,"Hello"$' );
		$renderer = $this->createMock( RendererInterface::class );
		$renderer->method( 'render' )->willReturn( new RenderResult( '<div>Hello</div>', array() ) );

		$this->assertSame( '<div>Hello</div>', $this->filter( $this->frontend( $renderer ), '$TX,"Hello"$' ) );
	}

	public function test_editors_get_a_live_render_instead_of_the_visitor_cache(): void {
		Functions\when( 'get_option' )->justReturn( array( 'cache_enabled' => true ) );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'current_user_can' )->justReturn( true );
		$read = array();
		Functions\when( 'get_post_meta' )->alias( static function ( int $id, string $key ) use ( &$read ): string {
			$read[] = $key;
			return '';
		} );
		$this->post( '$DA,KEY="subtitle"$' );
		$renderer = $this->createMock( RendererInterface::class );
		$renderer->expects( $this->once() )->method( 'render' )->willReturn( new RenderResult( '<div>form with Save</div>', array() ) );

		$this->assertSame( '<div>form with Save</div>', $this->filter( $this->frontend( $renderer ), '$DA,KEY="subtitle"$' ) );
		$this->assertNotContains( Cache::META_KEY, $read );
	}

	public function test_script_is_only_needed_by_documents_with_controls(): void {
		$this->assertFalse( Frontend::needs_script( '<div class="dolpress-document"><p>Text</p></div>' ) );
		$this->assertTrue( Frontend::needs_script( '<button data-dolpress-action="top">Top</button>' ) );
		$this->assertTrue( Frontend::needs_script( '<button data-dolpress-song="C">Play</button>' ) );
	}

	public function test_a_theme_may_run_the_content_on_an_empty_field(): void {
		// apply_filters( 'the_content', get_field( 'x' ) ) passes null.
		$this->post( '$TX,"Hello"$' );
		$frontend = $this->frontend( $this->never_renders() );

		$this->assertNull( $frontend->claim_content( null ) );
		$this->assertNull( $frontend->filter_content( null ) );
	}

	public function test_content_another_plugin_replaced_stays_replaced(): void {
		// Membership plugins swap the content for a sign-up notice, or nothing.
		$this->post( '$TX,"Members only"$' );
		$frontend = $this->frontend( $this->never_renders() );

		foreach ( array( '<p>Please join to read this.</p>', '' ) as $replacement ) {
			$frontend->claim_content( '$TX,"Members only"$' );
			$this->assertSame( $replacement, $frontend->filter_content( $replacement ) );
		}
	}

	public function test_filters_that_rewrite_html_do_not_lose_the_document(): void {
		$this->post( '$TX,"Hello"$' );
		$renderer = $this->createStub( RendererInterface::class );
		$renderer->method( 'render' )->willReturn( new RenderResult( '<b>Hello</b>', array() ) );
		$frontend = $this->frontend( $renderer );
		$rewrites = array(
			static fn( string $html ): string => str_replace( 'data-dolpress-document', 'data-dolpress-document=""', $html ),
			static fn( string $html ): string => str_replace( ' data-dolpress-document></div>', ' data-dolpress-document=""/>', $html ),
			static fn( string $html ): string => '<p>' . str_replace( '></div>', ">\n</div>", $html ) . '</p>',
		);

		foreach ( $rewrites as $rewrite ) {
			$this->assertSame( '<b>Hello</b>', $frontend->filter_content( $rewrite( $frontend->claim_content( '$TX,"Hello"$' ) ) ) );
		}
	}

	private function saved_renders( Frontend $frontend, \Closure $show ): int {
		$saved = 0;
		Functions\when( 'update_post_meta' )->alias(
			static function () use ( &$saved ): bool {
				++$saved;
				return true;
			}
		);
		$show( $frontend );

		return $saved;
	}

	/** A plugin may show one document inside another, also while DolPress asks about an excerpt. */
	public function test_a_document_shown_while_asking_about_another_is_not_cached(): void {
		Functions\when( 'get_option' )->justReturn( array( 'cache_enabled' => true ) );
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'wp_prime_option_caches' )->justReturn( null );
		Functions\when( 'get_bloginfo' )->justReturn( '' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'remove_filter' )->justReturn( false );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		$this->post( '$TX,"Inner"$' );
		$renderer = $this->createStub( RendererInterface::class );
		$renderer->method( 'render' )->willReturn( new RenderResult( '<div>Inner</div>', array() ) );
		$outer = new \WP_Post( (object) array( 'ID' => 5, 'post_content' => '$TX,"Outer"$' ) );

		$shown = function ( Frontend $frontend ): void {
			$this->filter( $frontend, '$TX,"Inner"$' );
		};
		$this->assertSame( 1, $this->saved_renders( $this->frontend( $renderer ), $shown ), 'on its own page' );

		$asked = function ( Frontend $frontend ) use ( $shown, $outer ): void {
			Filters\expectApplied( 'the_content' )->andReturnUsing(
				static function ( string $content ) use ( $frontend, $shown ): string {
					$shown( $frontend );
					return $content;
				}
			);
			$frontend->as_shown( $outer, 'Outer' );
		};
		$this->assertSame( 0, $this->saved_renders( $this->frontend( $renderer ), $asked ) );
	}

	public function test_an_error_while_asking_about_a_document_does_not_mix_up_pages(): void {
		$this->post( '$TX,"Main"$' );
		Functions\when( 'remove_filter' )->justReturn( false );
		$renderer = $this->createStub( RendererInterface::class );
		$renderer->method( 'render' )->willReturnCallback( static fn( string $source ): RenderResult => new RenderResult( $source, array() ) );
		$frontend = $this->frontend( $renderer );
		Filters\expectApplied( 'the_content' )->andReturnUsing(
			static function ( string $content ) use ( $frontend ): string {
				$frontend->claim_content( $content );
				throw new \RuntimeException( 'plugin failed' );
			}
		);

		$content = $frontend->claim_content( '$TX,"Main"$' );
		try {
			$frontend->as_shown( new \WP_Post( (object) array( 'ID' => 8, 'post_content' => '$TX,"Secret"$' ) ), 'Secret' );
			$this->fail( 'The error belongs to the plugin.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'plugin failed', $error->getMessage() );
		}

		$this->assertSame( '$TX,"Main"$', $frontend->filter_content( $content ) );
	}
}
