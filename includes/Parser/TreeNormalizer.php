<?php
/**
 * Attach indent-scoped tree bodies after a flat parse.
 *
 * Native DolDoc uses $TR$ then $ID,+n$ … $ID,-n$. DolPress also keeps $/TR$.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Parser;

final class TreeNormalizer {
	/**
	 * Blank text allowed between a $TR$ and its $ID$ (fixed, so it does not
	 * vary with PHP's trim() defaults; src/parser/index.ts uses the same set).
	 */
	public const BLANK = " \t\n\r\0\x0B";

	public function __construct( private readonly int $max_nest = 8 ) {}

	/**
	 * @param list<array<string, mixed>> $arguments
	 */
	public static function delta_from_arguments( array $arguments ): int {
		$index = 0;
		foreach ( $arguments as $argument ) {
			$name  = strtoupper( (string) ( $argument['name'] ?? '' ) );
			$value = $argument['value'] ?? null;
			$key   = '' !== $name ? $name : '_' . $index;
			if ( '' === $name ) {
				++$index;
			}
			if ( ! in_array( $key, array( 'DELTA', 'N', '_0' ), true ) || ! is_numeric( $value ) ) {
				continue;
			}

			return (int) $value;
		}

		return 0;
	}

	/**
	 * Attach native tree bodies, then bound the depth so no tree nests deeper
	 * than the limit. Mirrored by normalizeTrees() in src/parser/index.ts.
	 *
	 * @param list<Node>        $nodes
	 * @param list<Diagnostic>  $diagnostics
	 * @return list<Node>
	 */
	public function normalize( array $nodes, array &$diagnostics = array() ): array {
		return $this->limit_depth( $this->attach_trees( $nodes ), $diagnostics, 0 );
	}

	/**
	 * @param list<Node> $nodes
	 * @return list<Node>
	 */
	private function attach_trees( array $nodes ): array {
		$out   = array();
		$count = count( $nodes );
		$i     = 0;

		while ( $i < $count ) {
			$node = $nodes[ $i ];
			if ( $this->is_open_tree( $node ) ) {
				/** @var CommandNode $node */
				$scope = $this->indent_scope( $nodes, $i + 1 );
				$out[] = $scope['consumed'] > 0 ? $this->with_children( $node, $scope['body'] ) : $node;
				$i    += 1 + $scope['consumed'];
				continue;
			}

			$out[] = $this->attach_inside( $node );
			++$i;
		}

		return $out;
	}

	/**
	 * The $ID,+n$ … $ID,-n$ scope that follows an open tree (whitespace may come
	 * first). Nested open trees take their own scope, so their $ID$s are not
	 * counted here. Returns nothing when the next command is not $ID,+n$.
	 *
	 * @param list<Node> $nodes
	 * @return array{body: list<Node>, consumed: int}
	 */
	private function indent_scope( array $nodes, int $start ): array {
		$count = count( $nodes );
		$i     = $start;
		while ( $i < $count && $nodes[ $i ] instanceof TextNode && '' === trim( $nodes[ $i ]->value, self::BLANK ) ) {
			++$i;
		}

		$first = $nodes[ $i ] ?? null;
		if ( ! $first instanceof CommandNode || 'ID' !== $first->code || self::delta_from_arguments( $first->arguments ) <= 0 ) {
			return array(
				'body'     => array(),
				'consumed' => 0,
			);
		}

		$body   = array_slice( $nodes, $start, $i - $start );
		$indent = 0;
		while ( $i < $count ) {
			$node = $nodes[ $i ];
			if ( $this->is_open_tree( $node ) ) {
				/** @var CommandNode $node */
				$inner  = $this->indent_scope( $nodes, $i + 1 );
				$body[] = $inner['consumed'] > 0 ? $this->with_children( $node, $inner['body'] ) : $node;
				$i     += 1 + $inner['consumed'];
				continue;
			}

			++$i;
			if ( $node instanceof CommandNode && 'ID' === $node->code ) {
				$body[]  = $node;
				$indent += self::delta_from_arguments( $node->arguments );
				if ( $indent <= 0 ) {
					break;
				}
				continue;
			}

			$body[] = $this->attach_inside( $node );
		}

		return array(
			'body'     => $body,
			'consumed' => $i - $start,
		);
	}

	/**
	 * A tree at depth >= the limit reports E_NESTING_LIMIT once and keeps its
	 * body flat: its children follow it as siblings instead of nesting deeper.
	 *
	 * @param list<Node>       $nodes
	 * @param list<Diagnostic> $diagnostics
	 * @return list<Node>
	 */
	private function limit_depth( array $nodes, array &$diagnostics, int $depth ): array {
		$out = array();
		foreach ( $nodes as $node ) {
			if ( ! $node instanceof CommandNode || array() === $node->children ) {
				$out[] = $node;
				continue;
			}

			if ( $depth < $this->max_nest ) {
				$out[] = $this->with_children( $node, $this->limit_depth( $node->children, $diagnostics, $depth + 1 ) );
				continue;
			}

			$diagnostics[] = new Diagnostic(
				'error',
				'E_NESTING_LIMIT',
				sprintf( 'Nesting exceeds the maximum depth of %d.', $this->max_nest ),
				$node->line,
				$node->column,
				$node->offset,
				$node->length
			);
			$out[]         = $this->with_children( $node, array() );
			foreach ( $this->limit_depth( $node->children, $diagnostics, $depth ) as $flat ) {
				$out[] = $flat;
			}
		}

		return $out;
	}

	/**
	 * A $TR$ that did not pair with $/TR$: it may own a native $ID$ scope.
	 */
	private function is_open_tree( Node $node ): bool {
		return $node instanceof CommandNode && 'TR' === $node->code && array() === $node->children;
	}

	private function attach_inside( Node $node ): Node {
		if ( $node instanceof CommandNode && array() !== $node->children ) {
			return $this->with_children( $node, $this->attach_trees( $node->children ) );
		}

		return $node;
	}

	/**
	 * @param list<Node> $children
	 */
	private function with_children( CommandNode $node, array $children ): CommandNode {
		return new CommandNode(
			$node->code,
			$node->flags,
			$node->arguments,
			$children,
			$node->unknown,
			$node->malformed,
			$node->raw,
			$node->offset,
			$node->length,
			$node->line,
			$node->column
		);
	}
}
