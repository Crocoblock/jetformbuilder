<?php

namespace JFB_Modules\Actions_V2\Insert_Post\Traits;

use Jet_Form_Builder\Actions\Methods\Abstract_Modifier;
use Jet_Form_Builder\Classes\Tools;
use Jet_Form_Builder\Exceptions\Silence_Exception;
use JFB_Modules\Block_Parsers\Fields\Hidden_Field_Parser;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Tells where the value a form field sends into a post property comes from:
 * from the form author, or from the visitor.
 */
trait Field_Source_Trait {

	/**
	 * Whether the value must be one of the options the author typed in: the
	 * field is a select, radio or checkbox with "Manual Input" options and
	 * without a custom value, so the visitor can only pick what was offered.
	 *
	 * @param string $field Form field name.
	 *
	 * @return array|null The offered values, null for any other field.
	 */
	protected function get_manual_options( string $field ) {
		try {
			$type     = jet_fb_context()->get_field_type( $field );
			$settings = '' === $type ? array() : jet_fb_context()->get_settings( $field );
		} catch ( \Exception $exception ) {
			return null;
		}

		if ( ! in_array( $type, array( 'checkbox-field', 'radio-field', 'select-field' ), true ) ) {
			return null;
		}

		$custom = $settings['custom_option'] ?? false;

		if ( is_array( $custom ) ? ! empty( $custom['allow'] ) : (bool) $custom ) {
			return null;
		}

		if ( 'manual_input' !== ( $settings['field_options_from'] ?? 'manual_input' ) ) {
			return null;
		}

		$values = array();

		foreach ( (array) ( $settings['field_options'] ?? array() ) as $index => $option ) {
			// Same value the option is rendered with: an option without a
			// value key is sent as its index.
			$option_value = is_array( $option ) ? ( $option['value'] ?? $index ) : null;

			if ( null !== $option_value ) {
				$values[] = (string) $option_value;
			}
		}

		return $values;
	}

	/**
	 * The field is a hidden field whose value the server computes (Manual
	 * Input, a static value, the current user...) and the submitted value is
	 * exactly that value.
	 *
	 * @param string $value Submitted value.
	 * @param string $field Form field name.
	 *
	 * @return bool
	 */
	protected function is_server_hidden_value( string $value, string $field ): bool {
		$expected = $this->get_hidden_server_value( $field );

		return is_scalar( $expected ) && (string) $expected === $value;
	}

	/**
	 * @param string $field Form field name.
	 *
	 * @return mixed Null when the field is not a hidden field or has no trusted value.
	 */
	protected function get_hidden_server_value( string $field ) {
		try {
			$parser = jet_fb_context()->resolve_parser( $field );
		} catch ( \Exception $exception ) {
			return null;
		}

		return $parser instanceof Hidden_Field_Parser ? $parser->get_server_value() : null;
	}

	/**
	 * Whether the submitter has a capability of the post type being saved
	 * (publish_posts, edit_others_posts...). A webhook is a trusted caller.
	 *
	 * @param string            $capability Capability key of the post type, e.g. "publish_posts".
	 * @param Abstract_Modifier $modifier
	 *
	 * @return bool
	 */
	protected function can_for_post_type( string $capability, Abstract_Modifier $modifier ): bool {
		if ( Tools::is_webhook() ) {
			return true;
		}

		$post_type = 'post';

		try {
			$value = $modifier->get( 'post_type' )->get_value( $modifier );

			if ( is_string( $value ) && '' !== $value ) {
				$post_type = $value;
			}
		} catch ( Silence_Exception $exception ) {
			// The default type is used.
			unset( $exception );
		}

		$type_object = get_post_type_object( $post_type );

		return current_user_can( $type_object->cap->$capability ?? $capability );
	}
}
