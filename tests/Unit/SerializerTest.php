<?php
/**
 * Serializer round-trip tests.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Tests\Unit;

use Nought\DolPress\Parser\CommandNode;
use Nought\DolPress\Parser\Node;
use Nought\DolPress\Parser\Parser;
use Nought\DolPress\Parser\Serializer;
use PHPUnit\Framework\TestCase;

final class SerializerTest extends TestCase {
	/**
	 * @dataProvider sources
	 */
	public function test_round_trip( string $source ): void {
		$result = ( new Parser() )->parse( $source );
		$again  = ( new Serializer() )->serialize( $result->document );

		if ( ! $result->has_errors() ) {
			$this->assertSame( $source, $again );
			return;
		}

		// With errors, malformed commands still come back as their raw text.
		$this->assertStringNotContainsString( '$??$', $again );
		foreach ( $this->malformed( $result->document->children ) as $raw ) {
			$this->assertStringContainsString( $raw, $again );
		}
	}

	public function test_malformed_and_recovered_input_keeps_raw_text(): void {
		foreach ( array( '$1$then $CR$', '$/1$x', '$CR hello$ after', '$TX,"oops$ more $CR$', '$TX*CX,"a"$ b' ) as $source ) {
			$result = ( new Parser() )->parse( $source );
			$this->assertTrue( $result->has_errors(), $source );
			$this->assertSame( $source, ( new Serializer() )->serialize( $result->document ), $source );
		}
	}

	public function test_nesting_limit_keeps_source(): void {
		foreach ( array( str_repeat( '$TR$', 10 ) . 'x' . str_repeat( '$/TR$', 10 ), str_repeat( '$TR,"B"$$ID,2$', 10 ) . 'x' . str_repeat( '$ID,-2$', 10 ) ) as $source ) {
			$result = ( new Parser() )->parse( $source );
			$this->assertSame( $source, ( new Serializer() )->serialize( $result->document ) );
		}
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function sources(): array {
		$out  = array();
		$path = dirname( __DIR__, 2 ) . '/grammar/fixtures.json';
		foreach ( json_decode( (string) file_get_contents( $path ), true ) as $fixture ) {
			$out[ 'fixture ' . $fixture['name'] ] = array( (string) $fixture['source'] );
		}

		$tricky = array(
			'$TX,"\q\$\"\\\\"$',
			'$ID,+5$$ID,-5$',
			'$tx+cx-ul , "a" ,  b = +1.50 ,TRUE, false $',
			"\$TR,\"t\"\$ \n\t\$ID,+2\$\nbody \$\$ \$TR\$\$ID,1\$in\$ID,-1\$\$ID,-2\$tail",
			'$TR$$TR,"a"$x$/tr$$/TR$',
			'$TR$ open widget then text',
			'$$$$$$',
			'$MU-UL,"x"$$DA-P+TRM,"y"$',
			"a\r\nb\rc\n\$CR\$",
			'日本語 $TX,"café 😀"$',
			'$WL, TYPE = "latest" , COUNT=05 $',
			'$TX,"a\nb"$',
			'$ZZ+Q,1,2,3$',
			'$TR$$ID,2$a$ID,-1$b$ID,-1$c',
		);
		foreach ( $tricky as $i => $source ) {
			$out[ 'tricky ' . $i ] = array( $source );
		}

		return $out;
	}

	/**
	 * @param list<Node> $nodes
	 * @return list<string>
	 */
	private function malformed( array $nodes ): array {
		$out = array();
		foreach ( $nodes as $node ) {
			if ( $node instanceof CommandNode ) {
				if ( $node->malformed ) {
					$out[] = $node->raw;
				}
				$out = array_merge( $out, $this->malformed( $node->children ) );
			}
		}

		return $out;
	}
}
