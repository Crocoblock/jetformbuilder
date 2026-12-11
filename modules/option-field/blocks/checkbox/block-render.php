<?php

namespace JFB_Modules\Option_Field\Blocks\Checkbox;

use Jet_Form_Builder\Blocks\Render\Base;
use Jet_Form_Builder\Classes\Builder_Helper;
use JFB_Modules\Option_Field\Html_Attributes_Injector;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Define text field renderer class
 */
class Block_Render extends Base {

	private const CHECK_MARK = '<span class="jet-form-builder__checkbox-mark" aria-hidden="true"></span>';

	public function get_name() {
		return 'checkbox-field';
	}

	private function get_check_mark(): string {
		$styles = $this->args['crocoblock_styles'] ?? array();

		foreach ( array( '', '__desktop', '__tablet', '__mobile' ) as $device ) {
			$values = $device ? ( $styles[ $device ] ?? array() ) : $styles;

			if ( ! empty( $values['checkbox_checked_mark_color'] ) ) {
				return self::CHECK_MARK;
			}
		}

		return '';
	}

	public function render_without_layout( $template = null, $args = array() ) {
		parent::render_without_layout( $template, $args );

		return $this->render_options();
	}

	public function render_options(): string {
		$required = $this->block_type->get_required_val();
		$default  = $this->args['default'] ?? array();
		$is_array_like_string = static function ( $value ) {
			if ( ! is_string( $value ) ) {
				return false;
			}

			$value = trim( $value );

			return '[' === substr( $value, 0, 1 ) && ']' === substr( $value, -1 );
		};

		$this->add_attribute( 'class', 'jet-form-builder__field checkboxes-field checkradio-field' );
		$this->add_attribute( 'class', $this->args['class_name'] );
		$this->add_attribute( 'required', $required );
		$dynamic_default = null;

		if (
			is_string( $default ) && (
				jet_form_builder()->regexp->has_macro( $default ) ||
				$is_array_like_string( $default )
			)
		) {
			$dynamic_default = $default;
		} elseif ( is_array( $default ) ) {
			$normalized_default = array_values( $default );
			$single_default     = $normalized_default[0] ?? '';

			if (
				1 === count( $normalized_default ) &&
				is_string( $single_default ) &&
				'[' === substr( trim( $single_default ), 0, 1 )
			) {
				$dynamic_default = $single_default;
			} else {
				$dynamic_default = wp_json_encode( $normalized_default );
			}
		}

		if (
			is_string( $dynamic_default ) && (
				jet_form_builder()->regexp->has_macro( $dynamic_default ) ||
				$is_array_like_string( $dynamic_default )
			)
		) {
			wp_enqueue_script( \Jet_Form_Builder\Blocks\Dynamic_Value::HANDLE );
			$this->add_attribute( 'data-default-val', $dynamic_default );
			$this->mark_default_literal();
		}

		$this->args['_jfb_data_attrs'] = array_merge(
			$this->args['_jfb_data_attrs'] ?? array(),
			\JFB_Modules\Option_Field\Selection_Limit::get_attributes( $this->args, $this->get_name() )
		);

		$auto_update_attrs = Html_Attributes_Injector::render_data_attributes( $this->args );
		$auto_update_attrs = $auto_update_attrs ? ' ' . $auto_update_attrs : '';

		$check_mark_attr = $this->get_check_mark() ? ' data-jfb-checkbox-mark' : '';
		$html            = '<div class="jet-form-builder__fields-group checkradio-wrap" data-jfb-sync' . $check_mark_attr . $auto_update_attrs . '>';

		if ( ! empty( $this->args['field_options'] ) ) {
			foreach ( $this->args['field_options'] as $value => $option ) {
				$html .= $this->render_option( $value, $option );
			}
		}

		if ( ! empty( $this->args['custom_option']['allow'] ) ) {
			$html .= $this->render_custom_option();
		}

		$html .= '</div>';
		$this->reset_attributes();

		return $html;
	}

	public function render_option( $value, $option ): string {
		$default = $this->args['default'] ?? array();

		if ( is_array( $option ) ) {
			$val   = $option['value'] ?? $value;
			$label = $option['label'] ?? $val;
			$keep_commas = ! empty( $option['keep_commas'] );
		} else {
			$val   = $value;
			$label = $option;
			$keep_commas = false;
		}

		$html = '<div class="jet-form-builder__field-wrap checkboxes-wrap checkradio-wrap">';

		$attrs = array(
			array( 'type', 'checkbox' ),
			array( 'name', esc_attr( $this->block_type->get_field_name() . $this->get_name_suffix() ) ),
			array( 'value', esc_attr( $val ) ),
			array( 'data-field-name', esc_attr( $this->args['name'] ) ),
			array( 'checked', in_array( (string) $val, $default, true ) ? 'checked' : '' ),
			array(
				'data-calculate',
				( is_array( $option ) && isset( $option['calculate'] ) && '' !== $option['calculate'] )
					? esc_attr( $option['calculate'] )
					: '',
			),
		);

		if ( $keep_commas ) {
			$attrs[] = array( 'data-keep-commas', '1' );
		}

		$item = sprintf(
			'<label class="jet-form-builder__field-label for-checkbox">
			<input %1$s %2$s><span>%3$s</span></label>',
			Builder_Helper::attrs( $attrs ),
			$this->get_attributes_string_save(),
			$this->get_check_mark() . $this->neutralize_generated_option_label( wp_kses_post( $label ) )
		);

		$html .= apply_filters(
			'jet-form-builder/render/checkbox-field/option',
			$item,
			$val,
			$option,
			$this
		);

		$html .= '</div>';

		return $html;
	}

	protected function render_custom_option(): string {
		$html        = '<div class="jet-form-builder__field-wrap checkboxes-wrap checkradio-wrap custom-option">';
		$has_options = ! empty( $this->args['field_options'] );

		$name     = esc_attr( $this->block_type->get_field_name() . $this->get_name_suffix() );
		$checkbox = sprintf(
			'<input %1$s %2$s value="">',
			Builder_Helper::attrs(
				array(
					array( 'type', 'checkbox' ),
					array( 'checked', $has_options ? 'checked' : '' ),
					array( 'data-field-name', esc_attr( $this->args['name'] ) ),
					array( 'data-custom', 1 ),
				)
			),
			$this->get_attributes_string_save()
		);

		$input = sprintf(
			'<input %s>',
			Builder_Helper::attrs(
				array(
					array( 'type', 'text' ),
					array( 'name', $name ),
					array( 'data-field-name', esc_attr( $this->args['name'] ) ),
					array( 'class', 'jet-form-builder__field text-field' ),
				)
			)
		);

		/**
		 * @since 3.2.0
		 */
		$item_template = apply_filters(
			'jet-form-builder/render/checkbox-field/custom-option',
			sprintf(
				'<label class="jet-form-builder__field-label for-checkbox">%1$s<span>%2$s</span><label>',
				$checkbox,
				$this->get_check_mark() . $input
			)
		);

		$custom_label = $this->args['custom_option']['label'] ?? '';
		$custom_label = $custom_label ?: __( '+ Add New', 'jet-form-builder' );

		$button = sprintf(
			'<button type="button" class="add-custom-option">%1$s<template>%2$s</template></button>',
			$custom_label,
			$html . $item_template . '</div>'
		);

		if ( ! $has_options ) {
			return $html . $item_template . '</div>' . $html . $button . '</div>';
		}

		$html .= $button . '</div>';

		return $html;
	}

	public function get_name_suffix(): string {
		return (
			count( $this->args['field_options'] ) > 1
			|| ! empty( $this->args['custom_option']['allow'] )
		) ? '[]' : '';
	}

	/**
	 * @see \Jet_Form_Builder\Blocks\Render\Calculated_Field_Render::get_fields_label_tag
	 *
	 * @return string
	 */
	protected function get_fields_label_tag(): string {
		return 'div';
	}

}
