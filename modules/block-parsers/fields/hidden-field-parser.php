<?php


namespace JFB_Modules\Block_Parsers\Fields;

use Jet_Form_Builder\Blocks\Types\Hidden_Field;
use Jet_Form_Builder\Classes\Security\Submitter_Identity;
use Jet_Form_Builder\Classes\Tools;
use JFB_Modules\Block_Parsers\Field_Data_Parser;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

class Hidden_Field_Parser extends Field_Data_Parser {

	/**
	 * Whether the value can come from data that visitors write: the request,
	 * a preset source, post/user meta, the referer... False only for a value
	 * the form author set (Manual Input, static value or the field's own
	 * Default Value), computed on the server.
	 *
	 * @var bool
	 */
	protected $value_from_source = true;

	public function type() {
		return 'hidden-field';
	}

	/**
	 * @return mixed
	 * @throws \Jet_Form_Builder\Blocks\Exceptions\Render_Empty_Field
	 */
	public function get_response() {
		$this->value_from_source = true;

		if ( $this->settings['render'] ?? true ) {
			return $this->value;
		}

		if ( Submitter_Identity::is_replaying() ) {
			return $this->get_replayed_value();
		}

		return $this->compute_value();
	}

	/**
	 * A replay (confirmation link, payment return) runs in the request of
	 * whoever opens the link. The record already holds the value computed on
	 * the server at submit time; a value computed now from a source would
	 * come from that person's query string, Referer, cookies or preset.
	 *
	 * Only the form author's own value (Manual Input, or its fallback to a
	 * plain Default Value) is taken from the form again: it does not depend
	 * on the request and keeps its provenance, so an HTML e-mail keeps the
	 * author's markup as on a regular submission.
	 *
	 * @return mixed
	 * @throws \Jet_Form_Builder\Blocks\Exceptions\Render_Empty_Field
	 */
	private function get_replayed_value() {
		if ( 'manual_input' === ( $this->settings['field_value'] ?? '' ) ) {
			$value = $this->compute_value();

			if ( ! $this->value_from_source && ! Tools::is_empty( $value ) ) {
				return $value;
			}
		}

		$this->value_from_source = true;

		return $this->value;
	}

	/**
	 * @return mixed
	 * @throws \Jet_Form_Builder\Blocks\Exceptions\Render_Empty_Field
	 */
	private function compute_value() {
		$value = $this->compute_server_value();

		if ( is_null( $value ) ) {
			// Falls back to the value sent by the browser.
			return $this->value;
		}

		return $value;
	}

	/**
	 * The value the server itself puts into the field, with the provenance
	 * kept in $value_from_source.
	 *
	 * @return mixed Null when the field has no computed value.
	 * @throws \Jet_Form_Builder\Blocks\Exceptions\Render_Empty_Field
	 */
	private function compute_server_value() {
		/** @var Hidden_Field $hidden_type */
		$hidden_type = clone jet_form_builder()->blocks->get_field_by_name( $this->type() );

		$hidden_type->set_rendering( false );
		// the exception will never be thrown
		$hidden_type->set_block_data( $this->settings );
		$hidden_type->set_preset();

		if ( ! isset( $hidden_type->block_attrs['field_value'] ) ) {
			return null;
		}

		// Provenance of the value actually returned, including the fallback
		// to a preset default when the chosen source is empty.
		$this->value_from_source = $hidden_type->is_default_from_source();

		return $hidden_type->block_attrs['field_value'];
	}

	/**
	 * The value the form author configured for this field, computed again on
	 * the server (Manual Input, a static value, the current user, the post
	 * the form is on...), whatever the browser sent. Lets an action tell a
	 * value the author placed in a rendered hidden field from one a visitor
	 * typed into the request.
	 *
	 * Sources that read the submit request itself (URL parameter, referer,
	 * a random string) and a field without a computed value give no
	 * trusted value.
	 *
	 * @return mixed Null when there is no trusted value.
	 */
	public function get_server_value() {
		$source = $this->settings['field_value'] ?? '';

		if (
			empty( $this->settings['_static_value'] )
			&& ( ! is_string( $source ) || in_array( $source, array( 'query_var', 'referer_url', 'random_string' ), true ) )
		) {
			return null;
		}

		$from_source = $this->value_from_source;

		try {
			$value = $this->compute_server_value();
		} catch ( \Exception $exception ) {
			$value = null;
		} finally {
			$this->value_from_source = $from_source;
		}

		return Tools::is_empty( $value ) ? null : $value;
	}

	public function is_value_from_source(): bool {
		return $this->value_from_source;
	}


}
