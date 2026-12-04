<?php
/**
 * Regression tests for defects found in the production-readiness review.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Nought\DolPress\Admin\SafeMode;
use Nought\DolPress\Rendering\Cache;
use Nought\DolPress\Rendering\Html;
use Nought\DolPress\Rendering\RenderContext;
use Nought\DolPress\Support\SettingsRepository;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
final class ReviewRegressionTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'sanitize_key' )->alias(
			static fn( string $key ): string => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) ?? ''
		);
	}

	protected function tearDown(): void {
		unset( $_GET[ SafeMode::QUERY ], $_GET['_wpnonce'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_safe_mode_with_valid_nonce_does_not_fatal(): void {
		// wp_verify_nonce() returns int 1|2 on success; returning that from a
		// bool method under strict_types used to throw a TypeError.
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );

		$_GET[ SafeMode::QUERY ] = '1';
		$_GET['_wpnonce']        = 'abc';

		$this->assertTrue( ( new SafeMode( new SettingsRepository() ) )->is_request_safe() );
	}

	public function test_safe_mode_with_bad_nonce_is_off(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_verify_nonce' )->justReturn( false );

		$_GET[ SafeMode::QUERY ] = '1';
		$_GET['_wpnonce']        = 'bad';

		$this->assertFalse( ( new SafeMode( new SettingsRepository() ) )->is_request_safe() );
	}

	public function test_kses_policy_keeps_aria_attributes(): void {
		$tags = Html::allowed_tags();

		$this->assertTrue( $tags['span']['aria-current'] ?? false, 'Breadcrumb aria-current must survive.' );
		$this->assertTrue( $tags['a']['aria-current'] ?? false, 'wp_nav_menu aria-current must survive.' );
		$this->assertTrue( $tags['nav']['aria-label'] ?? false );
		$this->assertTrue( $tags['svg']['aria-label'] ?? false );
		$this->assertTrue( $tags['input']['aria-describedby'] ?? false );
		$this->assertTrue( $tags['img']['decoding'] ?? false );
		$this->assertArrayNotHasKey( 'onclick', $tags['button'] );
		$this->assertArrayNotHasKey( 'style', $tags['a'] );
	}

	public function test_meta_dependencies_are_hashed_per_key(): void {
		// on_post_meta() bumps "meta:<key>"; the cache must depend on that
		// counter or public field edits never invalidate rendered output.
		$method = new \ReflectionMethod( Cache::class, 'dependency_types' );
		$cache  = new Cache( new SettingsRepository() );

		$types = $method->invoke(
			$cache,
			array(
				'meta'       => array( 'subtitle', 'subtitle', 'price' ),
				'attachment' => array( 3 ),
			)
		);

		$this->assertContains( 'meta:subtitle', $types );
		$this->assertContains( 'meta:price', $types );
		$this->assertContains( 'attachment', $types );
		$this->assertContains( 'option', $types );
		$this->assertNotContains( 'meta', $types );
		$this->assertSame( count( $types ), count( array_unique( $types ) ) );
	}

	public function test_render_budgets_are_enforced(): void {
		$context              = new RenderContext( 1, false, false, 0 );
		$context->query_limit = 2;
		$context->media_limit = 1;

		$this->assertTrue( $context->consume_query() );
		$this->assertTrue( $context->consume_query() );
		$this->assertFalse( $context->consume_query() );

		$this->assertTrue( $context->consume_media() );
		$this->assertFalse( $context->consume_media() );
	}

	public function test_child_context_inherits_budgets(): void {
		Functions\when( 'get_post' )->justReturn( null );

		$context              = new RenderContext( 1, false, false, 0 );
		$context->media_limit = 1;
		$context->consume_media();

		$child = $context->child( 2 );
		$this->assertNotNull( $child );
		$this->assertFalse( $child->consume_media() );
	}
}
