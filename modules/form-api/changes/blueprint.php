<?php

namespace JFB_Modules\Form_Api\Changes;

use JFB_Modules\Form_Api\Errors;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Convenience input for new forms. A blueprint only compiles into regular operations;
 * all checks happen on those operations and on the resulting form.
 *
 * {
 *   "title": "Contact",
 *   "fields": [
 *     { "type": "heading", "text": "Contact us" },
 *     { "type": "email", "name": "email", "label": "Email", "required": true },
 *     { "type": "columns", "columns": [ [ {field…} ], [ {field…} ] ] },
 *     { "type": "conditional", "function": "show", "conditions": [ … ], "fields": [ … ] },
 *     { "type": "page_break", "label": "Next" }
 *   ],
 *   "submit": { "label": "Send" },
 *   "actions": [ { "type": "save_record" } ]
 * }
 */
final class Blueprint {

	/**
	 * Field item type => [ block, field_type ].
	 */
	const FIELD_TYPES = array(
		'text'       => array( 'jet-forms/text-field', null ),
		'email'      => array( 'jet-forms/text-field', 'email' ),
		'tel'        => array( 'jet-forms/text-field', 'tel' ),
		'url'        => array( 'jet-forms/text-field', 'url' ),
		'password'   => array( 'jet-forms/text-field', 'password' ),
		'textarea'   => array( 'jet-forms/textarea-field', null ),
		'number'     => array( 'jet-forms/number-field', null ),
		'select'     => array( 'jet-forms/select-field', null ),
		'radio'      => array( 'jet-forms/radio-field', null ),
		'checkbox'   => array( 'jet-forms/checkbox-field', null ),
		'repeater'   => array( 'jet-forms/repeater-field', null ),
		'hidden'     => array( 'jet-forms/hidden-field', null ),
		'date'       => array( 'jet-forms/date-field', null ),
		'time'       => array( 'jet-forms/time-field', null ),
		'datetime'   => array( 'jet-forms/datetime-field', null ),
		'color'      => array( 'jet-forms/color-picker-field', null ),
		'range'      => array( 'jet-forms/range-field', null ),
		'calculated' => array( 'jet-forms/calculated-field', null ),
		'phone'      => array( 'jet-forms/phone-field', null ),
		'switcher'   => array( 'jet-forms/switcher', null ),
		'wysiwyg'    => array( 'jet-forms/wysiwyg-field', null ),
		'media'      => array( 'jet-forms/media-field', null ),
	);

	/**
	 * Layout item type => block. Item keys are mapped in layout().
	 */
	const LAYOUT_TYPES = array(
		'paragraph'    => 'core/paragraph',
		'heading'      => 'core/heading',
		'separator'    => 'core/separator',
		'group'        => 'core/group',
		'columns'      => 'core/columns',
		'conditional'  => 'jet-forms/conditional-block',
		'form_heading' => 'jet-forms/heading-field',
		'page_break'   => 'jet-forms/form-break-field',
		'progress_bar' => 'jet-forms/progress-bar',
	);

	const MAX_ITEMS = 150;

	/**
	 * @var array
	 */
	private $issues = array();

	/**
	 * @var int
	 */
	private $items = 0;

	/**
	 * @return array { operations: array, issues: array }
	 */
	public static function compile( array $blueprint ): array {
		$compiler   = new self();
		$operations = array();

		if ( isset( $blueprint['title'] ) ) {
			$operations[] = array(
				'op'    => 'set_title',
				'title' => $blueprint['title'],
			);
		}

		$fields = $blueprint['fields'] ?? array();
		if ( ! is_array( $fields ) || ! $fields ) {
			$compiler->issue( 'A blueprint needs at least one item in "fields".', 'blueprint.fields' );
		} else {
			foreach ( $compiler->items( $fields, 'blueprint.fields', false ) as $node ) {
				$operations[] = array_merge( array( 'op' => 'add_block' ), $node );
			}
		}

		if ( ! array_key_exists( 'submit', $blueprint ) || false !== $blueprint['submit'] ) {
			$submit       = is_array( $blueprint['submit'] ?? null ) ? $blueprint['submit'] : array();
			$operations[] = array(
				'op'    => 'add_block',
				'type'  => 'jet-forms/submit-field',
				'attrs' => array_intersect_key( $submit, array_flip( array( 'label', 'add_prev', 'prev_label' ) ) ),
			);
		}

		foreach ( array_values( (array) ( $blueprint['actions'] ?? array() ) ) as $index => $action ) {
			$action = (array) $action;
			if ( ! isset( $action['type'] ) ) {
				$compiler->issue( 'Action type is required.', "blueprint.actions[{$index}].type" );
				continue;
			}
			$operation = array(
				'op'       => 'add_action',
				'type'     => $action['type'],
				// Settings inline, or in "settings" when a setting is itself named "type" (JetEngine CCT).
				'settings' => is_array( $action['settings'] ?? null ) ? $action['settings'] : array_diff_key( $action, array_flip( array( 'type', 'enabled', 'conditions', 'condition_operator' ) ) ),
				'enabled'  => $action['enabled'] ?? true,
			);
			foreach ( array( 'conditions', 'condition_operator' ) as $key ) {
				if ( isset( $action[ $key ] ) ) {
					$operation[ $key ] = $action[ $key ];
				}
			}
			$operations[] = $operation;
		}

		foreach ( (array) ( $blueprint['settings'] ?? array() ) as $key => $value ) {
			$operations[] = array(
				'op'    => 'set_setting',
				'key'   => $key,
				'value' => $value,
			);
		}

		if ( isset( $blueprint['preset'] ) ) {
			$operations[] = array(
				'op'     => 'set_preset',
				'preset' => $blueprint['preset'],
			);
		}

		return array(
			'operations' => $operations,
			'issues'     => $compiler->issues,
		);
	}

	private function items( $items, string $path, bool $in_repeater ): array {
		$nodes = array();

		foreach ( array_values( (array) $items ) as $index => $item ) {
			if ( ++$this->items > self::MAX_ITEMS ) {
				$this->issue( 'A blueprint is limited to ' . self::MAX_ITEMS . ' items.', $path );
				break;
			}
			$item = (array) $item;
			$type = $item['type'] ?? null;
			$here = "{$path}[{$index}]";

			if ( isset( self::FIELD_TYPES[ $type ] ) ) {
				$node = $this->field( $item, $here, $in_repeater );
			} elseif ( isset( self::LAYOUT_TYPES[ $type ] ) ) {
				$node = $this->layout( $item, $here, $in_repeater );
			} else {
				$this->issue( 'Item type must be one of: ' . implode( ', ', array_merge( array_keys( self::FIELD_TYPES ), array_keys( self::LAYOUT_TYPES ) ) ), "{$here}.type" );
				$node = null;
			}

			if ( $node ) {
				$nodes[] = $node;
			}
		}

		return $nodes;
	}

	private function field( array $item, string $path, bool $in_repeater ) {
		list( $block, $field_type ) = self::FIELD_TYPES[ $item['type'] ];

		$attrs = array_diff_key( $item, array_flip( array( 'type', 'options', 'fields', 'ref', 'styles' ) ) );
		if ( $field_type ) {
			$attrs['field_type'] = $field_type;
		}
		if ( isset( $item['options'] ) ) {
			$attrs['field_options'] = $item['options'];
		}

		$node = $this->node( $block, $attrs, $item );

		if ( 'repeater' === $item['type'] ) {
			if ( $in_repeater ) {
				$this->issue( 'Nested repeaters are not supported.', $path );
				return null;
			}
			$node['children'] = $this->items( $item['fields'] ?? array(), "{$path}.fields", true );
		} elseif ( isset( $item['fields'] ) ) {
			$this->issue( 'Only repeater, group and conditional items may contain fields.', "{$path}.fields" );
		}

		return $node;
	}

	private function layout( array $item, string $path, bool $in_repeater ) {
		$type  = $item['type'];
		$block = self::LAYOUT_TYPES[ $type ];

		switch ( $type ) {
			case 'paragraph':
				return $this->node( $block, array( 'content' => $item['text'] ?? '' ), $item );

			case 'heading':
				return $this->node( $block, array_filter( array( 'content' => $item['text'] ?? '', 'level' => $item['level'] ?? null ), array( $this, 'is_set' ) ), $item );

			case 'group':
				$node             = $this->node( $block, array(), $item );
				$node['children'] = $this->items( $item['fields'] ?? array(), "{$path}.fields", $in_repeater );
				return $node;

			case 'columns':
				$columns = $item['columns'] ?? null;
				if ( ! is_array( $columns ) || count( $columns ) < 2 || count( $columns ) > 4 ) {
					$this->issue( 'Columns need 2-4 lists of items.', "{$path}.columns" );
					return null;
				}
				$node             = $this->node( $block, array(), $item );
				$node['children'] = array();
				foreach ( array_values( $columns ) as $index => $column ) {
					$node['children'][] = array(
						'type'     => 'core/column',
						'attrs'    => array(),
						'children' => $this->items( $column, "{$path}.columns[{$index}]", $in_repeater ),
					);
				}
				return $node;

			case 'conditional':
				$node             = $this->node(
					$block,
					array(
						'func_type'  => $item['function'] ?? 'show',
						'conditions' => $item['conditions'] ?? array(),
					),
					$item
				);
				$node['children'] = $this->items( $item['fields'] ?? array(), "{$path}.fields", $in_repeater );
				return $node;
		}

		// Remaining layout items map their keys to attributes as is.
		return $this->node( $block, array_diff_key( $item, array_flip( array( 'type', 'ref' ) ) ), $item );
	}

	private function node( string $block, array $attrs, array $item ): array {
		$node = array(
			'type'  => $block,
			'attrs' => $attrs,
		);
		if ( isset( $item['ref'] ) ) {
			$node['ref'] = $item['ref'];
		}
		if ( isset( $item['styles'] ) ) {
			$node['styles'] = $item['styles'];
		}

		return $node;
	}

	private function is_set( $value ): bool {
		return null !== $value;
	}

	private function issue( string $message, string $path ) {
		$this->issues[] = Errors::issue( 'invalid_value', $message, $path );
	}
}
