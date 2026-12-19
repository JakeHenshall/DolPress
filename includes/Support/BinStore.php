<?php
/**
 * Numbered document binary blobs for sprites.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Support;

final class BinStore {
	public const META_KEY = '_dolpress_bins';

	public const MAX_NUM = 999;

	public const MAX_BYTES = 262144;

	/**
	 * Request-scoped bins layered over stored meta, keyed by post ID. Set only by
	 * with_pending() so an editor preview can render sprites the author has not
	 * saved yet without writing them to the live post.
	 *
	 * @var array<int, list<array{num: int, tag: string, data: string}>>
	 */
	private static array $pending = array();

	/**
	 * Runs $callback with $bins visible to every BinStore lookup for $post_id,
	 * overriding stored bins with the same number. Nothing is persisted.
	 *
	 * @template T
	 * @param list<array{num: int, tag: string, data: string}> $bins Clean bins (see from_transport()).
	 * @param callable(): T                                    $callback
	 * @return T
	 */
	public static function with_pending( int $post_id, array $bins, callable $callback ): mixed {
		if ( $post_id < 1 || array() === $bins ) {
			return $callback();
		}

		$previous                  = self::$pending[ $post_id ] ?? null;
		self::$pending[ $post_id ] = $bins;
		try {
			return $callback();
		} finally {
			if ( null === $previous ) {
				unset( self::$pending[ $post_id ] );
			} else {
				self::$pending[ $post_id ] = $previous;
			}
		}
	}

	/**
	 * Normalises bins received over REST or a form post ({num, tag, data} with
	 * base64 data) into clean storage rows. Invalid rows are dropped; later
	 * duplicates of a number win.
	 *
	 * @param mixed $raw
	 * @return list<array{num: int, tag: string, data: string}>
	 */
	public static function from_transport( mixed $raw, int $max = 40 ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();
		foreach ( array_slice( $raw, 0, max( 0, $max ) ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$num = (int) ( $item['num'] ?? 0 );
			if ( $num < 1 || $num > self::MAX_NUM ) {
				continue;
			}
			$data = (string) ( $item['data'] ?? '' );
			$bin  = base64_decode( $data, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary sprite transport.
			$data = is_string( $bin ) && '' !== $bin ? $bin : $data;
			if ( '' === $data || strlen( $data ) > self::MAX_BYTES ) {
				continue;
			}
			$out[ $num ] = array(
				'num'  => $num,
				'tag'  => self::clean_tag( (string) ( $item['tag'] ?? '' ) ),
				'data' => $data,
			);
		}

		return array_values( $out );
	}

	/**
	 * @return list<array{num: int, tag: string, data: string}>
	 */
	public function all( int $post_id ): array {
		$stored = $this->stored( $post_id );
		if ( ! isset( self::$pending[ $post_id ] ) ) {
			return $stored;
		}

		$merged = array();
		foreach ( array_merge( $stored, self::$pending[ $post_id ] ) as $item ) {
			$merged[ $item['num'] ] = $item;
		}

		return array_values( $merged );
	}

	/**
	 * Bins persisted in post meta, ignoring any request-scoped pending bins.
	 *
	 * @return list<array{num: int, tag: string, data: string}>
	 */
	public function stored( int $post_id ): array {
		if ( $post_id < 1 || ! function_exists( 'get_post_meta' ) ) {
			return array();
		}

		$raw = get_post_meta( $post_id, self::META_KEY, true );
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();
		foreach ( $raw as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$num = (int) ( $item['num'] ?? 0 );
			if ( $num < 1 ) {
				continue;
			}
			$data = (string) ( $item['data'] ?? '' );
			if ( '' === $data ) {
				continue;
			}
			$out[] = array(
				'num'  => $num,
				'tag'  => self::clean_tag( (string) ( $item['tag'] ?? '' ) ),
				'data' => $data,
			);
		}

		return $out;
	}

	/**
	 * @return list<int>
	 */
	public function numbers( int $post_id ): array {
		return array_map( static fn( array $item ): int => $item['num'], $this->stored( $post_id ) );
	}

	/**
	 * @return array{num: int, tag: string, data: string}|null
	 */
	public function get( int $post_id, int $num ): ?array {
		foreach ( $this->all( $post_id ) as $item ) {
			if ( $item['num'] === $num ) {
				return $item;
			}
		}

		return null;
	}

	/**
	 * @return array{num: int, tag: string, data: string}|null
	 */
	public function get_by_tag( int $post_id, string $tag ): ?array {
		$tag = self::clean_tag( $tag );
		if ( '' === $tag ) {
			return null;
		}

		foreach ( $this->all( $post_id ) as $item ) {
			if ( $item['tag'] === $tag ) {
				return $item;
			}
		}

		return null;
	}

	/**
	 * Adds or replaces bins by number, keeping every other stored bin.
	 *
	 * @param array<mixed> $bins
	 */
	public function merge( int $post_id, array $bins ): bool {
		if ( array() === $bins ) {
			return true;
		}

		return $this->put( $post_id, array_merge( $this->stored( $post_id ), $bins ), true );
	}

	/**
	 * Replaces the stored bins. With $last_wins, a later row replaces an
	 * earlier row with the same number (merge semantics); otherwise the first
	 * row for a number is kept.
	 *
	 * @param array<mixed> $bins
	 */
	public function put( int $post_id, array $bins, bool $last_wins = false ): bool {
		if ( $post_id < 1 || ! function_exists( 'update_post_meta' ) ) {
			return false;
		}

		$clean = array();
		$seen  = array();
		foreach ( $bins as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$num = (int) ( $item['num'] ?? 0 );
			if ( $num < 1 || $num > self::MAX_NUM || ( ! $last_wins && isset( $seen[ $num ] ) ) ) {
				continue;
			}
			$data = (string) ( $item['data'] ?? '' );
			if ( strlen( $data ) > self::MAX_BYTES ) {
				$data = substr( $data, 0, self::MAX_BYTES );
			}
			if ( '' === $data ) {
				continue;
			}
			$seen[ $num ]  = true;
			$clean[ $num ] = array(
				'num'  => $num,
				'tag'  => self::clean_tag( (string) ( $item['tag'] ?? '' ) ),
				'data' => $data,
			);
		}

		// update_post_meta() unslashes its value; slash first so backslashes in
		// sprite data survive the round trip.
		update_post_meta( $post_id, self::META_KEY, wp_slash( array_values( $clean ) ) );

		return true;
	}

	private static function clean_tag( string $tag ): string {
		return sanitize_text_field( $tag );
	}
}
