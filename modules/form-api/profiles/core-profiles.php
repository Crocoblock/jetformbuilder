<?php

namespace JFB_Modules\Form_Api\Profiles;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Authoring profiles of JetFormBuilder core blocks and actions.
 *
 * Keep each profile next to what it describes in spirit: one entry per block/action,
 * only attributes whose editor save and runtime behavior are known.
 */
final class Core_Profiles {

	public static function register( Registry $registry ) {
		self::register_fields( $registry );
		self::register_actions( $registry );
		self::register_settings( $registry );
	}

	private static function register_settings( Registry $registry ) {
		$args = array(
			'submit_type'      => array( 'type' => 'enum', 'enum' => array( 'reload', 'ajax' ) ),
			'fields_layout'    => array( 'type' => 'enum', 'enum' => array( 'column', 'row' ) ),
			'required_mark'    => array( 'type' => 'plain_text', 'max' => 10 ),
			'enable_progress'  => array( 'type' => 'boolean' ),
			'clear'            => array( 'type' => 'boolean' ),
			'fields_label_tag' => array( 'type' => 'enum', 'enum' => array( 'label', 'div' ) ),
			'markup_type'      => array( 'type' => 'enum', 'enum' => array( 'div', 'fieldset' ) ),
			'load_nonce'       => array( 'type' => 'enum', 'enum' => array( 'render', 'hide' ) ),
		);
		foreach ( $args as $key => $rule ) {
			$registry->register_setting( $key, '_jf_args', $key, $rule );
		}

		$messages = array( 'success', 'failed', 'validation_failed', 'captcha_failed', 'invalid_email', 'empty_field', 'internal_error', 'upload_max_files', 'upload_max_size', 'upload_mime_types' );
		foreach ( $messages as $key ) {
			$registry->register_setting( "messages.{$key}", '_jf_messages', $key, array( 'type' => 'plain_text', 'max' => 300 ) );
		}
	}

	private static function common_field_attributes(): array {
		return array(
			'name'     => array(
				'type'     => 'field_name',
				'required' => true,
			),
			'label'    => array(
				'type' => 'plain_text',
				'max'  => 200,
			),
			'desc'     => array(
				'type' => 'plain_text',
				'max'  => 500,
			),
			'required' => array( 'type' => 'boolean' ),
		);
	}

	private static function register_fields( Registry $registry ) {
		$common = self::common_field_attributes();
		$length = array(
			'minlength' => array(
				'type' => 'integer',
				'min'  => 0,
				'max'  => 100000,
			),
			'maxlength' => array(
				'type' => 'integer',
				'min'  => 1,
				'max'  => 100000,
			),
		);

		$registry->register_block(
			'jet-forms/text-field',
			array(
				'description' => 'Single-line input: text, email, tel, url or password. A password field has no default, is never prefilled by a preset, and showEye adds a show/hide button.',
				'has_name'    => true,
				'attributes'  => array_merge(
					$common,
					array(
						'field_type'  => array(
							'type' => 'enum',
							'enum' => array( 'text', 'email', 'tel', 'url', 'password' ),
						),
						'showEye'     => array( 'type' => 'boolean' ),
						'placeholder' => array(
							'type' => 'plain_text',
							'max'  => 200,
						),
						'default'     => array(
							'type' => 'plain_text',
							'max'  => 500,
						),
					),
					$length
				),
			)
		);

		$registry->register_block(
			'jet-forms/textarea-field',
			array(
				'description' => 'Multi-line text input.',
				'has_name'    => true,
				'attributes'  => array_merge(
					$common,
					array(
						'placeholder' => array(
							'type' => 'plain_text',
							'max'  => 200,
						),
						'default'     => array(
							'type' => 'multiline_text',
							'max'  => 2000,
						),
					),
					$length
				),
			)
		);

		$registry->register_block(
			'jet-forms/number-field',
			array(
				'description' => 'Numeric input with optional bounds and step.',
				'has_name'    => true,
				'attributes'  => array_merge(
					$common,
					array(
						'placeholder' => array(
							'type' => 'plain_text',
							'max'  => 200,
						),
						'min'         => array( 'type' => 'number' ),
						'max'         => array( 'type' => 'number' ),
						'step'        => array(
							'type' => 'number',
							'min'  => 0,
						),
						'default'     => array( 'type' => 'decimal_string' ),
					)
				),
			)
		);

		$options = array(
			'field_options'           => array(
				'type'      => 'options',
				'max_items' => 100,
			),
			'field_options_from'      => array(
				'type'        => 'enum',
				'enum'        => array( 'manual_input', 'posts', 'terms' ),
				'description' => 'manual_input uses field_options; posts and terms list published posts of field_options_post_type or terms of field_options_tax',
			),
			'field_options_post_type' => array( 'type' => 'viewable_post_type' ),
			'field_options_tax'       => array( 'type' => 'taxonomy' ),
			'value_from_key'          => array(
				'type'        => 'enum',
				'enum'        => array( '', 'post_title', 'post_name', 'name', 'slug' ),
				'description' => 'Option value: empty = ID; posts: post_title or post_name; terms: name or slug',
			),
		);

		$registry->register_block(
			'jet-forms/select-field',
			array(
				'description' => 'Dropdown with a manual list of options.',
				'has_name'    => true,
				'attributes'  => array_merge(
					$common,
					$options,
					array(
						'default'     => self::text( 200 ),
						'placeholder' => array(
							'type' => 'plain_text',
							'max'  => 200,
						),
					)
				),
			)
		);

		$registry->register_block(
			'jet-forms/radio-field',
			array(
				'description' => 'Single choice from a manual list of options.',
				'has_name'    => true,
				'attributes'  => array_merge( $common, $options, array( 'default' => self::text( 200 ) ) ),
			)
		);

		$registry->register_block(
			'jet-forms/checkbox-field',
			array(
				'description' => 'Multiple choice from a manual list of options.',
				'has_name'    => true,
				'attributes'  => array_merge( $common, $options ),
			)
		);

		$registry->register_block(
			'jet-forms/repeater-field',
			array(
				'description' => 'Repeatable group of fields; rows are added manually by the visitor. Children use their own naming scope.',
				'has_name'    => true,
				'container'   => true,
				'scope'       => true,
				'attributes'  => array_merge(
					$common,
					array(
						'new_item_label' => array(
							'type' => 'plain_text',
							'max'  => 100,
						),
					)
				),
			)
		);

		$registry->register_block(
			'jet-forms/submit-field',
			array(
				'description' => 'Submit button; on the last page of a multi-page form it can also show Back (add_prev, prev_label).',
				'kind'        => 'button',
				'attributes'  => array(
					'label'      => array(
						'type' => 'plain_text',
						'max'  => 100,
					),
					'add_prev'   => array( 'type' => 'boolean' ),
					'prev_label' => self::text( 100 ),
				),
			)
		);

		self::register_more_fields( $registry, $common );
		self::register_layout( $registry );
	}

	private static function register_layout( Registry $registry ) {
		$registry->register_block(
			'core/paragraph',
			array(
				'description' => 'Plain text paragraph (no formatting).',
				'kind'        => 'layout',
				'virtual'     => array( 'content' ),
				'attributes'  => array(
					'content' => array(
						'type'     => 'plain_text',
						'max'      => 2000,
						'required' => true,
					),
				),
			)
		);
		$registry->register_block(
			'core/heading',
			array(
				'description' => 'Plain text heading, level 2-4.',
				'kind'        => 'layout',
				'virtual'     => array( 'content' ),
				'attributes'  => array(
					'content' => array(
						'type'     => 'plain_text',
						'max'      => 200,
						'required' => true,
					),
					'level'   => array(
						'type' => 'enum',
						'enum' => array( 2, 3, 4 ),
					),
				),
			)
		);
		$registry->register_block(
			'core/separator',
			array(
				'description' => 'Horizontal line.',
				'kind'        => 'layout',
			)
		);
		$registry->register_block(
			'core/group',
			array(
				'description' => 'Plain group of blocks (layout only; does not change field scope).',
				'kind'        => 'layout',
				'container'   => true,
			)
		);
		$registry->register_block(
			'core/columns',
			array(
				'description' => 'Columns row; contains only core/column blocks.',
				'kind'        => 'layout',
				'container'   => true,
				'children'    => array( 'core/column' ),
			)
		);
		$registry->register_block(
			'core/column',
			array(
				'description' => 'One column inside core/columns.',
				'kind'        => 'layout',
				'container'   => true,
				'parents'     => array( 'core/columns' ),
			)
		);
		$registry->register_block(
			'jet-forms/conditional-block',
			array(
				'description' => 'Shows or hides its blocks depending on field values (func_type show|hide).',
				'kind'        => 'layout',
				'container'   => true,
				'attributes'  => array(
					'func_type'  => array(
						'type' => 'enum',
						'enum' => array( 'show', 'hide' ),
					),
					'conditions' => array( 'type' => 'conditions' ),
				),
			)
		);
		$registry->register_block(
			'jet-forms/heading-field',
			array(
				'description' => 'Form heading with optional description.',
				'kind'        => 'layout',
				'attributes'  => array(
					'label' => self::text( 200 ),
					'desc'  => self::text( 500 ),
				),
			)
		);
		$registry->register_block(
			'jet-forms/form-break-field',
			array(
				'description' => 'Page break: ends the current page with Next (and optional Back) buttons.',
				'kind'        => 'layout',
				'parents'     => array( 'root' ),
				'attributes'  => array(
					'label'           => self::text( 100 ),
					'add_next_button' => array( 'type' => 'boolean' ),
					'add_prev'        => array( 'type' => 'boolean' ),
					'prev_label'      => self::text( 100 ),
					'label_progress'  => self::text( 100 ),
				),
			)
		);
		$registry->register_block(
			'jet-forms/progress-bar',
			array(
				'description' => 'Progress bar for multi-page forms.',
				'kind'        => 'layout',
				'parents'     => array( 'root' ),
			)
		);
	}

	private static function text( int $max ): array {
		return array(
			'type' => 'plain_text',
			'max'  => $max,
		);
	}

	private static function register_more_fields( Registry $registry, array $common ) {
		$labelled = array_diff_key( $common, array( 'required' => true ) );

		$registry->register_block(
			'jet-forms/hidden-field',
			array(
				'description'   => 'Hidden value resolved when the form is rendered (current post/user, URL query variable, date) or a fixed manual value. To fill it from the form preset, use field_value manual_input with an empty hidden_value.',
				'has_name'      => true,
				'attributes'    => array(
					'name'          => $common['name'],
					'field_value'   => array(
						'type' => 'enum',
						'enum' => array( 'manual_input', 'post_id', 'post_title', 'post_url', 'post_type', 'author_id', 'author_name', 'current_term_id', 'term_url', 'user_id', 'user_email', 'user_name', 'query_var', 'referer_url', 'current_date' ),
					),
					'hidden_value'  => self::text( 500 ),
					'query_var_key' => array(
						'type'    => 'field_name',
						'comment' => 'URL query variable name',
					),
					'date_format'   => self::text( 50 ),
					'render'        => array( 'type' => 'boolean' ),
				),
				'required_when' => array(
					'query_var_key' => array( 'field_value', 'query_var' ),
				),
			)
		);

		$temporal = array(
			'jet-forms/date-field'     => array( 'date', 'Date picker.', true ),
			'jet-forms/time-field'     => array( 'time', 'Time picker.', false ),
			'jet-forms/datetime-field' => array( 'datetime', 'Date and time picker.', true ),
		);
		foreach ( $temporal as $name => $config ) {
			list( $type, $description, $timestamp ) = $config;

			$attributes = array_merge(
				$common,
				array(
					'default' => array( 'type' => $type ),
					'min'     => array( 'type' => $type ),
					'max'     => array( 'type' => $type ),
				)
			);
			if ( $timestamp ) {
				$attributes['is_timestamp'] = array( 'type' => 'boolean' );
			}
			$registry->register_block(
				$name,
				array(
					'description' => $description,
					'has_name'    => true,
					'attributes'  => $attributes,
				)
			);
		}

		$registry->register_block(
			'jet-forms/color-picker-field',
			array(
				'description' => 'Color picker; value is a hex color.',
				'has_name'    => true,
				'attributes'  => array_merge( $common, array( 'default' => array( 'type' => 'color' ) ) ),
			)
		);

		$registry->register_block(
			'jet-forms/range-field',
			array(
				'description' => 'Slider between min and max.',
				'has_name'    => true,
				'attributes'  => array_merge(
					$labelled,
					array(
						'min'    => array( 'type' => 'number' ),
						'max'    => array( 'type' => 'number' ),
						'step'   => array(
							'type' => 'number',
							'min'  => 0,
						),
						'prefix' => self::text( 20 ),
						'suffix' => self::text( 20 ),
					)
				),
			)
		);

		$registry->register_block(
			'jet-forms/calculated-field',
			array(
				'description' => 'Number calculated in the browser from other fields. Formula: numbers, %field_name%, + - * / %, parentheses, Math functions.',
				'has_name'    => true,
				'attributes'  => array_merge(
					$labelled,
					array(
						'calc_formula'       => array(
							'type'     => 'formula',
							'required' => true,
						),
						'precision'          => array(
							'type' => 'integer',
							'min'  => 0,
							'max'  => 100, // Number.prototype.toFixed() accepts 0-100.
						),
						'calc_prefix'        => self::text( 20 ),
						'calc_suffix'        => self::text( 20 ),
						'calc_hidden'        => array( 'type' => 'boolean' ),
						'separate_decimals'  => array(
							'type' => 'enum',
							'enum' => array( '.', ',' ),
						),
						'separate_thousands' => array(
							'type' => 'enum',
							'enum' => array( '', ',', '.', ' ' ),
						),
					)
				),
			)
		);

		$registry->register_block(
			'jet-forms/phone-field',
			array(
				'description' => 'International phone input.',
				'has_name'    => true,
				'attributes'  => array_merge(
					$common,
					array(
						'default_country'    => array( 'type' => 'country' ),
						'separate_dial_code' => array( 'type' => 'boolean' ),
						'save_format'        => array(
							'type' => 'enum',
							'enum' => array( 'e164', 'national', 'international' ),
						),
					)
				),
			)
		);

		$registry->register_block(
			'jet-forms/switcher',
			array(
				'description' => 'On/off switch; submits value_active when on.',
				'has_name'    => true,
				'attributes'  => array_merge( $common, array( 'value_active' => self::text( 200 ) ) ),
			)
		);

		$registry->register_block(
			'jet-forms/wysiwyg-field',
			array(
				'description' => 'Rich text editor input.',
				'has_name'    => true,
				'attributes'  => array_merge(
					$common,
					array(
						'rows' => array(
							'type' => 'integer',
							'min'  => 2,
							'max'  => 50,
						),
					)
				),
			)
		);

		$registry->register_block(
			'jet-forms/media-field',
			array(
				'description' => 'File upload. allowed_user_cap: "all" = logged-in users, "upload_files" = users who can upload, "any_user" = anyone including guests.',
				'has_name'    => true,
				'attributes'  => array_merge(
					$common,
					array(
						'max_files'         => array(
							'type' => 'integer',
							'min'  => 1,
							'max'  => 20,
						),
						'max_size'          => array(
							'type' => 'number',
							'min'  => 0.1,
							'max'  => 100,
						),
						'allowed_mimes'     => array(
							'type'      => 'list',
							'max_items' => 10,
							'enum'      => array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf', 'text/plain' ),
						),
						'allowed_user_cap'  => array(
							'type' => 'enum',
							'enum' => array( 'all', 'upload_files', 'any_user' ),
						),
						'insert_attachment' => array( 'type' => 'boolean' ),
						'value_format'      => array(
							'type' => 'enum',
							'enum' => array( 'id', 'url', 'ids', 'both' ),
						),
					)
				),
				'risks'       => array(
					array( 'allowed_user_cap', 'any_user', 'public_upload' ),
					array( 'insert_attachment', true, 'creates_media' ),
				),
			)
		);
	}

	private static function register_actions( Registry $registry ) {
		$registry->register_action(
			'insert_post',
			array(
				'description'     => 'Create a post from submitted fields. fields_map maps a form field to post_title, post_content or post_excerpt.',
				'external_effect' => true,
				'settings'        => array(
					'post_type'   => array(
						'type'     => 'post_type',
						'required' => true,
					),
					'post_status' => array(
						'type' => 'enum',
						'enum' => array( 'draft', 'pending', 'private', 'publish' ),
					),
					'fields_map'  => array(
						'type'     => 'field_map',
						'targets'  => array( 'post_title', 'post_content', 'post_excerpt' ),
						'required' => true,
					),
				),
				'defaults'        => array(
					'post_type'   => 'post',
					'post_status' => 'draft',
				),
				'risks'           => array(
					array( 'post_status', 'publish', 'publishes_content' ),
				),
			)
		);

		$registry->register_action(
			'redirect_to_page',
			array(
				'description'   => 'Redirect after submission: static_page (redirect_page), current_page, inserted_post or custom_url (redirect_url).',
				'settings'      => array(
					'redirect_type'   => array(
						'type'     => 'enum',
						'enum'     => array( 'static_page', 'current_page', 'inserted_post', 'custom_url' ),
						'required' => true,
					),
					'redirect_page'   => array( 'type' => 'page_id' ),
					'redirect_url'    => array( 'type' => 'url' ),
					'redirect_hash'   => array(
						'type' => 'plain_text',
						'max'  => 100,
					),
					'open_in_new_tab' => array( 'type' => 'boolean' ),
				),
				'required_when' => array(
					'redirect_page' => array( 'redirect_type', 'static_page' ),
					'redirect_url'  => array( 'redirect_type', 'custom_url' ),
				),
				'risks'         => array(
					array(
						'redirect_url',
						function ( $url ) {
							return is_string( $url ) && wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST );
						},
						'external_redirect',
					),
				),
			)
		);

		$registry->register_action(
			'save_record',
			array(
				'description' => 'Store each submission in Form Records.',
				'settings'    => array(
					'save_user_data' => array( 'type' => 'boolean' ),
					'save_spam'      => array( 'type' => 'boolean' ),
				),
				'defaults'    => array(
					'save_user_data' => false,
					'save_spam'      => false,
				),
			)
		);

		$registry->register_action(
			'send_email',
			array(
				'description'     => 'Send a plain-text email to the site administrator or to an address from an Email field. Subject and content may use %field_name% macros.',
				'external_effect' => true,
				'settings'        => array(
					'mail_to'    => array(
						'type'     => 'enum',
						'enum'     => array( 'admin', 'form' ),
						'required' => true,
					),
					'from_field' => array(
						'type'       => 'field_ref',
						'field_type' => 'email',
					),
					'subject'    => array(
						'type'     => 'plain_text',
						'max'      => 255,
						'required' => true,
					),
					'content'    => array(
						'type'     => 'multiline_text',
						'max'      => 10000,
						'required' => true,
					),
				),
				'defaults'        => array(
					'mail_to' => 'admin',
				),
				'fixed'           => array(
					'content_type'   => 'text/plain',
					'reply_to'       => '',
					'disable_format' => true,
				),
				'required_when'   => array(
					'from_field' => array( 'mail_to', 'form' ),
				),
				'macro_settings'  => array( 'subject', 'content' ),
			)
		);
	}
}
