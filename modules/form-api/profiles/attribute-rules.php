<?php

namespace JFB_Modules\Form_Api\Profiles;

use JFB_Modules\Form_Api\Errors;
use JFB_Modules\Form_Api\Validation\Formula;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Value checks shared by block and action profiles.
 *
 * A rule is an array: `type` plus optional `max`, `min`, `enum`, `max_items`.
 */
final class Attribute_Rules {

	const FIELD_NAME_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/D';

	const ACTION_CONDITION_OPERATORS = array( 'equal', 'greater', 'less', 'between', 'one_of', 'contain' );

	const CONDITION_OPERATORS = array( 'equal', 'not_equal', 'empty', 'not_empty', 'greater', 'greater_or_eq', 'less', 'less_or_eq', 'between', 'not_between', 'one_of', 'not_one_of' );

	/**
	 * Operators that accept a whole `%field_name%` value instead of a literal.
	 */
	const FIELD_MACRO_OPERATORS = array( 'equal', 'not_equal' );

	const FIELD_MACRO_PATTERN = '/^%([a-z][a-z0-9_]{0,63})%$/D';

	const RENDER_STATE_PATTERN = '/^[A-Z0-9.]{1,200}$/D';

	/**
	 * Pattern-checked string types: [ regex, JSON Schema pattern, human description ].
	 */
	const PATTERNS = array(
		'date'     => array( '/^\d{4}-\d{2}-\d{2}$/D', '^\\d{4}-\\d{2}-\\d{2}$', 'a date YYYY-MM-DD' ),
		'time'     => array( '/^\d{2}:\d{2}$/D', '^\\d{2}:\\d{2}$', 'a time HH:MM' ),
		'datetime' => array( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', '^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}$', 'a date and time YYYY-MM-DDTHH:MM' ),
		'color'    => array( '/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/D', '^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$', 'a hex color like #1e90ff' ),
		'country'  => array( '/^(?:auto|[a-z]{2})$/D', '^(auto|[a-z]{2})$', '"auto" or a two-letter lowercase country code' ),
	);

	/**
	 * @return array[] Issues; empty when the value is valid.
	 */
	public static function check( array $rule, $value, string $path ): array {
		switch ( $rule['type'] ) {
			case 'field_name':
				if ( ! is_string( $value ) || ! preg_match( self::FIELD_NAME_PATTERN, $value ) ) {
					return array( self::invalid( $path, 'a lowercase name: letter first, then letters, digits or "_", up to 64 characters' ) );
				}
				return array();

			case 'field_ref':
				if ( ! is_string( $value ) || ! preg_match( self::FIELD_NAME_PATTERN, $value ) ) {
					return array( self::invalid( $path, 'an existing field name' ) );
				}
				return array();

			case 'plain_text':
				return self::check_text( $rule, $value, $path, false );

			case 'multiline_text':
				return self::check_text( $rule, $value, $path, true );

			case 'boolean':
				return is_bool( $value ) ? array() : array( self::invalid( $path, 'a boolean' ) );

			case 'integer':
				if ( ! is_int( $value ) ) {
					return array( self::invalid( $path, 'an integer' ) );
				}
				return self::check_range( $rule, $value, $path );

			case 'number':
				if ( ! is_int( $value ) && ! is_float( $value ) ) {
					return array( self::invalid( $path, 'a number' ) );
				}
				if ( ! is_finite( (float) $value ) ) {
					return array( self::invalid( $path, 'a finite number' ) );
				}
				return self::check_range( $rule, $value, $path );

			case 'enum':
				return in_array( $value, $rule['enum'], true )
					? array()
					: array( self::invalid( $path, 'one of: ' . implode( ', ', $rule['enum'] ) ) );

			case 'options':
				return self::check_options( $rule, $value, $path );

			case 'date':
			case 'time':
			case 'datetime':
			case 'color':
			case 'country':
				list( $regex, , $expected ) = self::PATTERNS[ $rule['type'] ];
				if ( ! is_string( $value ) || ! preg_match( $regex, $value ) || ! self::real_date( $rule['type'], $value ) ) {
					return array( self::invalid( $path, $expected ) );
				}
				return array();

			case 'formula':
				if ( ! is_string( $value ) ) {
					return array( self::invalid( $path, 'a formula string' ) );
				}
				// JetFormBuilder skips a field whose formula is empty() in PHP, and "0" is empty().
				if ( '0' === $value ) {
					return array( Errors::issue( 'unsupported_formula', 'A formula of exactly "0" is treated as empty by JetFormBuilder and the field is not rendered. Use "0.0" or "0 + 0".', $path ) );
				}
				$parsed = Formula::parse( $value );
				return $parsed['valid']
					? array()
					: array( Errors::issue( 'unsupported_formula', $parsed['error'] . ' Supported: numbers, %field_name%, + - * / %, parentheses and Math.' . implode( '/', array_keys( Formula::MATH ) ) . '.', $path ) );

			case 'conditions':
				return self::check_conditions( $value, $path );

			case 'action_conditions':
				return self::check_action_conditions( $value, $path );

			case 'field_map':
				if ( ! is_array( $value ) || ! $value || count( $value ) > 30 || array_values( $value ) === $value ) {
					return array( self::invalid( $path, 'an object {field_name: target} with 1-30 entries' ) );
				}
				$issues = array();
				foreach ( $value as $field => $target ) {
					if ( ! preg_match( self::FIELD_NAME_PATTERN, (string) $field ) ) {
						$issues[] = self::invalid( "{$path}.{$field}", 'a field name as key' );
					}
					if ( ! in_array( $target, $rule['targets'], true ) ) {
						$issues[] = self::invalid( "{$path}.{$field}", 'one of: ' . implode( ', ', $rule['targets'] ) );
					}
				}
				if ( count( array_unique( $value ) ) !== count( $value ) ) {
					$issues[] = Errors::issue( 'duplicate_target', 'Each target can be filled by one field only.', $path );
				}
				return $issues;

			case 'post_type':
				$object = is_string( $value ) ? get_post_type_object( $value ) : null;
				return $object && $object->public && 'attachment' !== $value
					? array()
					: array( self::invalid( $path, 'a registered public post type' ) );

			case 'decimal_string':
				return is_string( $value ) && ( '' === $value || self::decimal( $value ) )
					? array()
					: array( self::invalid( $path, 'a number as a string, such as "1" or "2.5"' ) );

			case 'viewable_post_type':
				return is_string( $value ) && post_type_exists( $value ) && is_post_type_viewable( $value ) && 'attachment' !== $value
					? array()
					: array( self::invalid( $path, 'a post type visitors can view (for example post or page)' ) );

			case 'taxonomy':
				return is_string( $value ) && taxonomy_exists( $value ) && is_taxonomy_viewable( $value )
					? array()
					: array( self::invalid( $path, 'a taxonomy visitors can view (for example category or post_tag)' ) );

			case 'page_id':
				return is_int( $value ) && 'page' === get_post_type( $value ) && 'publish' === get_post_status( $value )
					? array()
					: array( self::invalid( $path, 'the ID of a published page' ) );

			case 'url':
				return is_string( $value ) && strlen( $value ) <= 2000 && preg_match( '#^https?://#i', $value ) && wp_http_validate_url( $value )
					? array()
					: array( self::invalid( $path, 'an http(s) URL' ) );

			case 'list':
				if ( ! is_array( $value ) || array_values( $value ) !== $value || count( $value ) > ( $rule['max_items'] ?? 20 ) ) {
					return array( self::invalid( $path, 'a list' ) );
				}
				foreach ( $value as $item ) {
					if ( ! in_array( $item, $rule['enum'], true ) ) {
						return array( self::invalid( $path, 'items from: ' . implode( ', ', $rule['enum'] ) ) );
					}
				}
				return array();
		}

		$action = Action_Rules::check( $rule, $value, $path );
		if ( null !== $action ) {
			return $action;
		}

		return array( Errors::issue( 'unsupported_attribute', 'No rule for this value.', $path ) );
	}

	/**
	 * JSON Schema fragment for catalogs and tool input schemas.
	 */
	public static function schema( array $rule ): array {
		switch ( $rule['type'] ) {
			case 'field_name':
			case 'field_ref':
				return array_filter(
					array(
						'type'        => 'string',
						'pattern'     => '^[a-z][a-z0-9_]{0,63}$',
						'description' => isset( $rule['field_type'] ) ? "Name of a root {$rule['field_type']} field" : null,
					)
				);
			case 'plain_text':
			case 'multiline_text':
				return array(
					'type'      => 'string',
					'maxLength' => $rule['max'] ?? 200,
				);
			case 'boolean':
				return array( 'type' => 'boolean' );
			case 'integer':
			case 'number':
				$schema = array( 'type' => $rule['type'] );
				if ( isset( $rule['min'] ) ) {
					$schema['minimum'] = $rule['min'];
				}
				if ( isset( $rule['max'] ) ) {
					$schema['maximum'] = $rule['max'];
				}
				return $schema;
			case 'enum':
				return array( 'enum' => $rule['enum'] );
			case 'date':
			case 'time':
			case 'datetime':
			case 'color':
			case 'country':
				return array(
					'type'    => 'string',
					'pattern' => self::PATTERNS[ $rule['type'] ][1],
				);
			case 'formula':
				return array(
					'type'        => 'string',
					'maxLength'   => Formula::MAX_LENGTH,
					'description' => 'Numbers, %field_name%, + - * / %, parentheses, Math.' . implode( '/', array_keys( Formula::MATH ) ),
				);
			case 'action_conditions':
				return array(
					'type'        => 'array',
					'maxItems'    => 10,
					'description' => 'Rows {field, operator, value, negate?}. Operators: ' . implode( ', ', self::ACTION_CONDITION_OPERATORS ) . '. between: "min, max" (exclusive); one_of: "a, b".',
					'items'       => array( 'type' => 'object' ),
				);
			case 'field_map':
				return array(
					'type'                 => 'object',
					'maxProperties'        => 30,
					'additionalProperties' => array( 'enum' => $rule['targets'] ),
				);
			case 'post_type':
				return array(
					'type'        => 'string',
					'description' => 'Registered public post type, e.g. post or page',
				);
			case 'decimal_string':
				return array(
					'type'        => 'string',
					'description' => 'Number as a string, e.g. "1" or "2.5"',
				);
			case 'viewable_post_type':
				return array(
					'type'        => 'string',
					'description' => 'Post type visitors can view, e.g. post or page',
				);
			case 'taxonomy':
				return array(
					'type'        => 'string',
					'description' => 'Registered public taxonomy, e.g. category or post_tag',
				);
			case 'page_id':
				return array(
					'type'        => 'integer',
					'description' => 'ID of a published page',
				);
			case 'url':
				return array(
					'type'      => 'string',
					'format'    => 'uri',
					'maxLength' => 2000,
				);
			case 'conditions':
				return array(
					'type'        => 'array',
					'maxItems'    => 50,
					'description' => 'Rows {field, operator, value} joined by AND; put {"or_operator": true} between groups for OR. Operators: ' . implode( ', ', self::CONDITION_OPERATORS ) . '. between: "min, max"; one_of: "a, b, c"; empty/not_empty: value "". equal/not_equal also accept another field as value: "%field_name%". Render-state row: {"operator": "render_state", "render_state": ["DEFAULT.STATE"]} (ids from get-catalog kind "conditions").',
					'items'       => array( 'type' => 'object' ),
				);
			case 'list':
				return array(
					'type'     => 'array',
					'maxItems' => $rule['max_items'] ?? 20,
					'items'    => array( 'enum' => $rule['enum'] ),
				);
			case 'options':
				return array(
					'type'     => 'array',
					'minItems' => 1,
					'maxItems' => $rule['max_items'] ?? 100,
					'items'    => array(
						'type'       => 'object',
						'required'   => array( 'value', 'label' ),
						'properties' => array(
							'value'     => array( 'type' => 'string', 'maxLength' => 200 ),
							'label'     => array( 'type' => 'string', 'maxLength' => 200 ),
							'calculate' => array(
								'type'        => 'string',
								'description' => 'Number a calculated field uses for this option instead of its value, e.g. a price',
							),
						),
					),
				);
		}

		$action = Action_Rules::schema( $rule );

		return null === $action ? array() : $action;
	}

	private static function check_text( array $rule, $value, string $path, bool $multiline ): array {
		if ( ! is_string( $value ) ) {
			return array( self::invalid( $path, 'a string' ) );
		}
		$max = $rule['max'] ?? 200;
		if ( strlen( $value ) > $max ) {
			return array( self::invalid( $path, "at most {$max} bytes" ) );
		}
		if ( false !== strpos( $value, '<' ) ) {
			return array( self::invalid( $path, 'plain text without HTML' ) );
		}
		if ( ! $multiline && preg_match( '/[\r\n]/', $value ) ) {
			return array( self::invalid( $path, 'a single line' ) );
		}
		if ( ! wp_check_invalid_utf8( $value ) && '' !== $value ) {
			return array( self::invalid( $path, 'valid UTF-8' ) );
		}

		return array();
	}

	/**
	 * Literal conditions of a Conditional Block (field comparisons and OR separators).
	 */
	private static function check_conditions( $rows, string $path ): array {
		if ( ! is_array( $rows ) || array_values( $rows ) !== $rows || count( $rows ) > 50 ) {
			return array( self::invalid( $path, 'a list of at most 50 conditions' ) );
		}

		$issues      = array();
		$previous_or = true;

		foreach ( $rows as $index => $row ) {
			$where = "{$path}[{$index}]";

			if ( is_array( $row ) && array( 'or_operator' ) === array_keys( $row ) && true === $row['or_operator'] ) {
				if ( $previous_or ) {
					$issues[] = Errors::issue( 'invalid_condition_group', 'OR must separate two groups of conditions.', $where );
				}
				$previous_or = true;
				continue;
			}
			$previous_or = false;

			if ( is_array( $row ) && 'render_state' === ( $row['operator'] ?? null ) ) {
				$issues = array_merge( $issues, self::check_render_state_row( $row, $where ) );
				continue;
			}
			if ( ! is_array( $row ) || array_diff( array_keys( $row ), array( 'field', 'operator', 'value' ) ) ) {
				$issues[] = self::invalid( $where, 'an object with field, operator and value' );
				continue;
			}
			if ( ! is_string( $row['field'] ?? null ) || ! preg_match( self::FIELD_NAME_PATTERN, $row['field'] ) ) {
				$issues[] = self::invalid( "{$where}.field", 'a field name' );
			}
			$operator = $row['operator'] ?? null;
			if ( ! in_array( $operator, self::CONDITION_OPERATORS, true ) ) {
				$issues[] = self::invalid( "{$where}.operator", 'one of: ' . implode( ', ', self::CONDITION_OPERATORS ) );
				continue;
			}

			$value = $row['value'] ?? '';
			if ( in_array( $operator, self::FIELD_MACRO_OPERATORS, true ) && is_string( $value ) && preg_match( self::FIELD_MACRO_PATTERN, $value, $macro ) ) {
				if ( $macro[1] === $row['field'] ) {
					$issues[] = Errors::issue( 'invalid_condition_value', 'A field cannot be compared with itself.', "{$where}.value" );
				}
				continue;
			}
			if ( ! is_string( $value ) || strlen( $value ) > 200 || preg_match( '/[<%{\[]/', $value ) ) {
				$issues[] = self::invalid( "{$where}.value", 'a plain literal up to 200 bytes, or a whole "%field_name%" for equal/not_equal' );
				continue;
			}

			$parts = array_map( 'trim', explode( ',', $value ) );
			switch ( $operator ) {
				case 'empty':
				case 'not_empty':
					$ok = '' === $value;
					break;
				case 'greater':
				case 'greater_or_eq':
				case 'less':
				case 'less_or_eq':
					$ok = self::decimal( $value );
					break;
				case 'between':
				case 'not_between':
					$ok = 2 === count( $parts ) && self::decimal( $parts[0] ) && self::decimal( $parts[1] ) && (float) $parts[0] <= (float) $parts[1];
					break;
				case 'one_of':
				case 'not_one_of':
					$ok = ! in_array( '', $parts, true ) && count( $parts ) <= 50;
					break;
				default:
					$ok = 1 === count( $parts );
			}
			if ( ! $ok ) {
				$issues[] = Errors::issue( 'invalid_condition_value', "Value does not fit operator \"{$operator}\".", "{$where}.value" );
			}
		}

		if ( $rows && $previous_or ) {
			$issues[] = Errors::issue( 'invalid_condition_group', 'Conditions cannot end with OR.', $path );
		}

		return $issues;
	}

	/**
	 * Render-state row: { operator: render_state, render_state: [ id, ... ] }. Only existing states may be
	 * referenced; states are created in the editor, never by the API.
	 */
	private static function check_render_state_row( array $row, string $where ): array {
		$states = $row['render_state'] ?? null;
		if ( array_diff( array_keys( $row ), array( 'operator', 'render_state' ) ) ) {
			return array( self::invalid( $where, 'an object with operator and render_state only' ) );
		}
		if ( ! is_array( $states ) || ! $states || count( $states ) > 50 || array_values( $states ) !== $states ) {
			return array( self::invalid( "{$where}.render_state", 'a list of 1-50 render state ids' ) );
		}
		if ( count( array_unique( $states, SORT_REGULAR ) ) !== count( $states ) ) {
			return array( self::invalid( "{$where}.render_state", 'distinct render state ids' ) );
		}

		$issues = array();
		$known  = self::render_states();
		foreach ( $states as $index => $state ) {
			if ( ! is_string( $state ) || ! preg_match( self::RENDER_STATE_PATTERN, $state ) ) {
				$issues[] = self::invalid( "{$where}.render_state[{$index}]", 'an id of uppercase letters, digits and dots' );
			} elseif ( ! isset( $known[ $state ] ) ) {
				$issues[] = Errors::issue( 'unknown_render_state', "Render state \"{$state}\" does not exist. Create it in the form editor first.", "{$where}.render_state[{$index}]" );
			}
		}

		return $issues;
	}

	/**
	 * Render states known to JetFormBuilder: built-in plus custom ones.
	 *
	 * @return array id => label
	 */
	public static function render_states(): array {
		$states = array();
		foreach ( \Jet_Form_Builder\Blocks\Conditional_Block\Render_State::instance()->to_array() as $state ) {
			if ( is_array( $state ) && is_string( $state['value'] ?? null ) && '' !== $state['value'] ) {
				$states[ $state['value'] ] = (string) ( $state['label'] ?? $state['value'] );
			}
		}

		return $states;
	}

	/**
	 * Field names a Conditional Block's conditions depend on: watched fields and `%field%` values.
	 *
	 * @return string[]
	 */
	public static function condition_references( array $rows ): array {
		$fields = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( is_string( $row['field'] ?? null ) && '' !== $row['field'] ) {
				$fields[] = $row['field'];
			}
			if ( is_string( $row['value'] ?? null ) && preg_match( self::FIELD_MACRO_PATTERN, $row['value'], $macro ) ) {
				$fields[] = $macro[1];
			}
		}

		return array_values( array_unique( $fields ) );
	}

	/**
	 * Action conditions in authoring form: { field, operator, value, negate? }.
	 */
	private static function check_action_conditions( $rows, string $path ): array {
		if ( ! is_array( $rows ) || array_values( $rows ) !== $rows || count( $rows ) > 10 ) {
			return array( self::invalid( $path, 'a list of at most 10 conditions' ) );
		}

		$issues = array();
		foreach ( $rows as $index => $row ) {
			$where = "{$path}[{$index}]";
			if ( ! is_array( $row ) || array_diff( array_keys( $row ), array( 'field', 'operator', 'value', 'negate' ) ) ) {
				$issues[] = self::invalid( $where, 'an object with field, operator, value and optional negate' );
				continue;
			}
			if ( ! is_string( $row['field'] ?? null ) || ! preg_match( self::FIELD_NAME_PATTERN, $row['field'] ) ) {
				$issues[] = self::invalid( "{$where}.field", 'a field name' );
			}
			if ( isset( $row['negate'] ) && ! is_bool( $row['negate'] ) ) {
				$issues[] = self::invalid( "{$where}.negate", 'a boolean' );
			}
			$operator = $row['operator'] ?? null;
			$value    = $row['value'] ?? null;
			if ( ! in_array( $operator, self::ACTION_CONDITION_OPERATORS, true ) ) {
				$issues[] = self::invalid( "{$where}.operator", 'one of: ' . implode( ', ', self::ACTION_CONDITION_OPERATORS ) );
				continue;
			}
			if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 200 || preg_match( '/[<%{\[]/', $value ) ) {
				$issues[] = self::invalid( "{$where}.value", 'a non-empty plain literal up to 200 bytes' );
				continue;
			}
			$parts = array_map( 'trim', explode( ',', $value ) );
			$ok    = true;
			if ( in_array( $operator, array( 'greater', 'less' ), true ) ) {
				$ok = self::decimal( $value );
			} elseif ( 'between' === $operator ) {
				$ok = 2 === count( $parts ) && self::decimal( $parts[0] ) && self::decimal( $parts[1] ) && (float) $parts[0] < (float) $parts[1];
			} elseif ( 'one_of' === $operator ) {
				$ok = ! in_array( '', $parts, true );
			}
			if ( ! $ok ) {
				$issues[] = Errors::issue( 'invalid_condition_value', "Value does not fit operator \"{$operator}\".", "{$where}.value" );
			}
		}

		return $issues;
	}

	private static function decimal( string $value ): bool {
		return (bool) preg_match( '/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/D', $value ) && is_finite( (float) $value );
	}

	private static function real_date( string $type, string $value ): bool {
		if ( 'date' === $type ) {
			list( $year, $month, $day ) = array_map( 'intval', explode( '-', $value ) );
			return checkdate( $month, $day, $year );
		}
		if ( 'datetime' === $type ) {
			list( $date, $time ) = explode( 'T', $value );
			return self::real_date( 'date', $date ) && self::real_date( 'time', $time );
		}
		if ( 'time' === $type ) {
			list( $hours, $minutes ) = array_map( 'intval', explode( ':', $value ) );
			return $hours < 24 && $minutes < 60;
		}

		return true;
	}

	private static function check_range( array $rule, $value, string $path ): array {
		if ( isset( $rule['min'] ) && $value < $rule['min'] ) {
			return array( self::invalid( $path, "a value >= {$rule['min']}" ) );
		}
		if ( isset( $rule['max'] ) && $value > $rule['max'] ) {
			return array( self::invalid( $path, "a value <= {$rule['max']}" ) );
		}

		return array();
	}

	private static function check_options( array $rule, $value, string $path ): array {
		$max = $rule['max_items'] ?? 100;

		if ( ! is_array( $value ) || ! $value || count( $value ) > $max || array_values( $value ) !== $value ) {
			return array( self::invalid( $path, "a list of 1-{$max} options" ) );
		}

		$issues = array();
		$seen   = array();

		foreach ( $value as $index => $option ) {
			$item_path = "{$path}[{$index}]";

			if ( ! is_array( $option ) || array_diff( array_keys( $option ), array( 'value', 'label', 'calculate' ) ) ) {
				$issues[] = self::invalid( $item_path, 'an object with "value", "label" and optional "calculate"' );
				continue;
			}
			// Number used by calculated fields instead of the value, e.g. a price ("120" or "12.5").
			if ( array_key_exists( 'calculate', $option ) && ! ( is_string( $option['calculate'] ) && self::decimal( $option['calculate'] ) ) ) {
				$issues[] = self::invalid( "{$item_path}.calculate", 'a number as a string, such as "120" or "12.5"' );
			}
			foreach ( array( 'value', 'label' ) as $key ) {
				$text_rule = array( 'max' => 200 );
				$text      = $option[ $key ] ?? null;
				if ( ! is_string( $text ) || '' === trim( $text ) ) {
					$issues[] = self::invalid( "{$item_path}.{$key}", 'a non-empty string' );
					continue;
				}
				$issues = array_merge( $issues, self::check_text( $text_rule, $text, "{$item_path}.{$key}", false ) );
			}
			if ( isset( $option['value'] ) && is_string( $option['value'] ) ) {
				if ( false !== strpos( $option['value'], ',' ) ) {
					// Conditions list values as "a, b": a comma inside a value cannot be matched.
					$issues[] = self::invalid( "{$item_path}.value", 'a value without commas' );
				}
				if ( isset( $seen[ $option['value'] ] ) ) {
					$issues[] = Errors::issue( 'duplicate_option_value', 'Option values must be unique.', "{$item_path}.value" );
				}
				$seen[ $option['value'] ] = true;
			}
		}

		return $issues;
	}

	private static function invalid( string $path, string $expected ): array {
		return Errors::issue( 'invalid_value', "Expected {$expected}.", $path );
	}
}
