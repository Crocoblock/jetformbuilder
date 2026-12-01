<?php

namespace JFB_Modules\Form_Api\Profiles;

use JFB_Modules\Form_Api\Errors;
use JFB_Modules\Form_Api\Site\Site_Schema;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Settings of actions without a strict profile ("raw" profile): any registered JetFormBuilder
 * action can be added and configured, its settings are stored as given after structural checks.
 *
 * Such actions get the risk `unprofiled_action` and are listed with every value in the
 * pre-publish check (Review). Secret-looking values are masked when read; the mask cannot be
 * written back.
 */
final class Raw_Settings {

	const MASK       = '__jfb_hidden__';
	const MAX_DEPTH  = 6;
	const MAX_LEAVES = 300;
	const MAX_STRING = 10000;
	const KEY        = '/^[A-Za-z0-9_\-.:@ ]{1,100}$/';

	/**
	 * Plugin folders whose actions may be authored: JetFormBuilder itself, its official add-ons
	 * and the Crocoblock plugins with official JetFormBuilder integrations. Actions of any other
	 * (custom or third-party) plugin stay opaque.
	 */
	const OFFICIAL_PLUGINS = array(
		'jetformbuilder',
		'jet-engine',
		'jet-booking',
		'jet-appointments-booking',
		'jet-form-builder-address-autocomplete',
		'jet-form-builder-colorpicker',
		'jet-form-builder-convertkit-action',
		'jet-form-builder-drag-and-drop-file-upload',
		'jet-form-builder-formless-actions-endpoints',
		'jet-form-builder-hierarchical-select',
		'jet-form-builder-hubspot-action',
		'jet-form-builder-limit-form-responses',
		'jet-form-builder-login-action',
		'jet-form-builder-mailerlite-action',
		'jet-form-builder-mailpoet-action',
		'jet-form-builder-moosend-action',
		'jet-form-builder-paypal-subscriptions',
		'jet-form-builder-pdf',
		'jet-form-builder-save-progress',
		'jet-form-builder-schedule-forms',
		'jet-form-builder-select-autocomplete',
		'jet-form-builder-signature-field',
		'jet-form-builder-stripe-gateway',
		'jet-form-builder-woo-action',
	);

	/**
	 * Plugin folder that defines a class, or '' when it is not inside the plugins directory.
	 */
	public static function plugin_of( $object ): string {
		try {
			$file = ( new \ReflectionClass( $object ) )->getFileName();
		} catch ( \ReflectionException $exception ) {
			return '';
		}
		$base = wp_normalize_path( WP_PLUGIN_DIR ) . '/';
		$file = wp_normalize_path( (string) $file );

		return 0 === strpos( $file, $base ) ? strtok( substr( $file, strlen( $base ) ), '/' ) : '';
	}

	/**
	 * Registered action types of official plugins => labels.
	 *
	 * @return string[]
	 */
	public static function registered(): array {
		$actions = isset( jet_form_builder()->actions ) && method_exists( jet_form_builder()->actions, 'get_actions' ) ? jet_form_builder()->actions->get_actions() : array();
		/**
		 * Filters the plugin folders whose actions the Form API may author.
		 *
		 * @param string[] $plugins Plugin folder names.
		 */
		$official = (array) apply_filters( 'jet-form-builder/form-api/official-action-plugins', self::OFFICIAL_PLUGINS );
		$types    = array();
		foreach ( (array) $actions as $type => $action ) {
			if ( ! is_object( $action ) || ! in_array( self::plugin_of( $action ), $official, true ) ) {
				continue;
			}
			if ( is_string( $type ) && preg_match( '/^[a-z0-9_\-]{1,64}$/', $type ) ) {
				$types[ $type ] = is_object( $action ) && method_exists( $action, 'get_name' ) ? (string) $action->get_name() : $type;
			}
		}

		return $types;
	}

	public static function check( $settings, string $path ): array {
		if ( ! is_array( $settings ) || ( $settings && array_values( $settings ) === $settings ) ) {
			return array( Errors::issue( 'invalid_value', 'settings must be an object.', $path ) );
		}
		$leaves = 0;
		$issues = array();
		self::walk( $settings, $path, 1, $leaves, $issues );
		if ( $leaves > self::MAX_LEAVES ) {
			$issues[] = Errors::issue( 'invalid_value', 'Too many values (more than ' . self::MAX_LEAVES . ').', $path );
		}

		return $issues;
	}

	private static function walk( array $value, string $path, int $depth, int &$leaves, array &$issues ) {
		if ( $depth > self::MAX_DEPTH ) {
			$issues[] = Errors::issue( 'invalid_value', 'Nested deeper than ' . self::MAX_DEPTH . ' levels.', $path );
			return;
		}
		foreach ( $value as $key => $item ) {
			$where = "{$path}.{$key}";
			if ( ! is_int( $key ) && ! preg_match( self::KEY, (string) $key ) ) {
				$issues[] = Errors::issue( 'invalid_value', 'Keys may hold letters, digits, spaces and _ - . : @ (up to 100).', $where );
				continue;
			}
			if ( is_array( $item ) ) {
				self::walk( $item, $where, $depth + 1, $leaves, $issues );
				continue;
			}
			++$leaves;
			if ( self::MASK === $item ) {
				$issues[] = Errors::issue( 'masked_value', 'This value is hidden when read. Leave the setting out to keep it, or give the real value.', $where );
			} elseif ( is_string( $item ) && strlen( $item ) > self::MAX_STRING ) {
				$issues[] = Errors::issue( 'invalid_value', 'Text longer than ' . self::MAX_STRING . ' characters.', $where );
			} elseif ( null !== $item && ! is_scalar( $item ) ) {
				$issues[] = Errors::issue( 'invalid_value', 'Only text, numbers, booleans, lists and objects are allowed.', $where );
			}
		}
	}

	public static function is_secret_key( $key ): bool {
		return is_string( $key ) && ( Site_Schema::is_sensitive_key( $key ) || (bool) preg_match( '/((^|_)(api|key|secret|token|pass|password|apikey)$|webhook|hook_url)/i', $key ) );
	}

	/**
	 * Settings with secret-looking values replaced by the mask.
	 */
	public static function mask( array $settings ): array {
		foreach ( $settings as $key => $value ) {
			if ( is_array( $value ) ) {
				$settings[ $key ] = self::mask( $value );
			} elseif ( self::is_secret_key( $key ) && '' !== $value && null !== $value && false !== $value ) {
				$settings[ $key ] = self::MASK;
			}
		}

		return $settings;
	}

	/**
	 * Setting keys used by this action type in forms on this site (types only, never values),
	 * so the agent sees the stored shape the editor writes.
	 *
	 * @return array { key path => type }
	 */
	public static function shape_on_site( string $type ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows  = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_jf_actions' AND meta_value LIKE %s ORDER BY meta_id DESC LIMIT 20",
				'%' . $wpdb->esc_like( '"type":"' . $type . '"' ) . '%'
			)
		);
		$shape = array();
		foreach ( $rows as $raw ) {
			foreach ( (array) json_decode( (string) $raw, true ) as $action ) {
				if ( is_array( $action ) && ( $action['type'] ?? '' ) === $type && is_array( $action['settings'][ $type ] ?? null ) ) {
					self::collect( $action['settings'][ $type ], '', $shape );
				}
			}
		}
		ksort( $shape );

		return array_slice( $shape, 0, 80, true );
	}

	private static function collect( array $value, string $prefix, array &$shape ) {
		$is_list = $value && array_values( $value ) === $value;
		foreach ( $value as $key => $item ) {
			$path = $is_list ? "{$prefix}[]" : ( '' === $prefix ? (string) $key : "{$prefix}.{$key}" );
			if ( is_array( $item ) && $item ) {
				$shape[ $path ] = array_values( $item ) === $item ? 'list' : 'object';
				self::collect( $item, $path, $shape );
			} else {
				$type           = is_array( $item ) ? 'list' : gettype( $item );
				$shape[ $path ] = self::is_secret_key( $key ) ? "{$type} (secret)" : $type;
			}
			if ( $is_list ) {
				break;
			}
		}
	}
}
