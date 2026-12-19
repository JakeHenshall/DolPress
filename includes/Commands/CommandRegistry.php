<?php
/**
 * Command registry and registration hook.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Commands;

require_once __DIR__ . '/PresentationCommands.php';
require_once __DIR__ . '/WordPressCommands.php';
require_once __DIR__ . '/LayoutCommands.php';
require_once __DIR__ . '/WidgetCommands.php';
require_once __DIR__ . '/MacroCommand.php';
require_once __DIR__ . '/SpriteCommands.php';

use Nought\DolPress\Contracts\CommandInterface;
use Nought\DolPress\Contracts\CommandRegistryInterface;
use Nought\DolPress\Parser\Codes;
use Nought\DolPress\Sprites\Decoder;
use Nought\DolPress\Support\BinStore;
use Nought\DolPress\Support\SettingsRepository;

final class CommandRegistry implements CommandRegistryInterface {
	/**
	 * @var array<string, CommandInterface>
	 */
	private array $commands = array();

	public static function create_default( SettingsRepository $settings ): self {
		$registry = new self();
		$actions  = new ActionRegistry( $settings );
		$bins     = new BinStore();
		$decoder  = new Decoder();

		$int_arg = static fn( string $name, int $min, int $max, int $default ): array => array(
			'name'    => $name,
			'type'    => 'int',
			'min'     => $min,
			'max'     => $max,
			'default' => $default,
		);

		$registry->add( new TextCommand() );
		$registry->add( new BreakCommand() );
		$registry->add( new ColourCommand( 'FG' ) );
		$registry->add( new ColourCommand( 'BG' ) );
		$registry->add( new ColourCommand( 'FD' ) );
		$registry->add( new ColourCommand( 'BD' ) );
		$registry->add( new ToggleCommand( 'UL', 'Underline', 'dolpress-ul' ) );
		$registry->add( new ToggleCommand( 'IV', 'Invert', 'dolpress-iv' ) );
		$registry->add( new ToggleCommand( 'HL', 'Highlight', 'dolpress-hl' ) );
		$registry->add( new ToggleCommand( 'WW', 'Word wrap', 'dolpress-ww' ) );
		$registry->add( new ToggleCommand( 'BK', 'Blink', 'dolpress-bk' ) );
		$registry->add( new LinkCommand() );
		$registry->add( new ButtonCommand( $actions ) );
		$registry->add( new TreeCommand() );
		$registry->add( new ImageCommand() );
		$registry->add( new RuleCommand() );
		$registry->add( new SiteCommand() );
		$registry->add( new LogoCommand() );
		$registry->add( new CurrentPostCommand() );
		$registry->add( new AuthorCommand() );
		$registry->add( new TaxonomyCommand() );
		$registry->add( new MenuCommand() );
		$registry->add( new BreadcrumbCommand() );
		$registry->add( new SelectedPostCommand() );
		$registry->add( new LoopCommand( $settings ) );
		$registry->add( new CommentsCommand() );
		$registry->add( new MetaCommand( $settings ) );
		$hold = array( 'H' );
		$registry->add( new LayoutCommand( 'SR', 'Soft break', 'Soft wrap break (natively inserted by word wrap).', array(), array(), array(), array( '$SR$' ), '<wbr class="dolpress-sr" />' ) );
		$registry->add( new LayoutCommand( 'TB', 'Tab', 'Tab stop.', array(), array(), array(), array( '$TB$' ), '<span class="dolpress-tb">    </span>' ) );
		$registry->add( new LayoutCommand( 'PB', 'Page break', 'Page break (applies when printing).', array(), array(), array(), array( '$PB$' ), '<hr class="dolpress-pb" />' ) );
		$registry->add( new LayoutCommand( 'PL', 'Page length', 'Page length in lines. No effect on the web (pages are not a fixed number of lines); accepted so native documents render, and noted once in the editor. +WR (window-relative) and +H are accepted.', array( 'WR', 'H' ), array( $int_arg( 'N', 1, 200, 60 ) ), array( $int_arg( 'N', 1, 200, 60 ) ), array( '$PL,60$' ) ) );
		$registry->add( new LayoutCommand( 'LM', 'Left margin', 'Absolute left margin, in characters, for following lines (indent from $ID$ adds to it). +H holds it through $CL$.', $hold, array( $int_arg( 'N', 0, 200, 0 ) ), array( $int_arg( 'N', 0, 200, 0 ) ), array( '$LM,4$' ) ) );
		$registry->add( new LayoutCommand( 'RM', 'Right margin', 'Right margin for following lines: the column text wraps at, counted from the left edge (from the right edge with +WR). 0 or no value removes it. +H holds it through $CL$.', array( 'WR', 'H' ), array( $int_arg( 'N', 0, 255, 0 ) ), array( $int_arg( 'N', 0, 255, 0 ) ), array( '$RM,60$', '$RM+WR,4$' ) ) );
		$registry->add( new BandCommand( 'HD' ) );
		$registry->add( new BandCommand( 'FO' ) );
		$registry->add( new IndentCommand() );
		$registry->add( new LayoutCommand( 'SX', 'Shift X', 'Shift following text up to 7 pixels right (negative: left). +H holds it through $CL$.', $hold, array( $int_arg( 'N', -7, 7, 0 ) ), array( $int_arg( 'N', -7, 7, 0 ) ), array( '$SX,2$' ) ) );
		$registry->add( new LayoutCommand( 'SY', 'Shift Y', 'Shift following text up to 7 pixels down (negative: up). +H holds it through $CL$.', $hold, array( $int_arg( 'N', -7, 7, 0 ) ), array( $int_arg( 'N', -7, 7, 0 ) ), array( '$SY,2$' ) ) );
		$registry->add( new CursorMoveCommand() );
		$registry->add( new AnchorCommand() );
		$registry->add( new MarkerCommand() );
		$registry->add( new LayoutCommand( 'CU', 'Cursor', 'Saved editor cursor position. No effect on the web: it only places the TempleOS editor cursor when the document is opened. Accepted so native documents render, and noted once in the editor.', array(), array(), array(), array( '$CU$' ) ) );
		$registry->add( new LayoutCommand( 'PT', 'Prompt', 'Start of a user prompt: following text shows in the prompt colour (green) until the next $FG$, $FD$ or $CL$.', $hold, array(), array(), array( '$PT$' ) ) );
		$registry->add( new LayoutCommand( 'CL', 'Clear', 'Clears attributes set by earlier commands (colours, toggles, indent, margins, shifts, prompt) except those set with +H. $CL+H$ clears held ones too. Earlier output stays on the page: a published page is not a terminal screen.', $hold, array(), array(), array( '$CL$', '$CL+H$' ) ) );
		$registry->add( new BinRefCommand( 'IB' ) );
		$registry->add( new BinRefCommand( 'IS' ) );
		$registry->add( new ErrorCommand() );
		$registry->add( new DataCommand( $settings ) );
		$registry->add( new CheckBoxCommand( $settings ) );
		$registry->add( new ListCommand( $settings ) );
		$registry->add( new MenuValCommand( $actions ) );
		$registry->add( new HexCommand( $settings, $bins ) );
		$registry->add( new MacroCommand( $actions ) );
		$registry->add( new SpriteCommand( $bins, $decoder ) );
		$registry->add( new SongCommand() );
		$registry->add( new HtmlCodeCommand( $settings ) );

		return $registry;
	}

	public function register(): void {
		do_action( 'dolpress/register_commands', $this );
	}

	public function add( CommandInterface $command ): void {
		$this->commands[ strtoupper( $command->code() ) ] = $command;
	}

	public function get( string $code ): ?CommandInterface {
		return $this->commands[ strtoupper( $code ) ] ?? null;
	}

	public function has( string $code ): bool {
		return isset( $this->commands[ strtoupper( $code ) ] );
	}

	/**
	 * @return list<string>
	 */
	public function codes(): array {
		$codes = array_keys( $this->commands );
		sort( $codes );

		return $codes;
	}

	/**
	 * @return list<string>
	 */
	public function paired(): array {
		$paired = array();
		foreach ( $this->commands as $command ) {
			$def = $command->definition();
			if ( ! empty( $def['paired'] ) ) {
				$paired[] = strtoupper( $command->code() );
			}
		}

		return array() === $paired ? Codes::PAIRED : $paired;
	}

	public function schemas(): array {
		$out = array();
		foreach ( $this->commands as $command ) {
			$out[] = $command->definition();
		}

		return $out;
	}
}
