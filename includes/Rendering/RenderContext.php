<?php
/**
 * Render-time context and resource visibility.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Rendering;

final class RenderContext {
	public int $query_count = 0;
	public int $media_count = 0;
	public int $loop_count  = 0;
	public int $depth       = 0;

	/**
	 * Per-document budgets; the renderer overwrites these from settings.
	 */
	public int $query_limit = 10;
	public int $media_limit = 40;

	/**
	 * @var array<string, list<int|string>>
	 */
	public array $dependencies = array();

	/**
	 * @param array<int, bool> $seen_posts
	 */
	public function __construct(
		public readonly int $post_id,
		public readonly bool $is_preview,
		public readonly bool $is_editor,
		public readonly int $user_id,
		public array $seen_posts = array()
	) {
		if ( $post_id > 0 ) {
			$this->seen_posts[ $post_id ] = true;
		}
	}

	/** @var array<string, int> */
	public array $anchor_ids = array();

	private ?bool $can_edit = null;

	private ?self $parent = null;

	/** False when a visitor may see something else, also in a nested document. */
	private bool $cacheable = true;

	/** Comment forms in the outermost document so far. */
	private int $form_count = 0;

	/** @var array<string, string> Markup WordPress made, by its placeholder. */
	private array $trusted = array();

	/**
	 * Whether the viewer may use editor-only controls (field saving, plugin
	 * macros). Only anonymous renders are cached, and an anonymous viewer can
	 * never edit, so output that depends on this never leaks between users.
	 */
	public function can_edit(): bool {
		if ( null === $this->can_edit ) {
			$this->can_edit = $this->is_editor
				|| ( $this->user_id > 0 && $this->post_id > 0 && function_exists( 'current_user_can' ) && current_user_can( 'edit_post', $this->post_id ) );
		}

		return $this->can_edit;
	}

	/**
	 * Holds the place of markup that WordPress made and prints as it is, such as
	 * its comment form. Sanitizing is for what authors write: it would show the
	 * spam traps in that form and stop its captcha.
	 *
	 * @return string Text that nobody can guess, so authors cannot write it.
	 */
	public function trust( string $html ): string {
		$placeholder = 'dolpress' . bin2hex( random_bytes( 16 ) );

		$this->root()->trusted[ $placeholder ] = $html;

		return $placeholder;
	}

	/** Puts trusted markup in its place, once the rest was sanitized. */
	public function fill( string $html ): string {
		return strtr( $html, $this->trusted );
	}

	/** For what the next visitor may see differently. */
	public function forbid_cache(): void {
		$this->cacheable = false;
		$this->parent?->forbid_cache();
	}

	public function is_cacheable(): bool {
		return $this->cacheable;
	}

	/** Counts from 0 in one document, with the documents listed in it. */
	public function next_form(): int {
		return $this->root()->form_count++;
	}

	private function root(): self {
		return $this->parent?->root() ?? $this;
	}

	public static function for_post( int $post_id, bool $is_preview = false, bool $is_editor = false ): self {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

		return new self( $post_id, $is_preview, $is_editor, $user_id );
	}

	/**
	 * Either answer makes the output depend on that post: it can be published,
	 * hidden or renamed later.
	 */
	public function can_view_post( int $id ): bool {
		$this->note_dependency( 'post', $id );
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		$status = get_post_status( $post );
		// The render is cached for every visitor, so a password this one entered
		// must not open other posts. A document's own page needs it already.
		if ( '' !== (string) $post->post_password && ( $id !== $this->post_id || post_password_required( $post ) ) ) {
			return $this->is_preview && current_user_can( 'edit_post', $id );
		}

		if ( 'publish' === $status ) {
			return true;
		}

		return $this->is_preview && current_user_can( 'edit_post', $id );
	}

	public function can_view_attachment( int $id ): bool {
		$this->note_dependency( 'attachment', $id );
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type ) {
			return false;
		}

		$parent = (int) $post->post_parent;
		if ( $parent > 0 ) {
			return $this->can_view_post( $parent );
		}

		return current_user_can( 'read_post', $id ) || 'publish' === get_post_status( $post );
	}

	/**
	 * Spends one unit of the document's database-query budget.
	 */
	public function consume_query(): bool {
		if ( $this->query_count >= $this->query_limit ) {
			return false;
		}
		++$this->query_count;

		return true;
	}

	/**
	 * Spends one unit of the document's media budget.
	 */
	public function consume_media(): bool {
		if ( $this->media_count >= $this->media_limit ) {
			return false;
		}
		++$this->media_count;

		return true;
	}

	public function note_dependency( string $type, int|string $id ): void {
		$this->dependencies[ $type ] ??= array();
		$this->dependencies[ $type ][] = $id;
		$this->parent?->note_dependency( $type, $id );
	}

	public function child( int $post_id ): ?self {
		if ( isset( $this->seen_posts[ $post_id ] ) || $this->depth >= 2 ) {
			return null;
		}

		$child                         = new self( $post_id, $this->is_preview, $this->is_editor, $this->user_id, $this->seen_posts );
		$child->parent                 = $this;
		$child->seen_posts[ $post_id ] = true;
		$child->depth                  = $this->depth + 1;
		$child->query_count            = $this->query_count;
		$child->media_count            = $this->media_count;
		$child->loop_count             = $this->loop_count;
		$child->query_limit            = $this->query_limit;
		$child->media_limit            = $this->media_limit;

		return $child;
	}

	/**
	 * @return array<string, int|string>
	 */
	public function cache_key_parts(): array {
		return array(
			'post'    => $this->post_id,
			'preview' => $this->is_preview ? 1 : 0,
			'editor'  => $this->is_editor ? 1 : 0,
			'user'    => $this->is_preview || $this->is_editor ? $this->user_id : 0,
			'locale'  => function_exists( 'determine_locale' ) ? determine_locale() : 'en_US',
		);
	}
}
