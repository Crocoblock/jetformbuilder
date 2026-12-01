<?php

namespace JFB_Modules\Form_Api\Site;

use JFB_Modules\Form_Api\Errors;
use JFB_Modules\Post_Type\Module as Post_Type_Module;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Read-only reference of the site structure for authoring: public post types and taxonomies,
 * the meta keys of posts, terms and users, and a title search for published posts and terms
 * (to get IDs for a redirect page, an option source or a preset).
 *
 * Only names, labels and IDs are returned, never meta values. Meta keys come from:
 * - `registered`: register_meta();
 * - `jetengine`:  JetEngine meta boxes;
 * - `in_use`:     keys found on recent objects of that type (not registered anywhere);
 * - anything added with the `jet-form-builder/form-api/site-schema/meta-keys` filter.
 * Keys that look private (passwords, tokens, sessions, capabilities) are never listed and
 * cannot be used in presets, see `is_sensitive_key()`.
 */
final class Site_Schema {

	const SECTIONS = array( 'post_types', 'taxonomies', 'user' );

	/** Meta keys returned per object. */
	const MAX_KEYS = 100;

	/** Recent objects looked at for keys in use. */
	const SAMPLE = 200;

	const MAX_FOUND = 20;

	/**
	 * Key form usable in a preset: letters, digits, _ - . :, optionally starting with "_".
	 */
	const KEY_PATTERN = '/^_?[A-Za-z0-9][A-Za-z0-9_\-.:]{0,190}$/';

	const SENSITIVE_PATTERN = '/(passw|password|passwd|pass_?phrase|pwd|token|secret|session|nonce|salt|oauth|auth[_-]?(key|code|token)|api[_-]?key|private[_-]?key|capabilit|user_level|activation[_-]?key|totp|2fa|otp_|recovery[_-]?code|card_?(number|num|last_?4|exp|cvc|cvv|brand)|cvv|cvc|iban|ssn\b)/i';

	/**
	 * WordPress user settings stored as user meta: not user data, so not listed as in use.
	 */
	const USER_INTERNAL_PATTERN = '/^(rich_editing|syntax_highlighting|comment_shortcuts|admin_color|use_ssl|show_admin_bar_front|show_welcome_panel|locale|dismissed_wp_pointers|default_password_nag|primary_blog|source_domain|community-events-location|nav_menu_recently_edited|enable_custom_fields|closedpostboxes_|metaboxhidden_|meta-box-order_|screen_layout_|manage.*columnshidden|edit_.*_per_page|.*_per_page$|user-settings|persisted_preferences|dashboard_quick_press_last_post_id|elementor_|jet_|dismissed_|icl_|wpml|woocommerce_admin_|wc_last_active|jetpack_|videopress|rtladminbar|trp_|infinite_scrolling|ehp_)/i';

	/**
	 * @return array|\WP_Error
	 */
	public static function get( array $input ) {
		$find     = $input['find'] ?? null;
		$sections = isset( $input['sections'] ) ? array_values( array_intersect( self::SECTIONS, (array) $input['sections'] ) ) : ( null === $find ? self::SECTIONS : array() );
		$result   = array();

		if ( isset( $input['post_type'] ) && ! self::viewable_post_type( (string) $input['post_type'] ) ) {
			return Errors::make( 'invalid_input', 'post_type must be a public post type; call get-site-schema without it to see them.' );
		}
		if ( isset( $input['taxonomy'] ) && ! self::public_taxonomy( (string) $input['taxonomy'] ) ) {
			return Errors::make( 'invalid_input', 'taxonomy must be a public taxonomy; call get-site-schema without it to see them.' );
		}

		if ( in_array( 'post_types', $sections, true ) ) {
			$result['post_types'] = array();
			foreach ( self::post_types( $input['post_type'] ?? null ) as $type ) {
				$result['post_types'][] = array(
					'name'         => $type->name,
					'label'        => $type->label,
					'hierarchical' => (bool) $type->hierarchical,
					'taxonomies'   => array_values( array_filter( get_object_taxonomies( $type->name ), array( self::class, 'public_taxonomy' ) ) ),
					'meta'         => self::keys( 'post', $type->name ),
				);
			}
		}
		if ( in_array( 'taxonomies', $sections, true ) ) {
			$result['taxonomies'] = array();
			foreach ( self::taxonomies( $input['taxonomy'] ?? null ) as $taxonomy ) {
				$result['taxonomies'][] = array(
					'name'         => $taxonomy->name,
					'label'        => $taxonomy->label,
					'hierarchical' => (bool) $taxonomy->hierarchical,
					'post_types'   => array_values( array_filter( (array) $taxonomy->object_type, array( self::class, 'viewable_post_type' ) ) ),
					'meta'         => self::keys( 'term', $taxonomy->name ),
				);
			}
		}
		if ( in_array( 'user', $sections, true ) ) {
			$result['user'] = array( 'meta' => self::keys( 'user', '' ) );
		}

		if ( null !== $find ) {
			$found = self::find( (array) $find );
			if ( is_wp_error( $found ) ) {
				return $found;
			}
			$result['found'] = $found;
		}

		$result['notes'] = array(
			'Only names and labels are returned, never stored values.',
			'Preset map values: meta:<key> reads a meta key of the preset object (user, post or term); terms:<taxonomy> fills term IDs of the post. Keys marked in_use were found on existing content but are not registered: confirm with the user what they hold.',
			'Options of select, radio and checkbox fields: field_options_from posts with field_options_post_type, or terms with field_options_tax, using names from this reference.',
			'Keys that look private (passwords, tokens, sessions, capabilities) are not listed and cannot be used in presets.',
		);

		return $result;
	}

	/**
	 * Meta keys known for an object type, sensitive keys excluded.
	 *
	 * @param string $object_type post | term | user.
	 * @param string $subtype     Post type or taxonomy; empty for users.
	 *
	 * @return array[] { key, label?, type?, source }
	 */
	public static function keys( string $object_type, string $subtype ): array {
		static $cache = array();
		if ( ! isset( $cache[ "{$object_type}|{$subtype}" ] ) ) {
			$cache[ "{$object_type}|{$subtype}" ] = self::collect_keys( $object_type, $subtype );
		}

		return $cache[ "{$object_type}|{$subtype}" ];
	}

	private static function collect_keys( string $object_type, string $subtype ): array {
		$keys = array();
		$add  = function ( string $key, string $source, string $label = '', string $type = '', array $format = array() ) use ( &$keys, $object_type ) {
			if ( isset( $keys[ $key ] ) || ! preg_match( self::KEY_PATTERN, $key ) || self::is_sensitive_key( $key ) ) {
				return;
			}
			if ( 'in_use' === $source && ( is_protected_meta( $key, $object_type ) || ( 'user' === $object_type && self::is_user_internal( $key ) ) ) ) {
				return;
			}
			$keys[ $key ] = array_filter(
				array(
					'key'    => $key,
					'label'  => $label,
					'type'   => $type,
					'source' => $source,
				),
				'strlen'
			);
			if ( $format ) {
				$keys[ $key ]['stored_as'] = $format;
			}
		};

		$registered = get_registered_meta_keys( $object_type, $subtype );
		if ( '' !== $subtype ) {
			$registered += get_registered_meta_keys( $object_type, '' );
		}
		foreach ( $registered as $key => $args ) {
			if ( is_protected_meta( $key, $object_type ) || ( 'user' === $object_type && self::is_user_internal( (string) $key ) ) ) {
				continue;
			}
			$add( (string) $key, 'registered', (string) ( $args['description'] ?? '' ), (string) ( $args['type'] ?? '' ) );
		}

		foreach ( self::jetengine_fields( $object_type, $subtype ) as $field ) {
			$add( (string) $field['name'], 'jetengine', (string) ( $field['title'] ?? '' ), (string) ( $field['type'] ?? '' ), self::stored_format( $field ) );
		}

		/**
		 * Filters extra meta keys for the site reference (for example ACF or another fields plugin).
		 * Return items { key, label?, type? }; they are listed with source "plugin".
		 *
		 * @param array  $extra       Items to add.
		 * @param string $object_type post | term | user.
		 * @param string $subtype     Post type or taxonomy; empty for users.
		 */
		foreach ( (array) apply_filters( 'jet-form-builder/form-api/site-schema/meta-keys', array(), $object_type, $subtype ) as $item ) {
			if ( is_array( $item ) && is_string( $item['key'] ?? null ) ) {
				$add( $item['key'], 'plugin', (string) ( $item['label'] ?? '' ), (string) ( $item['type'] ?? '' ) );
			}
		}

		foreach ( self::form_written( $object_type )[ $subtype ] ?? array() as $key => $written ) {
			/* translators: 1: form ID, 2: field name. */
			$add( (string) $key, 'form_action', sprintf( 'written by form #%1$d from field "%2$s"', $written['form_id'], $written['field'] ), '', array_diff_key( $written, array_flip( array( 'form_id', 'field' ) ) ) );
		}

		foreach ( self::keys_in_use( $object_type, $subtype ) as $key ) {
			$add( (string) $key, 'in_use' );
		}

		$keys = array_values( $keys );
		if ( count( $keys ) > self::MAX_KEYS ) {
			$keys   = array_slice( $keys, 0, self::MAX_KEYS );
			$keys[] = array( 'truncated' => true );
		}

		return $keys;
	}

	/**
	 * Whether a key is listed for any of the given subtypes (empty list: any public one).
	 *
	 * @param string   $object_type post | term | user.
	 * @param string[] $subtypes    Post types or taxonomies.
	 */
	public static function is_known_key( string $key, string $object_type, array $subtypes = array() ): bool {
		if ( 'user' === $object_type ) {
			$subtypes = array( '' );
		} elseif ( ! $subtypes ) {
			$subtypes = 'post' === $object_type
				? wp_list_pluck( self::post_types( null ), 'name' )
				: wp_list_pluck( self::taxonomies( null ), 'name' );
		}
		foreach ( $subtypes as $subtype ) {
			if ( in_array( $key, array_column( self::keys( $object_type, (string) $subtype ), 'key' ), true ) ) {
				return true;
			}
		}

		return false;
	}

	public static function is_sensitive_key( string $key ): bool {
		global $wpdb;
		$plain = 0 === strpos( $key, $wpdb->base_prefix ) ? substr( $key, strlen( $wpdb->base_prefix ) ) : $key;

		return (bool) preg_match( self::SENSITIVE_PATTERN, $key )
			|| in_array( ltrim( $plain, '_' ), array( 'capabilities', 'user_level', 'session_tokens', 'application_passwords' ), true )
			|| (bool) preg_match( '/^[0-9]+_(capabilities|user_level)$/', $plain );
	}

	public static function viewable_post_type( $name ): bool {
		return is_string( $name )
			&& post_type_exists( $name )
			&& is_post_type_viewable( $name )
			&& ! in_array( $name, array( 'attachment', Post_Type_Module::SLUG ), true );
	}

	public static function public_taxonomy( $name ): bool {
		$taxonomy = is_string( $name ) ? get_taxonomy( $name ) : false;

		return $taxonomy && $taxonomy->public && 'post_format' !== $name;
	}

	/**
	 * @return \WP_Post_Type[]
	 */
	private static function post_types( $only ): array {
		$types = get_post_types( array( 'public' => true ), 'objects' );

		return array_values(
			array_filter(
				$types,
				function ( $type ) use ( $only ) {
					return self::viewable_post_type( $type->name ) && ( null === $only || $only === $type->name );
				}
			)
		);
	}

	/**
	 * @return \WP_Taxonomy[]
	 */
	private static function taxonomies( $only ): array {
		return array_values(
			array_filter(
				get_taxonomies( array( 'public' => true ), 'objects' ),
				function ( $taxonomy ) use ( $only ) {
					return self::public_taxonomy( $taxonomy->name ) && ( null === $only || $only === $taxonomy->name );
				}
			)
		);
	}

	private static function is_user_internal( string $key ): bool {
		global $wpdb;

		return 0 === strpos( $key, $wpdb->base_prefix ) || (bool) preg_match( self::USER_INTERNAL_PATTERN, $key );
	}

	/**
	 * How JetEngine stores a field (decides which form fields it can prefill).
	 *
	 * @return array { format, value_format?, sub_fields? }
	 */
	public static function stored_format( array $field ): array {
		$type = (string) ( $field['type'] ?? '' );
		switch ( $type ) {
			case 'date':
			case 'datetime-local':
				return array( 'format' => ! empty( $field['is_timestamp'] ) ? 'timestamp' : ( 'date' === $type ? 'Y-m-d' : 'Y-m-d\\TH:i' ) );
			case 'time':
				return array( 'format' => 'H:i' );
			case 'checkbox':
				return array( 'format' => ! empty( $field['is_array'] ) ? 'list' : 'map' );
			case 'select':
			case 'posts':
				return array( 'format' => ! empty( $field['is_multiple'] ) ? 'list' : 'scalar' );
			case 'media':
				return array(
					'format'       => 'media',
					'value_format' => (string) ( $field['value_format'] ?? 'id' ),
				);
			case 'gallery':
				return array(
					'format'       => 'gallery',
					'value_format' => (string) ( $field['value_format'] ?? 'id' ),
				);
			case 'switcher':
				return array( 'format' => 'true_false' );
			case 'repeater':
				return array(
					'format'     => 'repeater',
					'sub_fields' => array_values( array_filter( array_map( 'strval', array_column( (array) ( $field['repeater-fields'] ?? array() ), 'name' ) ), 'strlen' ) ),
				);
			case 'wysiwyg':
				return array( 'format' => 'html' );
		}

		return array( 'format' => 'scalar' );
	}

	/**
	 * Stored format of a meta key for any of the subtypes (empty: any public one), or null when unknown.
	 *
	 * @param string   $object_type post | term | user.
	 * @param string[] $subtypes    Post types or taxonomies.
	 *
	 * @return array|null
	 */
	public static function meta_format( string $key, string $object_type, array $subtypes = array() ) {
		if ( 'user' === $object_type ) {
			$subtypes = array( '' );
		} elseif ( ! $subtypes ) {
			$subtypes = 'post' === $object_type
				? wp_list_pluck( self::post_types( null ), 'name' )
				: wp_list_pluck( self::taxonomies( null ), 'name' );
		}
		foreach ( $subtypes as $subtype ) {
			foreach ( self::jetengine_fields( $object_type, (string) $subtype ) as $field ) {
				if ( $key === $field['name'] ) {
					return self::stored_format( $field );
				}
			}
		}
		foreach ( $subtypes as $subtype ) {
			$written = self::form_written( $object_type )[ (string) $subtype ][ $key ] ?? null;
			if ( $written ) {
				return array_diff_key( $written, array_flip( array( 'form_id', 'field' ) ) );
			}
		}

		return null;
	}

	/**
	 * Meta keys that JetFormBuilder actions of forms on this site write, with the format the
	 * writing form field produces (checkbox → list, date → Y-m-d or timestamp, media by its
	 * value_format, repeater rows).
	 *
	 * @return array { subtype => { key => { format, value_format?, sub_fields?, form_id, field } } }
	 */
	public static function form_written( string $object_type ): array {
		static $cache = array();
		if ( isset( $cache[ $object_type ] ) ) {
			return $cache[ $object_type ];
		}
		$types = array(
			'user' => array( 'register_user', 'update_user' ),
			'post' => array( 'insert_post' ),
			'term' => array( 'insert_term' ),
		)[ $object_type ] ?? array();
		$found = array();
		if ( ! $types ) {
			return $cache[ $object_type ] = $found; // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found
		}

		global $wpdb;
		$like = array();
		foreach ( $types as $type ) {
			$like[] = $wpdb->prepare( 'pm.meta_value LIKE %s', '%' . $wpdb->esc_like( '"type":"' . $type . '"' ) . '%' );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the LIKE parts are prepared above.
		$ids = $wpdb->get_col( "SELECT pm.post_id FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_jf_actions' AND p.post_status IN ('publish','draft','pending','private') AND (" . implode( ' OR ', $like ) . ') ORDER BY pm.post_id DESC LIMIT 50' );

		foreach ( $ids as $form_id ) {
			$post = get_post( (int) $form_id );
			if ( ! $post ) {
				continue;
			}
			$model  = \JFB_Modules\Form_Api\Spec\Model::load( $post );
			$blocks = array();
			\JFB_Modules\Form_Api\Spec\Tree::walk(
				$model->blocks,
				function ( $node ) use ( &$blocks ) {
					if ( is_string( $node['attrs']['name'] ?? null ) && ! isset( $blocks[ $node['attrs']['name'] ] ) ) {
						$blocks[ $node['attrs']['name'] ] = $node;
					}
				}
			);
			foreach ( $model->actions as $action ) {
				$type = (string) ( $action['type'] ?? '' );
				if ( ! in_array( $type, $types, true ) ) {
					continue;
				}
				foreach ( self::written_pairs( $type, (array) ( $action['settings'][ $type ] ?? array() ) ) as $pair ) {
					list( $field, $key, $subtype ) = $pair;
					if ( isset( $found[ $subtype ][ $key ] ) || ! isset( $blocks[ $field ] ) || ! preg_match( self::KEY_PATTERN, $key ) || self::is_sensitive_key( $key ) ) {
						continue;
					}
					$found[ $subtype ][ $key ] = array_merge(
						self::field_format( $blocks[ $field ] ),
						array(
							'form_id' => (int) $form_id,
							'field'   => $field,
						)
					);
				}
			}
		}

		return $cache[ $object_type ] = $found; // phpcs:ignore Squiz.PHP.DisallowMultipleAssignments.Found
	}

	/**
	 * [ form_field, meta_key, subtype ] written by one action.
	 */
	private static function written_pairs( string $type, array $settings ): array {
		$pairs = array();
		switch ( $type ) {
			case 'register_user':
				foreach ( (array) ( $settings['meta_fields_map'] ?? array() ) as $field => $key ) {
					$pairs[] = array( (string) $field, (string) $key, '' );
				}
				break;
			case 'update_user':
				foreach ( (array) ( $settings['fields_map'] ?? array() ) as $field => $target ) {
					if ( ! in_array( $target, array_merge( \JFB_Modules\Form_Api\Profiles\Action_Profiles::USER_PROPS, array( 'role' ) ), true ) ) {
						$pairs[] = array( (string) $field, (string) $target, '' );
					}
				}
				break;
			case 'insert_post':
				foreach ( (array) ( $settings['fields_map'] ?? array() ) as $field => $target ) {
					if ( ! in_array( $target, \JFB_Modules\Form_Api\Profiles\Action_Profiles::POST_PROPS, true ) && 0 !== strpos( (string) $target, 'jet_tax__' ) ) {
						$pairs[] = array( (string) $field, (string) $target, (string) ( $settings['post_type'] ?? 'post' ) );
					}
				}
				break;
			case 'insert_term':
				foreach ( (array) ( $settings['fields_map'] ?? array() ) as $field => $target ) {
					if ( ! in_array( $target, array( 'term_id', 'name', 'slug', 'parent' ), true ) ) {
						$pairs[] = array( (string) $field, (string) $target, str_replace( 'jet_tax__', '', (string) ( $settings['taxonomy'] ?? '' ) ) );
					}
				}
				break;
		}

		return $pairs;
	}

	/**
	 * Format a JetFormBuilder field submits (what an action stores as meta).
	 */
	private static function field_format( array $node ): array {
		$attrs = (array) ( $node['attrs'] ?? array() );
		switch ( $node['blockName'] ?? '' ) {
			case 'jet-forms/checkbox-field':
				return array( 'format' => 'list' );
			case 'jet-forms/date-field':
				return array( 'format' => ! empty( $attrs['is_timestamp'] ) ? 'timestamp' : 'Y-m-d' );
			case 'jet-forms/datetime-field':
				return array( 'format' => ! empty( $attrs['is_timestamp'] ) ? 'timestamp' : 'Y-m-d\\TH:i' );
			case 'jet-forms/time-field':
				return array( 'format' => 'H:i' );
			case 'jet-forms/media-field':
				return array(
					'format'       => 'media',
					'value_format' => \JFB_Modules\Form_Api\Changes\Preset::media_format( $attrs ),
				);
			case 'jet-forms/repeater-field':
				$inner = array();
				\JFB_Modules\Form_Api\Spec\Tree::walk(
					$node['innerBlocks'] ?? array(),
					function ( $child ) use ( &$inner ) {
						if ( is_string( $child['attrs']['name'] ?? null ) ) {
							$inner[] = $child['attrs']['name'];
						}
					}
				);
				return array(
					'format'     => 'repeater',
					'sub_fields' => $inner,
				);
			case 'jet-forms/wysiwyg-field':
				return array( 'format' => 'html' );
		}

		return array( 'format' => 'scalar' );
	}

	private static function jetengine_fields( string $object_type, string $subtype ): array {
		if ( ! function_exists( 'jet_engine' ) || ! isset( jet_engine()->meta_boxes ) || ! method_exists( jet_engine()->meta_boxes, 'get_fields_for_context' ) ) {
			return array();
		}
		$boxes = jet_engine()->meta_boxes;

		if ( 'user' === $object_type ) {
			$groups = array_values( (array) $boxes->get_fields_for_context( 'user' ) );
		} else {
			$groups = array( (array) $boxes->get_fields_for_context( 'post' === $object_type ? 'post_type' : 'taxonomy', $subtype ) );
		}

		$fields = array();
		foreach ( $groups as $group ) {
			foreach ( (array) $group as $field ) {
				if ( ! is_array( $field ) || ! is_string( $field['name'] ?? null )
					|| ! in_array( $field['object_type'] ?? 'field', array( 'field', '' ), true )
					|| 'html' === ( $field['type'] ?? '' ) ) {
					continue;
				}
				$fields[] = $field;
			}
		}

		return $fields;
	}

	/**
	 * Keys stored on the most recent objects of this type. Only keys, never values.
	 *
	 * @return string[]
	 */
	private static function keys_in_use( string $object_type, string $subtype ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		if ( 'post' === $object_type ) {
			$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('auto-draft', 'trash') ORDER BY ID DESC LIMIT %d", $subtype, self::SAMPLE ) );
			$table = $wpdb->postmeta;
			$id    = 'post_id';
		} elseif ( 'term' === $object_type ) {
			$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s ORDER BY term_id DESC LIMIT %d", $subtype, self::SAMPLE ) );
			$table = $wpdb->termmeta;
			$id    = 'term_id';
		} else {
			$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} ORDER BY ID DESC LIMIT %d", self::SAMPLE ) );
			$table = $wpdb->usermeta;
			$id    = 'user_id';
		}
		if ( ! $ids ) {
			return array();
		}
		$ids = implode( ',', array_map( 'intval', $ids ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column names are fixed, IDs are integers.
		$keys = $wpdb->get_col( "SELECT DISTINCT meta_key FROM {$table} WHERE {$id} IN ({$ids}) ORDER BY meta_key LIMIT 300" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return array_map( 'strval', (array) $keys );
	}

	/**
	 * Published posts of a post type, or terms of a taxonomy, by title.
	 *
	 * @return array|\WP_Error
	 */
	private static function find( array $find ) {
		$in       = (string) ( $find['in'] ?? '' );
		$search   = is_string( $find['search'] ?? null ) ? $find['search'] : '';
		$per_page = max( 1, min( self::MAX_FOUND, (int) ( $find['per_page'] ?? 10 ) ) );

		if ( self::viewable_post_type( $in ) ) {
			$query = new \WP_Query(
				array(
					'post_type'           => $in,
					'post_status'         => 'publish',
					's'                   => $search,
					'posts_per_page'      => $per_page,
					'orderby'             => '' === $search ? 'date' : 'relevance',
					'ignore_sticky_posts' => true,
					'no_found_rows'       => true,
					'suppress_filters'    => false,
				)
			);
			$items = array();
			foreach ( $query->posts as $post ) {
				$items[] = array(
					'id'    => (int) $post->ID,
					'title' => $post->post_title,
					'slug'  => $post->post_name,
					'url'   => get_permalink( $post ),
				);
			}

			return array(
				'kind'  => 'post',
				'in'    => $in,
				'items' => $items,
				'note'  => 'Published only. Use the id for redirect_page and similar settings.',
			);
		}

		if ( self::public_taxonomy( $in ) ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $in,
					'search'     => $search,
					'number'     => $per_page,
					'hide_empty' => false,
				)
			);
			if ( is_wp_error( $terms ) ) {
				return Errors::make( 'invalid_input', $terms->get_error_message() );
			}
			$items = array();
			foreach ( $terms as $term ) {
				$items[] = array(
					'id'     => (int) $term->term_id,
					'name'   => $term->name,
					'slug'   => $term->slug,
					'parent' => (int) $term->parent,
					'count'  => (int) $term->count,
				);
			}

			return array(
				'kind'  => 'term',
				'in'    => $in,
				'items' => $items,
			);
		}

		return Errors::make( 'invalid_input', 'find.in must be a public post type (for example page) or a public taxonomy (for example category).' );
	}
}
