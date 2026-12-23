<?php
/**
 * Settings screen under Settings > DolPress.
 *
 * @package DolPress
 */

declare(strict_types=1);

namespace Nought\DolPress\Admin;

use Nought\DolPress\Support\PostTypePolicy;
use Nought\DolPress\Support\SettingsRepository;
use Nought\DolPress\Support\SettingsSanitizer;

final class SettingsPage {
	public function __construct( private readonly SettingsRepository $settings ) {}

	public function register(): void {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
	}

	public function register_menu(): void {
		add_options_page(
			__( 'DolPress', 'dolpress' ),
			__( 'DolPress', 'dolpress' ),
			'manage_options',
			'dolpress',
			array( $this, 'render_page' )
		);
	}

	public function register_settings(): void {
		register_setting(
			'dolpress',
			SettingsRepository::OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this->settings, 'sanitise_from_request' ),
				'default'           => SettingsSanitizer::defaults(),
				'show_in_rest'      => false,
			)
		);

		$this->add_section( 'editor', __( 'Editor', 'dolpress' ), __( 'New posts of the selected types open in DolPress. Posts that already hold blocks, HTML or shortcodes keep their own editor and are shown unchanged; use “Edit in DolPress” in the post list to convert one.', 'dolpress' ) );
		$this->add_field( 'editor', 'enabled_post_types', __( 'Enabled post types', 'dolpress' ), 'render_post_types', '', '' );
		$this->add_field( 'editor', 'default_mode', __( 'Default editor mode', 'dolpress' ), 'render_select', __( 'Each author’s last used mode takes priority.', 'dolpress' ) );
		$this->add_field( 'editor', 'strict_diagnostics', __( 'Strict publishing diagnostics', 'dolpress' ), 'render_checkbox', __( 'Warn authors before publishing documents with structural errors.', 'dolpress' ) );

		$this->add_section( 'output', __( 'Public pages', 'dolpress' ), '' );
		$this->add_field( 'output', 'public_invalid_command', __( 'Invalid commands', 'dolpress' ), 'render_select', __( 'What visitors see where a command has a mistake. Authors always see it highlighted in the preview.', 'dolpress' ) );
		$this->add_field( 'output', 'html_code_enabled', __( 'Allow $HC$ HTML', 'dolpress' ), 'render_checkbox', __( 'Show HTML from $HC$, limited to the tags WordPress allows in posts. Off by default.', 'dolpress' ) );
		$this->add_field( 'output', 'cache_enabled', __( 'Cache rendered output', 'dolpress' ), 'render_checkbox', __( 'Store finished pages and refresh them when the content they show changes. Recommended.', 'dolpress' ) );

		$this->add_section( 'access', __( 'Data access', 'dolpress' ), __( 'Anyone who can write a document can show and use what is listed here, so add only what may be public.', 'dolpress' ) );
		$this->add_field( 'access', 'allowed_meta_keys', __( 'Allowed public meta keys', 'dolpress' ), 'render_list', __( 'One custom field name per line. Names beginning with an underscore are private and are rejected.', 'dolpress' ) );
		$this->add_field( 'access', 'allowed_macros', __( 'Allowed named macros', 'dolpress' ), 'render_list', __( 'Plugin macros that may run from $MA$, one per line. Built-in actions (top, print, jump, url) do not need listing.', 'dolpress' ) );

		$this->add_section( 'limits', __( 'Limits per document', 'dolpress' ), __( 'These keep one document from slowing the site down. The defaults suit most sites.', 'dolpress' ) );
		foreach ( self::limit_labels() as $key => $label ) {
			$this->add_field( 'limits', $key, $label, 'render_number' );
		}

		$this->add_section( 'recovery', __( 'Recovery and data', 'dolpress' ), '' );
		$this->add_field( 'recovery', 'fallback_behaviour', __( 'If a document cannot be rendered', 'dolpress' ), 'render_select' );
		$this->add_field( 'recovery', 'global_disable', __( 'Emergency disable', 'dolpress' ), 'render_checkbox', __( 'Turn off the DolPress editor and rendering everywhere without deleting content.', 'dolpress' ) );
		$this->add_field( 'recovery', 'uninstall_delete_data', __( 'Delete data on uninstall', 'dolpress' ), 'render_checkbox', __( 'When unchecked, settings are preserved after uninstall. Posts are never deleted.', 'dolpress' ) );
	}

	/**
	 * @return array<string, string>
	 */
	private static function limit_labels(): array {
		return array(
			'max_source_bytes'  => __( 'Document size (bytes)', 'dolpress' ),
			'max_command_count' => __( 'Commands', 'dolpress' ),
			'max_token_count'   => __( 'Tokens', 'dolpress' ),
			'max_nesting_depth' => __( 'Nesting depth', 'dolpress' ),
			'max_loop_count'    => __( 'Post loops', 'dolpress' ),
			'max_query_count'   => __( 'Database queries', 'dolpress' ),
			'max_media_count'   => __( 'Media items', 'dolpress' ),
			'max_render_ms'     => __( 'Slow render warning (milliseconds)', 'dolpress' ),
		);
	}

	/**
	 * @return array<string, array<string, string>>
	 */
	private static function choices(): array {
		return array(
			'default_mode'           => array(
				'source'   => __( 'Source', 'dolpress' ),
				'rendered' => __( 'Rendered', 'dolpress' ),
				'split'    => __( 'Split', 'dolpress' ),
			),
			'public_invalid_command' => array(
				'hide'   => __( 'Hide from visitors', 'dolpress' ),
				'escape' => __( 'Show as text', 'dolpress' ),
			),
			'fallback_behaviour'     => array(
				'escaped'  => __( 'Show its source as text', 'dolpress' ),
				'snapshot' => __( 'Show the last good version when there is one', 'dolpress' ),
			),
		);
	}

	private function add_section( string $id, string $title, string $text ): void {
		add_settings_section(
			'dolpress_' . $id,
			$title,
			static function () use ( $text ): void {
				if ( '' !== $text ) {
					echo '<p>' . esc_html( $text ) . '</p>';
				}
			},
			'dolpress'
		);
	}

	private function add_field( string $section, string $id, string $title, string $callback, string $description = '', ?string $label_for = null ): void {
		add_settings_field(
			$id,
			$title,
			array( $this, $callback ),
			'dolpress',
			'dolpress_' . $section,
			array(
				'label_for'   => $label_for ?? ( 'dolpress_' . $id ),
				'key'         => $id,
				'description' => $description,
			)
		);
	}

	private static function describedby( string $key, string $description ): string {
		return '' === $description ? '' : ' aria-describedby="dolpress_' . esc_attr( $key ) . '_description"';
	}

	private static function description( string $key, string $description ): void {
		if ( '' !== $description ) {
			echo '<p class="description" id="dolpress_' . esc_attr( $key ) . '_description">' . esc_html( $description ) . '</p>';
		}
	}

	/**
	 * @param array<string, mixed> $args
	 */
	public function render_post_types( array $args ): void {
		unset( $args );
		$enabled = $this->settings->get( 'enabled_post_types', PostTypePolicy::DEFAULT_ENABLED );
		$types   = get_post_types( array( 'public' => true ), 'objects' );

		echo '<fieldset>';
		echo '<legend class="screen-reader-text">' . esc_html__( 'Enabled post types', 'dolpress' ) . '</legend>';
		// Unticked boxes are not submitted; without this, "none" looks like "not sent".
		echo '<input type="hidden" name="' . esc_attr( SettingsRepository::OPTION_KEY ) . '[enabled_post_types][]" value="" />';
		foreach ( $types as $type ) {
			if ( PostTypePolicy::is_blocked( $type->name ) ) {
				continue;
			}

			$checked = in_array( $type->name, (array) $enabled, true );
			printf(
				'<label><input type="checkbox" name="%1$s[enabled_post_types][]" value="%2$s" %3$s /> %4$s <code>%2$s</code></label><br />',
				esc_attr( SettingsRepository::OPTION_KEY ),
				esc_attr( $type->name ),
				checked( $checked, true, false ),
				esc_html( $type->label )
			);
		}
		echo '</fieldset>';
	}

	/**
	 * @param array<string, mixed> $args
	 */
	public function render_select( array $args ): void {
		$key         = (string) $args['key'];
		$description = (string) ( $args['description'] ?? '' );
		$current     = (string) $this->settings->get( $key, '' );
		printf(
			'<select id="dolpress_%1$s" name="%2$s[%1$s]"%3$s>',
			esc_attr( $key ),
			esc_attr( SettingsRepository::OPTION_KEY ),
			self::describedby( $key, $description ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in describedby().
		);
		foreach ( self::choices()[ $key ] ?? array() as $value => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $value ), selected( $current, $value, false ), esc_html( $label ) );
		}
		echo '</select>';
		self::description( $key, $description );
	}

	/**
	 * @param array<string, mixed> $args
	 */
	public function render_list( array $args ): void {
		$key         = (string) $args['key'];
		$description = (string) ( $args['description'] ?? '' );
		printf(
			'<textarea id="dolpress_%1$s" name="%2$s[%1$s]" rows="4" cols="40" class="regular-text code" spellcheck="false"%3$s>%4$s</textarea>',
			esc_attr( $key ),
			esc_attr( SettingsRepository::OPTION_KEY ),
			self::describedby( $key, $description ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in describedby().
			esc_textarea( implode( "\n", (array) $this->settings->get( $key, array() ) ) )
		);
		self::description( $key, $description );
	}

	/**
	 * @param array<string, mixed> $args
	 */
	public function render_checkbox( array $args ): void {
		$key = (string) $args['key'];
		// The hidden 0 is what an unticked box submits; settings that are on by
		// default could not be switched off without it.
		printf(
			'<input type="hidden" name="%2$s[%1$s]" value="0" /><label><input type="checkbox" id="dolpress_%1$s" name="%2$s[%1$s]" value="1" %3$s /> %4$s</label>',
			esc_attr( $key ),
			esc_attr( SettingsRepository::OPTION_KEY ),
			checked( (bool) $this->settings->get( $key, false ), true, false ),
			esc_html( (string) ( $args['description'] ?? '' ) )
		);
	}

	/**
	 * @param array<string, mixed> $args
	 */
	public function render_number( array $args ): void {
		$key         = (string) $args['key'];
		$range       = SettingsSanitizer::LIMITS[ $key ];
		$description = sprintf(
			/* translators: 1: lowest allowed number, 2: highest allowed number, 3: default number. */
			__( 'From %1$s to %2$s. Default: %3$s.', 'dolpress' ),
			number_format_i18n( $range['min'] ),
			number_format_i18n( $range['max'] ),
			number_format_i18n( (int) SettingsSanitizer::defaults()[ $key ] )
		);
		printf(
			'<input type="number" id="dolpress_%1$s" name="%2$s[%1$s]" value="%3$s" min="%4$s" max="%5$s" style="width:8em"%6$s />',
			esc_attr( $key ),
			esc_attr( SettingsRepository::OPTION_KEY ),
			esc_attr( (string) (int) $this->settings->get( $key, 0 ) ),
			esc_attr( (string) $range['min'] ),
			esc_attr( (string) $range['max'] ),
			self::describedby( $key, $description ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in describedby().
		);
		self::description( $key, $description );
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage DolPress settings.', 'dolpress' ) );
		}

		echo '<div class="wrap"><h1>' . esc_html__( 'DolPress', 'dolpress' ) . '</h1>';
		echo '<form action="options.php" method="post">';
		settings_fields( 'dolpress' );
		do_settings_sections( 'dolpress' );
		submit_button();
		echo '</form></div>';
	}
}
