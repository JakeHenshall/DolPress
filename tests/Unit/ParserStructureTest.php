<?php
/**
 * Parser tree structure: nesting limit and extension-paired codes.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Tests\Unit;

use Nought\DolPress\Contracts\CommandInterface;
use Nought\DolPress\Contracts\CommandRegistryInterface;
use Nought\DolPress\Parser\CommandNode;
use Nought\DolPress\Parser\Codes;
use Nought\DolPress\Parser\Node;
use Nought\DolPress\Parser\Parser;
use PHPUnit\Framework\TestCase;

final class ParserStructureTest extends TestCase {
	/**
	 * @return iterable<string, array{string, int}>
	 */
	public static function deep_sources(): iterable {
		yield 'paired' => array( str_repeat( '$TR$', 40 ) . 'x' . str_repeat( '$/TR$', 40 ), 32 );
		yield 'native' => array( str_repeat( '$TR,"B"$$ID,2$', 40 ) . 'x' . str_repeat( '$ID,-2$', 40 ), 32 );
		yield 'mixed' => array( str_repeat( '$TR$$TR,"B"$$ID,2$', 20 ) . 'x' . str_repeat( '$ID,-2$$/TR$', 20 ), 32 );
	}

	/**
	 * @dataProvider deep_sources
	 */
	public function test_nesting_depth_is_bounded( string $source, int $over ): void {
		$result = ( new Parser() )->parse( $source );
		$codes  = array_map( static fn( $item ) => $item->code, $result->diagnostics );

		$this->assertSame( 8, $this->depth( $result->document->children ) );
		$this->assertSame( array_fill( 0, $over, 'E_NESTING_LIMIT' ), $codes );
	}

	public function test_unclosed_tree_is_not_an_error(): void {
		$result = ( new Parser() )->parse( '$TR,"t"$body' );
		$this->assertSame( array(), $result->diagnostics );
	}

	public function test_unclosed_extension_paired_code_reports_e_unclosed(): void {
		$parser = new Parser( null, $this->registry( array( 'ZB' ) ) );
		$result = $parser->parse( '$ZB$inner' );
		$codes  = array_map( static fn( $item ) => $item->code, $result->diagnostics );
		$this->assertSame( array( 'E_UNCLOSED' ), $codes );

		$node = $result->document->children[0];
		$this->assertInstanceOf( CommandNode::class, $node );
		$this->assertTrue( $node->malformed );
		$this->assertCount( 1, $node->children );

		$closed = $parser->parse( '$ZB$inner$/ZB$' );
		$this->assertSame( array(), $closed->diagnostics );
	}

	/**
	 * @param list<Node> $nodes
	 */
	private function depth( array $nodes ): int {
		$max = 0;
		foreach ( $nodes as $node ) {
			if ( $node instanceof CommandNode && array() !== $node->children ) {
				$max = max( $max, 1 + $this->depth( $node->children ) );
			}
		}

		return $max;
	}

	/**
	 * @param list<string> $extra_paired
	 */
	private function registry( array $extra_paired ): CommandRegistryInterface {
		return new class( $extra_paired ) implements CommandRegistryInterface {
			/**
			 * @param list<string> $extra
			 */
			public function __construct( private readonly array $extra ) {}

			public function register(): void {}

			public function get( string $code ): ?CommandInterface {
				return null;
			}

			public function has( string $code ): bool {
				return in_array( strtoupper( $code ), $this->codes(), true );
			}

			public function codes(): array {
				return array_values( array_merge( Codes::CORE, $this->extra ) );
			}

			public function paired(): array {
				return array_values( array_merge( Codes::PAIRED, $this->extra ) );
			}

			public function schemas(): array {
				return array();
			}
		};
	}
}
