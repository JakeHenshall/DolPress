<?php
/**
 * Frontend rendering outside singular views.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Tests\Unit;

use Brain\Monkey;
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
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function frontend( RendererInterface $renderer ): Frontend {
		$settings = new SettingsRepository();

		return new Frontend( $settings, $renderer, new SafeMode( $settings ), new Cache( $settings ) );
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

		$html = $this->frontend( $renderer )->filter_content( '<p>$TX,"Hello"$</p>' );

		$this->assertSame( '<div class="dolpress-document"><span>Hello</span></div>', $html );
	}

	public function test_post_types_not_enabled_are_untouched(): void {
		$this->post( '$TX,"Hello"$', 'product' );
		$renderer = $this->createMock( RendererInterface::class );
		$renderer->expects( $this->never() )->method( 'render' );

		$this->assertSame( '<p>Original</p>', $this->frontend( $renderer )->filter_content( '<p>Original</p>' ) );
	}

	public function test_empty_documents_are_untouched(): void {
		$this->post( "  \n" );
		$renderer = $this->createMock( RendererInterface::class );
		$renderer->expects( $this->never() )->method( 'render' );

		$this->assertSame( '', $this->frontend( $renderer )->filter_content( '' ) );
	}
}
