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
use Nought\DolPress\Admin\SafeMode;
use Nought\DolPress\Contracts\RendererInterface;
use Nought\DolPress\Rendering\Cache;
use Nought\DolPress\Rendering\Excerpt;
use Nought\DolPress\Rendering\Frontend;
use Nought\DolPress\Support\SettingsRepository;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
final class ExcerptTest extends TestCase {
	/** WordPress's the_content, with the callbacks of the latest excerpt(). */
	private ?\Closure $the_content = null;

	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__ ) . '/stubs/WP_Post.php';
		Monkey\setUp();
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'post_password_required' )->justReturn( false );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'esc_html' )->alias( static fn( string $text ): string => htmlspecialchars( $text, ENT_QUOTES, 'UTF-8', false ) );
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'is_embed' )->justReturn( false );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'wp_trim_words' )->alias(
			static function ( string $text, int $num = 55, ?string $more = null ): string {
				$words = preg_split( '/\s+/', trim( strip_tags( $text ) ) ) ?: array(); // As core does.
				return count( $words ) > $num ? implode( ' ', array_slice( $words, 0, $num ) ) . $more : implode( ' ', $words );
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @param callable|null $early What a plugin does to the_content before DolPress puts the document in.
	 * @param callable|null $late  The same, but afterwards.
	 */
	private function excerpt( ?callable $early = null, ?callable $late = null ): Excerpt {
		$settings = new SettingsRepository();
		$renderer = $this->createMock( RendererInterface::class );
		$renderer->expects( $this->never() )->method( 'render' );
		$frontend = new Frontend( $settings, $renderer, new SafeMode( $settings ), new Cache( $settings ) );
		$same     = static fn( string $content ): string => $content;
		if ( null === $this->the_content ) {
			Filters\expectApplied( 'the_content' )->zeroOrMoreTimes()->andReturnUsing( fn( string $content ): string => ( $this->the_content )( $content ) );
		}
		$this->the_content = static fn( string $content ): string => ( $late ?? $same )( (string) $frontend->filter_content( ( $early ?? $same )( (string) $frontend->claim_content( $content ) ) ) );

		return new Excerpt( $settings, new Parser(), $frontend );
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

	public function test_a_document_without_readable_text_has_no_excerpt(): void {
		$post    = $this->post( '$DA,"Folder",KEY="folder"$ $BT,"Store",ACTION="submit-form"$' );
		$excerpt = $this->excerpt();

		$this->assertSame( '', $excerpt->filter_excerpt( '', $post ) );
		// Core (priority 10) fills an empty excerpt from the raw source.
		$this->assertSame( '', $excerpt->discard_source( $post->post_content, $post ) );
		$this->assertSame( 'Hand written', $excerpt->discard_source( $excerpt->filter_excerpt( 'Hand written', $post ), $post ) );
	}

	public function test_excerpts_core_built_for_other_posts_are_kept(): void {
		$post    = $this->post( '<p>Classic</p>' );
		$excerpt = $this->excerpt();

		$excerpt->filter_excerpt( '', $post );
		$this->assertSame( 'Classic', $excerpt->discard_source( 'Classic', $post ) );
	}

	public function test_core_cannot_have_the_last_word(): void {
		$excerpt = $this->excerpt();
		$excerpt->register();

		$this->assertSame( 9, has_filter( 'get_the_excerpt', array( $excerpt, 'filter_excerpt' ) ) );
		$this->assertSame( 11, has_filter( 'get_the_excerpt', array( $excerpt, 'discard_source' ) ) );
	}

	/** What an SEO plugin reads from the post while the page head is printed. */
	private function described( \WP_Post $post, ?callable $early = null, ?callable $late = null ): string {
		// For a page address like /about/, WordPress has two copies of the post.
		$current         = clone $post;
		$GLOBALS['post'] = $current;
		Functions\when( 'get_queried_object' )->justReturn( $post );
		$before  = $post->post_excerpt;
		$excerpt = $this->excerpt( $early, $late );
		$excerpt->prepare_description();
		$this->assertSame( $before, $post->post_excerpt, 'not before the head is printed' );
		$excerpt->lend_description();
		$seen = $post->post_excerpt;
		$this->assertSame( $seen, $current->post_excerpt, 'both copies' );
		$this->assertSame( $current, $GLOBALS['post'], 'the current post stays current' );
		$excerpt->forget_description();
		$this->assertSame( array( $before, $before ), array( $post->post_excerpt, $current->post_excerpt ), 'changed only while the head is printed' );
		unset( $GLOBALS['post'] );

		return $seen;
	}

	public function test_seo_plugins_are_served_while_the_page_head_is_printed(): void {
		$excerpt = $this->excerpt();
		$excerpt->register();

		// Running the_content inside wp_head upsets themes and page builders.
		$this->assertSame( PHP_INT_MAX, has_action( 'template_redirect', array( $excerpt, 'prepare_description' ) ) );
		$this->assertSame( PHP_INT_MIN, has_action( 'wp_head', array( $excerpt, 'lend_description' ) ) );
		$this->assertSame( PHP_INT_MAX, has_action( 'wp_head', array( $excerpt, 'forget_description' ) ) );
		foreach ( array( 'rank_math/replacements', 'wpseo_replacements' ) as $hook ) {
			$this->assertSame( 10, has_filter( $hook, array( $excerpt, 'describe_in_template' ) ) );
		}
	}

	/** Membership plugins replace the_content, some of them late. */
	public function test_text_that_a_plugin_hides_on_the_page_is_not_quoted(): void {
		$notice = static fn(): string => '<p>Subscribe to read this.</p>';
		foreach ( array( array( $notice, null ), array( null, $notice ) ) as list( $early, $late ) ) {
			$post             = $this->post( '$TX,"Members report",H=2$ The paid secret is 4711.' );
			$post->post_title = 'Members report';

			$this->assertSame( 'Subscribe to read this.', $this->excerpt( $early, $late )->filter_excerpt( '', $post ), 'as for any other post' );
			$this->assertSame( 'Members report', $this->described( $post, $early, $late ) );
			$this->assertSame(
				array( '%excerpt%' => 'Members report' ),
				$this->excerpt( $early, $late )->describe_in_template( array( '%excerpt%' => $post->post_content ), (object) array( 'ID' => 7 ) )
			);
		}
	}

	public function test_a_plugin_that_adds_to_the_page_does_not_change_the_text(): void {
		$add = static fn( string $content ): string => $content . '<p>Share this</p>';

		$this->assertSame( 'Welcome', $this->excerpt( $add, $add )->filter_excerpt( '', $this->post( '$TX,"Welcome"$' ) ) );
	}

	public function test_a_plugin_may_ask_for_the_excerpt_while_it_filters_the_page(): void {
		$post    = $this->post( '$TX,"Members report"$' );
		$excerpt = null;
		$teaser  = static function () use ( &$excerpt, $post ): string {
			return '<p>' . $excerpt->filter_excerpt( '', $post ) . ' Subscribe.</p>';
		};
		$excerpt = $this->excerpt( $teaser );

		$this->assertSame( 'Subscribe.', $excerpt->filter_excerpt( '', $post ) );
	}

	public function test_seo_plugins_get_readable_text_instead_of_source(): void {
		// Rank Math, Jetpack and others describe a page by its stored content
		// when the excerpt is empty.
		$this->assertSame( 'Welcome It costs $5.', $this->described( $this->post( '$TX,"Welcome",H=2$ It costs $$5.' ) ) );
	}

	public function test_a_document_without_text_is_described_by_its_title(): void {
		$post             = $this->post( '$DA,KEY="city"$' );
		$post->post_title = 'Your city';

		$this->assertSame( 'Your city', $this->described( $post ) );
		$post->post_title = 'Your <em>city</em>';
		$this->assertSame( 'Your city', $this->described( $post ) );

		Functions\when( 'get_bloginfo' )->justReturn( 'My site' );
		$post->post_title = '';
		$this->assertSame( 'My site', $this->described( $post ) );
	}

	public function test_only_a_visible_document_without_an_excerpt_is_described(): void {
		$own               = $this->post( '$TX,"Welcome"$' );
		$own->post_excerpt = 'By hand';
		$this->assertSame( 'By hand', $this->described( $own ) );
		$this->assertSame( '', $this->described( $this->post( '<p>Ordinary post</p>' ) ) );

		Functions\when( 'post_password_required' )->justReturn( true );
		$this->assertSame( '', $this->described( $this->post( '$TX,"Secret"$' ) ) );
	}

	public function test_describing_a_long_document_reads_only_its_beginning(): void {
		// The cut can fall anywhere, also inside a command or a character.
		foreach ( range( 0, 60 ) as $shift ) {
			$source = 'Start' . str_repeat( 'é', 8155 ) . str_repeat( 'x', $shift ) . ' $LK,"link",URL="https://example.org"$ The end';
			$seen   = $this->described( $this->post( $source ) );
			$this->assertStringStartsWith( 'Starté', $seen );
			$this->assertStringNotContainsString( 'end', $seen );
			$this->assertStringNotContainsString( '$', $seen );
			$this->assertStringNotContainsString( 'URL', $seen );
			$this->assertTrue( mb_check_encoding( $seen, 'UTF-8' ) );
		}
	}

	public function test_excerpts_keep_text_that_looks_like_a_tag(): void {
		$this->assertSame( 'Is a &lt;b then stop &amp; go', $this->excerpt()->filter_excerpt( '', $this->post( 'Is a <b then stop & go$CR$' ) ) );
	}

	public function test_yoast_gets_readable_text_for_its_variables(): void {
		$post = $this->post( '$TX,"Welcome",H=2$ It costs $$5.' );

		$this->assertSame(
			array(
				'%%excerpt%%'      => 'Welcome It costs $5.',
				'%%post_content%%' => 'Welcome It costs $5.',
				'%%title%%'        => 'A title',
			),
			$this->excerpt()->describe_in_template(
				array(
					'%%excerpt%%'      => $post->post_content,
					'%%post_content%%' => $post->post_content,
					'%%title%%'        => 'A title',
				),
				(object) array( 'ID' => 7 )
			)
		);
	}

	public function test_rank_math_gets_readable_text_for_its_excerpt_variable(): void {
		// Rank Math keeps its own copy of the post, so it asks through a filter.
		$post   = $this->post( '$TX,"Welcome",H=2$ It costs $$5.' );
		$source = array(
			'%title%'           => 'A title',
			'%excerpt%'         => $post->post_content,
			'%seo_description%' => 'Written for search',
		);

		$this->assertSame(
			array(
				'%title%'           => 'A title',
				'%excerpt%'         => 'Welcome It costs $5.',
				'%seo_description%' => 'Written for search',
			),
			$this->excerpt()->describe_in_template( $source, (object) array( 'ID' => 7 ) )
		);
		$this->assertSame( array( '%title%' => 'A title' ), $this->excerpt()->describe_in_template( array( '%title%' => 'A title' ), (object) array( 'ID' => 7 ) ) );
	}

	public function test_rank_math_keeps_descriptions_that_are_not_source(): void {
		$given = array( '%excerpt%' => 'By hand' );
		$args  = (object) array( 'ID' => 7 );

		$own               = $this->post( '$TX,"Welcome"$' );
		$own->post_excerpt = 'By hand';
		$this->assertSame( $given, $this->excerpt()->describe_in_template( $given, $args ) );

		$this->post( '<p>Ordinary post</p>' );
		$this->assertSame( $given, $this->excerpt()->describe_in_template( $given, $args ) );

		$this->post( '$TX,"Welcome"$' );
		$this->assertSame( $given, $this->excerpt()->describe_in_template( $given, (object) array( 'ID' => '' ) ), 'a category or author page' );
	}

	public function test_rank_math_never_gets_the_text_of_a_locked_document(): void {
		$post             = $this->post( '$TX,"Secret"$' );
		$post->post_title = 'Members';
		Functions\when( 'post_password_required' )->justReturn( true );

		$this->assertSame( array( '%excerpt%' => 'Members' ), $this->excerpt()->describe_in_template( array( '%excerpt%' => '$TX,"Secret"$' ), (object) array( 'ID' => 7 ) ) );
	}

	public function test_a_teaser_is_quoted_as_the_page_shows_it(): void {
		// Some paywalls keep the first words, others remove empty elements.
		$teaser = static fn( string $content ): string => implode( ' ', array_slice( explode( ' ', strip_tags( $content ) ), 0, 3 ) ) . ' Subscribe to read on.';
		$tidy   = static fn( string $content ): string => (string) preg_replace( '#<(\w+)[^>]*></\1>#', '', $content );
		$post   = $this->post( '$TX,"Members report",H=2$ The paid secret is 4711.' );

		$post->post_title = 'Report';
		$this->assertSame( 'Members report The Subscribe to read on.', $this->excerpt( null, $teaser )->filter_excerpt( '', $post ) );
		$this->assertSame( 'Report', $this->described( $post, null, $teaser ) );
		$this->assertSame( 'Members report The paid secret is 4711.', $this->excerpt( null, $tidy )->filter_excerpt( '', $post ) );

		$cut = static fn( string $content ): string => (string) preg_replace( '#(<div[^>]*>\S+ \S+ \S+).*?</div>#s', '$1</div> Subscribe to read on.', $content );
		$this->assertSame( 'Members report The Subscribe to read on.', $this->excerpt( null, $cut )->filter_excerpt( '', $post ), 'the markup is still there' );
		$this->assertSame( 'Report', $this->described( $post, null, $cut ) );
	}

	public function test_changes_to_the_markup_alone_are_not_a_replacement(): void {
		$links = static fn( string $content ): string => str_replace( 'shop', '<a href="/shop">shop</a>', $content ) . '<p>Share this</p>';

		$this->assertSame( 'Our shop &amp; café', $this->excerpt( null, $links )->filter_excerpt( '', $this->post( 'Our shop & café$CR$' ) ) );
	}

	public function test_excerpts_work_when_nothing_filters_the_content(): void {
		$post              = $this->post( '$TX,"Main"$ text' );
		$excerpt           = $this->excerpt();
		$this->the_content = static fn( string $content ): string => $content;

		$this->assertSame( 'Main text', $excerpt->filter_excerpt( '', $post ) );
	}

	public function test_every_excerpt_in_a_list_is_filled(): void {
		$excerpt = $this->excerpt();

		$this->assertSame( 'One', $excerpt->filter_excerpt( '', $this->post( '$TX,"One"$' ) ) );
		$this->assertSame( 'Two', $excerpt->filter_excerpt( '', $this->post( '$TX,"Two"$' ) ) );
	}

	public function test_excerpts_work_in_the_admin(): void {
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );

		$this->assertSame( 'One', $this->excerpt()->filter_excerpt( '', $this->post( '$TX,"One"$' ) ) );
		$add = static fn( string $content ): string => $content . '<p>Share this</p>';
		$this->assertSame( 'One', $this->excerpt( $add )->filter_excerpt( '', $this->post( '$TX,"One"$' ) ) );
	}

	/** Membership plugins look at these to decide what a visitor may read. */
	public function test_plugins_are_asked_as_if_the_page_showed_this_document(): void {
		$post                         = $this->post( '$TX,"Members report"$' );
		$other                        = new \WP_Post( (object) array( 'ID' => 99 ) );
		$GLOBALS['post']              = $other;
		$GLOBALS['wp_query']          = (object) array( 'in_the_loop' => false );
		$GLOBALS['wp_current_filter'] = array( 'wp_head' );
		// Some filters remove themselves after their first use, such as the
		// product list of a WooCommerce shop page. The page still needs them.
		$hook                              = (object) array( 'callbacks' => array( 'once' ) );
		$GLOBALS['wp_filter']['the_content'] = $hook;
		Functions\expect( 'remove_filter' )->once()->with( 'the_content', 'wp_filter_content_tags', 12 )->andReturnUsing(
			static function (): bool {
				$GLOBALS['wp_filter']['the_content']->callbacks = array();
				return true;
			}
		);
		$seen = array();
		$look = static function ( string $content ) use ( &$seen ): string {
			$seen = array( $GLOBALS['post']->ID, $GLOBALS['wp_query']->in_the_loop, in_array( 'get_the_excerpt', $GLOBALS['wp_current_filter'], true ) );
			return $content;
		};

		$this->excerpt( $look )->filter_excerpt( '', $post );

		$this->assertSame( array( 7, true, true ), $seen );
		$this->assertSame( array( $other, false, array( 'wp_head' ) ), array( $GLOBALS['post'], $GLOBALS['wp_query']->in_the_loop, $GLOBALS['wp_current_filter'] ) );
		$this->assertSame( $hook, $GLOBALS['wp_filter']['the_content'] );
		$this->assertSame( array( 'once' ), $hook->callbacks, 'the page has all its filters' );
		unset( $GLOBALS['post'], $GLOBALS['wp_query'], $GLOBALS['wp_current_filter'], $GLOBALS['wp_filter'] );
	}

	public function test_a_plugin_that_prints_does_not_print_before_the_page(): void {
		$print = static function ( string $content ): string {
			echo '<p>Follow us</p>';
			ob_start(); // And forgets to close it.
			echo 'More';
			return $content;
		};
		$close = static function ( string $content ): string {
			ob_end_flush(); // Closes a buffer that is not its own.
			return $content;
		};
		$level = ob_get_level();

		$this->expectOutputString( '<header>' );
		echo '<header>';
		foreach ( array( $print, $close ) as $filter ) {
			$this->assertSame( 'Welcome', $this->described( $this->post( '$TX,"Welcome"$' ), $filter ) );
			$this->assertSame( $level, ob_get_level() );
		}
	}

	public function test_excerpts_work_while_a_plugin_rewrites_the_finished_page(): void {
		// PHP allows no new output buffer there: the page would be blank.
		$post    = $this->post( '$TX,"Welcome"$' );
		$excerpt = $this->excerpt();
		$page    = '';
		ob_start(
			static function () use ( $excerpt, $post, &$page ): string {
				$page = $excerpt->filter_excerpt( '', $post );
				return '';
			}
		);
		ob_end_flush();

		$this->assertSame( 'Welcome', $page );
	}

	public function test_only_the_page_of_the_document_lends_a_description(): void {
		$post = $this->post( '$TX,"Welcome"$' );
		Functions\when( 'get_queried_object' )->justReturn( $post );
		$other           = new \WP_Post( (object) array( 'ID' => 99 ) );
		$GLOBALS['post'] = $other;
		$excerpt         = $this->excerpt();
		$excerpt->prepare_description();
		$excerpt->lend_description();
		$this->assertSame( array( 'Welcome', '' ), array( $post->post_excerpt, $other->post_excerpt ) );
		$excerpt->forget_description();

		foreach ( array( 'is_singular' => false, 'is_feed' => true, 'is_embed' => true ) as $condition => $value ) {
			Functions\when( $condition )->justReturn( $value );
			$excerpt = $this->excerpt();
			$excerpt->prepare_description();
			$excerpt->lend_description();
			$this->assertSame( '', $post->post_excerpt, $condition );
			Functions\when( $condition )->justReturn( ! $value );
		}
		unset( $GLOBALS['post'] );
	}

	public function test_yoast_never_gets_source_for_the_content_of_a_post_with_an_excerpt(): void {
		$post               = $this->post( '$TX,"Welcome"$' );
		$post->post_excerpt = 'By hand';

		$this->assertSame(
			array(
				'%%excerpt%%'      => 'By hand',
				'%%post_content%%' => 'Welcome',
			),
			$this->excerpt()->describe_in_template(
				array(
					'%%excerpt%%'      => 'By hand',
					'%%post_content%%' => $post->post_content,
				),
				(object) array( 'ID' => 7 )
			)
		);
	}
}
