<?php


namespace JFB_Modules\Actions_V2\Insert_Post\Properties;

use Jet_Form_Builder\Actions\Methods\Abstract_Modifier;
use Jet_Form_Builder\Actions\Methods\Base_Object_Property;
use JFB_Modules\Actions_V2\Insert_Post\Traits\Field_Source_Trait;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

class Post_Status_Property extends Base_Object_Property {

	use Field_Source_Trait;

	public function get_id(): string {
		return 'post_status';
	}

	public function get_label(): string {
		return __( 'Post Status', 'jet-form-builder' );
	}

	public function can_attach( string $key, $value ): bool {
		if ( empty( $value ) || 'from-field' === $value ) {
			return false;
		}
		if ( 'keep-current' === $value ) {
			$this->exclude();

			return false;
		}

		return parent::can_attach( $key, $value );
	}

	/**
	 * A status sent by a form field ("Post Status: Get from the form field",
	 * or a field mapped to Post Status) is visitor data. It is used only when
	 * it is a registered, non-internal status or "trash" (the action offers
	 * "Move to Trash" too) and comes from the form author:
	 *
	 * - a select, radio or checkbox with options the author typed in: one of
	 *   those options;
	 * - a hidden field: the value the server computes for it (Manual Input,
	 *   a static value...), whatever the browser sent.
	 *
	 * From any other field, or when a hidden field comes back with another
	 * value, a status that publishes the post (publish, future) is used only
	 * when the submitter may publish posts of this type, and a hidden field
	 * with another value is not used at all unless the submitter may publish.
	 * Otherwise it is ignored: a new post gets the default status, an updated
	 * post keeps its status. A status from the action settings is not checked.
	 *
	 * @param string            $key
	 * @param mixed             $value
	 * @param Abstract_Modifier $modifier
	 */
	public function do_before( string $key, $value, Abstract_Modifier $modifier ) {
		$field = method_exists( $modifier, 'get_current_field_name' ) ? $modifier->get_current_field_name() : '';

		if ( '' !== $field && ! $this->is_allowed_field_status( $value, $field, $modifier ) ) {
			return;
		}

		parent::do_before( $key, $value, $modifier );
	}

	/**
	 * @param mixed             $value    Submitted status.
	 * @param string            $field    Form field name.
	 * @param Abstract_Modifier $modifier
	 *
	 * @return bool
	 */
	protected function is_allowed_field_status( $value, string $field, Abstract_Modifier $modifier ): bool {
		$statuses = array_merge( get_post_stati( array( 'internal' => false ) ), array( 'trash' ) );
		$allowed  = is_string( $value )
			&& in_array( $value, $statuses, true )
			&& $this->is_trusted_status( $value, $field, $modifier );

		/**
		 * Whether a post status sent by a form field may be used.
		 *
		 * @since 3.6.8.1
		 *
		 * @param bool   $allowed Registered, non-internal status (or "trash") that the form author offered, or that the submitter may set.
		 * @param mixed  $value   Submitted status.
		 * @param string $field   Form field name.
		 */
		return (bool) apply_filters( 'jet-form-builder/insert-post/allow-field-status', $allowed, $value, $field );
	}

	/**
	 * @param string            $value
	 * @param string            $field
	 * @param Abstract_Modifier $modifier
	 *
	 * @return bool
	 */
	protected function is_trusted_status( string $value, string $field, Abstract_Modifier $modifier ): bool {
		$options = $this->get_manual_options( $field );

		if ( is_array( $options ) ) {
			// Only what the form author offered, from anyone.
			return in_array( $value, $options, true );
		}

		if ( $this->is_server_hidden_value( $value, $field ) ) {
			return true;
		}

		// The author set a value for this hidden field and the request carries another one.
		$tampered = null !== $this->get_hidden_server_value( $field );

		if ( ! $tampered && ! in_array( $value, array( 'publish', 'future' ), true ) ) {
			return true;
		}

		return $this->can_for_post_type( 'publish_posts', $modifier );
	}
}
