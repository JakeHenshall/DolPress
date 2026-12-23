<?php
/**
 * Telling DolPress documents apart from content written before the plugin.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Nought\DolPress\Admin\EditorReplacement;
use Nought\DolPress\Admin\SafeMode;
use Nought\DolPress\Rest\DocumentController;
use Nought\DolPress\Support\DocumentPolicy;
use Nought\DolPress\Support\SettingsRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
final class DocumentPolicyTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__ ) . '/stubs/WP_Post.php';
		Monkey\setUp();
		Functions\when( 'wp_parse_args' )->alias(
			static function ( mixed $args ): array {
				if ( ! is_string( $args ) ) {
					return is_object( $args ) ? get_object_vars( $args ) : (array) $args;
				}
				parse_str( $args, $parsed );
				return $parsed;
			}
		);
		unset( $_GET[ DocumentPolicy::OPEN_QUERY ] );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'has_shortcode' )->justReturn( false );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'wp_is_post_revision' )->justReturn( false );
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'apply_filters' )->returnArg( 2 );
	}

	protected function tearDown(): void {
		unset( $_GET[ DocumentPolicy::OPEN_QUERY ], $_GET['post'], $GLOBALS['pagenow'] );
		$_POST = array();
		unset( $_GET[ DocumentPolicy::SAVE_QUERY ] );
		Monkey\tearDown();
		parent::tearDown();
	}

	private function post( string $content ): \WP_Post {
		$post               = new \WP_Post();
		$post->ID           = 12;
		$post->post_content = $content;

		return $post;
	}

	private function editor(): EditorReplacement {
		$settings = new SettingsRepository();

		return new EditorReplacement( $settings, new SafeMode( $settings ) );
	}

	/**
	 * @return array<string, array{string, bool}>
	 */
	public static function contents(): array {
		return array(
			'command'                  => array( '$TX,"Hello"$', true ),
			'bare command'             => array( 'Line one$CR$Line two', true ),
			'command with flags'       => array( '$TX+CX-UL,"Hello"$', true ),
			'closing command'          => array( 'x $/TR$', true ),
			'html next to a command'   => array( '<b>x</b> $TX,"y"$', true ),
			'keyword in classic html'  => array( '<p>$Id$ and segment $AN$</p>', false ),
			'more tag is not html'     => array( 'One$CR$<!--more-->Two', true ),
			'email address is not html' => array( 'Write to <me@example.org>$CR$', true ),
			'block content'            => array( '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->', false ),
			'block content with a $XX$' => array( '<!-- wp:code --><pre>$TX,"a"$</pre><!-- /wp:code -->', false ),
			'classic html'             => array( 'Hello <em>world</em>', false ),
			'prices are not commands'  => array( 'It cost $500, then $US, 20 and $5$', false ),
			'plain text'               => array( "One.\n\nTwo.", false ),
			'lowercase command'        => array( '$tx,"hello"$', true ),
			'escaped quote and dollar' => array( '$TX,"say \\"$5\\"",H=2$', true ),
			'code with variables'      => array( '<pre>get_item( $id, $name );</pre>', false ),
			'code with a value'        => array( 'foo( $id, 5, $x );', false ),
			'code with a string'       => array( 'get_post_meta( $ID, "key", true ); $x', false ),
			'query in code'            => array( '"SELECT $id, name FROM $table"', false ),
			'link in code'             => array( '<h2>Lesson</h2><pre>$q = "id=$id,name=$name";</pre>', false ),
			'joined variables'         => array( '"$id,foo-$bar"', false ),
			'blank after the text'     => array( '$TX,"Hello" $', true ),
			'comma after the text'     => array( '$TX,"Hello",$', true ),
		);
	}

	#[DataProvider( 'contents' )]
	public function test_documents_are_recognised_by_their_commands( string $content, bool $expected ): void {
		$this->assertSame( $expected, DocumentPolicy::is_document( $this->post( $content ) ) );
	}

	public function test_a_post_started_in_dolpress_is_a_document_without_any_command(): void {
		Functions\when( 'get_post_meta' )->justReturn( '1' );

		$this->assertTrue( DocumentPolicy::is_document( $this->post( 'Just prose.' ) ) );
	}

	public function test_block_markup_wins_over_the_marker(): void {
		Functions\when( 'get_post_meta' )->justReturn( '1' );

		$this->assertFalse( DocumentPolicy::is_document( $this->post( '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' ) ) );
	}

	public function test_existing_block_and_html_posts_keep_their_native_editor(): void {
		$this->assertFalse( $this->editor()->should_replace( $this->post( '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' ) ) );
		$this->assertFalse( $this->editor()->should_replace( $this->post( 'Hello <em>world</em>' ) ) );
	}

	public function test_shortcode_pages_keep_their_native_editor(): void {
		Functions\when( 'get_shortcode_regex' )->justReturn( '\[(gallery)\]' );

		$this->assertFalse( $this->editor()->should_replace( $this->post( '[gallery]' ) ) );
	}

	public function test_new_plain_and_dolpress_posts_open_in_dolpress(): void {
		$this->assertTrue( $this->editor()->should_replace( $this->post( '' ) ) );
		$this->assertTrue( $this->editor()->should_replace( $this->post( 'Plain prose' ) ) );
		$this->assertTrue( $this->editor()->should_replace( $this->post( '$TX,"Hello"$' ) ) );
	}

	public function test_an_author_can_choose_to_open_an_existing_post_in_dolpress(): void {
		$_GET[ DocumentPolicy::OPEN_QUERY ] = '1';

		$this->assertTrue( $this->editor()->should_replace( $this->post( 'Hello <em>world</em>' ) ) );
	}

	public function test_an_existing_posts_own_editor_choice_is_left_alone(): void {
		// Classic Editor and similar plugins decide per post; the type-level
		// answer must not have been switched off underneath them.
		$GLOBALS['pagenow'] = 'post.php';
		$_GET['post']       = '12';
		$editor             = $this->editor();

		$this->assertTrue( $editor->disable_block_editor_type( true, 'post' ) );
		$native = $this->post( '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' );
		$this->assertTrue( $editor->disable_block_editor_post( true, $native ) );
		$this->assertFalse( $editor->disable_block_editor_post( false, $native ) );
		$this->assertFalse( $editor->disable_block_editor_post( true, $this->post( '$TX,"Hello"$' ) ) );
	}

	public function test_new_posts_and_quick_drafts_do_not_become_blocks(): void {
		$GLOBALS['pagenow'] = 'post.php'; // Quick Draft posts here without a post in the URL.

		$this->assertFalse( $this->editor()->disable_block_editor_type( true, 'post' ) );
		$this->assertTrue( $this->editor()->disable_block_editor_type( true, 'product' ) );
	}

	public function test_opening_a_new_post_marks_it_as_a_document(): void {
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_textarea' )->returnArg();
		// Core escapes the post it hands over for users without the visual editor.
		$stored = $this->post( 'Existing prose' );
		Functions\when( 'get_post' )->alias( static function () use ( &$stored ): \WP_Post {
			return $stored;
		} );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		$marked = array();
		Functions\when( 'update_metadata' )->alias( static function ( string $type, int $id, string $key, string $value ) use ( &$marked ): bool {
			$marked[] = array( $id, $key, $value );
			return true;
		} );
		ob_start();
		$this->editor()->mount( $this->post( 'Existing &lt;prose' ) );
		$this->assertSame( array(), $marked );
		$this->assertStringContainsString( '>Existing prose</textarea>', (string) ob_get_contents() );
		$stored = $this->post( '' );
		$this->editor()->mount( $stored );
		ob_end_clean();

		$this->assertSame( array( array( 12, DocumentPolicy::META_KEY, '1' ) ), $marked );
	}

	public function test_saving_from_the_classic_editor_makes_it_an_ordinary_post_again(): void {
		Functions\expect( 'delete_metadata' )->once()->with( 'post', 12, DocumentPolicy::META_KEY );
		Functions\expect( 'update_metadata' )->once()->with( 'post', 12, DocumentPolicy::META_KEY, md5( 'It costs $$5' ) );
		$_POST = array( 'action' => 'editpost', 'post_ID' => '12', 'content' => '<b>Hi</b>' );
		$this->editor()->track_save( 12, $this->post( 'It costs $$5' ) );
		$_POST[ \Nought\DolPress\Rest\DocumentController::FORM_NONCE ] = 'x';
		$this->editor()->track_save( 12, $this->post( 'It costs $$5' ) ); // DolPress's own form.
		$this->addToAssertionCount( 1 );
	}

	public function test_native_posts_offer_a_link_to_open_them_in_dolpress(): void {
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'get_the_title' )->justReturn( 'Old post' );
		Functions\when( 'get_edit_post_link' )->justReturn( 'post.php?post=12&action=edit' );
		Functions\when( 'add_query_arg' )->alias( static fn( string $key, string $value, string $url ): string => "$url&$key=$value" );

		$actions = $this->editor()->row_actions( array( 'edit' => 'Edit' ), $this->post( 'Hello <em>world</em>' ) );
		$this->assertStringContainsString( 'post.php?post=12&action=edit&dolpress_open=1', $actions['dolpress'] );
		$this->assertSame( array( 'edit' => 'Edit' ), $this->editor()->row_actions( array( 'edit' => 'Edit' ), $this->post( '$CR$' ) ) );
	}

	public function test_html_put_into_a_post_started_in_dolpress_is_shown_as_html(): void {
		// An importer or page builder filled a page that was only opened here.
		Functions\when( 'get_post_meta' )->justReturn( '1' );

		$this->assertFalse( DocumentPolicy::is_document( $this->post( '<h2>Built elsewhere</h2>' ) ) );
		$this->assertTrue( DocumentPolicy::is_document( $this->post( 'Use <br> to break$CR$a line' ) ) );
	}

	public function test_saving_in_dolpress_makes_prose_a_document(): void {
		// Otherwise "$$5" shows as "$5" in the preview but "$$5" to visitors.
		$marked = array();
		Functions\when( 'update_metadata' )->alias( static function ( string $type, int $id, string $key, string $value ) use ( &$marked ): bool {
			$marked[ $key ] = $value;
			return true;
		} );
		$_POST = array( 'action' => 'editpost', 'post_ID' => '12', 'content' => 'It costs $$5' );
		$_POST[ \Nought\DolPress\Rest\DocumentController::FORM_NONCE ] = 'x';
		$this->editor()->track_save( 12, $this->post( 'It costs $$5' ) );

		$this->assertSame( array( DocumentPolicy::META_KEY => md5( 'It costs $$5' ) ), $marked );
	}

	public function test_previewing_changes_marks_the_revision_and_not_the_public_post(): void {
		// A preview of a published post posts the same form but saves a revision.
		Functions\when( 'wp_is_post_revision' )->justReturn( 12 );
		Functions\expect( 'update_metadata' )->once()->with( 'post', 99, DocumentPolicy::META_KEY, md5( 'It costs $$5' ) );
		$_POST = array( 'action' => 'editpost', 'post_ID' => '12', 'content' => 'It costs $$5', \Nought\DolPress\Rest\DocumentController::FORM_NONCE => 'x' );
		$this->editor()->track_save( 99, $this->post( 'It costs $$5' ) );
		$this->addToAssertionCount( 1 );
	}

	public function test_a_preview_is_shown_the_way_it_will_be_published(): void {
		$content = 'Use the <b> tag';
		Functions\when( 'is_preview' )->justReturn( true );
		Functions\when( 'get_post_meta' )->justReturn( md5( 'The published text' ) );
		Functions\when( 'wp_get_post_autosave' )->justReturn( $this->post( $content ) );
		Functions\when( 'get_metadata' )->justReturn( md5( $content ) );
		$this->assertTrue( DocumentPolicy::is_document( $this->post( $content ) ) );

		Functions\when( 'get_metadata' )->justReturn( '' ); // Previewed from the native editor.
		$this->assertFalse( DocumentPolicy::is_document( $this->post( $content ) ) );
	}

	public function test_restoring_a_revision_restores_how_it_was_written(): void {
		Functions\when( 'get_metadata' )->alias( static fn( string $type, int $id ): string => 50 === $id ? md5( 'x' ) : '' );
		Functions\when( 'get_post' )->justReturn( $this->post( 'Before' ) );
		Functions\when( 'wp_get_post_revisions' )->justReturn( array() );
		Functions\expect( 'update_metadata' )->once()->with( 'post', 12, DocumentPolicy::META_KEY, md5( 'x' ) );
		Functions\expect( 'delete_metadata' )->once()->with( 'post', 12, DocumentPolicy::META_KEY );
		$this->editor()->track_restore( 12, 50 );
		$this->editor()->track_restore( 12, 51 ); // From before the post was converted.
		$this->addToAssertionCount( 1 );
	}

	public function test_restoring_a_revision_made_by_quick_edit_keeps_the_document(): void {
		// Only the editor marks revisions, but another one has the same text.
		$other     = $this->post( 'It costs $$5' );
		$other->ID = 50;
		Functions\when( 'get_metadata' )->alias( static fn( string $type, int $id ): string => 50 === $id ? md5( 'It costs $$5' ) : '' );
		Functions\when( 'get_post' )->justReturn( $this->post( 'It costs $$5' ) );
		Functions\when( 'wp_is_post_autosave' )->justReturn( false );
		Functions\when( 'wp_get_post_revisions' )->justReturn( array( $this->post( 'Else' ), $other ) );
		Functions\expect( 'update_metadata' )->once()->with( 'post', 12, DocumentPolicy::META_KEY, md5( 'It costs $$5' ) );
		Functions\expect( 'delete_metadata' )->never();
		$this->editor()->track_restore( 12, 51 );
		$this->addToAssertionCount( 1 );
	}

	public function test_restoring_the_version_from_before_undoes_a_conversion(): void {
		// Converting changed only the title, and Preview left an autosave: both
		// are marked and have the text of the ordinary post.
		$autosave      = $this->post( '<b>Hi</b>' );
		$autosave->ID  = 50;
		$converted     = $this->post( '<b>Hi</b>' );
		$converted->ID = 52;
		Functions\when( 'get_metadata' )->alias( static fn( string $type, int $id ): string => 51 === $id ? '' : md5( '<b>Hi</b>' ) );
		Functions\when( 'get_post' )->justReturn( $this->post( '<b>Hi</b>' ) );
		Functions\when( 'wp_is_post_autosave' )->alias( static fn( \WP_Post $post ): int|false => 50 === $post->ID ? 12 : false );
		Functions\when( 'wp_get_post_revisions' )->justReturn( array( $converted, $autosave ) );
		Functions\expect( 'update_metadata' )->never();
		Functions\expect( 'delete_metadata' )->once()->with( 'post', 12, DocumentPolicy::META_KEY );
		$this->editor()->track_restore( 12, 51 );
		$this->addToAssertionCount( 1 );
	}

	public function test_line_endings_changed_by_an_export_do_not_matter(): void {
		Functions\when( 'get_post_meta' )->justReturn( DocumentPolicy::fingerprint( "Use <b>\r\nhere" ) );

		$this->assertTrue( DocumentPolicy::is_document( $this->post( "Use <b>\nhere" ) ) );
	}

	/**
	 * Saved by someone who may not write HTML, also with Quick Edit or a plugin.
	 */
	public function test_characters_encoded_by_wordpress_do_not_matter(): void {
		Functions\when( 'get_post_meta' )->justReturn( DocumentPolicy::fingerprint( "Research & <b>\nIt costs \$\$5." ) );

		$this->assertTrue( DocumentPolicy::is_document( $this->post( "Research &amp; &lt;b&gt;\nIt costs \$\$5." ) ) );
	}

	public function test_words_in_angle_brackets_are_not_html(): void {
		$this->assertTrue( DocumentPolicy::is_document( $this->post( 'Press <Enter> to start.$CR$Then type.' ) ) );
	}

	public function test_text_saved_in_dolpress_is_trusted_as_long_as_it_is_unchanged(): void {
		$content = 'Use the <b> tag. It costs $$5.';
		Functions\when( 'get_post_meta' )->justReturn( md5( $content ) );

		$this->assertTrue( DocumentPolicy::is_document( $this->post( $content ) ) );
		// An importer or page builder replaced it afterwards.
		$this->assertFalse( DocumentPolicy::is_document( $this->post( '<b>Other</b> text' ) ) );
		$this->assertFalse( DocumentPolicy::is_document( $this->post( "Imported paragraph.\n\nAnother." ) ) );
		// A line of prose reads the same either way, except for "$$".
		$this->assertTrue( DocumentPolicy::is_document( $this->post( 'It costs $$6.' ) ) );
	}

	public function test_a_shortcode_put_into_a_post_that_was_only_opened_here_still_runs(): void {
		Functions\when( 'get_post_meta' )->justReturn( '1' );
		Functions\when( 'get_shortcode_regex' )->justReturn( '\[(contact-form)[^\]]*\]' );

		$this->assertFalse( DocumentPolicy::is_document( $this->post( '[contact-form id="4"]' ) ) );
	}

	public function test_existing_plain_text_with_paragraphs_or_embeds_keeps_its_editor(): void {
		// Saving it here would join the paragraphs and lose the embed.
		$this->assertTrue( DocumentPolicy::is_native( $this->post( "First paragraph.\n\nSecond paragraph." ) ) );
		$this->assertTrue( DocumentPolicy::is_native( $this->post( 'https://www.youtube.com/watch?v=x' ) ) );
		$this->assertFalse( DocumentPolicy::is_native( $this->post( 'One line' ) ) );
		Functions\when( 'get_post_meta' )->justReturn( md5( "First paragraph.\n\nSecond paragraph." ) );
		$this->assertFalse( DocumentPolicy::is_native( $this->post( "First paragraph.\n\nSecond paragraph." ) ) );
	}

	public function test_only_the_submitted_post_is_marked(): void {
		// A translation plugin may update a second post during the same request.
		Functions\expect( 'update_metadata' )->never();
		Functions\expect( 'delete_metadata' )->never();
		$_POST = array( 'action' => 'editpost', 'post_ID' => '12', 'content' => 'x', \Nought\DolPress\Rest\DocumentController::FORM_NONCE => 'x' );
		$this->editor()->track_save( 13, $this->post( '[contact-form id="4"]' ) );
		unset( $_POST[ \Nought\DolPress\Rest\DocumentController::FORM_NONCE ] );
		$this->editor()->track_save( 13, $this->post( 'y' ) );
		$this->addToAssertionCount( 1 );
	}

	public function test_a_draft_autosaved_here_stays_a_document(): void {
		// Draft autosaves replace the post itself and send no form.
		Functions\expect( 'update_metadata' )->once()->with( 'post', 12, DocumentPolicy::META_KEY, md5( 'Use the <b> tag' ) );
		$_GET[ DocumentPolicy::SAVE_QUERY ] = '12';
		$this->editor()->track_save( 99, $this->post( 'A revision' ) );
		$this->editor()->track_save( 12, $this->post( 'Use the <b> tag' ) );
		unset( $_GET[ DocumentPolicy::SAVE_QUERY ] );
		$this->editor()->track_save( 12, $this->post( 'Saved by something else' ) );
		$this->addToAssertionCount( 1 );
	}

	public function test_only_a_post_that_was_never_saved_becomes_a_draft(): void {
		// A save that arrives after Publish must not unpublish the post.
		$status = 'auto-draft';
		Functions\when( 'get_post_status' )->alias( static function () use ( &$status ): string {
			return $status;
		} );
		$data = static fn(): \stdClass => (object) array( 'ID' => 12, 'post_content' => 'x' );

		$this->assertObjectNotHasProperty( 'post_status', $this->editor()->start_draft( $data() ) );
		$_GET[ DocumentPolicy::SAVE_QUERY ] = '12';
		$this->assertSame( 'draft', $this->editor()->start_draft( $data() )->post_status );
		$status = 'publish';
		$this->assertObjectNotHasProperty( 'post_status', $this->editor()->start_draft( $data() ) );
		$error = new \stdClass();
		$this->assertSame( $error, $this->editor()->start_draft( $error ) );
		unset( $_GET[ DocumentPolicy::SAVE_QUERY ] );
	}

	/**
	 * WordPress takes "<" for the start of a tag in what authors save, and drops
	 * what follows. In DolPress it is a character.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function authors_text(): array {
		return array(
			'a comparison'       => array( 'if a<b then $TX,"x"$ end', 'if a&lt;b then $TX,"x"$ end' ),
			'two of them'        => array( '$TX,"a<b, c>d"$', '$TX,"a&lt;b, c>d"$' ),
			'an address'         => array( '$TX,"see <https://example.org>"$', '$TX,"see &lt;https://example.org>"$' ),
			'code'               => array( '$TX,"<script>x()</script>"$', '$TX,"&lt;script>x()&lt;/script>"$' ),
			'a tag WordPress keeps' => array( '$TX,"x"$ <b>bold</b> <!--more--> a<b', '$TX,"x"$ <b>bold</b> <!--more--> a&lt;b' ),
			'HTML that is meant' => array( '$HC,"<i onclick=\\"x\\">a</i>"$ a<b $HC,"<u x>"$', '$HC,"<i onclick=\\"x\\">a</i>"$ a&lt;b $HC,"<u x>"$' ),
			'quotes in text'     => array( '$TX,"say \\"a<b\\""$', '$TX,"say \\"a&lt;b\\""$' ),
			'HTML left open'     => array( '$TX,"x"$ $HC,"<i>a<b', '$TX,"x"$ $HC,"<i>a<b' ),
			'encoded before'     => array( '$TX,"a &lt; b"$ c<d', '$TX,"a &lt; b"$ c&lt;d' ),
		);
	}

	#[DataProvider( 'authors_text' )]
	public function test_what_authors_type_survives_the_html_filter( string $typed, string $stored ): void {
		Functions\when( 'wp_kses' )->alias( static fn( string $html ): string => in_array( $html, array( '<b>', '</b>', '<!--more-->' ), true ) ? $html : '' );
		$_GET[ DocumentPolicy::SAVE_QUERY ] = '12';
		$this->assertSame( 'cut off', $this->stored_content( $typed ), 'WordPress did not filter it.' );

		add_filter( 'content_save_pre', 'wp_filter_post_kses' );

		$this->assertSame( $stored, $this->stored_content( $typed ) );
	}

	/**
	 * What WordPress is about to store after its filter shortened the content.
	 *
	 * @param array<string, mixed> $target
	 */
	private function stored_content( string $typed, array $target = array( 'ID' => 12, 'post_type' => 'post' ) ): string {
		Functions\when( 'sanitize_post_field' )->returnArg( 2 );
		$GLOBALS['wpdb'] = new class() {
			public string $posts = 'wp_posts';
			public function get_col_charset(): string {
				return 'utf8mb4';
			}
		};
		$data = $this->editor()->keep_text( array( 'post_content' => 'cut off', 'post_title' => 'T' ), $target + array( 'post_content' => 'cut off' ), $target + array( 'post_content' => addslashes( $typed ) ) );
		$this->assertSame( 'T', $data['post_title'] );

		return stripslashes( $data['post_content'] );
	}

	public function test_only_text_written_in_dolpress_is_kept_from_the_html_filter(): void {
		Functions\when( 'wp_kses' )->justReturn( '' );
		Functions\when( 'get_post' )->alias( fn( int $id ): ?\WP_Post => 12 === $id ? $this->post( '$TX,"stored"$' ) : null );
		add_filter( 'content_save_pre', 'wp_filter_post_kses' );
		$revision = array( 'ID' => 0, 'post_type' => 'revision', 'post_parent' => 12 );
		$other    = array( 'ID' => 13, 'post_type' => 'post' );

		foreach ( array( array( DocumentPolicy::SAVE_QUERY => '12' ), array() ) as $rest ) {
			$_GET  = $rest;
			$_POST = $rest ? array() : array( 'action' => 'editpost', 'post_ID' => '12', DocumentController::FORM_NONCE => 'x' );
			// Prose without a command is a document when it is written in DolPress.
			$this->assertSame( 'a&lt;b', $this->stored_content( 'a<b' ) );
			$this->assertSame( 'a&lt;b', $this->stored_content( 'a<b', $revision ) );
			$this->assertSame( 'cut off', $this->stored_content( 'a<b', $other ), 'A plugin saves another post meanwhile.' );
			$this->assertSame( 'cut off', $this->stored_content( 'a<b', array( 'ID' => 0, 'post_type' => 'post' ) ) );
			$this->assertSame( 'cut off', $this->stored_content( '<!-- wp:html -->$TX,"x"$<p onclick="x">' ), 'Blocks stay blocks.' );
		}
	}

	/**
	 * Quick Edit saves the content again, and so do many plugins.
	 */
	public function test_documents_saved_elsewhere_keep_their_text(): void {
		Functions\when( 'wp_kses' )->justReturn( '' );
		$post = $this->post( '$TX,"a<b"$' );
		Functions\when( 'get_post' )->alias( static fn(): \WP_Post => $post );
		add_filter( 'content_save_pre', 'wp_filter_post_kses' );

		$this->assertSame( '$TX,"a&lt;b"$', $this->stored_content( '$TX,"a<b"$' ) );
		$this->assertSame( 'cut off', $this->stored_content( '<p onclick="x">HTML</p>' ) );
		$post->post_type = 'product';
		$this->assertSame( 'cut off', $this->stored_content( '$TX,"a<b"$' ), 'Not a type DolPress handles.' );
		$post->post_type = 'post';
		Functions\when( 'get_option' )->justReturn( array( 'global_disable' => true ) );
		$this->assertSame( 'cut off', $this->stored_content( '$TX,"a<b"$' ) );
	}

	/**
	 * WordPress passes on what the caller gave it: an object, a query string,
	 * or nothing at all when a plugin applies the filter itself.
	 */
	public function test_posts_saved_by_plugins_in_other_ways_are_left_alone(): void {
		add_filter( 'content_save_pre', 'wp_filter_post_kses' );
		$data = array( 'post_content' => 'kept' );
		foreach ( array( (object) array( 'post_title' => 'x' ), 'post_title=x', null, array( 'post_content' => null ) ) as $original ) {
			$this->assertSame( $data, $this->editor()->keep_text( $data, array( 'ID' => 12 ), $original ) );
		}
		$this->assertSame( $data, $this->editor()->keep_text( $data ) );
	}

	public function test_emoji_are_encoded_for_old_databases(): void {
		Functions\when( 'wp_kses' )->justReturn( '' );
		Functions\when( 'wp_encode_emoji' )->alias( static fn( string $text ): string => str_replace( '😀', '&#x1f600;', $text ) );
		add_filter( 'content_save_pre', 'wp_filter_post_kses' );
		$_GET[ DocumentPolicy::SAVE_QUERY ] = '12';
		$this->assertSame( 'a&lt;b 😀', $this->stored_content( 'a<b 😀' ) );

		$GLOBALS['wpdb'] = new class() {
			public string $posts = 'wp_posts';
			public function get_col_charset(): string {
				return 'utf8';
			}
		};
		$data = $this->editor()->keep_text( array( 'post_content' => '' ), array( 'ID' => 12, 'post_type' => 'post' ), array( 'post_content' => 'a<b 😀' ) );
		$this->assertSame( 'a&lt;b &#x1f600;', $data['post_content'] );
	}

	public function test_hostile_text_is_saved_quickly(): void {
		Functions\when( 'wp_kses' )->justReturn( '' );
		$started = microtime( true );
		foreach ( array( '$HC,"<', '$HC,\\"<', '$HC\\"<', '$ID,"', '$ID,"\\"', '<' ) as $piece ) {
			$text = str_repeat( $piece, intdiv( 100000, strlen( $piece ) ) );
			DocumentPolicy::encode_text( $text );
			DocumentPolicy::has_command( $text );
		}

		// Took minutes when each piece was compared with all that follow it.
		$this->assertLessThan( 5, microtime( true ) - $started );

		$long = str_repeat( 'word \\" ', 14000 );
		$this->assertTrue( DocumentPolicy::has_command( '$TX,"' . $long . '"$' ) );
		$this->assertSame( '$HC,"' . $long . '<"$&lt;', DocumentPolicy::encode_text( '$HC,"' . $long . '<"$<' ) );
	}

	public function test_the_editor_listens_where_wordpress_saves(): void {
		$editor = $this->editor();
		$editor->register();

		$this->assertSame( PHP_INT_MIN, has_filter( 'wp_insert_post_data', array( $editor, 'keep_text' ) ), 'It starts from the original, so what plugins change comes after.' );
		$this->assertGreaterThan( 10, has_filter( 'wp_refresh_nonces', array( $editor, 'refresh_nonce' ) ), 'WordPress adds its own at 10.' );
	}

	/**
	 * WordPress renews its own form tokens after a new login. With an old one
	 * the sprites of a document would be dropped without a word.
	 */
	public function test_the_token_for_sprites_is_renewed_with_those_of_wordpress(): void {
		Functions\when( 'wp_create_nonce' )->alias( static fn( string $action ): string => 'new ' . $action );
		$editor = $this->editor();
		$data   = array( 'wp-refresh-post-nonces' => array( 'post_id' => '12' ) );

		$renewed = $editor->refresh_nonce( array( 'wp-refresh-post-nonces' => array( 'replace' => array( '_wpnonce' => 'n' ) ) ), $data );
		$this->assertSame(
			array(
				'_wpnonce'                      => 'n',
				DocumentController::FORM_NONCE => 'new ' . DocumentController::form_nonce_action( 12 ),
			),
			$renewed['wp-refresh-post-nonces']['replace']
		);

		// WordPress gives none to someone who may not edit the post.
		$refused = array( 'wp-refresh-post-nonces' => array( 'check' => 1 ) );
		$this->assertSame( $refused, $editor->refresh_nonce( $refused, $data ) );
		$this->assertSame( array(), $editor->refresh_nonce( array(), array() ) );
	}
}
