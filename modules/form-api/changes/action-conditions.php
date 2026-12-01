<?php

namespace JFB_Modules\Form_Api\Changes;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Converts action conditions between the API form { field, operator, value, negate }
 * and JetFormBuilder's stored form { execute, operator, field, default }.
 */
final class Action_Conditions {

	/**
	 * Stored keys the API understands; editor-only keys are ignored when empty or boolean.
	 */
	const IGNORED_KEYS = array( '__visible', 'type', 'compare_value_format_type', 'compare_value_format_custom' );

	public static function to_stored( array $rows ): array {
		return array_map(
			function ( array $row ) {
				return array(
					'execute'  => empty( $row['negate'] ),
					'operator' => $row['operator'],
					'field'    => $row['field'],
					'default'  => $row['value'],
				);
			},
			$rows
		);
	}

	/**
	 * @return array|null API rows, or null when stored conditions use settings the API does not model.
	 */
	public static function to_authoring( array $stored ) {
		$rows = array();

		foreach ( $stored as $row ) {
			if ( ! is_array( $row ) ) {
				return null;
			}
			foreach ( self::IGNORED_KEYS as $key ) {
				$ignorable = ! isset( $row[ $key ] ) || '' === $row[ $key ] || is_bool( $row[ $key ] ) || ( 'type' === $key && 'field' === $row[ $key ] );
				if ( ! $ignorable ) {
					return null;
				}
				unset( $row[ $key ] );
			}
			if ( array_diff( array_keys( $row ), array( 'execute', 'operator', 'field', 'default' ) ) || ! is_string( $row['field'] ?? null ) ) {
				return null;
			}
			$item = array(
				'field'    => $row['field'],
				'operator' => (string) ( $row['operator'] ?? '' ),
				'value'    => (string) ( $row['default'] ?? '' ),
			);
			if ( isset( $row['execute'] ) && false === $row['execute'] ) {
				$item['negate'] = true;
			}
			$rows[] = $item;
		}

		return $rows;
	}
}
