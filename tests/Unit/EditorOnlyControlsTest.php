<?php
/**
 * Field saving and plugin macros only render as live controls for editors.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Nought\DolPress\Commands\ActionRegistry;
use Nought\DolPress\Commands\CommandRegistry;
use Nought\DolPress\Commands\DataCommand;
use Nought\DolPress\Commands\MacroCommand;
use Nought\DolPress\Commands\MenuValCommand;
use Nought\DolPress\Parser\Parser;
use Nought\DolPress\Rendering\RenderContext;
use Nought\DolPress\Rendering\Renderer;
use Nought\DolPress\Support\SettingsRepository;
use Nought\DolPress\Support\SettingsSanitizer;
use PHPUnit\Framework\TestCase;

final class EditorOnlyControlsTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubEscapeFunctions();
		Functions\stubTranslationFunctions();
		Functions\when( 'get_option' )->justReturn(
			array_merge(
				SettingsSanitizer::defaults(),
				array(
					'allowed_macros'    => array( 'mymacro' ),
					'allowed_meta_keys' => array( 'subtitle' ),
					'cache_enabled'     => false,
				)
			)
		);
		Functions\when( 'get_post_meta' )->justReturn( 'Hello' );
		Functions\when( 'wp_kses' )->returnArg( 1 );
		Functions\when( 'wp_json_encode' )->alias( static fn( mixed $data ): string => (string) json_encode( $data ) );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		ActionRegistry::register( 'mymacro', static function (): void {} );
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

	public function test_plugin_macro_is_text_for_visitors(): void {
		$command = new MacroCommand( new ActionRegistry( new SettingsRepository() ) );
		$html    = $command->render( array( 'TEXT' => 'Run', 'ACTION' => 'mymacro' ), array(), $this->visitor() );
		$this->assertStringNotContainsString( '<button', $html );
		$this->assertStringContainsString( 'dolpress-ma--blocked', $html );
	}

	public function test_plugin_macro_is_a_button_for_editors(): void {
		$command = new MacroCommand( new ActionRegistry( new SettingsRepository() ) );
		$html    = $command->render( array( 'TEXT' => 'Run', 'ACTION' => 'mymacro' ), array(), $this->editor() );
		$this->assertStringContainsString( 'data-dolpress-action="mymacro"', $html );
	}

	public function test_builtin_macro_still_works_for_visitors(): void {
		$command = new MacroCommand( new ActionRegistry( new SettingsRepository() ) );
		$html    = $command->render( array( 'TEXT' => 'Top', 'ACTION' => 'top' ), array(), $this->visitor() );
		$this->assertStringContainsString( 'data-dolpress-action="top"', $html );
	}

	public function test_menu_plugin_action_is_text_for_visitors(): void {
		$command = new MenuValCommand( new ActionRegistry( new SettingsRepository() ) );
		$html    = $command->render( array( 'TEXT' => 'Run', 'ACTION' => 'mymacro' ), array(), $this->visitor() );
		$this->assertStringNotContainsString( '<button', $html );
	}

	public function test_fields_are_read_only_for_visitors(): void {
		$command = new DataCommand( new SettingsRepository() );
		$this->assertStringContainsString( ' disabled', $command->render( array( 'KEY' => 'subtitle' ), array(), $this->visitor() ) );
		$this->assertStringNotContainsString( ' disabled', $command->render( array( 'KEY' => 'subtitle' ), array(), $this->editor() ) );
	}

	public function test_form_and_save_button_only_for_editors(): void {
		$settings = new SettingsRepository();
		$renderer = new Renderer( new Parser( $settings ), CommandRegistry::create_default( $settings ), $settings );

		$visitor = $renderer->render( '$DA,KEY="subtitle"$', $this->visitor() )->html;
		$editor  = $renderer->render( '$DA,KEY="subtitle"$', $this->editor() )->html;

		$this->assertStringNotContainsString( '<form', $visitor );
		$this->assertStringContainsString( 'value="Hello"', $visitor );
		$this->assertStringContainsString( '<form', $editor );
	}

	public function test_fields_join_the_save_form_by_id_without_nesting(): void {
		$settings = new SettingsRepository();
		$renderer = new Renderer( new Parser( $settings ), CommandRegistry::create_default( $settings ), $settings );
		$html     = $renderer->render( '$DA,KEY="subtitle"$', $this->editor() )->html;

		$this->assertStringContainsString( 'form="dolpress-form-5"', $html );
		$this->assertStringContainsString( '<form id="dolpress-form-5"', $html );
		// The field comes before the (button-only) form, not inside it.
		$this->assertLessThan( strpos( $html, '<form id="dolpress-form-5"' ), strpos( $html, 'form="dolpress-form-5"' ) );
	}
}
