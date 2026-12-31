<?php

namespace JFB_Modules\Rich_Content;

use Jet_Form_Builder\Classes\Tools;
use Jet_Form_Builder\Exceptions\Repository_Exception;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Tells the author's own text from the visitor's one in the value of a field.
 * Only the author's text may be parsed as a template: Reply-To taken from a
 * field, and a dynamic preset inserted with `%field%`.
 */
class Author_Field_Value {

	/**
	 * Whether the value is exactly the text the author typed in the form: a
	 * hidden field with "Manual Input", an option typed by hand (also when the
	 * field accepts a custom value too), an item of Advanced Choices, the active
	 * value of a Switcher, or an unchanged Default Value.
	 *
	 * The value is compared with the form itself. Other values computed on the
	 * server (user or post meta, a preset, a generator...) are not accepted:
	 * visitors can write their sources. An empty value is not a text.
	 *
	 * @param string $field Form field name.
	 *
	 * @return bool
	 */
	public static function is_author_value( string $field ): bool {
		$settings = jet_fb_context()->get_settings( $field );

		switch ( jet_fb_context()->get_field_type( $field ) ) {
			case 'hidden-field':
				$allowed = 'manual_input' === ( $settings['field_value'] ?? '' )
					? array( Tools::to_string( $settings['hidden_value'] ?? '' ) )
					: array();
				break;
			case 'switcher':
				$allowed = array( self::get_author_text( $settings['value_active'] ?? '' ) );
				break;
			case 'choices-field':
				$allowed = self::get_author_choices( $field );
				break;
			default:
				$allowed = self::get_author_options( $field );
		}

		$allowed[] = self::get_author_text( $settings['default'] ?? '' );
		$allowed   = array_diff( $allowed, array( '' ) );

		$values = array_map(
			array( Tools::class, 'to_string' ),
			(array) jet_fb_context()->get_value( $field )
		);

		return $values && ! array_diff( $values, $allowed );
	}

	/**
	 * A setting that also accepts a preset, when it is typed as a text. A preset
	 * is not a text: its result comes from a source that visitors can write.
	 *
	 * @param mixed $setting
	 *
	 * @return string
	 */
	private static function get_author_text( $setting ): string {
		if ( ! is_scalar( $setting ) || false !== strpos( (string) $setting, 'jet_preset' ) ) {
			return '';
		}

		return (string) $setting;
	}

	/**
	 * Values of the items of Advanced Choices. The items are inner blocks, and
	 * the context of the request does not keep them, so the form is read.
	 *
	 * @param string $field
	 *
	 * @return string[]
	 */
	private static function get_author_choices( string $field ): array {
		$form_id = jet_fb_handler()->get_form_id();

		if ( ! $form_id ) {
			return array();
		}

		$block  = jet_form_builder()->form->get_field_by_name( $form_id, $field );
		$blocks = $block['innerBlocks'] ?? array();
		$values = array();

		while ( $blocks ) {
			$inner = array_shift( $blocks );

			if ( 'jet-forms/choice' === $inner['blockName'] ) {
				$values[] = Tools::to_string( $inner['attrs']['value'] ?? '' );
			}

			$blocks = array_merge( $blocks, $inner['innerBlocks'] ?? array() );
		}

		return $values;
	}

	/**
	 * Values of the options the author typed in a select, radio or checkbox.
	 * The source is read as the field is rendered: an empty or an unknown one
	 * means "Manual Input", see Support_Option_Query_Trait::get_query().
	 *
	 * @param string $field
	 *
	 * @return string[]
	 */
	private static function get_author_options( string $field ): array {
		if ( ! in_array(
			jet_fb_context()->get_field_type( $field ),
			array( 'checkbox-field', 'radio-field', 'select-field' ),
			true
		) ) {
			return array();
		}

		$settings = jet_fb_context()->get_settings( $field );
		$source   = ! empty( $settings['field_options_from'] ) ? $settings['field_options_from'] : 'manual_input';

		try {
			$source = jet_form_builder()->module( 'option-query' )->get_query( $source )->rep_item_id();
		} catch ( Repository_Exception $exception ) {
			$source = 'manual_input';
		}

		if ( 'manual_input' !== $source ) {
			return array();
		}

		$values = array();

		foreach ( (array) ( $settings['field_options'] ?? array() ) as $index => $option ) {
			// An option without a value is sent as its index, see Manual_Query::fetch().
			$values[] = Tools::to_string( $option['value'] ?? $index );
		}

		return $values;
	}
}
