<?php


namespace Jet_Form_Builder\Classes\Filters;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

class User_Prop_By_Id_Filter extends Base_Filter {

	/**
	 * Login secrets. The user ID often comes from a form field, i.e. from the
	 * visitor, and the result is sent in an e-mail or a URL.
	 */
	const RESTRICTED_PROPERTIES = array(
		'user_pass',
		'user_activation_key',
		'session_tokens',
	);

	public function get_id(): string {
		return 'user';
	}

	public function callback_args(): array {
		return array( 'user_login' );
	}

	public function apply_macros( $value, ...$args ): string {
		list( $prop ) = $args;

		$user = get_user_by( 'ID', $value );

		if ( ! $user ) {
			return $value;
		}

		/**
		 * User properties and meta keys the `user` macro filter never returns.
		 *
		 * @param string[] $properties
		 */
		$restricted = (array) apply_filters(
			'jet-form-builder/content-filters/user/restricted-properties',
			self::RESTRICTED_PROPERTIES
		);

		$restricted = array_map( array( self::class, 'get_property_key' ), $restricted );

		if ( in_array( self::get_property_key( $prop ), $restricted, true ) ) {
			return '';
		}

		$result = $user->get( $prop );

		// Meta can hold an array or an object, which has no text form.
		return is_scalar( $result ) ? (string) $result : '';
	}

	/**
	 * WordPress reads some meta keys by an old name too. The list repeats the
	 * private WP_User::$back_compat_keys.
	 *
	 * @param mixed $property
	 *
	 * @return mixed The key the value is stored under.
	 */
	private static function get_property_key( $property ) {
		global $wpdb;

		$prefix  = $wpdb->get_blog_prefix();
		$aliases = array(
			'id'                         => 'ID',
			'user_firstname'             => 'first_name',
			'user_lastname'              => 'last_name',
			'user_description'           => 'description',
			'user_level'                 => $prefix . 'user_level',
			$prefix . 'usersettings'     => $prefix . 'user-settings',
			$prefix . 'usersettingstime' => $prefix . 'user-settings-time',
		);

		return is_string( $property ) ? ( $aliases[ $property ] ?? $property ) : $property;
	}
}
