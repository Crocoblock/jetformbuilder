<?php


namespace JFB_Modules\Actions_V2\Insert_Post\Properties;

use Jet_Form_Builder\Actions\Methods\Abstract_Modifier;
use Jet_Form_Builder\Actions\Methods\Base_Object_Property;
use JFB_Modules\Actions_V2\Insert_Post\Traits\Field_Source_Trait;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

class Post_Author_Property extends Base_Object_Property {

	use Field_Source_Trait;

	public function get_id(): string {
		return 'post_author';
	}

	public function get_label(): string {
		return __( 'Post Author', 'jet-form-builder' );
	}

	/**
	 * An author sent by a form field is visitor data. It is used when it
	 * comes from the form author:
	 *
	 * - a select, radio or checkbox with options the author typed in: one of
	 *   those options;
	 * - a hidden field: the value the server computes for it (the current
	 *   user, Manual Input, a static value...), whatever the browser sent.
	 *
	 * From any other field, or when a hidden field comes back with another
	 * value, it is used only when it is empty, the submitter's own ID, or the
	 * submitter may edit posts of other users. Otherwise it is ignored: a new
	 * post belongs to the submitter, an updated post keeps its author.
	 *
	 * @param string            $key
	 * @param mixed             $value
	 * @param Abstract_Modifier $modifier
	 */
	public function do_before( string $key, $value, Abstract_Modifier $modifier ) {
		$field = method_exists( $modifier, 'get_current_field_name' ) ? $modifier->get_current_field_name() : '';

		if ( '' !== $field && ! $this->is_allowed_field_author( $value, $field, $modifier ) ) {
			return;
		}

		parent::do_before( $key, $value, $modifier );
	}

	/**
	 * @param mixed             $value    Submitted author.
	 * @param string            $field    Form field name.
	 * @param Abstract_Modifier $modifier
	 *
	 * @return bool
	 */
	protected function is_allowed_field_author( $value, string $field, Abstract_Modifier $modifier ): bool {
		$allowed = is_scalar( $value ) && $this->is_trusted_author( (string) $value, $field, $modifier );

		/**
		 * Whether a post author sent by a form field may be used.
		 *
		 * @since 3.6.9
		 *
		 * @param bool   $allowed Empty value, the submitter's own ID, an author the form author offered, or any user when the submitter may edit posts of other users.
		 * @param mixed  $value   Submitted author.
		 * @param string $field   Form field name.
		 */
		return (bool) apply_filters( 'jet-form-builder/insert-post/allow-field-author', $allowed, $value, $field );
	}

	/**
	 * @param string            $value
	 * @param string            $field
	 * @param Abstract_Modifier $modifier
	 *
	 * @return bool
	 */
	protected function is_trusted_author( string $value, string $field, Abstract_Modifier $modifier ): bool {
		$value = trim( $value );

		if ( '' === $value || ! ctype_digit( $value ) ) {
			// An empty value leaves the default author. Anything but a user ID is not a valid author.
			return '' === $value;
		}

		$user_id = (int) $value;
		$options = $this->get_manual_options( $field );

		if ( is_array( $options ) && in_array( $value, $options, true ) ) {
			return true;
		}

		if (
			0 === $user_id
			|| ( is_user_logged_in() && get_current_user_id() === $user_id )
			|| $this->is_server_hidden_value( $value, $field )
		) {
			return true;
		}

		return $this->can_for_post_type( 'edit_others_posts', $modifier );
	}
}
