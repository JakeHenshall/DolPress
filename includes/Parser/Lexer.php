<?php
/**
 * Bounded lexer for DolPress source (grammar 0.2, see grammar/v0.2.ebnf).
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Parser;

use Nought\DolPress\Support\SettingsRepository;

final class Lexer {
	private const IDENT = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_';

	private string $source;
	private int $length;
	private int $index       = 0;
	private int $line        = 1;
	private int $column      = 1;
	private int $token_count = 0;
	private int $max_tokens;

	/**
	 * @var list<Diagnostic>
	 */
	private array $diagnostics = array();

	public function __construct( private readonly ?SettingsRepository $settings = null ) {
		$this->max_tokens = (int) ( $this->settings?->get( 'max_token_count', 20000 ) ?? 20000 );
	}

	/**
	 * @return array{tokens: list<Token>, diagnostics: list<Diagnostic>}
	 */
	public function tokenize( string $source ): array {
		$this->source      = $source;
		$this->length      = strlen( $source );
		$this->index       = 0;
		$this->line        = 1;
		$this->column      = 1;
		$this->token_count = 0;
		$this->diagnostics = array();

		$max_bytes = (int) ( $this->settings?->get( 'max_source_bytes', 102400 ) ?? 102400 );
		if ( $this->length > $max_bytes ) {
			$this->diagnostics[] = new Diagnostic(
				'error',
				'E_SOURCE_TOO_LARGE',
				sprintf( 'Source exceeds the maximum of %d bytes.', $max_bytes ),
				1,
				1,
				0,
				$this->length,
				'Reduce the document size or raise the limit in DolPress settings.'
			);
			$this->source        = substr( $source, 0, $max_bytes );
			$this->length        = strlen( $this->source );
		}

		$tokens = array();
		while ( $this->index < $this->length ) {
			if ( $this->token_count >= $this->max_tokens ) {
				$this->diagnostics[] = new Diagnostic(
					'error',
					'E_TOKEN_LIMIT',
					sprintf( 'Token limit of %d reached; remaining source was skipped.', $this->max_tokens ),
					$this->line,
					$this->column,
					$this->index,
					$this->length - $this->index
				);
				break;
			}

			$char = $this->source[ $this->index ];
			if ( '$' === $char ) {
				$tokens[] = $this->read_dollar_or_command();
				continue;
			}

			$tokens[] = $this->read_text();
		}

		$tokens[] = new Token( Token::EOF, '', $this->index, 0, $this->line, $this->column );

		return array(
			'tokens'      => $tokens,
			'diagnostics' => $this->diagnostics,
		);
	}

	private function read_text(): Token {
		$start        = $this->index;
		$start_line   = $this->line;
		$start_column = $this->column;
		$buffer       = $this->take( strcspn( $this->source, '$', $this->index ) );

		return $this->emit( Token::TEXT, $buffer, $start, $this->index - $start, $start_line, $start_column );
	}

	private function read_dollar_or_command(): Token {
		$start        = $this->index;
		$start_line   = $this->line;
		$start_column = $this->column;

		if ( $this->peek( 1 ) === '$' ) {
			$this->advance();
			$this->advance();
			return $this->emit( Token::LITERAL_DOLLAR, '$', $start, 2, $start_line, $start_column );
		}

		$this->advance();

		if ( $this->index < $this->length && '/' === $this->source[ $this->index ] ) {
			$this->advance();
			$code = $this->read_code();
			if ( 2 !== strlen( $code ) ) {
				$this->diagnostics[] = $this->error_at( 'E_CLOSE_CODE', 'Closing command is missing a two-character code.', $start, $start_line, $start_column );
				$this->consume_until_dollar();
				return $this->emit( Token::ERROR, substr( $this->source, $start, $this->index - $start ), $start, $this->index - $start, $start_line, $start_column );
			}
			$this->skip_spaces();
			if ( $this->index < $this->length && '$' === $this->source[ $this->index ] ) {
				$this->advance();
			} else {
				$this->diagnostics[] = $this->error_at( 'E_UNTERMINATED', 'Command is missing a closing dollar.', $start, $start_line, $start_column );
			}

			return $this->emit( Token::COMMAND_END, $code, $start, $this->index - $start, $start_line, $start_column );
		}

		$code = $this->read_code();
		if ( 2 !== strlen( $code ) ) {
			$this->diagnostics[] = $this->error_at(
				'E_BAD_CODE',
				'A command starts with two letters. To show a dollar sign, type $$.',
				$start,
				$start_line,
				$start_column,
				'Use a command such as $CR$ or $TX,"text"$.'
			);
			$this->consume_until_dollar();
			return $this->emit( Token::ERROR, substr( $this->source, $start, $this->index - $start ), $start, $this->index - $start, $start_line, $start_column );
		}

		return $this->read_command_body( $code, $start, $start_line, $start_column );
	}

	private function read_command_body( string $code, int $start, int $start_line, int $start_column ): Token {
		$flags     = array();
		$arguments = array();

		// Flags come before the first comma: "+NAME" sets a flag and "-NAME"
		// clears one (native DolDoc, e.g. $MU-UL,...$). A cleared flag is kept
		// with its leading "-", so in_array( 'UL', $flags ) stays false.
		while ( $this->index < $this->length && in_array( $this->source[ $this->index ], array( '+', '-' ), true ) ) {
			$sign = $this->source[ $this->index ];
			$this->advance();
			$flag = $this->read_ident();
			if ( '' === $flag ) {
				$this->diagnostics[] = $this->error_at( 'E_BAD_FLAG', 'Flag names must be alphanumeric.', $this->index, $this->line, $this->column );
				break;
			}
			$flags[] = ( '-' === $sign ? '-' : '' ) . strtoupper( $flag );
		}

		$this->skip_spaces();

		if ( $this->index < $this->length && ',' === $this->source[ $this->index ] ) {
			$this->advance();
			$this->skip_spaces();
			$arguments = $this->read_arguments( $start, $start_line, $start_column );
		}

		if ( $this->index < $this->length && '$' === $this->source[ $this->index ] ) {
			$this->advance();
		} else {
			$this->diagnostics[] = $this->error_at( 'E_UNTERMINATED', 'Command is missing a closing dollar.', $start, $start_line, $start_column );
			$this->consume_until_dollar();
		}

		$raw = substr( $this->source, $start, $this->index - $start );

		$encoded = function_exists( 'wp_json_encode' )
			? wp_json_encode(
				array(
					'code'      => strtoupper( $code ),
					'flags'     => $flags,
					'arguments' => $arguments,
					'raw'       => $raw,
				)
			)
			: json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
				array(
					'code'      => strtoupper( $code ),
					'flags'     => $flags,
					'arguments' => $arguments,
					'raw'       => $raw,
				),
				JSON_UNESCAPED_UNICODE
			);

		return $this->emit(
			Token::COMMAND_START,
			is_string( $encoded ) ? $encoded : $raw,
			$start,
			$this->index - $start,
			$start_line,
			$start_column
		);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function read_arguments( int $start, int $start_line, int $start_column ): array {
		$arguments = array();

		while ( $this->index < $this->length && '$' !== $this->source[ $this->index ] ) {
			$this->skip_spaces();
			if ( $this->index >= $this->length || '$' === $this->source[ $this->index ] ) {
				break;
			}

			if ( ',' === $this->source[ $this->index ] ) {
				$this->advance();
				continue;
			}

			$argument = $this->read_argument();
			if ( null !== $argument ) {
				$arguments[] = $argument;
			} else {
				$this->diagnostics[] = $this->error_at( 'E_BAD_ARGUMENT', 'Could not parse command argument.', $this->index, $this->line, $this->column );
				$this->skip_until_comma_or_end();
			}
		}

		return $arguments;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function read_argument(): ?array {
		$this->skip_spaces();
		if ( $this->index >= $this->length ) {
			return null;
		}

		$char = $this->source[ $this->index ];

		if ( '"' === $char ) {
			return array(
				'name'  => '',
				'value' => $this->read_string(),
				'kind'  => 'string',
			);
		}

		if ( $this->is_number_start() ) {
			return array(
				'name'  => '',
				'value' => $this->read_number(),
				'kind'  => 'number',
			);
		}

		$ident = $this->read_ident();
		if ( '' === $ident ) {
			return null;
		}

		$this->skip_spaces();
		if ( $this->index < $this->length && '=' === $this->source[ $this->index ] ) {
			$this->advance();
			$this->skip_spaces();
			$value = $this->read_value();
			return array(
				'name'  => strtoupper( $ident ),
				'value' => $value['value'],
				'kind'  => $value['kind'],
			);
		}

		$upper = strtoupper( $ident );
		if ( in_array( $upper, array( 'TRUE', 'FALSE' ), true ) ) {
			return array(
				'name'  => '',
				'value' => 'TRUE' === $upper,
				'kind'  => 'boolean',
			);
		}

		return array(
			'name'  => '',
			'value' => $ident,
			'kind'  => 'ident',
		);
	}

	/**
	 * @return array{value: mixed, kind: string}
	 */
	private function read_value(): array {
		if ( $this->index >= $this->length ) {
			return array(
				'value' => '',
				'kind'  => 'ident',
			);
		}

		$char = $this->source[ $this->index ];
		if ( '"' === $char ) {
			return array(
				'value' => $this->read_string(),
				'kind'  => 'string',
			);
		}

		if ( $this->is_number_start() ) {
			return array(
				'value' => $this->read_number(),
				'kind'  => 'number',
			);
		}

		$ident = $this->read_ident();
		$upper = strtoupper( $ident );
		if ( in_array( $upper, array( 'TRUE', 'FALSE' ), true ) ) {
			return array(
				'value' => 'TRUE' === $upper,
				'kind'  => 'boolean',
			);
		}

		return array(
			'value' => $ident,
			'kind'  => 'ident',
		);
	}

	private function read_string(): string {
		$this->advance();
		$buffer = '';
		// Where the first unescaped "$" was, so a missing closing quote recovers
		// there instead of swallowing the rest of the document.
		$first_dollar = null;

		while ( $this->index < $this->length ) {
			$char = $this->source[ $this->index ];
			if ( '"' === $char ) {
				$this->advance();
				return $buffer;
			}

			if ( '$' === $char && null === $first_dollar ) {
				$first_dollar = array( $this->index, $this->line, $this->column, strlen( $buffer ) );
			}

			if ( '\\' === $char ) {
				$next = $this->peek( 1 );
				$this->advance();
				$this->advance();
				$buffer .= match ( $next ) {
					'n' => "\n",
					't' => "\t",
					'"' => '"',
					'\\' => '\\',
					'$' => '$',
					default => $next,
				};
				continue;
			}

			// Copy up to the next character that needs handling. A "$" already
			// recorded above is ordinary text, so step over it first.
			$buffer .= $this->take( 1 + strcspn( $this->source, '"\\$', $this->index + 1 ) );
		}

		if ( null !== $first_dollar ) {
			[ $this->index, $this->line, $this->column ] = $first_dollar;
			$buffer                                      = substr( $buffer, 0, $first_dollar[3] );
		}

		$this->diagnostics[] = $this->error_at( 'E_UNTERMINATED_STRING', 'String is missing a closing quote.', $this->index, $this->line, $this->column );
		return $buffer;
	}

	private function is_number_start(): bool {
		if ( $this->index >= $this->length ) {
			return false;
		}

		$char = $this->source[ $this->index ];
		if ( $this->is_digit( $char ) ) {
			return true;
		}

		return ( '-' === $char || '+' === $char ) && $this->is_digit( $this->peek( 1 ) );
	}

	private function read_number(): int|float {
		$start = $this->index;
		if ( '-' === $this->source[ $this->index ] || '+' === $this->source[ $this->index ] ) {
			$this->advance();
		}

		while ( $this->index < $this->length && $this->is_digit( $this->source[ $this->index ] ) ) {
			$this->advance();
		}

		if ( $this->index < $this->length && '.' === $this->source[ $this->index ] && $this->is_digit( $this->peek( 1 ) ) ) {
			$this->advance();
			while ( $this->index < $this->length && $this->is_digit( $this->source[ $this->index ] ) ) {
				$this->advance();
			}
			return (float) substr( $this->source, $start, $this->index - $start );
		}

		return (int) substr( $this->source, $start, $this->index - $start );
	}

	private function read_code(): string {
		$buffer = '';
		for ( $i = 0; $i < 2; $i++ ) {
			if ( $this->index >= $this->length ) {
				break;
			}
			$char = $this->source[ $this->index ];
			if ( ! preg_match( '/[A-Za-z]/', $char ) ) {
				break;
			}
			$buffer .= $char;
			$this->advance();
		}

		return $buffer;
	}

	private function read_ident(): string {
		// Never spans a line break or a multi-byte character.
		$count         = strspn( $this->source, self::IDENT, $this->index );
		$ident         = substr( $this->source, $this->index, $count );
		$this->index  += $count;
		$this->column += $count;

		return $ident;
	}

	private function consume_until_dollar(): void {
		$this->take( strcspn( $this->source, '$', $this->index ) );
		if ( $this->index < $this->length && '$' === $this->source[ $this->index ] ) {
			$this->advance();
		}
	}

	private function skip_until_comma_or_end(): void {
		$this->take( strcspn( $this->source, ',$', $this->index ) );
	}

	private function skip_spaces(): void {
		$count         = strspn( $this->source, " \t", $this->index );
		$this->index  += $count;
		$this->column += $count;
	}

	private function peek( int $ahead ): string {
		$pos = $this->index + $ahead;
		return $pos < $this->length ? $this->source[ $pos ] : '';
	}

	/**
	 * Consumes $count bytes at once and returns them, moving the line and
	 * column exactly as that many advance() calls would.
	 */
	private function take( int $count ): string {
		if ( $count < 1 ) {
			return '';
		}

		$span         = substr( $this->source, $this->index, $count );
		$this->index += strlen( $span );

		// End of the last line break in the span, or 0 when it has none.
		$lines = substr_count( $span, "\n" );
		$tail  = $lines > 0 ? (int) strrpos( $span, "\n" ) + 1 : 0;
		if ( str_contains( $span, "\r" ) ) {
			// A CR only ends a line when no LF follows, which may be the byte
			// just after this span.
			$lone = preg_match_all( '/\r(?!\n)/', $span, $matches, PREG_OFFSET_CAPTURE );
			if ( $lone && str_ends_with( $span, "\r" ) && "\n" === $this->peek( 0 ) ) {
				array_pop( $matches[0] );
				--$lone;
			}
			if ( $lone ) {
				$lines += $lone;
				$tail   = max( $tail, $matches[0][ $lone - 1 ][1] + 1 );
			}
		}

		if ( $lines > 0 ) {
			$this->line  += $lines;
			$this->column = 1;
		}

		// Columns count UTF-16 units; see advance().
		$rest          = $tail > 0 ? substr( $span, $tail ) : $span;
		$this->column += strlen( $rest );
		if ( preg_match( '/[\x80-\xFF]/', $rest ) ) {
			$this->column += (int) preg_match_all( '/[\xF0-\xFF]/', $rest ) - (int) preg_match_all( '/[\x80-\xBF]/', $rest );
		}

		return $span;
	}

	private function advance(): void {
		if ( $this->index >= $this->length ) {
			return;
		}

		$char = $this->source[ $this->index ];
		// LF, CRLF and a lone CR each end one line.
		if ( "\n" === $char || ( "\r" === $char && "\n" !== $this->peek( 1 ) ) ) {
			++$this->line;
			$this->column = 1;
		} else {
			// Columns count UTF-16 units, as the editor does: continuation bytes
			// add nothing and a 4-byte sequence (a surrogate pair) adds two.
			$byte = ord( $char );
			if ( $byte < 0x80 || $byte >= 0xC0 ) {
				$this->column += $byte >= 0xF0 ? 2 : 1;
			}
		}
		++$this->index;
	}

	private function is_digit( string $char ): bool {
		return 1 === strlen( $char ) && $char >= '0' && $char <= '9';
	}

	private function emit( string $kind, string $value, int $offset, int $length, int $line, int $column ): Token {
		++$this->token_count;
		return new Token( $kind, $value, $offset, $length, $line, $column );
	}

	private function error_at( string $code, string $message, int $offset, int $line, int $column, ?string $help = null ): Diagnostic {
		return new Diagnostic( 'error', $code, $message, $line, $column, $offset, 1, $help );
	}
}
