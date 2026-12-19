<?php
/**
 * Renderer output.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Rendering;

use Nought\DolPress\Parser\Diagnostic;

final class RenderResult {
	/**
	 * @param list<Diagnostic> $diagnostics
	 * @param array<string, mixed> $dependencies
	 * @param bool                 $cacheable False when a command whose
	 *                                        definition sets 'cacheable' => false
	 *                                        rendered; callers must not store
	 *                                        this HTML in the render cache.
	 */
	public function __construct(
		public readonly string $html,
		public readonly array $diagnostics,
		public readonly array $dependencies = array(),
		public readonly bool $cacheable = true
	) {}
}
