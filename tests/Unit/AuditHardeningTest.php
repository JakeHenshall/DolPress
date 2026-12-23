<?php
/**
 * Defects found by the security, caching and accessibility audit.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Nought\DolPress\Activator;
use Nought\DolPress\Commands\ActionRegistry;
use Nought\DolPress\Commands\BreadcrumbCommand;
use Nought\DolPress\Commands\ButtonCommand;
use Nought\DolPress\Commands\CommandRegistry;
use Nought\DolPress\Commands\CommentsCommand;
use Nought\DolPress\Commands\HtmlCodeCommand;
use Nought\DolPress\Commands\LoopCommand;
use Nought\DolPress\Commands\SpriteCommand;
use Nought\DolPress\Parser\Parser;
use Nought\DolPress\Rendering\RenderContext;
use Nought\DolPress\Rendering\Renderer;
use Nought\DolPress\Rest\DocumentController;
use Nought\DolPress\Sprites\Decoder;
use Nought\DolPress\Support\BinStore;
use Nought\DolPress\Support\SettingsRepository;
use Nought\DolPress\Support\SettingsSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
final class AuditHardeningTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__ ) . '/stubs/WP_Post.php';
		require_once dirname( __DIR__ ) . '/stubs/WP_REST.php';
		Monkey\setUp();
		Functions\stubEscapeFunctions();
		Functions\stubTranslationFunctions();
		$this->settings( array() );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'wp_kses' )->returnArg( 1 );
		Functions\when( 'wp_json_encode' )->alias( static fn( mixed $data ): string => (string) json_encode( $data ) );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'post_password_required' )->justReturn( false );
		Functions\when( 'sanitize_key' )->alias( static fn( string $key ): string => strtolower( $key ) );
		Functions\when( 'sanitize_text_field' )->returnArg();
		ActionRegistry::register( 'mymacro', static function (): void {} );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @param array<string, mixed> $values
	 */
	private function settings( array $values ): void {
		Functions\when( 'get_option' )->justReturn( array_merge( SettingsSanitizer::defaults(), array( 'cache_enabled' => false, 'allowed_macros' => array( 'mymacro' ) ), $values ) );
	}

	private function visitor(): RenderContext {
		return new RenderContext( 5, false, false, 0 );
	}

	private function editor(): RenderContext {
		return new RenderContext( 5, false, true, 1 );
	}

	private function published( int $id ): void {
		$post            = new \WP_Post();
		$post->ID        = $id;
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
	}

	private function html( string $source, ?RenderContext $context = null ): string {
		$settings = new SettingsRepository();

		return ( new Renderer( new Parser( $settings ), CommandRegistry::create_default( $settings ), $settings ) )->render( $source, $context ?? $this->editor() )->html;
	}

	// Cache dependencies.

	public function test_checking_another_posts_visibility_makes_the_render_depend_on_it(): void {
		// Otherwise its title stays in the cached page after it goes private.
		$this->published( 12 );
		$context = $this->visitor();
		$context->can_view_post( 12 );

		$this->assertSame( array( 12 ), $context->dependencies['post'] ?? null );
	}

	public function test_posts_checked_through_a_child_context_count_for_the_document(): void {
		$this->published( 12 );
		$context = $this->visitor();
		$child   = $context->child( 12 );
		$this->assertInstanceOf( RenderContext::class, $child );
		$child->note_dependency( 'attachment', 9 );

		$this->assertSame( array( 9 ), $context->dependencies['attachment'] ?? null );
	}

	/**
	 * A membership plugin may answer the next visitor differently.
	 */
	public function test_pages_with_excerpts_of_other_posts_are_not_cached(): void {
		$this->published( 12 );
		Functions\when( 'get_the_excerpt' )->justReturn( 'Paid words' );
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		$settings = new SettingsRepository();
		$render   = fn( string $source ): \Nought\DolPress\Rendering\RenderResult => ( new Renderer( new Parser( $settings ), CommandRegistry::create_default( $settings ), $settings ) )->render( $source, $this->visitor() );

		$result = $render( '$WP,ID=12,FIELD="excerpt"$' );
		$this->assertStringContainsString( 'Paid words', $result->html );
		$this->assertFalse( $result->cacheable );
		$this->assertTrue( $render( '$WP,ID=12,FIELD="id"$' )->cacheable );
	}

	public function test_an_empty_loop_still_depends_on_posts(): void {
		Functions\when( 'get_post_type_object' )->justReturn( (object) array( 'public' => true ) );
		Functions\when( '_prime_post_caches' )->justReturn( null );
		$context = $this->visitor();
		$html    = ( new LoopCommand( new SettingsRepository() ) )->render( array( 'TYPE' => 'manual', 'IDS' => '', 'EMPTY' => 'Nothing yet' ), array(), $context );

		$this->assertSame( 'Nothing yet', $html );
		$this->assertArrayHasKey( 'post', $context->dependencies );
	}

	// Controls that cannot work for visitors.

	public function test_plugin_macro_button_is_text_for_visitors(): void {
		$command = new ButtonCommand( new ActionRegistry( new SettingsRepository() ) );

		$this->assertSame( 'Run', $command->render( array( 'TEXT' => 'Run', 'ACTION' => 'mymacro' ), array(), $this->visitor() ) );
		$this->assertStringContainsString( '<button', $command->render( array( 'TEXT' => 'Run', 'ACTION' => 'mymacro' ), array(), $this->editor() ) );
	}

	public function test_save_button_is_text_for_visitors(): void {
		$command = new ButtonCommand( new ActionRegistry( new SettingsRepository() ) );

		$this->assertSame( 'Save', $command->render( array( 'TEXT' => 'Save', 'ACTION' => 'submit-form' ), array(), $this->visitor() ) );
	}

	// Security.

	public function test_html_code_uses_the_same_rules_as_ordinary_posts(): void {
		$this->settings( array( 'html_code_enabled' => true ) );
		Functions\expect( 'wp_kses_post' )->once()->with( '<form action="https://evil.example"><input type="password"></form>' )->andReturn( '' );
		$command = new HtmlCodeCommand( new SettingsRepository() );

		$this->assertStringNotContainsString( '<form', $command->render( array( 'HTML' => '<form action="https://evil.example"><input type="password"></form>' ), array(), $this->visitor() ) );
	}

	public function test_oversized_sprite_files_are_not_read_into_memory(): void {
		$this->published( 12 );
		$path = tempnam( sys_get_temp_dir(), 'dolpress' );
		$file = fopen( $path, 'w' );
		ftruncate( $file, 64 * 1024 * 1024 ); // Sparse, but reading it allocates 64 MB.
		fclose( $file );
		$attachment            = new \WP_Post();
		$attachment->ID        = 12;
		$attachment->post_type = 'attachment';
		$attachment->post_parent = 0;
		Functions\when( 'get_post' )->justReturn( $attachment );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_attached_file' )->justReturn( $path );

		memory_reset_peak_usage();
		$before = memory_get_usage();
		$html   = ( new SpriteCommand( new BinStore(), new Decoder() ) )->render( array( 'BP' => '12' ), array(), $this->visitor() );
		$spent  = memory_get_peak_usage() - $before;
		unlink( $path );

		$this->assertSame( '', $html );
		$this->assertLessThan( 8 * 1024 * 1024, $spent );
	}

	public function test_saving_a_field_keeps_backslashes(): void {
		$this->settings( array( 'allowed_meta_keys' => array( 'path' ) ) );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_slash' )->alias( 'addslashes' );
		$saved = null;
		Functions\when( 'update_post_meta' )->alias( static function ( int $id, string $key, string $value ) use ( &$saved ): bool {
			$saved = stripslashes( $value ); // As WordPress does.
			return true;
		} );
		$this->save_form( array( 'path' => 'C:\\temp' ) );

		$this->assertSame( 'C:\\temp', $saved );
	}

	public function test_saving_a_field_respects_the_meta_keys_own_permission(): void {
		$this->settings( array( 'allowed_meta_keys' => array( 'price' ) ) );
		Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'edit_post_meta' !== $cap );
		Functions\expect( 'update_post_meta' )->never();
		$this->save_form( array( 'price' => '1' ) );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * @param array<string, string> $values
	 */
	private function save_form( array $values ): void {
		$settings = new SettingsRepository();
		( new DocumentController( $settings, new BinStore(), new ActionRegistry( $settings ) ) )->save_form(
			new \WP_REST_Request( array( 'postId' => 5, 'values' => $values ) )
		);
	}

	public function test_a_long_field_is_not_cut_in_the_middle_of_a_character(): void {
		// Half a character is invalid UTF-8, which sanitize_text_field() empties.
		$this->settings( array( 'allowed_meta_keys' => array( 'bio' ) ) );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_slash' )->returnArg();
		$saved = '';
		Functions\when( 'update_post_meta' )->alias( static function ( int $id, string $key, string $value ) use ( &$saved ): bool {
			$saved = $value;
			return true;
		} );
		$this->save_form( array( 'bio' => 'a' . str_repeat( 'é', 5000 ) ) );

		$this->assertNotSame( '', $saved );
		$this->assertSame( 1, preg_match( '//u', $saved ) );
	}

	public function test_a_malformed_sprite_submission_is_ignored_quietly(): void {
		Functions\when( 'wp_is_post_revision' )->justReturn( false );
		Functions\when( 'wp_is_post_autosave' )->justReturn( false );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_verify_nonce' )->justReturn( false );
		$_POST = array( DocumentController::FORM_FIELD => array( 'x' ), DocumentController::FORM_NONCE => array( 'x' ) );
		$settings = new SettingsRepository();
		$warnings = array();
		set_error_handler( static function ( int $level, string $message ) use ( &$warnings ): bool {
			$warnings[] = $message;
			return true;
		} );
		( new DocumentController( $settings, new BinStore(), new ActionRegistry( $settings ) ) )->persist_submitted_bins( 5, new \WP_Post() );
		restore_error_handler();
		$_POST = array();

		$this->assertSame( array(), $warnings );
	}

	public function test_no_save_button_when_no_field_was_shown(): void {
		$this->assertStringNotContainsString( '<form', $this->html( '$DA,KEY="nope"$' ) );
	}

	public function test_hex_view_can_be_scrolled_with_the_keyboard(): void {
		$this->settings( array( 'allowed_meta_keys' => array( 'blob' ) ) );
		Functions\when( 'get_post_meta' )->justReturn( 'data' );
		$this->assertStringContainsString( '<pre class="dolpress-hx" tabindex="0"', $this->html( '$HX,KEY="blob"$' ) );
		$this->assertArrayHasKey( 'tabindex', \Nought\DolPress\Rendering\Html::allowed_tags()['pre'] );
	}

	// Settings.

	public function test_settings_are_autoloaded_because_every_page_reads_them(): void {
		Functions\when( 'get_option' )->justReturn( null );
		$autoload = null;
		Functions\when( 'add_option' )->alias( static function ( string $name, mixed $value, string $deprecated, bool $flag ) use ( &$autoload ): bool {
			$autoload = $flag;
			return true;
		} );
		( new SettingsRepository() )->ensure_defaults();

		$this->assertTrue( $autoload );
	}

	// Readability.

	public function test_deep_margins_shrink_on_narrow_screens(): void {
		$this->assertStringContainsString( 'padding-inline-start:clamp(0px,100% - 12rem,60ch)', $this->html( '$LM,60$x' ) );
		$this->assertStringContainsString( 'padding-inline-start:4ch', $this->html( '$LM,4$x' ) );
		$this->assertStringContainsString( 'margin-inline-start:clamp(0px,100% - 12rem,60ch)', $this->html( '$CM,60,0$x' ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function meta_commands(): array {
		return array(
			'DA' => array( '$DA,KEY="nope"$' ),
			'CB' => array( '$CB,"Agree",KEY="nope"$' ),
			'LS' => array( '$LS,KEY="nope",D="A,B"$' ),
			'WM' => array( '$WM,KEY="nope"$' ),
			'HX' => array( '$HX,KEY="nope"$' ),
		);
	}

	#[DataProvider( 'meta_commands' )]
	public function test_authors_are_told_when_a_field_key_is_not_allowed( string $source ): void {
		$settings = new SettingsRepository();
		$result   = ( new Renderer( new Parser( $settings ), CommandRegistry::create_default( $settings ), $settings ) )->render( $source, $this->editor() );
		$codes    = array_map( static fn( $item ): string => $item->to_array()['code'], $result->diagnostics );

		$this->assertContains( 'W_META_KEY', $codes );
	}

	public function test_a_hidden_caption_still_names_the_sprite(): void {
		Functions\when( 'get_post_meta' )->justReturn( array( array( 'num' => 1, 'tag' => 'A red line', 'data' => Decoder::encode_line( 0, 0, 9, 9 ) ) ) );
		$command = new SpriteCommand( new BinStore(), new Decoder() );

		$this->assertStringContainsString( 'role="img" aria-label="A red line"', $command->render( array( 'BI' => 1 ), array( '-T' ), $this->visitor() ) );
	}

	public function test_breadcrumb_separators_are_not_read_out(): void {
		$this->published( 5 );
		Functions\when( 'home_url' )->justReturn( 'https://example.test/' );
		Functions\when( 'get_bloginfo' )->justReturn( 'Site' );
		Functions\when( 'get_post_ancestors' )->justReturn( array() );
		Functions\when( 'get_the_title' )->justReturn( 'Page' );

		$this->assertStringContainsString( '<span aria-hidden="true"> / </span>', ( new BreadcrumbCommand() )->render( array(), array(), $this->visitor() ) );
	}

	// Found by the independent review.

	public function test_a_visitor_who_entered_a_password_does_not_unlock_the_post_for_everyone(): void {
		// The page they open is cached and served to visitors without it.
		$post                = new \WP_Post();
		$post->ID            = 12;
		$post->post_password = 'secret';
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
		Functions\when( 'post_password_required' )->justReturn( false );

		$this->assertFalse( $this->visitor()->can_view_post( 12 ) );
		// Its own page is only rendered for visitors with the password.
		$this->assertTrue( ( new RenderContext( 12, false, false, 0 ) )->can_view_post( 12 ) );
	}

	public function test_a_stored_choice_that_is_no_longer_offered_is_kept(): void {
		// Without it the browser selects "S", and saving any field writes that.
		$this->settings( array( 'allowed_meta_keys' => array( 'size' ) ) );
		Functions\when( 'get_post_meta' )->justReturn( 'XL' );
		$html = $this->html( '$LS,KEY="size",D="S,M,L,0"$' );

		$this->assertStringContainsString( '<option value="XL" selected>XL</option>', $html );
		$this->assertStringContainsString( '<option value="0">0</option>', $html );

		Functions\when( 'get_post_meta' )->justReturn( 'M' );
		$this->assertSame( 4, substr_count( $this->html( '$LS,KEY="size",D="S,M,L,0"$' ), '<option' ) );
	}

	// Headings: screen-reader users move through a page by them (WCAG 1.3.1).

	public function test_text_can_be_a_heading(): void {
		$html = $this->html( 'Intro$TX,"Plans",H=2$Body $TX+CX+UL,"Centred",H=3$' );

		$this->assertStringContainsString( '<h2 class="dolpress-tx">Plans</h2>', $html );
		$this->assertStringContainsString( '<h3 class="dolpress-tx dolpress-tx--center dolpress-ul">Centred</h3>', $html );
		// A heading inside a paragraph is invalid; browsers would split it.
		$this->assertSame( 0, preg_match( '#<p[^>]*>(?:(?!</p>).)*<h[23]#s', $html ) );
	}

	public function test_a_heading_keeps_the_running_colour(): void {
		$html = $this->html( '$FG,RED$$TX,"Plans",H=2$' );

		$this->assertMatchesRegularExpression( '#<div[^>]*dolpress-colour-red[^>]*><h2#', $html );
		$this->assertSame( 0, preg_match( '#<(?:p|span)[^>]*>(?:(?!</(?:p|span)>).)*<h2#s', $html ) );
	}

	public function test_heading_levels_stay_within_the_page_outline(): void {
		// Level 1 is the post title; numbers are clamped as for other commands.
		$this->assertStringContainsString( '<h2 ', $this->html( '$TX,"Plans",H=1$' ) );
		$this->assertStringContainsString( '<h6 ', $this->html( '$TX,"Plans",H=9$' ) );
	}

	public function test_an_empty_heading_is_left_out(): void {
		// Screen readers would announce a heading with no name.
		$this->assertStringNotContainsString( '<h2', $this->html( 'Text $TX," ",H=2$ more' ) );
	}

	/**
	 * Stands in for WordPress: other code can print into the form, and the
	 * sanitizer drops tags and styles but, before 7.2, keeps script text.
	 */
	private function wordpress_prints_the_form( string $form ): void {
		Functions\when( 'get_post' )->alias( static fn( int $id ): \WP_Post => new \WP_Post( (object) array( 'ID' => $id ) ) );
		Functions\when( 'comments_open' )->justReturn( true );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'is_singular' )->justReturn( false );
		Functions\when( 'wp_kses' )->alias( static fn( string $html ): string => (string) preg_replace( array( '#</?script[^>]*>#', '# (?:style|data-sitekey)="[^"]*"#' ), '', $html ) );
		Functions\when( 'wp_print_inline_script_tag' )->alias(
			static function ( string $script ): void {
				echo '<script>' . $script . '</script>';
			}
		);
		Functions\when( 'comment_form' )->alias(
			static function () use ( $form ): void {
				do_action( 'comment_form_before' );
				if ( false !== has_action( 'comment_form_before', array( CommentsCommand::class, 'release_ids' ) ) ) {
					CommentsCommand::release_ids();
				}
				echo $form;
			}
		);
	}

	private function form_of( int $post_id, string $source = '$WC,MODE="form"$', bool $preview = false ): string {
		return $this->html( $source, new RenderContext( $post_id, $preview, $preview, 0 ) );
	}

	/**
	 * Spam traps are hidden by inline styles, and captchas need their scripts.
	 */
	public function test_the_comment_form_is_the_one_wordpress_made(): void {
		$form = '<form id="commentform"><p style="display: none"><textarea name="trap"></textarea></p><div data-sitekey="key"></div><script>captcha()</script></form>';
		$this->wordpress_prints_the_form( $form );

		$html = $this->form_of( 7, '$HC,"<script>evil()</script>"$ $WC,MODE="form"$' );

		$this->assertStringContainsString( '<div class="dolpress-wc-form">' . $form . '</div>', $html );
		$this->assertStringNotContainsString( '<script>evil', $html );
	}

	public function test_a_feed_has_no_comment_form(): void {
		$this->wordpress_prints_the_form( '<form id="commentform"></form>' );
		Functions\when( 'is_feed' )->justReturn( true );

		$this->assertStringNotContainsString( 'form', $this->form_of( 7 ) );
	}

	/**
	 * WordPress gives every comment form the same ids, so on a page with two the
	 * labels of the second point at the first. Themes and spam filters look for
	 * those ids, so one form keeps them.
	 */
	public function test_one_comment_form_of_a_page_keeps_the_ids_of_wordpress(): void {
		$this->wordpress_prints_the_form( '<label for="email">Email id="email"</label><input id="email" name="email" aria-describedby="email-notes"><input id="spam-filter-3"><span id=\'email-notes\'>Hidden</span>' );
		$own = static fn( string $n ): string => '<label for="dolpress-' . $n . '-email">Email id="email"</label><input id="dolpress-' . $n . '-email" name="email" aria-describedby="dolpress-' . $n . '-email-notes"><input id="spam-filter-3"><span id=\'dolpress-' . $n . '-email-notes\'>Hidden</span>';

		$html = $this->form_of( 7, '$WC,MODE="form"$ $WC,MODE="form"$' );
		$this->assertStringContainsString( '<label for="email">', $html );
		$this->assertStringContainsString( $own( '7-1' ), $html );
		$this->assertStringNotContainsString( 'script', $html, 'Only the form of the theme needs the ids.' );
		$this->assertStringContainsString( $own( '9-0' ), $this->form_of( 9 ), 'Another post in the list.' );
		// Plugins render the content for a description first and throw that away.
		$this->assertStringContainsString( '<label for="email">', $this->form_of( 7 ) );
		// The editor around a preview uses some of these ids itself.
		$this->assertStringContainsString( $own( '7-0' ), $this->form_of( 7, '$WC,MODE="form"$', true ) );

		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_queried_object_id' )->justReturn( 9 );
		$this->assertStringContainsString( '<label for="email">', $this->form_of( 9 ), 'The post the page is about.' );
		$this->assertStringContainsString( $own( '7-0' ), $this->form_of( 7 ) );
	}

	public function test_a_comment_form_gives_up_its_ids_when_the_form_of_the_theme_follows(): void {
		$this->wordpress_prints_the_form( '<textarea id="comment"></textarea>' );
		$this->assertStringNotContainsString( 'dolpress-wc-form', $this->form_of( 7, '$WC,MODE="list"$' ) );
		$this->assertFalse( has_action( 'comment_form_before', array( CommentsCommand::class, 'release_ids' ) ), 'A list has no form.' );

		$this->form_of( 7 );
		ob_start();
		comment_form();
		$theme = (string) ob_get_clean();

		$this->assertStringContainsString( '.dolpress-wc-form', $theme );
		$this->assertStringContainsString( '"comment_post_ID"', $theme );
	}

	public function test_a_comment_form_after_the_form_of_the_theme_has_ids_of_its_own(): void {
		$this->wordpress_prints_the_form( '<textarea id="comment"></textarea>' );
		ob_start();
		comment_form();
		ob_end_clean();

		$this->assertStringContainsString( '<textarea id="dolpress-7-0-comment">', $this->form_of( 7 ) );
	}

	/**
	 * WordPress prints a script beside this field that looks it up by its id.
	 */
	public function test_the_script_of_a_comment_form_finds_the_renamed_field(): void {
		$this->wordpress_prints_the_form( '<input id="_wp_unfiltered_html_comment_disabled"><script>document.getElementById(\'_wp_unfiltered_html_comment_disabled\').name=\'x\';</script>' );

		$this->assertStringContainsString( '<input id="dolpress-7-0-_wp_unfiltered_html_comment_disabled"><script>document.getElementById(\'dolpress-7-0-_wp_unfiltered_html_comment_disabled\').name=\'x\';', $this->form_of( 7, '$WC,MODE="form"$', true ) );
	}

	public function test_a_comment_form_that_fails_leaves_nothing_behind(): void {
		$this->wordpress_prints_the_form( '' );
		Functions\when( 'comment_form' )->alias(
			static function (): void {
				ob_start();
				echo 'half a form';
				throw new \RuntimeException( 'Broken filter' );
			}
		);
		$level = ob_get_level();

		$html = $this->form_of( 7, 'Before $WC,MODE="form"$ after' );

		$this->assertSame( $level, ob_get_level() );
		$this->assertStringNotContainsString( 'half a form', $html );
		$this->assertStringContainsString( 'after', $html );
	}

	/**
	 * A command of another plugin can show a document inside a document.
	 */
	public function test_a_comment_form_in_a_nested_document_is_whole_and_never_cached(): void {
		$this->wordpress_prints_the_form( '<p style="display: none">Trap</p><textarea id="comment"></textarea>' );
		$settings = new SettingsRepository();
		$renderer = new Renderer( new Parser( $settings ), CommandRegistry::create_default( $settings ), $settings );
		$outer    = new RenderContext( 7, false, false, 0 );
		$child    = $outer->child( 9 );
		$this->assertNotNull( $child );

		$inner = $renderer->render( '$WC,MODE="form"$', $child );
		$this->assertStringNotContainsString( 'Trap', $inner->html, 'The outer document sanitizes this again.' );
		$this->assertStringContainsString( '<p style="display: none">Trap</p>', $outer->fill( $inner->html ) );

		$result = $renderer->render( '$WC,MODE="form"$', $outer );
		$this->assertStringContainsString( 'id="dolpress-7-1-comment"', $result->html, 'The second form of the page.' );

		$outer = new RenderContext( 7, false, false, 0 );
		$child = $outer->child( 9 );
		Functions\when( 'get_comments_number' )->justReturn( 2 );
		$this->assertStringContainsString( '2', $renderer->render( '$WC,MODE="count"$', $child )->html );
		$this->assertFalse( $renderer->render( 'Text', $outer )->cacheable, 'It holds what one visitor sees.' );
		$this->assertTrue( $renderer->render( 'Text', new RenderContext( 7, false, false, 0 ) )->cacheable );
	}
}
