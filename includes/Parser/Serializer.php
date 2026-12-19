<?php
/**
 * Rebuilds DolPress source from a parsed document.
 *
 * Every node keeps the exact source it came from (a command's raw text, a text
 * node's value), so serialize( parse( $src )->document ) === $src for any input
 * that parses without errors: escapes, "+5", flag case and spacing all survive.
 * Malformed commands come back as their original raw text. Source the parser
 * dropped with an error (an unmatched $/TR$, anything past a size, token or
 * command limit) is not in the document and so is not emitted.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Parser;

final class Serializer {
	public function serialize( DocumentNode $document ): string {
		$out    = '';
		$cursor = $document->offset;
		$this->nodes( $document->children, $out, $cursor );

		return $out;
	}

	/**
	 * Walks nodes in source order. A node is emitted only if it starts at or
	 * after the end of what was already emitted: a paired $TR$..$/TR$ node's raw
	 * text spans its whole body, so its children are skipped, while a native
	 * $TR$ holds only the widget and its $ID$ scope children follow it.
	 *
	 * @param list<Node> $nodes
	 */
	private function nodes( array $nodes, string &$out, int &$cursor ): void {
		foreach ( $nodes as $node ) {
			if ( $node->offset >= $cursor ) {
				$out   .= $this->text( $node );
				$cursor = $node->offset + $node->length;
			}

			if ( $node instanceof CommandNode && array() !== $node->children ) {
				$this->nodes( $node->children, $out, $cursor );
			}
		}
	}

	private function text( Node $node ): string {
		if ( $node instanceof CommandNode ) {
			return $node->raw;
		}

		if ( $node instanceof TextNode ) {
			// "$$" is kept as a text node holding "$" over two source bytes.
			return ( '$' === $node->value && 2 === $node->length ) ? '$$' : $node->value;
		}

		return '';
	}
}
