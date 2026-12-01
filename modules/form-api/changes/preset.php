<?php

namespace JFB_Modules\Form_Api\Changes;

use JFB_Modules\Form_Api\Errors;
use JFB_Modules\Form_Api\Profiles\Attribute_Rules;
use JFB_Modules\Form_Api\Site\Site_Schema;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Form preset (`_jf_preset`): prefill fields from a user, post, term or a saved form record.
 *
 * API form: { source, from?, query_var?, taxonomy?, map?, restricted? }.
 * - user: from current_user | queried_user | query_var; map { field: property }.
 * - post: from current_post | query_var; map.
 * - term: from current_term | query_var (+ taxonomy); map.
 * - form_record: query_var holds the record ID; fields are matched by name, so there is no map.
 *
 * Map values are properties from SOURCES, or:
 * - `meta:<key>` (user, post, term): a meta key of that object, stored as { prop: <source>_meta, key };
 * - `terms:<taxonomy>` (post): term IDs of the post in that taxonomy, stored as { prop: post_terms, key }.
 * Keys that look private are refused (see Site_Schema::is_sensitive_key()).
 *
 * Values are resolved by JetFormBuilder at render time under its own access checks;
 * the API never reads or returns them.
 *
 * `restricted` (native "Restrict access"): absent or true keeps JetFormBuilder's access checks.
 * An existing `restricted: false` opt-out is shown as `restricted: false` and kept, but the API
 * never turns the checks off itself; that stays a decision made in the editor.
 */
final class Preset {

	const SOURCES = array(
		'user'        => array(
			'from'  => array( 'current_user', 'queried_user', 'query_var' ),
			'props' => array( 'ID', 'user_login', 'user_email', 'display_name', 'first_name', 'last_name', 'nickname', 'description', 'user_url', 'user_nicename', 'user_registered', 'roles' ),
		),
		'post'        => array(
			'from'  => array( 'current_post', 'query_var' ),
			'props' => array( 'ID', 'post_title', 'post_excerpt', 'post_content', 'post_name', 'post_status', 'post_type', 'post_date', 'post_author', 'post_parent', 'menu_order', 'post_thumb' ),
		),
		'term'        => array(
			'from'  => array( 'current_term', 'query_var' ),
			'props' => array( 'term_id', 'name', 'slug', 'description', 'parent', 'taxonomy', 'count' ),
		),
		'form_record' => array(
			'from'  => array( 'query_var' ),
			'props' => array(),
		),
	);

	const KEYS = array( 'source', 'from', 'query_var', 'taxonomy', 'map', 'restricted' );

	/**
	 * Property => kind of value, for target checks.
	 */
	const PROPERTY_KINDS = array(
		'ID'              => 'id',
		'term_id'         => 'id',
		'post_author'     => 'id',
		'post_parent'     => 'id',
		'parent'          => 'id',
		'menu_order'      => 'number',
		'count'           => 'number',
		'terms'           => 'term_ids',
		'roles'           => 'list',
		'post_thumb'      => 'media_id',
		'user_email'      => 'email',
		'user_url'        => 'url',
		'user_login'      => 'short_text',
		'display_name'    => 'short_text',
		'first_name'      => 'short_text',
		'last_name'       => 'short_text',
		'nickname'        => 'short_text',
		'user_nicename'   => 'short_text',
		'post_title'      => 'short_text',
		'post_name'       => 'short_text',
		'post_status'     => 'short_text',
		'post_type'       => 'short_text',
		'name'            => 'short_text',
		'slug'            => 'short_text',
		'taxonomy'        => 'short_text',
		'user_registered' => 'datetime_text',
		'post_date'       => 'datetime_text',
		'post_excerpt'    => 'long_text',
		'post_content'    => 'long_text',
		'description'     => 'long_text',
	);

	/**
	 * Kind of value => targets: block name, or "jet-forms/text-field:<field_type>".
	 */
	const TARGETS = array(
		'id'            => array( 'jet-forms/number-field', 'jet-forms/hidden-field', 'jet-forms/text-field:text', 'jet-forms/select-field', 'jet-forms/radio-field' ),
		'email'         => array( 'jet-forms/text-field:email', 'jet-forms/hidden-field' ),
		'short_text'    => array( 'jet-forms/text-field:text', 'jet-forms/textarea-field', 'jet-forms/hidden-field' ),
		'long_text'     => array( 'jet-forms/textarea-field', 'jet-forms/wysiwyg-field', 'jet-forms/hidden-field', 'jet-forms/text-field:text' ),
		'term_ids'      => array( 'jet-forms/select-field', 'jet-forms/radio-field', 'jet-forms/checkbox-field', 'jet-forms/hidden-field' ),
		'list'          => array( 'jet-forms/select-field', 'jet-forms/radio-field', 'jet-forms/checkbox-field', 'jet-forms/hidden-field' ),
		'number'        => array( 'jet-forms/number-field', 'jet-forms/range-field', 'jet-forms/hidden-field', 'jet-forms/text-field:text' ),
		'url'           => array( 'jet-forms/text-field:url', 'jet-forms/text-field:text', 'jet-forms/hidden-field' ),
		'datetime_text' => array( 'jet-forms/text-field:text', 'jet-forms/hidden-field' ),
		'media_id'      => array( 'jet-forms/media-field', 'jet-forms/hidden-field', 'jet-forms/number-field' ),
	);

	/**
	 * Media field settings as JetFormBuilder resolves them: value_format counts only with insert_attachment.
	 */
	public static function media_format( array $attrs ): string {
		return empty( $attrs['insert_attachment'] ) ? 'url' : (string) ( $attrs['value_format'] ?? 'url' );
	}

	/**
	 * Whether a value stored in a format fills the target field, following how JetFormBuilder
	 * converts preset values (dates from timestamps only for date/datetime fields, media by
	 * value_format, checkbox from lists only).
	 *
	 * @param array    $stored  { format, value_format?, sub_fields? } from Site_Schema::stored_format().
	 * @param string   $block   Target block name.
	 * @param array    $attrs   Target attributes.
	 * @param string[] $inner   Inner field names of a repeater target.
	 *
	 * @return array|null [ severity, message ] or null when it fits.
	 */
	public static function stored_issue( array $stored, string $block, array $attrs, array $inner = array() ) {
		$short  = str_replace( array( 'jet-forms/', '-field' ), '', $block );
		$format = $stored['format'] ?? 'scalar';
		$multi  = in_array( $block, array( 'jet-forms/checkbox-field' ), true );
		switch ( $format ) {
			case 'map':
				return array( 'error', 'JetEngine stores this checkbox as { option: "true"/"false" }, so nothing would be selected. Turn on "Save as array" for this JetEngine field first.' );
			case 'list':
				if ( $multi ) {
					return null;
				}
				return in_array( $block, array( 'jet-forms/select-field', 'jet-forms/radio-field', 'jet-forms/hidden-field' ), true )
					? array( 'warning', "Several values are stored; a {$short} field shows only the first one." )
					: array( 'error', 'Several values are stored; use a checkbox field.' );
			case 'timestamp':
				if ( in_array( $block, array( 'jet-forms/date-field', 'jet-forms/datetime-field' ), true ) ) {
					return null;
				}
				return array( 'warning', "The date is stored as a Unix timestamp; a {$short} field shows the raw number. Use a date or datetime field." );
			case 'Y-m-d':
				return in_array( $block, array( 'jet-forms/datetime-field', 'jet-forms/time-field' ), true ) ? array( 'error', 'A date (Y-m-d) does not fill a datetime or time field. Use a date field.' ) : null;
			case 'Y-m-d\TH:i':
				return in_array( $block, array( 'jet-forms/date-field', 'jet-forms/time-field' ), true ) ? array( 'error', 'A date and time does not fill a date or time field. Use a datetime field.' ) : null;
			case 'H:i':
				return in_array( $block, array( 'jet-forms/date-field', 'jet-forms/datetime-field' ), true ) ? array( 'error', 'A time does not fill a date field. Use a time field.' ) : null;
			case 'true_false':
				return 'jet-forms/checkbox-field' === $block ? array( 'error', 'A switcher stores "true"/"false"; use a switcher field.' ) : null;
			case 'media':
			case 'gallery':
				$stored_as = (string) ( $stored['value_format'] ?? 'id' );
				if ( 'jet-forms/media-field' !== $block ) {
					return 'both' === $stored_as ? array( 'error', 'The file is stored as { id, url }; only a media field with value_format "both" can show it.' ) : null;
				}
				$field_as = self::media_format( $attrs );
				$fits     = 'id' === $stored_as ? in_array( $field_as, array( 'id', 'ids' ), true ) : $field_as === $stored_as;
				if ( $fits ) {
					return null;
				}
				$need = 'url' === $stored_as ? 'value_format "url" (or insert_attachment off)' : 'insert_attachment on and value_format ' . ( 'id' === $stored_as ? '"id" or "ids"' : '"both"' );
				return array( 'error', "JetEngine stores this file as {$stored_as}; the media field needs {$need}." );
			case 'repeater':
				if ( 'jet-forms/repeater-field' !== $block ) {
					return array( 'error', 'A JetEngine repeater fills only a repeater field.' );
				}
				$missing = array_diff( $inner, (array) ( $stored['sub_fields'] ?? array() ) );
				return $missing ? array( 'warning', 'Inner fields ' . implode( ', ', $missing ) . ' have no matching JetEngine sub-field (' . implode( ', ', (array) ( $stored['sub_fields'] ?? array() ) ) . ') and stay empty. Name inner fields like the sub-fields.' ) : null;
		}

		return in_array( $block, array( 'jet-forms/repeater-field', 'jet-forms/media-field' ), true )
			? array( 'warning', "The stored format is not known; check that the {$short} field shows it." )
			: null;
	}

	/**
	 * Native map rule for an API map value, or null when the value is not valid for the source.
	 *
	 * @param mixed $prop API map value.
	 */
	public static function parse_prop( string $source, $prop ) {
		if ( ! is_string( $prop ) || ! isset( self::SOURCES[ $source ] ) ) {
			return null;
		}
		if ( in_array( $prop, self::SOURCES[ $source ]['props'], true ) ) {
			return array( 'prop' => $prop );
		}
		if ( 'form_record' !== $source && 0 === strpos( $prop, 'meta:' ) ) {
			$key = substr( $prop, 5 );

			return preg_match( Site_Schema::KEY_PATTERN, $key ) && ! Site_Schema::is_sensitive_key( $key )
				? array(
					'prop' => "{$source}_meta",
					'key'  => $key,
				)
				: null;
		}
		if ( 'post' === $source && 0 === strpos( $prop, 'terms:' ) ) {
			$taxonomy = substr( $prop, 6 );

			return taxonomy_exists( $taxonomy )
				? array(
					'prop' => 'post_terms',
					'key'  => $taxonomy,
				)
				: null;
		}

		return null;
	}

	/**
	 * API map value for a stored rule, or null when the rule is outside the profile.
	 *
	 * @param mixed $rule Stored fields_map entry.
	 */
	private static function rule_to_prop( string $source, $rule ) {
		if ( ! is_array( $rule ) || ! is_string( $rule['prop'] ?? null ) || array_diff( array_keys( $rule ), array( 'prop', 'key' ) ) ) {
			return null;
		}
		$prop = $rule['prop'];
		$key  = $rule['key'] ?? '';
		if ( in_array( $prop, self::SOURCES[ $source ]['props'], true ) ) {
			// The editor may leave an empty key behind after switching the property.
			return '' === $key ? $prop : null;
		}
		if ( ! is_string( $key ) || '' === $key ) {
			return null;
		}
		$value = "{$source}_meta" === $prop ? "meta:{$key}" : ( 'post_terms' === $prop ? "terms:{$key}" : null );

		$parsed = null === $value ? null : self::parse_prop( $source, $value );

		return $parsed && $prop === $parsed['prop'] && $key === $parsed['key'] ? $value : null;
	}

	/**
	 * Meta keys a preset in API form reads, grouped by object type.
	 *
	 * @return string[]
	 */
	public static function meta_keys( array $preset ): array {
		$keys = array();
		foreach ( (array) ( $preset['map'] ?? array() ) as $prop ) {
			if ( is_string( $prop ) && 0 === strpos( $prop, 'meta:' ) ) {
				$keys[] = substr( $prop, 5 );
			}
		}

		return array_values( array_unique( $keys ) );
	}

	/**
	 * Whether a property may fill a field of the given block (and text field type).
	 *
	 * @return string|null Null when allowed, otherwise the list of allowed targets.
	 */
	public static function target_issue( string $prop, string $block, string $field_type, array $attrs = array() ) {
		$kind = self::PROPERTY_KINDS[ 0 === strpos( $prop, 'terms:' ) ? 'terms' : $prop ] ?? null;
		if ( null === $kind ) {
			// meta:<key>: checked against its stored format by the validator.
			return null;
		}
		if ( 'media_id' === $kind && 'jet-forms/media-field' === $block && ! in_array( self::media_format( $attrs ), array( 'id', 'ids' ), true ) ) {
			return 'a media field with insert_attachment on and value_format "id" or "ids" (it is an attachment ID), hidden, number';
		}
		$target  = 'jet-forms/text-field' === $block ? "{$block}:{$field_type}" : $block;
		$allowed = self::TARGETS[ $kind ];

		return in_array( $target, $allowed, true )
			? null
			: implode(
				', ',
				array_map(
					function ( $item ) {
						return str_replace( array( 'jet-forms/', '-field', ':' ), array( '', '', ' ' ), $item );
					},
					$allowed
				)
			);
	}

	/**
	 * @return array Issues; empty when the API-form preset is valid in isolation.
	 */
	public static function check( $preset, string $path ): array {
		if ( ! is_array( $preset ) || array_diff( array_keys( $preset ), self::KEYS ) ) {
			return array( Errors::issue( 'invalid_value', 'Expected { source, from?, query_var?, taxonomy?, map?, restricted? }.', $path ) );
		}
		if ( array_key_exists( 'restricted', $preset ) && ! is_bool( $preset['restricted'] ) ) {
			return array( Errors::issue( 'invalid_value', 'restricted must be a boolean.', "{$path}.restricted" ) );
		}

		$source = $preset['source'] ?? null;
		if ( ! is_string( $source ) || ! isset( self::SOURCES[ $source ] ) ) {
			return array( Errors::issue( 'invalid_value', 'source must be one of: ' . implode( ', ', array_keys( self::SOURCES ) ), "{$path}.source" ) );
		}

		$issues = array();
		$from   = $preset['from'] ?? self::SOURCES[ $source ]['from'][0];
		if ( ! in_array( $from, self::SOURCES[ $source ]['from'], true ) ) {
			$issues[] = Errors::issue( 'invalid_value', 'from must be one of: ' . implode( ', ', self::SOURCES[ $source ]['from'] ), "{$path}.from" );
		}
		if ( 'query_var' === $from && ( ! is_string( $preset['query_var'] ?? null ) || ! preg_match( Attribute_Rules::FIELD_NAME_PATTERN, $preset['query_var'] ) ) ) {
			$issues[] = Errors::issue( 'invalid_value', 'query_var must be a lowercase name.', "{$path}.query_var" );
		}
		if ( 'query_var' !== $from && isset( $preset['query_var'] ) ) {
			$issues[] = Errors::issue( 'invalid_value', 'query_var is used only with from: query_var.', "{$path}.query_var" );
		}

		if ( 'term' === $source && 'query_var' === $from ) {
			if ( ! is_string( $preset['taxonomy'] ?? null ) || ! taxonomy_exists( $preset['taxonomy'] ) ) {
				$issues[] = Errors::issue( 'invalid_value', 'taxonomy must be a registered taxonomy.', "{$path}.taxonomy" );
			}
		} elseif ( isset( $preset['taxonomy'] ) ) {
			$issues[] = Errors::issue( 'invalid_value', 'taxonomy is used only by a term preset from query_var.', "{$path}.taxonomy" );
		}

		if ( 'form_record' === $source ) {
			if ( isset( $preset['map'] ) ) {
				$issues[] = Errors::issue( 'invalid_value', 'A form record preset fills fields by name; it has no map.', "{$path}.map" );
			}
			return $issues;
		}

		$map = $preset['map'] ?? null;
		if ( ! is_array( $map ) || ! $map || count( $map ) > 30 || array_values( $map ) === $map ) {
			$issues[] = Errors::issue( 'invalid_value', 'map must be an object { field_name: property } with 1-30 entries.', "{$path}.map" );
			return $issues;
		}
		foreach ( $map as $field => $prop ) {
			if ( null !== self::parse_prop( $source, $prop ) ) {
				continue;
			}
			if ( is_string( $prop ) && 0 === strpos( $prop, 'meta:' ) && Site_Schema::is_sensitive_key( substr( $prop, 5 ) ) ) {
				$issues[] = Errors::issue( 'sensitive_meta_key', 'This meta key looks private (password, token, session, capabilities, card data). A preset cannot read it.', "{$path}.map.{$field}" );
				continue;
			}
			$extra    = 'post' === $source ? ', meta:<key>, terms:<taxonomy>' : ', meta:<key>';
			$issues[] = Errors::issue( 'invalid_value', 'Property must be one of: ' . implode( ', ', self::SOURCES[ $source ]['props'] ) . $extra . ' (meta key: letters, digits, _ - . : ; taxonomy: a registered one; see get-site-schema).', "{$path}.map.{$field}" );
		}

		return $issues;
	}

	public static function to_stored( array $preset ): array {
		$source = $preset['source'];

		if ( 'form_record' === $source ) {
			$stored = array(
				'enabled'          => true,
				'from'             => 'form_record',
				'record_query_var' => $preset['query_var'],
			);
		} else {
			$stored = array(
				'enabled'        => true,
				'from'           => $source,
				"{$source}_from" => $preset['from'] ?? self::SOURCES[ $source ]['from'][0],
				'fields_map'     => array(),
			);
			if ( 'query_var' === $stored[ "{$source}_from" ] ) {
				$stored['query_var'] = $preset['query_var'];
				if ( 'term' === $source ) {
					$stored['term_taxonomy'] = $preset['taxonomy'];
				}
			}
			foreach ( $preset['map'] as $field => $prop ) {
				$stored['fields_map'][ $field ] = self::parse_prop( $source, $prop );
			}
		}
		if ( false === ( $preset['restricted'] ?? null ) ) {
			$stored['restricted'] = false;
		}

		return $stored;
	}

	/**
	 * @return array|null API form; null when no preset is enabled; [ 'opaque' => true ] when it uses unsupported settings.
	 */
	public static function to_authoring( array $stored ) {
		if ( empty( $stored['enabled'] ) ) {
			return null;
		}

		$source = $stored['from'] ?? null;
		if ( ! is_string( $source ) || ! isset( self::SOURCES[ $source ] ) || ! is_bool( $stored['restricted'] ?? true ) ) {
			return array( 'opaque' => true );
		}

		if ( 'form_record' === $source ) {
			$query_var = $stored['record_query_var'] ?? null;
			if (
				array_diff( array_keys( $stored ), array( 'enabled', 'from', 'record_query_var', 'fields_map', 'restricted' ) )
				|| ! empty( $stored['fields_map'] )
				|| ! is_string( $query_var )
				|| ! preg_match( Attribute_Rules::FIELD_NAME_PATTERN, $query_var )
			) {
				return array( 'opaque' => true );
			}
			$preset = array(
				'source'    => 'form_record',
				'from'      => 'query_var',
				'query_var' => $query_var,
			);
		} else {
			$known = array( 'enabled', 'from', "{$source}_from", 'query_var', 'fields_map', 'restricted' );
			if ( 'term' === $source ) {
				$known[] = 'term_taxonomy';
			}
			$from = $stored[ "{$source}_from" ] ?? self::SOURCES[ $source ]['from'][0];
			if ( array_diff( array_keys( $stored ), $known ) || ! in_array( $from, self::SOURCES[ $source ]['from'], true ) ) {
				return array( 'opaque' => true );
			}

			$map = array();
			foreach ( (array) ( $stored['fields_map'] ?? array() ) as $field => $rule ) {
				$prop = self::rule_to_prop( $source, $rule );
				if ( null === $prop ) {
					return array( 'opaque' => true );
				}
				$map[ $field ] = $prop;
			}

			$preset = array(
				'source' => $source,
				'from'   => $from,
				'map'    => $map,
			);
			if ( 'query_var' === $from ) {
				$preset['query_var'] = (string) ( $stored['query_var'] ?? '' );
				if ( 'term' === $source ) {
					$preset['taxonomy'] = (string) ( $stored['term_taxonomy'] ?? '' );
				}
			}
		}
		if ( false === ( $stored['restricted'] ?? true ) ) {
			$preset['restricted'] = false;
		}

		return $preset;
	}

	/**
	 * A preset that loads the data an "update" action of this form writes back, so the edit form
	 * opens with the current values: Update User → current user; Insert Post with ID → the post
	 * from the URL; Insert Term with term_id → the term from the URL. Password targets are skipped.
	 *
	 * @return array|null { preset, why } or null when the form has no such action.
	 */
	public static function suggest( array $actions ) {
		foreach ( $actions as $action ) {
			$type     = (string) ( $action['type'] ?? '' );
			$settings = (array) ( $action['settings'][ $type ] ?? array() );
			$map      = (array) ( $settings['fields_map'] ?? array() );
			$preset   = null;

			if ( 'update_user' === $type ) {
				$names = array( 'email' => 'user_email' );
				$props = array();
				foreach ( $map as $field => $target ) {
					if ( in_array( $target, array( 'ID', 'password', 'confirm_password', 'compare_password', 'role' ), true ) ) {
						continue;
					}
					$props[ $field ] = $names[ $target ] ?? ( in_array( $target, self::SOURCES['user']['props'], true ) ? $target : "meta:{$target}" );
				}
				$preset = array(
					'source' => 'user',
					'from'   => 'current_user',
					'map'    => $props,
				);
				$why    = 'Update User writes these fields back to the current user; this preset loads the current values first.';
			} elseif ( 'insert_post' === $type && in_array( 'ID', $map, true ) ) {
				$names = array( '_thumbnail_id' => 'post_thumb' );
				$props = array();
				foreach ( $map as $field => $target ) {
					// The ID field already gets the ID from the URL or the page.
					if ( in_array( $target, array( 'ID', 'post_date_gmt', 'comment_status', 'post_status' ), true ) ) {
						continue;
					}
					if ( 0 === strpos( (string) $target, 'jet_tax__' ) ) {
						$props[ $field ] = 'terms:' . substr( $target, 9 );
					} else {
						$props[ $field ] = $names[ $target ] ?? ( in_array( $target, self::SOURCES['post']['props'], true ) ? $target : "meta:{$target}" );
					}
				}
				$preset = array(
					'source'    => 'post',
					'from'      => 'query_var',
					'query_var' => 'post_id',
					'map'       => $props,
				);
				$why    = 'Insert/Update Post updates the post whose ID is submitted; this preset loads that post (ID from ?post_id=) so the form opens with its current values. Adjust query_var to the link you use.';
			} elseif ( 'insert_term' === $type && in_array( 'term_id', $map, true ) ) {
				$props = array();
				foreach ( $map as $field => $target ) {
					if ( 'term_id' !== $target ) {
						$props[ $field ] = in_array( $target, array( 'name', 'slug', 'parent' ), true ) ? $target : "meta:{$target}";
					}
				}
				$preset = array(
					'source'    => 'term',
					'from'      => 'query_var',
					'query_var' => 'term_id',
					'taxonomy'  => str_replace( 'jet_tax__', '', (string) ( $settings['taxonomy'] ?? '' ) ),
					'map'       => $props,
				);
				$why    = 'Insert/Update Term updates the term whose ID is submitted; this preset loads it from ?term_id=.';
			}

			if ( $preset && $preset['map'] ) {
				return array(
					'preset' => $preset,
					'why'    => $why . ' Fields with a literal default must lose it, and a hidden field that receives a value needs field_value "manual_input" with an empty hidden_value.',
				);
			}
		}

		return null;
	}

	/**
	 * Risks of a preset in API form.
	 */
	public static function risks( array $preset ): array {
		$risks = array();
		if ( 'query_var' === ( $preset['from'] ?? null ) ) {
			$risks[] = 'preset_from_url';
		}
		if ( false === ( $preset['restricted'] ?? null ) ) {
			$risks[] = 'preset_access_check_off';
		}
		if ( self::meta_keys( $preset ) ) {
			$risks[] = 'preset_reads_meta';
		}

		return $risks;
	}

	/**
	 * Plain-language explanation of a stored preset for the person who reviews the plan:
	 * where the ID comes from, what fills which field, who gets the values, what can go wrong
	 * and how to check it by hand. The agent shows it before saving.
	 */
	public static function explain( array $stored ): array {
		$preset = self::to_authoring( $stored );

		if ( null === $preset ) {
			return array(
				'summary'       => 'No preset: fields are not prefilled.',
				'check_by_hand' => array( 'Open the form page and check that fields start empty or with their defaults.' ),
			);
		}
		if ( ! empty( $preset['opaque'] ) ) {
			return array(
				'summary'       => 'The preset uses settings the API does not describe. It is kept as it is.',
				'check_by_hand' => array( 'Open the form in the editor (Preset settings) and review it there.' ),
			);
		}

		$source  = $preset['source'];
		$from    = $preset['from'];
		$var     = $preset['query_var'] ?? '';
		$off     = false === ( $preset['restricted'] ?? null );
		$fromurl = 'query_var' === $from;

		$id_from = array(
			'current_user' => 'the logged-in visitor',
			'queried_user' => 'the user whose author page is open',
			'current_post' => 'the post or page the form is shown on',
			'current_term' => 'the category or term archive the form is shown on',
			'query_var'    => "the URL parameter ?{$var}=<ID>, where anyone can type any ID",
		)[ $from ];

		$access = array(
			'user'        => 'Only that user themself and users who can edit users (administrators). Guests get empty fields.',
			'post'        => 'Only the post author and users who can edit others\' posts (editors, administrators). Guests get empty fields.',
			'term'        => 'Only users who can edit terms of the taxonomy ' . ( $fromurl ? '"' . ( $preset['taxonomy'] ?? '' ) . '"' : '"category" (JetFormBuilder checks this taxonomy for the current term)' ) . '. Guests and subscribers get empty fields.',
			'form_record' => 'Only records of this same form. Administrators and users with the form records capability see any of them; a logged-in visitor sees only their own records. Guests get empty fields.',
		)[ $source ];

		if ( 'form_record' === $source ) {
			$fields = array( 'Every field whose name matches a field saved in the record gets the saved value. Password fields are never filled.' );
		} else {
			$fields = array();
			foreach ( $preset['map'] as $field => $prop ) {
				$fields[] = "{$field} ← {$prop}";
			}
		}

		$dangers = array();
		if ( $off ) {
			$dangers[] = 'Access checks are OFF ("Restrict access" was switched off in the editor). Anyone who opens the page gets these values, including guests.' . ( $fromurl ? ' With the ID in the URL, this exposes the data of any ID they try.' : '' );
		}
		if ( $fromurl ) {
			$dangers[] = "The ID comes from the URL, so a visitor can try other IDs (?{$var}=1, 2, 3 ...). Only the access check stops them from seeing other people's data.";
		}
		if ( 'user' === $source && 'current_user' !== $from ) {
			$dangers[] = 'User properties include the email address and login. An administrator who opens the page for another user sees that user\'s data in the form, and submitting it may act on that data.';
		}
		if ( 'form_record' === $source ) {
			$dangers[] = 'Records hold what visitors submitted (names, emails, phones). Staff with the records capability can open any record of this form by changing the ID.';
			$dangers[] = 'Fields are matched by name: after a field is renamed, older records no longer fill it.';
		}
		$meta = 'form_record' === $source ? array() : self::meta_keys( $preset );
		if ( $meta ) {
			$dangers[] = 'Meta fields (' . implode( ', ', $meta ) . ') hold whatever a plugin or a person stored there, not only what the field name suggests. The value is put into the page for everyone who passes the access check. Make sure these keys hold nothing private.';
		}
		if ( ! $fromurl && ! $off ) {
			$dangers[] = 'The ID is not taken from the URL, so visitors cannot switch to someone else\'s data.';
		}
		if ( $fromurl ) {
			$dangers[] = 'Safer option when visitors should see only their own data: take the ID from the current user or the current post instead of the URL.';
		}

		$check = array( 'Open the page with the form while logged in as an administrator' . ( $fromurl ? " and add ?{$var}=<a real ID>" : '' ) . '. The fields should be filled.' );
		if ( $fromurl || 'queried_user' === $from ) {
			$check[] = 'Open the same URL in a private window (not logged in). The fields must stay empty.';
			$check[] = 'Log in as an ordinary user (for example a subscriber) and open the URL with an ID that belongs to someone else. The fields must stay empty.';
		} else {
			$check[] = 'Open the page in a private window (not logged in) and check what a guest sees.';
		}
		if ( $meta ) {
			$check[] = 'Compare each prefilled meta field (' . implode( ', ', $meta ) . ') with the value you see on that ' . $source . ' in WordPress. Arrays, dates and media are shown the way the plugin stored them.';
		}
		if ( $off ) {
			$check[] = 'Decide whether "Restrict access" should be switched back on in the editor (Preset settings).';
		}

		return array(
			'summary'       => sprintf( 'Fields are prefilled from %s; the ID comes from %s.', 'form_record' === $source ? 'a saved record of this form' : "a {$source}", $id_from ),
			'fields'        => $fields,
			'access_check'  => $off ? 'off' : 'on',
			'who_sees'      => $off ? 'Everyone who opens the page.' : $access,
			'dangers'       => $dangers,
			'check_by_hand' => $check,
		);
	}
}
