<?php
/**
 * Native flags and web behaviour of the widget, macro, sprite and song commands.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Nought\DolPress\Commands\ActionRegistry;
use Nought\DolPress\Commands\CheckBoxCommand;
use Nought\DolPress\Commands\DataCommand;
use Nought\DolPress\Commands\HexCommand;
use Nought\DolPress\Commands\ListCommand;
use Nought\DolPress\Commands\MacroCommand;
use Nought\DolPress\Commands\MenuValCommand;
use Nought\DolPress\Commands\SongCommand;
use Nought\DolPress\Commands\SpriteCommand;
use Nought\DolPress\Rendering\Frontend;
use Nought\DolPress\Rendering\RenderContext;
use Nought\DolPress\Sprites\Decoder;
use Nought\DolPress\Support\BinStore;
use Nought\DolPress\Support\SettingsRepository;
use Nought\DolPress\Support\SettingsSanitizer;
use PHPUnit\Framework\TestCase;

final class WidgetFlagsTest extends TestCase {
	/** @var array<string, mixed> */
	private array $meta = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubEscapeFunctions();
		Functions\stubTranslationFunctions();
		Functions\when( 'sanitize_text_field' )->returnArg( 1 );
		Functions\when( 'get_option' )->justReturn(
			array_merge(
				SettingsSanitizer::defaults(),
				array(
					'allowed_macros'    => array( 'mymacro', 'clock' ),
					'allowed_meta_keys' => array( 'subtitle', 'year', 'agree', 'size', 'blob' ),
				)
			)
		);
		$this->meta = array(
			'subtitle' => 'Hello',
			'year'     => '1999',
			'agree'    => '',
			'size'     => 'M',
		);
		Functions\when( 'get_post_meta' )->alias( fn( int $id, string $key ): mixed => $this->meta[ $key ] ?? '' );
		ActionRegistry::register( 'mymacro', static function (): void {} );
		ActionRegistry::register_tag( 'clock', static fn( int $post_id ): string => 'Tagged ' . $post_id );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function visitor(): RenderContext {
		return new RenderContext( 5, false, false, 0 );
	}

	private function editor(): RenderContext {
		return new RenderContext( 5, false, true, 1 );
	}

	private function actions(): ActionRegistry {
		return new ActionRegistry( new SettingsRepository() );
	}

	public function test_data_field_label_suffix_and_length_come_from_format(): void {
		$html = ( new DataCommand( new SettingsRepository() ) )->render(
			array(
				'KEY' => 'subtitle',
				'A'   => 'Subtitle:%s chars',
				'LEN' => 10,
			),
			array(),
			$this->editor()
		);
		$this->assertStringContainsString( '<span class="dolpress-da__label">Subtitle:</span>', $html );
		$this->assertStringContainsString( '<span class="dolpress-da__suffix">chars</span>', $html );
		$this->assertStringContainsString( 'maxlength="10" size="10"', $html );
		$this->assertStringContainsString( 'type="text"', $html );
		$this->assertStringContainsString( 'form="dolpress-form-5"', $html );
	}

	public function test_data_field_text_overrides_label_and_integer_format_is_numeric(): void {
		$command = new DataCommand( new SettingsRepository() );
		$html    = $command->render(
			array(
				'KEY'  => 'year',
				'A'    => 'Y:%4d',
				'TEXT' => 'Year',
			),
			array(),
			$this->editor()
		);
		$this->assertStringContainsString( 'dolpress-da__label">Year<', $html );
		$this->assertStringContainsString( 'type="number"', $html );

		// A non-numeric stored value stays a text field so it is not lost.
		$html = $command->render(
			array(
				'KEY' => 'subtitle',
				'A'   => '%d',
			),
			array(),
			$this->editor()
		);
		$this->assertStringContainsString( 'type="text"', $html );
		$this->assertStringContainsString( 'screen-reader-text">subtitle<', $html );
	}

	public function test_data_field_format_parser(): void {
		$this->assertSame(
			array(
				'label'      => 'Cost:',
				'conversion' => 'f',
				'suffix'     => 'GBP',
			),
			DataCommand::parse_format( 'Cost:%12.2f GBP' )
		);
		$this->assertSame( 's', DataCommand::parse_format( 'plain' )['conversion'] );
	}

	public function test_visitor_fields_are_disabled_and_not_tied_to_a_form(): void {
		$html = ( new DataCommand( new SettingsRepository() ) )->render( array( 'KEY' => 'subtitle' ), array(), $this->visitor() );
		$this->assertStringContainsString( ' disabled', $html );
		$this->assertStringNotContainsString( 'form=', $html );
	}

	public function test_checkbox_c_flag_checks_until_saved_and_minus_t_hides_label(): void {
		$command = new CheckBoxCommand( new SettingsRepository() );
		$args    = array(
			'TEXT' => 'Agree',
			'KEY'  => 'agree',
		);
		$this->assertStringContainsString( ' checked', $command->render( $args, array( 'C' ), $this->editor() ) );
		$this->assertStringNotContainsString( ' checked', $command->render( $args, array(), $this->editor() ) );

		$this->meta['agree'] = '0';
		$this->assertStringNotContainsString( ' checked', $command->render( $args, array( 'C' ), $this->editor() ) );

		$this->assertStringContainsString( '<span class="screen-reader-text">Agree</span>', $command->render( $args, array( '-T' ), $this->editor() ) );
	}

	public function test_list_visible_label(): void {
		$command = new ListCommand( new SettingsRepository() );
		$args    = array(
			'TEXT' => 'Size',
			'KEY'  => 'size',
			'D'    => 'S,M,L',
		);
		$html    = $command->render( $args, array(), $this->editor() );
		$this->assertStringContainsString( 'dolpress-ls__label">Size<', $html );
		$this->assertStringContainsString( '<option value="M" selected>', $html );
		$this->assertStringContainsString( 'screen-reader-text">Size<', $command->render( $args, array( '-T' ), $this->editor() ) );
	}

	public function test_menu_validate_reports_bad_action(): void {
		$command = new MenuValCommand( $this->actions() );
		$result  = $command->validate(
			array(
				'_0'     => 'Run',
				'ACTION' => 'nope',
			),
			array(),
			$this->editor()
		);
		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'E_BAD_ACTION', $result['diagnostics'][0]['code'] );
		$this->assertTrue(
			$command->validate(
				array(
					'_0'     => 'Top',
					'ACTION' => 'top',
				),
				array(),
				$this->editor()
			)['ok']
		);
	}

	public function test_menu_value_le_is_sent_only_to_plugin_macros(): void {
		$command = new MenuValCommand( $this->actions() );
		$plugin  = $command->render(
			array(
				'TEXT'   => 'Large',
				'ACTION' => 'mymacro',
				'LE'     => '3',
			),
			array(),
			$this->editor()
		);
		$this->assertStringContainsString( 'data-dolpress-le="3"', $plugin );

		$builtin = $command->render(
			array(
				'TEXT'   => 'Top',
				'ACTION' => 'top',
				'LE'     => '3',
			),
			array( '-UL', 'X', 'PU' ),
			$this->visitor()
		);
		$this->assertStringNotContainsString( 'data-dolpress-le', $builtin );
		$this->assertStringContainsString( 'dolpress-mu--plain', $builtin );
		$this->assertStringContainsString( 'data-dolpress-close="1"', $builtin );
		$this->assertStringContainsString( 'data-dolpress-confirm="1"', $builtin );
	}

	public function test_editor_only_actions_are_text_outside_the_editor(): void {
		$macro = new MacroCommand( $this->actions() );
		$menu  = new MenuValCommand( $this->actions() );
		foreach ( array( 'toggle-source', 'preview' ) as $action ) {
			$args = array(
				'TEXT'   => 'Go',
				'ACTION' => $action,
			);
			$front = new RenderContext( 5, true, false, 1 );
			$this->assertStringNotContainsString( '<button', $macro->render( $args, array(), $front ) );
			$this->assertStringNotContainsString( '<button', $menu->render( $args, array(), $front ) );
			$this->assertStringContainsString( 'data-dolpress-action="' . $action . '"', $macro->render( $args, array(), $this->editor() ) );
		}
	}

	public function test_macro_close_only_on_explicit_flag_and_click_hooks(): void {
		$command = new MacroCommand( $this->actions() );
		$args    = array(
			'TEXT'   => 'Top',
			'ACTION' => 'top',
			'RC'     => 'mymacro',
			'TC'     => 'nope',
		);
		$html    = $command->render( $args, array(), $this->editor() );
		$this->assertStringNotContainsString( 'data-dolpress-close', $html );
		$this->assertStringContainsString( 'data-dolpress-rc="mymacro"', $html );
		$this->assertStringNotContainsString( 'data-dolpress-tc', $html );
		$this->assertStringContainsString( '>Top</button>', $html );
		$this->assertStringContainsString( 'data-dolpress-close="1"', $command->render( $args, array( 'Q' ), $this->editor() ) );
		$this->assertStringNotContainsString( 'data-dolpress-rc', $command->render( $args, array(), $this->visitor() ) );
	}

	public function test_macro_tag_callback_supplies_the_label(): void {
		$html = ( new MacroCommand( $this->actions() ) )->render(
			array(
				'TEXT'   => 'Fallback',
				'ACTION' => 'top',
				'TC'     => 'clock',
			),
			array( 'TC' ),
			$this->visitor()
		);
		$this->assertStringContainsString( '>Tagged 5</button>', $html );
	}

	public function test_hex_dump_has_ascii_column_and_cap(): void {
		$dump = HexCommand::dump( "Hi\x00" );
		$this->assertStringStartsWith( '0000: 48 69 00', $dump );
		$this->assertStringEndsWith( '  Hi.', $dump );

		$long = HexCommand::dump( str_repeat( 'A', HexCommand::MAX_BYTES + 5 ) );
		$this->assertStringContainsString( '5 more bytes not shown', $long );
		$this->assertSame( HexCommand::MAX_BYTES / 16 + 1, substr_count( $long, "\n" ) + 1 );
	}

	public function test_hex_renders_meta_blob(): void {
		$this->meta['blob'] = 'ABC';
		$html               = ( new HexCommand( new SettingsRepository(), new BinStore() ) )->render( array( 'KEY' => 'blob' ), array(), $this->visitor() );
		$this->assertStringContainsString( '41 42 43', $html );
		$this->assertStringContainsString( 'ABC</pre>', $html );
	}

	public function test_sprite_caption_order_and_flags(): void {
		$this->meta[ BinStore::META_KEY ] = array(
			array(
				'num'  => 1,
				'tag'  => 'Pic',
				'data' => Decoder::encode_line( 0, 0, 4, 4, 4, 1 ),
			),
		);
		$command                          = new SpriteCommand( new BinStore(), new Decoder() );

		$default = $command->render( array( 'BI' => 1 ), array(), $this->visitor() );
		$this->assertLessThan( strpos( $default, '<svg' ), strpos( $default, '<figcaption>' ) );

		$fst = $command->render( array( 'BI' => 1 ), array( 'FST' ), $this->visitor() );
		$this->assertStringContainsString( 'dolpress-sp-figure--fst', $fst );
		$this->assertGreaterThan( strpos( $fst, '<svg' ), strpos( $fst, '<figcaption>' ) );

		$this->assertStringNotContainsString( '<figcaption', $command->render( array( 'BI' => 1 ), array( '-T' ), $this->visitor() ) );
	}

	public function test_song_label_and_note_cleaning(): void {
		$command = new SongCommand();
		$html    = $command->render(
			array(
				'NOTES' => 'Scale',
				'A'     => '4qC(D.Ets M3/4 <x>',
			),
			array(),
			$this->visitor()
		);
		$this->assertStringContainsString( '>Scale</button>', $html );
		$this->assertStringContainsString( 'data-dolpress-song="4qC(D.Ets M3/4"', $html );

		$this->assertStringContainsString( '>Play song</button>', $command->render( array( 'NOTES' => '4qCDE' ), array(), $this->visitor() ) );
		$this->assertStringContainsString(
			'>Play song</button>',
			$command->render(
				array(
					'NOTES' => 'Scale',
					'A'     => 'C',
				),
				array( '-T' ),
				$this->visitor()
			)
		);
	}

	public function test_frontend_strings_are_translatable(): void {
		$strings = Frontend::strings();
		foreach ( array( 'saved', 'saveFailed', 'done', 'actionFailed', 'confirm', 'playing', 'noNotes' ) as $key ) {
			$this->assertNotSame( '', $strings[ $key ] ?? '' );
		}
	}
}
