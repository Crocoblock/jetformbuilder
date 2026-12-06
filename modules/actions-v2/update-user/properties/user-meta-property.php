<?php


namespace JFB_Modules\Actions_V2\Update_User\Properties;

use Jet_Form_Builder\Actions\Methods\Abstract_Modifier;
use Jet_Form_Builder\Actions\Methods\Base_Object_Property;
use Jet_Form_Builder\Actions\Methods\Object_Dynamic_Property;
use Jet_Form_Builder\Classes\Tools;
use JFB_Compatibility\Jet_Engine\User_Repeater_Separate_Fields;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

class User_Meta_Property extends Base_Object_Property implements Object_Dynamic_Property {

	private static $restricted_meta;

	/**
	 * @since 3.1.6
	 */
	const RESTRICT_META_KEYS = array(
		'use_ssl',
		'dismissed_wp_pointers',
		'session_tokens',
	);

	protected $meta = array();

	public function get_id(): string {
		return 'user_meta';
	}

	public function get_label(): string {
		return __( 'User Meta', 'jet-form-builder' );
	}

	public function is_supported( string $key, $value ): bool {
		return ! self::is_restricted_key( $key );
	}

	/**
	 * @param mixed $key Meta key; a value that is not a scalar is never a restricted key.
	 */
	public static function is_restricted_key( $key ): bool {
		return is_scalar( $key ) && Tools::meta_key_matches_any( (string) $key, self::get_restricted_keys() );
	}

	public function do_before( string $key, $value, Abstract_Modifier $modifier ) {
		if ( ! Tools::is_repeater_val( $value ) ) {
			$this->meta[ $key ] = $value;

			return;
		}

		$this->meta[ $key ] = Tools::prepare_repeater_value( $value, $modifier->fields_map );
	}

	public function do_after( Abstract_Modifier $modifier ) {
		foreach ( $this->meta as $key => $value ) {
			$user_id = (int) $modifier->source_arr['ID'];

			update_user_meta( $user_id, $key, $value );

			// Mirror the value actually persisted (after sanitizers and short-circuit filters),
			// not the submitted one.
			$stored_value = get_user_meta( $user_id, $key, true );

			User_Repeater_Separate_Fields::sync( $user_id, $key, $stored_value, self::get_restricted_keys() );
		}
	}

	/**
	 * @since 3.1.6
	 */
	public static function get_restricted_keys(): array {
		if ( is_array( self::$restricted_meta ) ) {
			return self::$restricted_meta;
		}

		global $wpdb;

		self::$restricted_meta = apply_filters(
			'jet-form-builder/user-modifier/restricted-meta-keys',
			array_merge(
				array(
					$wpdb->get_blog_prefix() . 'user_level',
					$wpdb->get_blog_prefix() . 'capabilities',
					$wpdb->prefix . 'user-settings',
					$wpdb->prefix . 'user-settings-time',
					$wpdb->prefix . 'dashboard_quick_press_last_post_id',
				),
				self::RESTRICT_META_KEYS
			)
		);

		return self::$restricted_meta;
	}

}
