<?php
/**
 * Presentation and layout commands rendered through the real renderer.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Nought\DolPress\Commands\AbstractCommand;
use Nought\DolPress\Commands\ActionRegistry;
use Nought\DolPress\Commands\CommandRegistry;
use Nought\DolPress\Contracts\CommandInterface;
use Nought\DolPress\Parser\Diagnostic;
use Nought\DolPress\Parser\Parser;
use Nought\DolPress\Rendering\RenderContext;
use Nought\DolPress\Rendering\Renderer;
use Nought\DolPress\Rendering\RenderResult;
use Nought\DolPress\Support\SettingsRepository;
use Nought\DolPress\Support\SettingsSanitizer;
use PHPUnit\Framework\TestCase;

final class PresentationLayoutTest extends TestCase {
	private CommandRegistry $registry;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubEscapeFunctions();
		Functions\stubTranslationFunctions();
		Functions\when( 'get_option' )->justReturn( array_merge( SettingsSanitizer::defaults(), array( 'cache_enabled' => false ) ) );
		Functions\when( 'wp_kses' )->returnArg( 1 );
		Functions\when( 'wp_json_encode' )->alias( static fn( mixed $data ): string => (string) json_encode( $data ) );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'sanitize_title' )->alias( static fn( string $s ): string => strtolower( $s ) );
		Functions\when( 'get_posts' )->justReturn( array() );
		$this->registry = CommandRegistry::create_default( new SettingsRepository() );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function render( string $source, bool $editor = false ): RenderResult {
		$settings = new SettingsRepository();
		$renderer = new Renderer( new Parser( $settings, $this->registry ), $this->registry, $settings );

		return $renderer->render( $source, new RenderContext( 0, false, $editor, $editor ? 1 : 0 ) );
	}

	private function html( string $source, bool $editor = false ): string {
		return $this->render( $source, $editor )->html;
	}

	/**
	 * @return list<string>
	 */
	private function codes( RenderResult $result ): array {
		return array_map( static fn( Diagnostic $d ): string => $d->code, $result->diagnostics );
	}

	private function command( string $code ): CommandInterface {
		$command = $this->registry->get( $code );
		$this->assertNotNull( $command );

		return $command;
	}

	private function visitor(): RenderContext {
		return new RenderContext( 0, false, false, 0 );
	}

	// Task 2: active style reaches command output.

	public function test_colour_wraps_inline_command_output(): void {
		$html = $this->html( '$FG,RED$$TX,"x"$ $LK,"Site",URL="https://example.test"$' );
		$this->assertMatchesRegularExpression( '/<span class="[^"]*dolpress-colour-red[^"]*"><span class="dolpress-tx">x<\/span><\/span>/', $html );
		$this->assertMatchesRegularExpression( '/dolpress-colour-red[^"]*"><a class="dolpress-lk"/', $html );
		$this->assertStringContainsString( '</span> <span', $html, 'Whitespace between inline commands is kept.' );
	}

	public function test_plain_command_output_is_not_wrapped(): void {
		$this->assertStringNotContainsString( 'dolpress-run--cmd', $this->html( '$TX,"x"$' ) );
	}

	public function test_block_output_gets_block_wrapper_not_span(): void {
		$html = $this->html( '$FG,RED$$TR,"T"$body$/TR$' );
		$this->assertMatchesRegularExpression( '/<div class="dolpress-block [^"]*dolpress-colour-red[^"]*"><details/', $html );
		$this->assertDoesNotMatchRegularExpression( '/<span[^>]*><details/', $html );
	}

	public function test_underline_toggle_reaches_buttons(): void {
		$html = $this->html( '$UL,1$$BT,"Top",ACTION="top"$' );
		$this->assertMatchesRegularExpression( '/dolpress-ul[^"]*"><button/', $html );
	}

	// Task 1: colours and defaults.

	public function test_fg_without_colour_reverts_to_fd_default(): void {
		$html = $this->html( '$FD,BLUE$a$FG,RED$b$FG$c' );
		$this->assertMatchesRegularExpression( '/dolpress-colour-blue">a</', $html );
		$this->assertMatchesRegularExpression( '/dolpress-colour-red">b</', $html );
		$this->assertMatchesRegularExpression( '/dolpress-colour-blue">c</', $html );
	}

	public function test_bg_without_colour_reverts_to_bd_default(): void {
		$html = $this->html( '$BD,YELLOW$a$BG,RED$b$BG$c' );
		$this->assertMatchesRegularExpression( '/dolpress-bg-yellow">c</', $html );
	}

	public function test_fg_without_default_clears_colour(): void {
		$html = $this->html( '$FG,RED$a$FG$b' );
		$this->assertStringContainsString( '<span class="dolpress-run">b</span>', $html );
	}

	public function test_native_numeric_colours(): void {
		$this->assertStringContainsString( 'dolpress-colour-red', $this->html( '$FG,4$x' ) );
		$this->assertStringContainsString( 'dolpress-colour-purple', $this->html( '$FG,COLOR=5$x' ) );
	}

	public function test_colour_labels(): void {
		$this->assertSame( 'Default foreground colour', $this->command( 'FD' )->definition()['label'] );
		$this->assertSame( 'Default background colour', $this->command( 'BD' )->definition()['label'] );
		$this->assertSame( 'Background colour', $this->command( 'BG' )->definition()['label'] );
	}

	public function test_toggles_take_native_one_and_zero(): void {
		$html = $this->html( '$UL,1$a$UL,0$b$UL,0$c$IV,1$d' );
		$this->assertStringContainsString( 'dolpress-ul">a<', $html );
		$this->assertStringContainsString( '<span class="dolpress-run">b</span>', $html );
		$this->assertStringContainsString( '<span class="dolpress-run">c</span>', $html );
		$this->assertStringContainsString( 'dolpress-iv">d<', $html );
	}

	public function test_toggle_without_value_flips(): void {
		$html = $this->html( '$HL$a$HL$b' );
		$this->assertStringContainsString( 'dolpress-hl">a<', $html );
		$this->assertStringContainsString( '<span class="dolpress-run">b</span>', $html );
	}

	// Task 1: indent and margins apply to whole lines.

	public function test_indent_applies_to_every_line(): void {
		$html = $this->html( '$ID,2$Line one$CR$Line two$CR$$ID,-2$Back' );
		$this->assertStringContainsString( '<p class="dolpress-line" style="padding-inline-start:2ch"><span class="dolpress-run">Line one</span></p>', $html );
		$this->assertStringContainsString( '<p class="dolpress-line" style="padding-inline-start:2ch"><span class="dolpress-run">Line two</span></p>', $html );
		$this->assertStringContainsString( '<p><span class="dolpress-run">Back</span></p>', $html );
	}

	public function test_indent_on_new_source_line_splits_paragraph(): void {
		$html = $this->html( "Intro\n\$ID,2\$Indented\n\$ID,-2\$Back" );
		$this->assertStringContainsString( '<p><span class="dolpress-run">Intro ', $html );
		$this->assertStringContainsString( 'style="padding-inline-start:2ch"><span class="dolpress-run">Indented', $html );
		$this->assertStringContainsString( '<p><span class="dolpress-run">Back</span></p>', $html );
	}

	public function test_indent_mid_line_applies_from_next_line(): void {
		$html = $this->html( 'Start $ID,2$more$CR$next' );
		$this->assertStringContainsString( '<p><span class="dolpress-run">Start </span><span class="dolpress-run">more</span></p>', $html );
		$this->assertStringContainsString( 'style="padding-inline-start:2ch"><span class="dolpress-run">next', $html );
	}

	public function test_absolute_indent_with_lx(): void {
		$html = $this->html( '$ID,4$$ID+LX,1$x' );
		$this->assertStringContainsString( 'padding-inline-start:1ch', $html );
	}

	public function test_left_and_right_margins(): void {
		$this->assertStringContainsString( 'padding-inline-start:6ch', $this->html( '$LM,4$$ID,2$x' ) );
		$this->assertStringContainsString( 'max-width:61ch', $this->html( '$RM,60$x' ) );
		$this->assertStringContainsString( 'padding-inline-end:4ch', $this->html( '$RM+WR,4$x' ) );
		$this->assertStringNotContainsString( 'max-width', $this->html( '$RM,60$$RM$x' ) );
	}

	public function test_indent_applies_to_blocks(): void {
		$html = $this->html( '$ID,2$$HR$' );
		$this->assertStringContainsString( '<div class="dolpress-block" style="padding-inline-start:2ch"><hr class="dolpress-hr" /></div>', $html );
	}

	public function test_indent_scoped_tree_body_is_not_double_indented(): void {
		$html = $this->html( '$ID,2$$TR,"Branch"$$ID,2$Hi$ID,-2$' );
		$this->assertStringContainsString( 'dolpress-tr__body dolpress-tr__body--id', $html );
		$this->assertStringContainsString( '<p class="dolpress-line" style="padding-inline-start:2ch"><span class="dolpress-run">Hi</span></p>', $html );
		$this->assertStringNotContainsString( 'padding-inline-start:4ch', $html );
	}

	// Task 1: CM, PL, CU, PT, CL, HD/FO, MK.

	public function test_cursor_movement_becomes_breaks_and_space(): void {
		$html = $this->html( 'A$CM,4,2$B' );
		$this->assertSame( 2, substr_count( $html, '<br class="dolpress-cm-br" />' ) );
		$this->assertStringContainsString( '<span class="dolpress-cm" style="margin-inline-start:4ch"></span>', $html );
	}

	public function test_cursor_movement_minus_flags_and_upward_moves(): void {
		$no_rows = $this->command( 'CM' )->render( array( 'LE' => 3, 'RE' => 5 ), array( '-RE' ), $this->visitor() );
		$this->assertStringNotContainsString( '<br', $no_rows );
		$this->assertStringContainsString( 'margin-inline-start:3ch', $no_rows );
		$this->assertSame( '', $this->command( 'CM' )->render( array( 'LE' => 3, 'RE' => -2 ), array( '-LE' ), $this->visitor() ) );
	}

	public function test_page_length_is_noted_once_in_editor_only(): void {
		$editor = $this->render( '$PL,40$a$PL,50$b', true );
		$this->assertSame( 1, count( array_keys( $this->codes( $editor ), 'I_NO_WEB_EFFECT', true ) ) );
		$this->assertNotContains( 'I_NO_WEB_EFFECT', $this->codes( $this->render( '$PL,40$a' ) ) );
		$this->assertStringContainsString( 'a', $editor->html );
	}

	public function test_cursor_marker_renders_nothing_and_is_noted(): void {
		$result = $this->render( 'a$CU$b', true );
		$this->assertContains( 'I_NO_WEB_EFFECT', $this->codes( $result ) );
		$this->assertStringNotContainsString( 'CU', $result->html );
	}

	public function test_prompt_styles_following_text_until_fg(): void {
		$html = $this->html( '$PT$typed$FG$after' );
		$this->assertStringContainsString( 'dolpress-pt dolpress-fg dolpress-colour-green">typed<', $html );
		$this->assertStringContainsString( '<span class="dolpress-run">after</span>', $html );
	}

	public function test_clear_resets_style(): void {
		$this->assertStringContainsString( '<span class="dolpress-run">x</span>', $this->html( '$FG,RED$$UL,1$$ID,2$$CL$x' ) );
	}

	public function test_clear_keeps_held_and_clear_h_drops_them(): void {
		$this->assertStringContainsString( 'dolpress-colour-red">x<', $this->html( '$FG+H,RED$$UL,1$$CL$x' ) );
		$this->assertStringNotContainsString( 'dolpress-ul', $this->html( '$FG+H,RED$$UL,1$$CL$x' ) );
		$this->assertStringContainsString( '<span class="dolpress-run">x</span>', $this->html( '$FG+H,RED$$CL+H$x' ) );
	}

	public function test_header_and_footer_bands_are_hoisted_with_content(): void {
		$html = $this->html( 'Body$FO,1,"Bottom"$$HD,2,"Top"$' );
		$this->assertStringContainsString( '<div class="dolpress-document"><header class="dolpress-hd" style="min-height:2lh">Top</header>', $html );
		$this->assertStringContainsString( '<footer class="dolpress-fo" style="min-height:1lh">Bottom</footer></div>', $html );
		$this->assertStringNotContainsString( '<header', $this->html( '$HD,0$Body' ) );
	}

	public function test_marker_has_text_and_stable_id(): void {
		$html = $this->html( '$MK,"Colours"$ $MK,"Colours"$ $MK,"See",A="later"$' );
		$this->assertStringContainsString( '<span id="dolpress-an-colours" class="dolpress-mk">Colours</span>', $html );
		$this->assertStringContainsString( 'id="dolpress-an-colours-2"', $html );
		$this->assertStringContainsString( '<span id="dolpress-an-later" class="dolpress-mk">See</span>', $html );
	}

	// Task 4: links.

	public function test_mn_link_resolves_forward_marker(): void {
		$result = $this->render( '$LK,"Go",A="MN:Colours"$ then $MK,"Colours"$' );
		$this->assertStringContainsString( '<a class="dolpress-lk" href="#dolpress-an-colours">Go</a>', $result->html );
		$this->assertNotContains( 'W_MISSING_TARGET', $this->codes( $result ) );
	}

	public function test_mn_link_without_target_is_text_with_diagnostic(): void {
		$result = $this->render( '$LK,"Go",A="MN:Nowhere"$' );
		$this->assertStringNotContainsString( '<a ', $result->html );
		$this->assertStringContainsString( 'dolpress-lk--plain', $result->html );
		$this->assertContains( 'W_MISSING_TARGET', $this->codes( $result ) );
	}

	public function test_an_link_to_anchor(): void {
		$html = $this->html( '$AN,A="intro"$$LK,"Intro",A="AN:intro"$' );
		$this->assertStringContainsString( 'href="#dolpress-an-intro"', $html );
	}

	public function test_bare_aux_prefers_in_page_anchor(): void {
		Functions\expect( 'get_page_by_path' )->never();
		$html = $this->html( '$LK,"Intro",A="intro"$ $AN,A="intro"$' );
		$this->assertStringContainsString( 'href="#dolpress-an-intro"', $html );
	}

	public function test_bare_aux_without_anchor_falls_back_to_slug(): void {
		Functions\expect( 'get_page_by_path' )->once()->with( 'intro' )->andReturn( null );
		$html = $this->html( '$LK,"Intro",A="intro"$' );
		$this->assertStringNotContainsString( '<a ', $html );
	}

	public function test_tag_only_link_uses_text_as_target(): void {
		$html = $this->html( '$LK,"intro"$ $AN,A="intro"$' );
		$this->assertStringContainsString( 'href="#dolpress-an-intro"', $html );
	}

	public function test_resolve_link_filter_result_is_url_escaped(): void {
		Functions\when( 'apply_filters' )->alias(
			static fn( string $hook, mixed $value ): mixed => 'dolpress/resolve_link' === $hook ? 'https://example.test/?a=1&amp;b=2' : $value
		);
		$html = $this->command( 'LK' )->render( array( 'TEXT' => 'x', 'A' => 'FI:thing' ), array(), $this->visitor() );
		// The esc_url stub rewrites &amp; to &#038;; esc_attr alone would not.
		$this->assertStringContainsString( '#038;b=2', $html );
	}

	// Task 3: flags.

	public function test_minus_flags_are_valid_and_unknown_ones_warn(): void {
		$lk  = $this->command( 'LK' );
		$ok  = $lk->validate( array( '_0' => 'x' ), array( '-UL' ), $this->visitor() );
		$bad = $lk->validate( array( '_0' => 'x' ), array( '-ZZ' ), $this->visitor() );
		$this->assertSame( array(), $ok['diagnostics'] );
		$this->assertSame( 'W_BAD_FLAG', $bad['diagnostics'][0]['code'] );
		$this->assertStringContainsString( '-ZZ', $bad['diagnostics'][0]['message'] );
	}

	public function test_link_minus_ul_and_minus_l(): void {
		$lk   = $this->command( 'LK' );
		$args = array(
			'TEXT' => 'x',
			'URL'  => 'https://example.test/',
		);
		$this->assertStringContainsString( '<a class="dolpress-lk dolpress-lk--no-ul"', $lk->render( $args, array( '-UL' ), $this->visitor() ) );
		$this->assertStringContainsString( '<a class="dolpress-lk"', $lk->render( $args, array(), $this->visitor() ) );
		$this->assertStringNotContainsString( '<a ', $lk->render( $args, array( '-L' ), $this->visitor() ) );
	}

	public function test_link_html_arg_is_a_url_fallback(): void {
		$html = $this->command( 'LK' )->render( array( 'TEXT' => 'x', 'HTML' => 'https://example.test/h' ), array(), $this->visitor() );
		$this->assertStringContainsString( 'href="https://example.test/h"', $html );
	}

	public function test_button_minus_b_is_borderless(): void {
		$bt = $this->command( 'BT' );
		$this->assertStringContainsString( 'dolpress-bt--borderless', $bt->render( array( 'TEXT' => 'Top', 'ACTION' => 'top' ), array( '-B' ), $this->visitor() ) );
		$this->assertStringNotContainsString( 'borderless', $bt->render( array( 'TEXT' => 'Top', 'ACTION' => 'top' ), array( 'X', 'T' ), $this->visitor() ) );
	}

	public function test_tree_flags(): void {
		$tr   = $this->command( 'TR' );
		$args = array(
			'TITLE'     => 'T',
			'_children' => 'b',
		);
		$this->assertStringContainsString( '<details class="dolpress-tr"><summary class="dolpress-tr__title">', $tr->render( $args, array(), $this->visitor() ) );
		$this->assertStringContainsString( '<details class="dolpress-tr" open>', $tr->render( $args, array( '-C' ), $this->visitor() ) );
		$this->assertStringContainsString( '<details class="dolpress-tr">', $tr->render( $args + array( 'OPEN' => true ), array( 'C' ), $this->visitor() ) );
		$this->assertStringContainsString( 'dolpress-tr__title--no-ul', $tr->render( $args, array( '-UL' ), $this->visitor() ) );
		$static = $tr->render( $args, array( '-CA' ), $this->visitor() );
		$this->assertStringContainsString( 'dolpress-tr--static', $static );
		$this->assertStringNotContainsString( '<details', $static );
		$this->assertStringContainsString( 'dolpress-tr--static', $tr->render( $args, array( '-TR' ), $this->visitor() ) );
	}

	public function test_text_flags(): void {
		$tx = $this->command( 'TX' );
		$this->assertStringContainsString( 'class="dolpress-tx dolpress-ul dolpress-iv"', $tx->render( array( 'TEXT' => 'x' ), array( 'UL', 'IV' ), $this->visitor() ) );
		$this->assertStringContainsString( '<p class="dolpress-tx dolpress-tx--right"', $tx->render( array( 'TEXT' => 'x' ), array( 'RX' ), $this->visitor() ) );
		$this->assertStringContainsString( 'style="position:relative;left:2px;top:-1px"', $tx->render( array( 'TEXT' => 'x', 'SX' => 2, 'SY' => -1 ), array(), $this->visitor() ) );
		$this->assertStringContainsString( '<p class="dolpress-tx dolpress-tx--right">x</p>', $this->html( '$TX+RX,"x"$' ) );
	}

	// Task 5: IB, IS, ER.

	public function test_insert_binary_shows_tag_with_bin_number(): void {
		$this->assertStringContainsString( '<span class="dolpress-ib">&lt;3&gt;</span>', $this->html( '$IB,"<1>",BI=3$' ) );
		$this->assertStringContainsString( '<span class="dolpress-is">size</span>', $this->html( '$IS,"size",BI=3$' ) );
		$this->assertStringNotContainsString( 'dolpress-ib', $this->html( '$IB,BI=3$' ) );
	}

	public function test_error_marker_only_in_editor(): void {
		$this->assertStringNotContainsString( 'dolpress-er', $this->html( '$ER,"Broken"$' ) );
		$editor = $this->render( '$ER,"Broken"$', true );
		$this->assertStringContainsString( '<span class="dolpress-er" role="note">Broken</span>', $editor->html );
		$this->assertContains( 'W_ERROR_MARKER', $this->codes( $editor ) );
	}

	// Task 6: cacheable.

	public function test_non_cacheable_command_marks_result(): void {
		$this->assertTrue( $this->render( '$TX,"x"$' )->cacheable );

		$this->registry->add(
			new class() extends AbstractCommand {
				public function code(): string {
					return 'ZQ';
				}

				public function definition(): array {
					return array(
						'code'      => 'ZQ',
						'label'     => 'Volatile',
						'cacheable' => false,
						'schema'    => array(
							'flags'      => array(),
							'positional' => array(),
							'named'      => array(),
						),
					);
				}

				public function render( array $arguments, array $flags, RenderContext $context ): string {
					return 'now';
				}
			}
		);

		$this->assertFalse( $this->render( 'a $ZQ$' )->cacheable );
		$this->assertFalse( $this->render( '$TR,"T"$$ZQ$$/TR$' )->cacheable, 'Nested bodies count too.' );
	}

	public function test_registry_has_native_codes(): void {
		foreach ( array( 'IB', 'IS', 'ER', 'MK', 'CM', 'HD', 'FO' ) as $code ) {
			$this->assertTrue( $this->registry->has( $code ), $code );
		}
		$this->assertTrue( ActionRegistry::sanitise_name( 'top' ) === 'top' );
	}
}
