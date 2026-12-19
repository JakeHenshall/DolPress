<?php
/**
 * Parser fuzz: random input must not throw.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Tests\Unit;

use Nought\DolPress\Parser\Parser;
use Nought\DolPress\Parser\Serializer;
use PHPUnit\Framework\TestCase;

final class ParserFuzzTest extends TestCase {
	public function test_random_corpus_does_not_throw(): void {
		$parser = new Parser();
		$seeds  = array( '', '$', '$$', '$CR$', '$TX,"x"$', '$TR$a$/TR$', "\0\n\r$", '$ZZ$', '$1$', str_repeat( 'A', 5000 ) );

		for ( $i = 0; $i < 40; $i++ ) {
			$seeds[] = $this->noise( $i + 1 );
		}

		$serializer = new Serializer();
		foreach ( $seeds as $source ) {
			$result = $parser->parse( $source );
			$this->assertNotNull( $result->document );
			if ( ! $result->has_errors() ) {
				$this->assertSame( $source, $serializer->serialize( $result->document ) );
			}
		}
	}

	public function test_deep_nesting_is_bounded_and_reports_limit_once(): void {
		$result = ( new Parser() )->parse( str_repeat( '$TR$$ID,2$', 9000 ) );
		$limits = array_filter( $result->diagnostics, static fn( $d ) => 'E_COMMAND_LIMIT' === $d->code );
		$this->assertCount( 1, $limits );
	}

	private function noise( int $seed ): string {
		mt_srand( $seed );
		$chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ$+-,"=/\\\n\t 0123456789';
		$out   = '';
		$len   = 80 + ( $seed % 40 );
		for ( $i = 0; $i < $len; $i++ ) {
			$out .= $chars[ mt_rand( 0, strlen( $chars ) - 1 ) ];
		}

		return $out;
	}
}
