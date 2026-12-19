<?php
/**
 * Clickable macros mapped to allowlisted actions.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Commands;

use Nought\DolPress\Rendering\Html;
use Nought\DolPress\Rendering\RenderContext;

final class MacroCommand extends AbstractCommand {
	public function __construct( private readonly ActionRegistry $actions ) {}

	public function code(): string {
		return 'MA';
	}

	public function definition(): array {
		return array(
			'code'      => 'MA',
			'label'     => 'Macro',
			'help'      => 'Clickable action. Only allowlisted WordPress actions run; HolyC is never executed. toggle-source and preview only work in the editor and show as text elsewhere. Flags: +X/+Q close the enclosing dialog, popover or tree after the action (natively they leave the menu; -X is accepted and does nothing because a page is not a modal menu). -UL drops the default underline. +PU opens a url in a new window or asks before other actions. LC= and RC= name allowlisted plugin macros run on left click and right click (editors only). TC= names an allowlisted tag callback (ActionRegistry::register_tag) whose string becomes the label at render time. +LIS/+RIS send text to InStr, which runs HolyC, so they are accepted and ignored. +T is the default tag.',
			'group'     => 'macro',
			'cacheable' => true,
			'public'    => true,
			'preview'   => true,
			'examples'  => array( '$MA,"Back to top",ACTION="top"$', '$MA,"Section",ACTION="jump",AN="intro"$' ),
			'schema'    => array(
				'flags'      => array( 'X', 'UL', 'T', 'PU', 'Q', 'LC', 'RC', 'TC', 'LIS', 'RIS', '-X', '-UL', '-T' ),
				'positional' => array(
					array(
						'name'     => 'TEXT',
						'type'     => 'string',
						'required' => true,
					),
				),
				'named'      => array(
					array(
						'name'    => 'ACTION',
						'type'    => 'string',
						'default' => 'top',
					),
					array(
						'name' => 'LM',
						'type' => 'string',
					),
					array(
						'name' => 'RM',
						'type' => 'string',
					),
					array(
						'name' => 'URL',
						'type' => 'url',
					),
					array(
						'name' => 'AN',
						'type' => 'string',
					),
					array(
						'name' => 'LC',
						'type' => 'string',
					),
					array(
						'name' => 'RC',
						'type' => 'string',
					),
					array(
						'name' => 'TC',
						'type' => 'string',
					),
				),
			),
		);
	}

	public function validate( array $arguments, array $flags, RenderContext $context ): array {
		$result = parent::validate( $arguments, $flags, $context );

		return $this->actions->check_action( $result, (string) ( $result['arguments']['ACTION'] ?? $result['arguments']['LM'] ?? 'top' ) );
	}

	public function render( array $arguments, array $flags, RenderContext $context ): string {
		$action = ActionRegistry::sanitise_name( (string) ( $arguments['ACTION'] ?? $arguments['LM'] ?? 'top' ) );
		$text   = (string) ( $arguments['TEXT'] ?? '' );
		$tag    = ActionRegistry::sanitise_name( (string) ( $arguments['TC'] ?? '' ) );
		if ( '' !== $tag ) {
			$text = $this->actions->tag( $tag, $context->post_id ) ?? $text;
		}

		if ( '' === $action || ! $this->actions->is_live( $action, $context ) ) {
			return $this->el( 'span', Html::text( $text ), array( 'class' => 'dolpress-ma dolpress-ma--blocked' ) );
		}

		$attrs = ActionRegistry::button_attrs( $action, 'dolpress-ma', $arguments, $flags );
		// Click hooks post to the editor-only macro endpoint.
		foreach ( array( 'LC', 'RC' ) as $hook ) {
			$name = ActionRegistry::sanitise_name( (string) ( $arguments[ $hook ] ?? '' ) );
			if ( '' !== $name && $context->can_edit() && $this->actions->is_allowed( $name ) && ! $this->actions->is_builtin( $name ) ) {
				$attrs[ 'data-dolpress-' . strtolower( $hook ) ] = $name;
			}
		}

		return $this->el( 'button', Html::text( '' === $text ? 'Macro' : $text ), $attrs );
	}
}
