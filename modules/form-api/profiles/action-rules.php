<?php

namespace JFB_Modules\Form_Api\Profiles;

use JFB_Modules\Form_Api\Errors;
use JFB_Modules\Form_Api\Site\Site_Schema;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Value rules for action settings, in the shapes the JetFormBuilder editor stores.
 *
 * Map directions:
 * - `prop_map`   { form_field: target }, target = a listed property, a meta key (rule `meta`) or
 *                `jet_tax__<taxonomy>` (rule `terms`); used by Update User, Insert Post, Insert Term;
 * - `target_map` { target: form_field } with listed targets (Register User fields_map);
 * - `meta_map`   { form_field: meta or option key };
 * - `open_map`   { remote_key: form_field } for remote services (Mailchimp merge tags and similar);
 * - `field_key_map` { form_field: column } for JetEngine CCT fields;
 * - `bool_map`   { form_field: bool } (single_value_as_array).
 * Every rule that names form fields is listed in field_refs(), so the validator checks the fields
 * exist and rename_field rewrites them.
 */
final class Action_Rules {

	const MAP_MAX = 60;

	/**
	 * Meta keys a form must never write or read: WordPress internals and form storage.
	 */
	const FORBIDDEN_META = '/^(_wp_|_edit_|_oembed|_jf_|_jfb_|_elementor|_encloseme|_pingme|_trackbackme)/';

	const FORBIDDEN_TAXONOMIES = array( 'nav_menu', 'link_category', 'post_format', 'wp_theme', 'wp_template_part_area', 'wp_pattern_category' );

	/**
	 * @return array[]|null Issues, or null when the rule type is not an action rule.
	 */
	public static function check( array $rule, $value, string $path ) {
		switch ( $rule['type'] ) {
			case 'prop_map':
				return self::check_map(
					$value,
					$path,
					function ( $field, $target, $where ) use ( $rule ) {
						return array_merge( self::field_issue( $field, $where ), self::target_issue( $rule, $target, $where ) );
					},
					$rule
				);

			case 'target_map':
				return self::check_map(
					$value,
					$path,
					function ( $target, $field, $where ) use ( $rule ) {
						$issues = in_array( $target, $rule['targets'], true ) ? array() : array( self::invalid( $where, 'a key from: ' . implode( ', ', $rule['targets'] ) ) );
						return '' === $field ? $issues : array_merge( $issues, self::field_issue( $field, $where ) );
					},
					$rule
				);

			case 'meta_map':
				return self::check_map(
					$value,
					$path,
					function ( $field, $key, $where ) use ( $rule ) {
						return array_merge( self::field_issue( $field, $where ), self::meta_key_issues( (string) $key, $where, $rule['object'] ?? 'post' ) );
					},
					$rule
				);

			case 'field_key_map':
				return self::check_map(
					$value,
					$path,
					function ( $field, $key, $where ) {
						return array_merge( self::field_issue( $field, $where ), self::key_issue( $key, $where ) );
					},
					$rule
				);

			case 'open_map':
				return self::check_map(
					$value,
					$path,
					function ( $key, $field, $where ) {
						$issues = preg_match( '/^[A-Za-z0-9_\-.:]{1,100}$/', (string) $key ) ? array() : array( self::invalid( $where, 'a key of letters, digits and _ - . :' ) );
						return '' === $field ? $issues : array_merge( $issues, self::field_issue( $field, $where ) );
					},
					$rule
				);

			case 'literal_map':
				return self::check_map(
					$value,
					$path,
					function ( $key, $literal, $where ) {
						$issues = self::key_issue( $key, $where );
						if ( ! is_scalar( $literal ) || strlen( (string) $literal ) > 1000 || false !== strpos( (string) $literal, '<' ) ) {
							$issues[] = self::invalid( $where, 'a plain value up to 1000 characters' );
						}
						return $issues;
					},
					$rule
				);

			case 'bool_map':
				return self::check_map(
					$value,
					$path,
					function ( $field, $flag, $where ) {
						return array_merge( self::field_issue( $field, $where ), is_bool( $flag ) ? array() : array( self::invalid( $where, 'true or false' ) ) );
					},
					$rule
				);

			case 'meta_rows':
				if ( ! is_array( $value ) || ( $value && array_values( $value ) !== $value ) || count( $value ) > 30 ) {
					return array( self::invalid( $path, 'a list of { key, value } (up to 30)' ) );
				}
				$issues = array();
				foreach ( $value as $index => $row ) {
					$where = "{$path}[{$index}]";
					if ( ! is_array( $row ) || array_diff( array_keys( $row ), array( 'key', 'value' ) ) || ! is_string( $row['key'] ?? null ) ) {
						$issues[] = self::invalid( $where, '{ key, value }' );
						continue;
					}
					$issues = array_merge( $issues, self::meta_key_issues( $row['key'], "{$where}.key", $rule['object'] ?? 'post' ) );
					if ( ! is_scalar( $row['value'] ?? '' ) || strlen( (string) ( $row['value'] ?? '' ) ) > 1000 ) {
						$issues[] = self::invalid( "{$where}.value", 'a plain value up to 1000 characters' );
					}
				}
				return $issues;

			case 'roles':
				if ( is_string( $value ) ) {
					$value = '' === $value ? array() : array( $value );
				}
				if ( ! is_array( $value ) || array_values( $value ) !== $value || count( $value ) > 10 ) {
					return array( self::invalid( $path, 'a list of role slugs' ) );
				}
				foreach ( $value as $role ) {
					if ( 'administrator' === $role ) {
						return array( Errors::issue( 'forbidden_role', 'A form cannot give the administrator role.', $path ) );
					}
					if ( ! is_string( $role ) || ! wp_roles()->is_role( $role ) ) {
						return array( self::invalid( $path, 'registered roles: ' . implode( ', ', array_diff( array_keys( wp_roles()->get_names() ), array( 'administrator' ) ) ) ) );
					}
				}
				return array();

			case 'role':
				return is_string( $value ) && ( '' === $value || wp_roles()->is_role( $value ) )
					? array()
					: array( self::invalid( $path, 'a registered role slug' ) );

			case 'messages':
				if ( ! is_array( $value ) || ( $value && array_values( $value ) === $value ) ) {
					return array( self::invalid( $path, 'an object { message_key: text }' ) );
				}
				$issues = array();
				foreach ( $value as $key => $text ) {
					if ( ! in_array( $key, $rule['keys'], true ) ) {
						$issues[] = self::invalid( "{$path}.{$key}", 'a message key from: ' . implode( ', ', $rule['keys'] ) );
					} elseif ( ! is_string( $text ) || strlen( $text ) > 300 || false !== strpos( $text, '<' ) ) {
						$issues[] = self::invalid( "{$path}.{$key}", 'plain text up to 300 bytes' );
					}
				}
				return $issues;

			case 'tax_ref':
				return self::taxonomy_issue( is_string( $value ) && 0 === strpos( $value, 'jet_tax__' ) ? substr( $value, 9 ) : null, $path, '"jet_tax__<taxonomy>"' );

			case 'hook_name':
				return is_string( $value ) && preg_match( '/^[a-z0-9_\-]{1,100}$/D', $value )
					? array()
					: array( self::invalid( $path, 'a hook name of lowercase letters, digits, "_" and "-"' ) );

			case 'numeric_string':
				return ( is_string( $value ) && preg_match( '/^\d{0,9}$/D', $value ) ) || ( is_int( $value ) && $value >= 0 )
					? array()
					: array( self::invalid( $path, 'a whole number as a string, such as "10"' ) );

			case 'field_list':
				if ( ! is_array( $value ) || ( $value && array_values( $value ) !== $value ) || count( $value ) > 20 ) {
					return array( self::invalid( $path, 'a list of field names' ) );
				}
				$issues = array();
				foreach ( $value as $index => $field ) {
					$issues = array_merge( $issues, self::field_issue( $field, "{$path}[{$index}]" ) );
				}
				return $issues;

			case 'string_list':
				if ( ! is_array( $value ) || ( $value && array_values( $value ) !== $value ) || count( $value ) > 50 ) {
					return array( self::invalid( $path, 'a list of strings' ) );
				}
				foreach ( $value as $item ) {
					if ( ! is_string( $item ) || strlen( $item ) > 200 || false !== strpos( $item, '<' ) ) {
						return array( self::invalid( $path, 'plain strings up to 200 bytes' ) );
					}
				}
				return array();

			case 'email_list':
				if ( ! is_string( $value ) || strlen( $value ) > 1000 ) {
					return array( self::invalid( $path, 'comma-separated email addresses' ) );
				}
				foreach ( array_filter( array_map( 'trim', explode( ',', $value ) ), 'strlen' ) as $email ) {
					if ( ! is_email( $email ) ) {
						return array( self::invalid( $path, 'comma-separated email addresses (no macros)' ) );
					}
				}
				return array();

			case 'html_text':
				if ( ! is_string( $value ) || strlen( $value ) > ( $rule['max'] ?? 20000 ) ) {
					return array( self::invalid( $path, 'text up to ' . ( $rule['max'] ?? 20000 ) . ' bytes' ) );
				}
				return wp_kses_post( $value ) === $value ? array() : array( self::invalid( $path, 'HTML allowed in posts (no scripts, styles or event attributes)' ) );

			case 'secret':
				return is_string( $value ) && strlen( $value ) <= 500 && ! preg_match( '/[\r\n<]/', $value )
					? array()
					: array( self::invalid( $path, 'a single-line string up to 500 bytes' ) );

			case 'static_url':
				$issues = Attribute_Rules::check( array( 'type' => 'url' ), $value, $path );
				if ( ! $issues && preg_match( '/%[a-z][a-z0-9_]{0,63}%|\[/', (string) $value ) ) {
					$issues[] = Errors::issue( 'invalid_value', 'The URL must be fixed: no %field% macros or shortcodes, so a visitor cannot choose where the data goes.', $path );
				}
				return $issues;

			case 'post_of_type':
				$post = is_numeric( $value ) ? get_post( (int) $value ) : null;
				return $post && $post->post_type === $rule['post_type'] && 'trash' !== $post->post_status
					? array()
					: array( self::invalid( $path, "the ID of a {$rule['post_type']} post" ) );

			case 'options_page':
				return is_string( $value ) && in_array( $value, self::options_pages(), true )
					? array()
					: array( self::invalid( $path, 'a JetEngine options page slug: ' . implode( ', ', self::options_pages() ) ) );

			case 'cct':
				return is_string( $value ) && in_array( $value, self::ccts(), true )
					? array()
					: array( self::invalid( $path, 'a JetEngine Custom Content Type slug: ' . implode( ', ', self::ccts() ) ) );

			case 'key':
				return self::key_issue( $value, $path );
		}

		return null;
	}

	/**
	 * @return array|null JSON Schema fragment, or null when the rule type is not an action rule.
	 */
	public static function schema( array $rule ) {
		$object = array( 'type' => 'object' );
		switch ( $rule['type'] ) {
			case 'prop_map':
				$targets = $rule['props'];
				$extra   = array();
				if ( ! empty( $rule['meta'] ) ) {
					$extra[] = 'any other string = a ' . ( $rule['object'] ?? 'post' ) . ' meta key (see get-site-schema)';
				}
				if ( ! empty( $rule['terms'] ) ) {
					$extra[] = '"jet_tax__<taxonomy>" = post terms';
				}
				return $object + array( 'description' => '{ form_field: target }. Targets: ' . implode( ', ', $targets ) . ( $extra ? '; ' . implode( '; ', $extra ) : '' ) . '.' );
			case 'target_map':
				return $object + array( 'description' => '{ target: form_field }. Targets: ' . implode( ', ', $rule['targets'] ) . ( ! empty( $rule['required_keys'] ) ? '. Required: ' . implode( ', ', $rule['required_keys'] ) : '' ) . '.' );
			case 'meta_map':
				return $object + array( 'description' => '{ form_field: ' . ( 'option' === ( $rule['object'] ?? '' ) ? 'option key' : 'meta key' ) . ' }' );
			case 'field_key_map':
				return $object + array( 'description' => '{ form_field: column }' );
			case 'open_map':
				return $object + array( 'description' => '{ remote_key: form_field }; remote keys come from the service (list fields, merge tags)' );
			case 'literal_map':
				return $object + array( 'description' => '{ column: fixed value }' );
			case 'bool_map':
				return $object + array( 'description' => '{ form_field: true|false }' );
			case 'meta_rows':
				return array(
					'type'        => 'array',
					'description' => 'Fixed meta rows [{ key, value }]',
				);
			case 'roles':
				return array(
					'type'        => 'array',
					'items'       => array( 'enum' => array_values( array_diff( array_keys( wp_roles()->get_names() ), array( 'administrator' ) ) ) ),
					'description' => 'Role slugs; administrator is never allowed',
				);
			case 'role':
				return array( 'enum' => array_merge( array( '' ), array_keys( wp_roles()->get_names() ) ) );
			case 'messages':
				return $object + array( 'description' => 'Plain-text messages, keys: ' . implode( ', ', $rule['keys'] ) );
			case 'tax_ref':
				return array(
					'type'        => 'string',
					'pattern'     => '^jet_tax__[a-z0-9_\\-]+$',
					'description' => '"jet_tax__<taxonomy>"',
				);
			case 'hook_name':
				return array(
					'type'    => 'string',
					'pattern' => '^[a-z0-9_\\-]{1,100}$',
				);
			case 'numeric_string':
				return array(
					'type'    => 'string',
					'pattern' => '^\\d{0,9}$',
				);
			case 'field_list':
				return array(
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
					'description' => 'Form field names',
				);
			case 'string_list':
				return array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				);
			case 'email_list':
				return array(
					'type'        => 'string',
					'description' => 'Comma-separated email addresses',
				);
			case 'html_text':
				return array(
					'type'        => 'string',
					'description' => 'Text; HTML allowed in posts is accepted',
				);
			case 'secret':
				return array(
					'type'        => 'string',
					'description' => 'Secret: hidden when read; leave it out to keep the stored value',
				);
			case 'static_url':
				return array(
					'type'        => 'string',
					'format'      => 'uri',
					'description' => 'Fixed http(s) URL, no macros; hidden when read',
				);
			case 'post_of_type':
				return array(
					'type'        => 'integer',
					'description' => "ID of a {$rule['post_type']} post",
				);
			case 'options_page':
				return array( 'enum' => self::options_pages() );
			case 'cct':
				return array( 'enum' => self::ccts() );
			case 'key':
				return array(
					'type'    => 'string',
					'pattern' => '^[A-Za-z0-9_\\-]{1,100}$',
				);
		}

		return null;
	}

	/**
	 * Form field names a setting value refers to.
	 *
	 * @return string[]
	 */
	public static function field_refs( array $rule, $value ): array {
		if ( ! is_array( $value ) && ! is_string( $value ) ) {
			return array();
		}
		switch ( $rule['type'] ) {
			case 'field_ref':
				return is_string( $value ) && '' !== $value ? array( $value ) : array();
			case 'field_map':
			case 'prop_map':
			case 'meta_map':
			case 'field_key_map':
			case 'bool_map':
				return is_array( $value ) ? array_map( 'strval', array_keys( $value ) ) : array();
			case 'target_map':
			case 'open_map':
				return is_array( $value ) ? array_values( array_filter( array_map( 'strval', $value ), 'strlen' ) ) : array();
			case 'field_list':
				return is_array( $value ) ? array_map( 'strval', $value ) : array();
		}

		return array();
	}

	/**
	 * The setting value with a field renamed.
	 *
	 * @param mixed $value Stored value.
	 *
	 * @return mixed
	 */
	public static function rename_refs( array $rule, $value, string $old, string $new_name ) {
		switch ( $rule['type'] ) {
			case 'field_ref':
				return $value === $old ? $new_name : $value;
			case 'field_map':
			case 'prop_map':
			case 'meta_map':
			case 'field_key_map':
			case 'bool_map':
				if ( ! is_array( $value ) || ! array_key_exists( $old, $value ) ) {
					return $value;
				}
				$renamed = array();
				foreach ( $value as $key => $item ) {
					$renamed[ $key === $old ? $new_name : $key ] = $item;
				}
				return $renamed;
			case 'target_map':
			case 'open_map':
			case 'field_list':
				if ( ! is_array( $value ) ) {
					return $value;
				}
				foreach ( $value as $key => $item ) {
					if ( $item === $old ) {
						$value[ $key ] = $new_name;
					}
				}
				return $value;
		}

		return $value;
	}

	/**
	 * Issues of a meta key an action writes.
	 *
	 * @param string $object post | user | term | option.
	 */
	public static function meta_key_issues( string $key, string $path, string $object = 'post' ): array {
		if ( ! preg_match( Site_Schema::KEY_PATTERN, $key ) ) {
			return array( self::invalid( $path, 'a meta key of letters, digits and _ - . :' ) );
		}
		if ( Site_Schema::is_sensitive_key( $key ) ) {
			return array( Errors::issue( 'sensitive_meta_key', 'This key looks private (password, token, session, capabilities, card data). A form cannot write it.', $path ) );
		}
		if ( 'option' !== $object && preg_match( self::FORBIDDEN_META, $key ) ) {
			return array( Errors::issue( 'forbidden_meta_key', 'WordPress and JetFormBuilder internal meta cannot be written by a form.', $path ) );
		}
		if ( 'user' === $object && in_array( $key, array( 'use_ssl', 'dismissed_wp_pointers', 'session_tokens', 'roles', 'role' ), true ) ) {
			return array( Errors::issue( 'forbidden_meta_key', 'This user meta cannot be written by a form.', $path ) );
		}

		return array();
	}

	public static function allowed_taxonomy( $taxonomy ): bool {
		$object = is_string( $taxonomy ) ? get_taxonomy( $taxonomy ) : null;

		return $object && $object->show_ui && ! in_array( $taxonomy, self::FORBIDDEN_TAXONOMIES, true ) && 0 !== strpos( $taxonomy, 'wp_' );
	}

	public static function options_pages(): array {
		if ( ! function_exists( 'jet_engine' ) || ! isset( jet_engine()->options_pages ) || ! is_object( jet_engine()->options_pages ) ) {
			return array();
		}

		return array_values( array_map( 'strval', array_keys( (array) ( jet_engine()->options_pages->registered_pages ?? array() ) ) ) );
	}

	public static function ccts(): array {
		if ( ! class_exists( '\Jet_Engine\Modules\Custom_Content_Types\Module' ) ) {
			return array();
		}
		$manager = \Jet_Engine\Modules\Custom_Content_Types\Module::instance()->manager ?? null;

		return $manager && method_exists( $manager, 'get_content_types' ) ? array_values( array_map( 'strval', array_keys( (array) $manager->get_content_types() ) ) ) : array();
	}

	private static function check_map( $value, string $path, callable $item, array $rule ): array {
		if ( ! is_array( $value ) || ( $value && array_values( $value ) === $value ) || count( $value ) > self::MAP_MAX ) {
			return array( self::invalid( $path, 'an object with up to ' . self::MAP_MAX . ' entries' ) );
		}
		$issues = array();
		foreach ( $value as $key => $target ) {
			$issues = array_merge( $issues, $item( (string) $key, $target, "{$path}.{$key}" ) );
		}
		foreach ( (array) ( $rule['required_keys'] ?? array() ) as $required ) {
			if ( '' === (string) ( $value[ $required ] ?? '' ) ) {
				$issues[] = Errors::issue( 'missing_setting', "\"{$required}\" must be mapped to a form field.", "{$path}.{$required}" );
			}
		}
		foreach ( (array) ( $rule['required_targets'] ?? array() ) as $required ) {
			if ( ! in_array( $required, $value, true ) ) {
				$issues[] = Errors::issue( 'missing_setting', "Map a form field to \"{$required}\".", $path );
			}
		}
		if ( 'prop_map' === $rule['type'] ) {
			$fixed = array_intersect( $value, $rule['props'] );
			if ( count( array_unique( $fixed ) ) !== count( $fixed ) ) {
				$issues[] = Errors::issue( 'duplicate_target', 'Each property can be filled by one field only.', $path );
			}
		}

		return $issues;
	}

	private static function target_issue( array $rule, $target, string $path ): array {
		if ( ! is_string( $target ) || '' === $target ) {
			return array( self::invalid( $path, 'a target' ) );
		}
		if ( in_array( $target, (array) ( $rule['forbidden'] ?? array() ), true ) ) {
			return array( Errors::issue( 'forbidden_target', "\"{$target}\" cannot be set from a form field.", $path ) );
		}
		if ( in_array( $target, $rule['props'], true ) ) {
			return array();
		}
		if ( ! empty( $rule['terms'] ) && 0 === strpos( $target, 'jet_tax__' ) ) {
			return self::taxonomy_issue( substr( $target, 9 ), $path, '"jet_tax__<taxonomy>"' );
		}
		if ( ! empty( $rule['meta'] ) ) {
			return self::meta_key_issues( $target, $path, $rule['object'] ?? 'post' );
		}

		return array( self::invalid( $path, 'one of: ' . implode( ', ', $rule['props'] ) ) );
	}

	private static function taxonomy_issue( $taxonomy, string $path, string $form ): array {
		return self::allowed_taxonomy( $taxonomy )
			? array()
			: array( self::invalid( $path, "{$form} with a taxonomy that has an admin screen (not menus, link categories or post formats)" ) );
	}

	private static function field_issue( $field, string $path ): array {
		return is_string( $field ) && preg_match( Attribute_Rules::FIELD_NAME_PATTERN, $field ) ? array() : array( self::invalid( $path, 'a form field name' ) );
	}

	private static function key_issue( $key, string $path ): array {
		return is_string( $key ) && preg_match( '/^[A-Za-z0-9_\-]{1,100}$/D', $key ) ? array() : array( self::invalid( $path, 'a key of letters, digits, "_" and "-"' ) );
	}

	private static function invalid( string $path, string $expected ): array {
		return Errors::issue( 'invalid_value', "Expected {$expected}.", $path );
	}
}
