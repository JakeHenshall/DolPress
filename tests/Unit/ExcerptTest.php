<?php
/**
 * Excerpts must show readable text, never DolDoc source.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Nought\DolPress\Parser\Parser;
use Nought\DolPress\Rendering\Excerpt;
use Nought\DolPress\Support\SettingsRepository;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
final class ExcerptTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__ ) . '/stubs/WP_Post.php';
		Monkey\setUp();
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'post_password_required' )->justReturn( false );
		Functions\when( 'wp_trim_words' )->alias(
			static function ( string $text, int $num = 55, ?string $more = null ): string {
				$words = preg_split( '/\s+/', trim( $text ) ) ?: array();
				return count( $words ) > $num ? implode( ' ', array_slice( $words, 0, $num ) ) . $more : implode( ' ', $words );
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function excerpt(): Excerpt {
		return new Excerpt( new SettingsRepository(), new Parser() );
	}

	private function post( string $content, string $type = 'post' ): \WP_Post {
		$post               = new \WP_Post( new \stdClass() );
		$post->ID           = 7;
		$post->post_type    = $type;
		$post->post_content = $content;
		Functions\when( 'get_post' )->justReturn( $post );

		return $post;
	}

	public function test_plain_text_strips_command_syntax(): void {
		$text = $this->excerpt()->plain_text(
			'$TX+CX,"Welcome home"$$CR$Intro paragraph with $LK,"a link",URL="https://example.com"$ inside.$FG,RED$$HR$$WL,COUNT=3$'
		);

		$this->assertSame( 'Welcome home Intro paragraph with a link inside.', $text );
		$this->assertStringNotContainsString( '$', $text );
	}

	public function test_tree_title_and_body_are_included(): void {
		$text = $this->excerpt()->plain_text( '$TR,TITLE="Details"$Hidden body$/TR$' );

		$this->assertSame( 'Details Hidden body', $text );
	}

	public function test_generated_excerpt_is_trimmed_with_core_filters(): void {
		$post = $this->post( '$TX,"One two three four"$ five six' );
		Filters\expectApplied( 'excerpt_length' )->andReturn( 3 );
		Filters\expectApplied( 'excerpt_more' )->andReturn( '…' );
		Filters\expectApplied( 'wp_trim_excerpt' )->once()->andReturnFirstArg();

		$this->assertSame( 'One two three…', $this->excerpt()->filter_excerpt( '', $post ) );
	}

	public function test_manual_excerpt_wins(): void {
		$post = $this->post( '$TX,"Generated"$' );

		$this->assertSame( 'Hand written', $this->excerpt()->filter_excerpt( 'Hand written', $post ) );
	}

	public function test_disabled_post_types_are_left_to_core(): void {
		$post = $this->post( '$TX,"Generated"$', 'product' );

		$this->assertSame( '', $this->excerpt()->filter_excerpt( '', $post ) );
	}
}
