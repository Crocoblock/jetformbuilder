<?php


namespace JFB_Modules\Post_Type\Meta;

use Jet_Form_Builder\Admin\Tabs_Handlers\Base_Handler;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

class Messages_Meta extends Base_Meta_Type {

	/**
	 * English source strings (value and label) of the standard message types.
	 * Older versions stored them as a per-form copy of the default, whatever
	 * the language of the site was.
	 */
	const LEGACY_SOURCE_STRINGS = array(
		'success'           => array( 'Form successfully submitted.' ),
		'failed'            => array(
			'There was an error trying to submit form. Please try again later.',
			'Submit failed.',
		),
		'validation_failed' => array(
			'One or more fields have an error. Please check and try again.',
			'Validation error',
		),
		'captcha_failed'    => array( 'Captcha validation failed' ),
		'invalid_email'     => array(
			'The e-mail address entered is invalid.',
			'Entered an invalid email',
		),
		'empty_field'       => array(
			'The field is required.',
			'Required field is empty',
		),
		'internal_error'    => array(
			'Internal server error. Please try again later.',
			'Internal server error',
		),
		'upload_max_files'  => array(
			'Maximum upload files limit is reached.',
			'Media Specific: Max files limit',
		),
		'upload_max_size'   => array(
			'Upload max size exceeded.',
			'Media Specific: Max size reached',
		),
		'upload_mime_types' => array(
			'File type is not allowed.',
			'Media Specific: File type error',
		),
		'csrf_failed'       => array(
			'Invalid token',
			'CSRF token validation failed',
		),
		'nonce_failed'      => array(
			'Invalid nonce',
			'WP nonce validation failed',
		),
		'honeypot'          => array(
			'You are not allowed to fill in the honeypot field',
			'Honeypot validation failed',
		),
	);

	private $messages;

	public function __construct() {
		$this->messages = $this->get_filtered_messages();
	}

	public function get_id(): string {
		return '_jf_messages';
	}

	public function get_type(): string {
		return 'string';
	}

	/**
	 * Only explicit per-form overrides are stored, everything else is
	 * resolved in `query()` (global default, then hardcoded default).
	 */
	public function get_default(): string {
		return '{}';
	}

	private function get_messages(): array {
		return array(
			'success'           => array(
				'label' => __( 'Form successfully submitted.', 'jet-form-builder' ),
				'value' => 'Form successfully submitted.',
			),
			'failed'            => array(
				'label' => __( 'Submit failed.', 'jet-form-builder' ),
				'value' => 'There was an error trying to submit form. Please try again later.',
			),
			'validation_failed' => array(
				'label' => __( 'Validation error', 'jet-form-builder' ),
				'value' => 'One or more fields have an error. Please check and try again.',
			),
			'captcha_failed'    => array(
				'label' => __( 'Captcha validation failed', 'jet-form-builder' ),
				'value' => __( 'Captcha validation failed', 'jet-form-builder' ),
			),
			'invalid_email'     => array(
				'label' => __( 'Entered an invalid email', 'jet-form-builder' ),
				'value' => 'The e-mail address entered is invalid.',
			),
			'empty_field'       => array(
				'label' => __( 'Required field is empty', 'jet-form-builder' ),
				'value' => 'The field is required.',
			),
			'internal_error'    => array(
				'label' => __( 'Internal server error', 'jet-form-builder' ),
				'value' => 'Internal server error. Please try again later.',
			),
			'upload_max_files'  => array(
				'label' => __( 'Media Specific: Max files limit', 'jet-form-builder' ),
				'value' => 'Maximum upload files limit is reached.',
			),
			'upload_max_size'   => array(
				'label' => __( 'Media Specific: Max size reached', 'jet-form-builder' ),
				'value' => 'Upload max size exceeded.',
			),
			'upload_mime_types' => array(
				'label' => __( 'Media Specific: File type error', 'jet-form-builder' ),
				'value' => 'File type is not allowed.',
			),
		);
	}

	private function get_filtered_messages(): array {
		return apply_filters(
		// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			'jet-form-builder/message-types',
			$this->get_messages()
		);
	}

	public function messages(): array {
		$this->messages = $this->get_filtered_messages();

		return $this->messages;
	}

	/**
	 * Resolves the messages of a form: built-in text, then the site-wide
	 * default from the "Message Manager" tab, then the per-form override.
	 *
	 * A stored per-form value that is only a copy of a built-in text (the
	 * editor of older versions saved the whole set of built-in values or
	 * labels on the first edit) yields to the site-wide default of the same
	 * type. Without a site-wide default every stored value is returned as is.
	 *
	 * @param int|false $form_id
	 *
	 * @return array type => array( 'label', 'value' ) or string
	 */
	public function query( $form_id ) {
		$defaults  = $this->messages();
		$global    = $this->get_global_defaults( $defaults );
		$inherited = array_merge( $defaults, $global );
		$stored    = parent::query( $form_id );

		if ( empty( $stored ) || ! is_array( $stored ) ) {
			return $inherited;
		}

		$real_form_id  = $this->resolve_form_id( $form_id );
		$site_defaults = null;

		foreach ( $stored as $type => $value ) {
			if ( ! isset( $global[ $type ] ) ) {
				continue;
			}

			if ( null === $site_defaults ) {
				$site_defaults = $this->in_site_locale(
					function () {
						return $this->messages();
					}
				);
			}

			$copies = $this->legacy_copies( (string) $type, $site_defaults );

			if ( $this->is_legacy_copy( (string) $type, $value, $copies, $real_form_id ) ) {
				unset( $stored[ $type ] );
			}
		}

		return array_merge( $inherited, $stored );
	}

	/**
	 * The form the messages are read from: the parent form for a preview,
	 * the form being rendered when no ID is given.
	 *
	 * @param int|false $form_id
	 *
	 * @return int|false False when the form is not known.
	 */
	private function resolve_form_id( $form_id ) {
		if ( false === $form_id ) {
			$form_id = (int) jet_fb_live()->form_id;
		}

		$form = get_post( $form_id );

		if ( $form && $form->post_parent ) {
			$form_id = $form->post_parent;
		}

		return $form_id ? (int) $form_id : false;
	}

	/**
	 * Messages the form shows when it has no override of its own: built-in
	 * text and site-wide defaults, resolved for the site locale (labels are in
	 * the locale of the current user). Never includes values stored in a form.
	 *
	 * @return array type => array( 'label' => string, 'value' => string )
	 * @since 3.6.8
	 */
	public function get_inherited_defaults(): array {
		// labels follow the language of the current user, texts follow the site
		$labels    = $this->messages();
		$inherited = $this->in_site_locale(
			function () {
				$defaults = $this->messages();

				return array_merge( $defaults, $this->get_global_defaults( $defaults ) );
			}
		);

		foreach ( $inherited as $type => $message ) {
			if ( is_array( $message ) && isset( $labels[ $type ]['label'] ) ) {
				$inherited[ $type ]['label'] = $labels[ $type ]['label'];
			}
		}

		return $inherited;
	}

	/**
	 * Data the block editor needs to predict what a visitor will see for a
	 * stored per-form value.
	 *
	 * - builtin: built-in text of the type
	 * - has_global: a non-empty site-wide default exists for the type
	 * - legacy_copies: stored values that yield to the site-wide default
	 *
	 * @param int|false $form_id ID of the form being edited, passed to the
	 *                           `jet-form-builder/messages/legacy-copy-yields-to-global`
	 *                           filter. False when not known.
	 *
	 * @return array type => array( 'builtin' => string, 'has_global' => bool, 'legacy_copies' => string[] )
	 * @since 3.6.8
	 */
	public function get_inheritance_config( $form_id = false ): array {
		// the same set of copies as in `query()`: the site locale and English
		return $this->in_site_locale(
			function () use ( $form_id ) {
				$defaults = $this->messages();
				$global   = $this->get_global_defaults( $defaults );
				$config   = array();

				foreach ( array_keys( $defaults ) as $type ) {
					$type   = (string) $type;
					$copies = array();

					if ( isset( $global[ $type ] ) ) {
						$all = $this->legacy_copies( $type, $defaults );

						foreach ( $all as $copy ) {
							if ( $this->is_legacy_copy( $type, $copy, $all, $form_id ) ) {
								$copies[] = $copy;
							}
						}
					}

					$config[ $type ] = array(
						'builtin'       => $this->builtin_value( $type, $defaults ),
						'has_global'    => isset( $global[ $type ] ),
						'legacy_copies' => $copies,
					);
				}

				return $config;
			}
		);
	}

	/**
	 * @param callable $callback
	 *
	 * @return mixed
	 */
	private function in_site_locale( callable $callback ) {
		$switched = switch_to_locale( get_locale() );

		try {
			return $callback();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	private function builtin_value( string $type, array $defaults ): string {
		$value = $defaults[ $type ]['value'] ?? '';

		return is_string( $value ) ? $value : '';
	}

	/**
	 * Strings that older versions stored as a per-form copy of the built-in
	 * message of the type: the built-in value and label and the English source
	 * strings of the standard types. Callers pass the built-in messages in the
	 * site locale, so the verdict is the same for every visitor and for the
	 * editor, whatever the language of the user is.
	 *
	 * @param string $type
	 * @param array  $defaults type => array( 'label' => string, 'value' => string ), site locale
	 *
	 * @return string[]
	 */
	private function legacy_copies( string $type, array $defaults ): array {
		$copies = array();

		foreach ( array( 'value', 'label' ) as $key ) {
			$text = $defaults[ $type ][ $key ] ?? '';

			if ( is_string( $text ) && '' !== $text ) {
				$copies[] = $text;
			}
		}

		if ( isset( self::LEGACY_SOURCE_STRINGS[ $type ] ) ) {
			$copies = array_merge( $copies, self::LEGACY_SOURCE_STRINGS[ $type ] );
		}

		return array_values( array_unique( $copies ) );
	}

	/**
	 * Whether the stored per-form value is a copy of a built-in text and
	 * therefore yields to the site-wide default.
	 *
	 * @param string    $type
	 * @param mixed     $value    Stored per-form value.
	 * @param string[]  $copies   See `legacy_copies()`.
	 * @param int|false $form_id  The form the value belongs to.
	 *
	 * @return bool
	 */
	private function is_legacy_copy( string $type, $value, array $copies, $form_id ): bool {
		if ( ! is_string( $value ) || ! in_array( $value, $copies, true ) ) {
			return false;
		}

		/**
		 * Whether a per-form message that equals a built-in text (value or
		 * label) is treated as a copy of the default and replaced by the
		 * site-wide default of the same type. Return false to always keep
		 * the text stored in the form.
		 *
		 * @param bool      $yields  Default true.
		 * @param string    $type    Message type, e.g. `success`.
		 * @param string    $value   Text stored in the form.
		 * @param int|false $form_id Form ID (the parent form for a preview), false when not known.
		 */
		return (bool) apply_filters(
			// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			'jet-form-builder/messages/legacy-copy-yields-to-global',
			true,
			$type,
			$value,
			$form_id
		);
	}

	/**
	 * Site-wide default messages, saved via the "Message Manager" settings
	 * tab. Only non-empty string overrides of known types are returned, so a
	 * blank field there never shadows the built-in default. A text equal to the
	 * built-in one is stored as blank when the tab is saved, so the stored
	 * value is honoured as it is, whatever the locale of the request is.
	 * A missing or broken option gives an empty result.
	 *
	 * @param array $defaults type => array( 'label' => string, 'value' => string )
	 *
	 * @return array type => array( 'label' => string, 'value' => string )
	 * @since 3.6.8
	 */
	private function get_global_defaults( array $defaults ): array {
		$raw = get_option( Base_Handler::PREFIX . 'message-manager-tab', '' );

		if ( ! is_string( $raw ) || '' === $raw ) {
			return array();
		}

		$saved = json_decode( $raw, true );

		if ( ! is_array( $saved ) ) {
			return array();
		}

		$global = array();

		foreach ( $saved as $type => $value ) {
			if ( ! is_string( $value ) || '' === $value || ! isset( $defaults[ $type ]['label'] ) ) {
				continue;
			}

			$global[ $type ] = array(
				'label' => $defaults[ $type ]['label'],
				'value' => $value,
			);
		}

		return $global;
	}


	public function get_values() {
		return $this->get_by_key( 'value' );
	}

	public function get_labels(): array {
		return $this->get_by_key( 'label' );
	}

	public function get_by_key( $key ): array {
		$messages = array();

		foreach ( $this->messages() as $type => $message ) {
			if ( ! isset( $message[ $key ] ) ) {
				break;
			}
			$messages[ $type ] = $message[ $key ];
		}

		return $messages;
	}
}
