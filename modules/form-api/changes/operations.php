<?php

namespace JFB_Modules\Form_Api\Changes;

use JFB_Modules\Form_Api\Errors;
use JFB_Modules\Form_Api\Profiles\Attribute_Rules;
use JFB_Modules\Form_Api\Profiles\Raw_Settings;
use JFB_Modules\Form_Api\Profiles\Registry;
use JFB_Modules\Form_Api\Profiles\Styles;
use JFB_Modules\Form_Api\Spec\Model;
use JFB_Modules\Form_Api\Spec\Tree;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Applies one operation to a Model in memory.
 *
 * Each method returns a short human-readable summary for the diff, or an array of issues.
 * Operations only check structure and profiles; value rules are checked by the Validator
 * on the whole resulting form.
 */
final class Operations {

	const TYPES = array(
		'set_title',
		'add_block',
		'update_block',
		'move_block',
		'remove_block',
		'add_action',
		'update_action',
		'remove_action',
		'set_preset',
		'remove_preset',
		'rename_field',
		'set_setting',
		'unset_setting',
		'set_styles',
	);

	/**
	 * @var Registry
	 */
	private $registry;

	/**
	 * @var array Summary of risks found while applying operations.
	 */
	public $risks = array();

	/**
	 * @var int[] IDs of actions added or changed by the plan.
	 */
	public $touched_actions = array();

	public function __construct( Registry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * @return string|array Summary, or a list of issues.
	 */
	public function apply( Model $model, array $operation, string $path ) {
		$type = $operation['op'] ?? null;

		if ( ! in_array( $type, self::TYPES, true ) ) {
			return array( Errors::issue( 'invalid_operation', 'Unknown operation; expected one of: ' . implode( ', ', self::TYPES ), "{$path}.op" ) );
		}

		return $this->{$type}( $model, $operation, $path );
	}

	private function set_title( Model $model, array $operation, string $path ) {
		$title = $operation['title'] ?? null;

		if ( ! is_string( $title ) || '' === trim( $title ) || strlen( $title ) > 200 || false !== strpos( $title, '<' ) ) {
			return array( Errors::issue( 'invalid_value', 'Title must be 1-200 bytes of plain text.', "{$path}.title" ) );
		}

		$model->title       = $title;
		$model->title_dirty = true;

		return sprintf( 'Set title to "%s"', $title );
	}

	private function add_block( Model $model, array $operation, string $path ) {
		$parent_path = array();

		if ( isset( $operation['parent'] ) && null !== $operation['parent'] ) {
			$parent_path = $model->locate( $operation['parent'] );
			if ( null === $parent_path ) {
				return array( Errors::issue( 'node_not_found', 'Parent block not found.', "{$path}.parent" ) );
			}
		}

		$issue = $this->placement_issue( $model->blocks, $parent_path, $operation['type'] ?? '', "{$path}.parent" );
		if ( $issue ) {
			return array( $issue );
		}

		$node = $this->build_node( $model, $operation, $path, 0 );
		if ( isset( $node[0]['code'] ) ) {
			return $node;
		}

		$index = isset( $operation['index'] ) && is_int( $operation['index'] ) ? $operation['index'] : null;

		$model->blocks = Tree::insert( $model->blocks, $parent_path, $index, $node );

		return sprintf( 'Add %s%s', $operation['type'], isset( $node['attrs']['name'] ) ? " \"{$node['attrs']['name']}\"" : '' );
	}

	/**
	 * @return array Node, or a list of issues.
	 */
	private function build_node( Model $model, array $spec, string $path, int $depth ): array {
		$type    = $spec['type'] ?? null;
		$profile = $this->registry->block( $type );

		if ( ! $profile ) {
			return array( Errors::issue( 'unsupported_block', 'This block type cannot be authored through the Form API (see get-catalog for supported types). Tell the user to add it in the WordPress form editor; do not add it any other way.', "{$path}.type" ) );
		}
		if ( $depth > 4 ) {
			return array( Errors::issue( 'limit_exceeded', 'Nesting is too deep.', $path ) );
		}

		$attrs  = isset( $spec['attrs'] ) && is_array( $spec['attrs'] ) ? $spec['attrs'] : array();
		$issues = $this->check_attribute_names( $profile->attributes(), $attrs, "{$path}.attrs" );
		if ( $issues ) {
			return $issues;
		}

		$id = $model->next_node_id();
		if ( isset( $spec['ref'] ) && is_string( $spec['ref'] ) && '' !== $spec['ref'] ) {
			$model->refs[ $spec['ref'] ] = $id;
		}

		$children = array();
		foreach ( (array) ( $spec['children'] ?? array() ) as $index => $child ) {
			$child_type = ( (array) $child )['type'] ?? '';
			$child_rule = $this->registry->block( $child_type );
			if ( ! $profile->accepts( (string) $child_type ) || ( $child_rule && ! $child_rule->allowed_under( $type ) ) ) {
				return array( Errors::issue( 'invalid_parent', "{$type} cannot contain {$child_type}.", "{$path}.children[{$index}]" ) );
			}
			$built = $this->build_node( $model, (array) $child, "{$path}.children[{$index}]", $depth + 1 );
			if ( isset( $built[0]['code'] ) ) {
				return $built;
			}
			$children[] = $built;
		}

		$node = array(
			'blockName'        => $type,
			'attrs'            => $attrs,
			'innerBlocks'      => $children,
			'innerHTML'        => '',
			'innerContent'     => array(),
			'__id'             => $id,
			'__dirty'          => true,
			'__children_dirty' => true,
		);
		if ( isset( $spec['styles'] ) ) {
			list( $node, $issues ) = Styles::apply( $node, $spec['styles'], 'desktop', $this->style_classes( $model->blocks, '' ), $path );
			if ( $issues ) {
				return $issues;
			}
		}

		return $node;
	}

	private function set_styles( Model $model, array $operation, string $path ) {
		$node_path = $model->locate( $operation['id'] ?? null );
		if ( null === $node_path ) {
			return array( Errors::issue( 'node_not_found', 'Block not found. Use an id from get-form, a ref from this plan, or "name:<field>".', "{$path}.id" ) );
		}

		$node = Tree::get( $model->blocks, $node_path );
		if ( ! $this->registry->node_profile( $node ) ) {
			return array( Errors::issue( 'opaque_block', 'This block cannot be edited through the Form API. Tell the user to change it in the WordPress form editor; do not change it any other way.', "{$path}.id" ) );
		}

		list( $node, $issues ) = Styles::apply( $node, $operation['styles'] ?? null, $operation['device'] ?? null, $this->style_classes( $model->blocks, $node['__id'] ), $path );
		if ( $issues ) {
			return $issues;
		}
		$model->blocks = Tree::replace( $model->blocks, $node_path, $node );

		return sprintf( 'Set %s styles of %s %s: %s', $operation['device'] ?? 'desktop', $node['blockName'], $node['__id'], implode( ', ', array_keys( $operation['styles'] ) ) );
	}

	/**
	 * Style class names used by blocks other than $except_id.
	 *
	 * @return string[]
	 */
	private function style_classes( array $blocks, string $except_id ): array {
		$classes = array();
		Tree::walk(
			$blocks,
			function ( $node ) use ( &$classes, $except_id ) {
				$class = $node['attrs'][ Styles::ATTRIBUTE ][ Styles::CLASS_KEY ] ?? null;
				if ( is_string( $class ) && '' !== $class && $node['__id'] !== $except_id ) {
					$classes[] = $class;
				}
			}
		);

		return $classes;
	}

	private function update_block( Model $model, array $operation, string $path ) {
		$node_path = $model->locate( $operation['id'] ?? null );
		if ( null === $node_path ) {
			return array( Errors::issue( 'node_not_found', 'Block not found. Use an id from get-form, a ref from this plan, or "name:<field>".', "{$path}.id" ) );
		}

		$node    = Tree::get( $model->blocks, $node_path );
		$profile = $this->registry->node_profile( $node );
		if ( ! $profile ) {
			return array( Errors::issue( 'opaque_block', 'This block has formatting or settings the Form API does not cover, so it cannot be edited here. Tell the user to change it in the WordPress form editor; do not change it any other way.', "{$path}.id" ) );
		}

		$attrs = isset( $operation['attrs'] ) && is_array( $operation['attrs'] ) ? $operation['attrs'] : array();
		if ( ! $attrs ) {
			return array( Errors::issue( 'invalid_operation', 'Provide at least one attribute.', "{$path}.attrs" ) );
		}
		$issues = $this->check_attribute_names( $profile->attributes(), $attrs, "{$path}.attrs" );
		if ( $issues ) {
			return $issues;
		}

		foreach ( $attrs as $attribute => $value ) {
			if ( null === $value ) {
				unset( $node['attrs'][ $attribute ] );
			} else {
				$node['attrs'][ $attribute ] = $value;
			}
		}
		$node['__dirty'] = true;
		$model->blocks   = Tree::replace( $model->blocks, $node_path, $node );

		return sprintf( 'Update %s %s: %s', $node['blockName'], $node['__id'], implode( ', ', array_keys( $attrs ) ) );
	}

	private function move_block( Model $model, array $operation, string $path ) {
		$node_path = $model->locate( $operation['id'] ?? null );
		if ( null === $node_path ) {
			return array( Errors::issue( 'node_not_found', 'Block not found.', "{$path}.id" ) );
		}

		list( $blocks, $node ) = Tree::remove( $model->blocks, $node_path );

		$parent_path = array();
		if ( isset( $operation['parent'] ) && null !== $operation['parent'] ) {
			$model_copy         = clone $model;
			$model_copy->blocks = $blocks;
			$parent_path        = $model_copy->locate( $operation['parent'] );
			if ( null === $parent_path ) {
				return array( Errors::issue( 'node_not_found', 'Target parent not found (a block cannot be moved into itself).', "{$path}.parent" ) );
			}
		}

		$issue = $this->placement_issue( $blocks, $parent_path, (string) $node['blockName'], "{$path}.parent" );
		if ( $issue ) {
			return array( $issue );
		}

		$index         = isset( $operation['index'] ) && is_int( $operation['index'] ) ? $operation['index'] : null;
		$model->blocks = Tree::insert( $blocks, $parent_path, $index, $node );

		return sprintf( 'Move %s %s', $node['blockName'] ?? 'block', $node['__id'] );
	}

	private function remove_block( Model $model, array $operation, string $path ) {
		$node_path = $model->locate( $operation['id'] ?? null );
		if ( null === $node_path ) {
			return array( Errors::issue( 'node_not_found', 'Block not found.', "{$path}.id" ) );
		}

		$node = Tree::get( $model->blocks, $node_path );
		if ( ! $this->registry->node_profile( $node ) ) {
			return array( Errors::issue( 'opaque_block', 'Blocks without an authoring profile cannot be removed through the API.', "{$path}.id" ) );
		}

		list( $model->blocks ) = Tree::remove( $model->blocks, $node_path );
		$this->risks[]         = 'removes_content';

		return sprintf( 'Remove %s %s', $node['blockName'], $node['__id'] );
	}

	private function add_action( Model $model, array $operation, string $path ) {
		$type    = $operation['type'] ?? null;
		$profile = $this->registry->action( $type );

		if ( ! $profile ) {
			return array( Errors::issue( 'unsupported_action', 'This action type is not registered on this site (see get-catalog actions for the registered types). Tell the user which plugin provides it; do not add it any other way.', "{$path}.type" ) );
		}

		$settings = isset( $operation['settings'] ) && is_array( $operation['settings'] ) ? $operation['settings'] : array();
		$issues   = $this->check_action_settings( $profile, $settings, "{$path}.settings" );
		if ( $profile->is_single() && in_array( $type, array_column( $model->actions, 'type' ), true ) ) {
			$issues[] = Errors::issue( 'invalid_operation', 'This action can be added only once per form.', "{$path}.type" );
		}
		if ( ! $profile->allows_conditions() && ! empty( $operation['conditions'] ) ) {
			$issues[] = Errors::issue( 'invalid_operation', 'This action does not use conditions.', "{$path}.conditions" );
		}
		if ( $issues ) {
			return $issues;
		}

		$conditions = $this->action_conditions( $operation, $path );
		if ( isset( $conditions[0]['code'] ) ) {
			return $conditions;
		}

		$id     = $model->next_action_id();
		$action = array(
			'id'          => $id,
			'type'        => $type,
			'settings'    => array( $type => array_merge( $profile->defaults(), $settings, $profile->fixed() ) ),
			'editor_name' => '',
			'conditions'  => Action_Conditions::to_stored( (array) $conditions ),
			'events'      => array(),
			'is_execute'  => ! isset( $operation['enabled'] ) || false !== $operation['enabled'],
		);
		if ( isset( $operation['condition_operator'] ) ) {
			$action['condition_operator'] = $operation['condition_operator'];
		}
		if ( $profile->is_single() ) {
			// Verification runs first: other actions may depend on its result.
			array_unshift( $model->actions, $action );
		} else {
			$model->actions[] = $action;
		}

		$model->actions_dirty    = true;
		$this->touched_actions[] = $id;
		if ( $profile->has_external_effect() ) {
			$this->risks[] = 'external_effect';
		}
		if ( $profile->is_raw() ) {
			$this->risks[] = 'unprofiled_action';
		}

		return sprintf( 'Add action %s #%d', $type, $id );
	}

	private function update_action( Model $model, array $operation, string $path ) {
		$index = $model->action_index( $operation['id'] ?? null );
		if ( null === $index ) {
			return array( Errors::issue( 'action_not_found', 'Action not found.', "{$path}.id" ) );
		}

		$action  = $model->actions[ $index ];
		$type    = (string) ( $action['type'] ?? '' );
		$profile = $this->registry->action( $type );
		if ( ! $profile ) {
			return array( Errors::issue( 'opaque_action', 'This action cannot be edited through the Form API. Tell the user to change it in the WordPress form editor; do not change it any other way.', "{$path}.id" ) );
		}

		$settings = isset( $operation['settings'] ) && is_array( $operation['settings'] ) ? $operation['settings'] : array();
		$issues   = $this->check_action_settings( $profile, $settings, "{$path}.settings" );
		if ( $issues ) {
			return $issues;
		}
		if ( ! $settings && ! isset( $operation['enabled'] ) && ! array_key_exists( 'conditions', $operation ) && ! isset( $operation['condition_operator'] ) ) {
			return array( Errors::issue( 'invalid_operation', 'Provide settings, enabled, conditions or condition_operator.', $path ) );
		}
		if ( array_key_exists( 'conditions', $operation ) ) {
			$conditions = $this->action_conditions( $operation, $path );
			if ( isset( $conditions[0]['code'] ) ) {
				return $conditions;
			}
			$action['conditions'] = Action_Conditions::to_stored( (array) $conditions );
		}
		if ( isset( $operation['condition_operator'] ) ) {
			$action['condition_operator'] = $operation['condition_operator'];
		}

		$current = (array) ( $action['settings'][ $type ] ?? array() );
		foreach ( $settings as $setting => $value ) {
			if ( null === $value ) {
				unset( $current[ $setting ] );
			} else {
				$current[ $setting ] = $value;
			}
		}
		$action['settings'][ $type ] = array_merge( $current, $profile->fixed() );

		if ( isset( $operation['enabled'] ) ) {
			$action['is_execute'] = (bool) $operation['enabled'];
		}

		$model->actions[ $index ] = $action;
		$model->actions_dirty     = true;
		$this->touched_actions[]  = (int) $action['id'];
		if ( $profile->has_external_effect() ) {
			$this->risks[] = 'external_effect';
		}
		if ( $profile->is_raw() ) {
			$this->risks[] = 'unprofiled_action';
		}

		return sprintf( 'Update action %s #%d', $type, $action['id'] );
	}

	private function remove_action( Model $model, array $operation, string $path ) {
		$index = $model->action_index( $operation['id'] ?? null );
		if ( null === $index ) {
			return array( Errors::issue( 'action_not_found', 'Action not found.', "{$path}.id" ) );
		}

		$action = $model->actions[ $index ];
		array_splice( $model->actions, $index, 1 );
		$model->actions_dirty = true;
		$this->risks[]        = 'removes_action';

		return sprintf( 'Remove action %s #%d', $action['type'] ?? '?', $action['id'] ?? 0 );
	}

	private function set_setting( Model $model, array $operation, string $path ) {
		return $this->change_setting( $model, $operation, $path, true );
	}

	private function unset_setting( Model $model, array $operation, string $path ) {
		return $this->change_setting( $model, $operation, $path, false );
	}

	private function change_setting( Model $model, array $operation, string $path, bool $set ) {
		$settings = $this->registry->settings();
		$key      = $operation['key'] ?? null;
		if ( ! is_string( $key ) || ! isset( $settings[ $key ] ) ) {
			return array( Errors::issue( 'unsupported_setting', 'Unknown setting. Allowed: ' . implode( ', ', array_keys( $settings ) ), "{$path}.key" ) );
		}

		list( $meta_key, $meta_path, $rule ) = $settings[ $key ];
		$values                              = $model->settings_object( $meta_key );
		if ( $set ) {
			$issues = Attribute_Rules::check( $rule, $operation['value'] ?? null, "{$path}.value" );
			if ( $issues ) {
				return $issues;
			}
			$values[ $meta_path ] = $operation['value'];
		} else {
			unset( $values[ $meta_path ] );
		}
		$model->settings_meta[ $meta_key ] = $values;

		return $set ? sprintf( 'Set %s', $key ) : sprintf( 'Reset %s', $key );
	}

	private function rename_field( Model $model, array $operation, string $path ) {
		return ( new Rename( $this->registry ) )->apply( $model, $operation, $path );
	}

	private function set_preset( Model $model, array $operation, string $path ) {
		$preset = $operation['preset'] ?? null;
		$issues = Preset::check( $preset, "{$path}.preset" );
		if ( $issues ) {
			return $issues;
		}

		if ( false === ( $preset['restricted'] ?? null ) && false !== ( $model->preset['restricted'] ?? true ) ) {
			return array( Errors::issue( 'restricted_preset', 'Access checks of a preset can only be turned off in the form editor.', "{$path}.preset.restricted" ) );
		}

		$model->preset       = Preset::to_stored( $preset );
		$model->preset_dirty = true;

		return 'form_record' === $preset['source']
			? sprintf( 'Set preset from a form record (record ID from ?%s, fields matched by name)', $preset['query_var'] )
			: sprintf( 'Set preset from %s (%d fields)', $preset['source'], count( $preset['map'] ) );
	}

	private function remove_preset( Model $model, array $operation, string $path ) {
		if ( empty( $model->preset['enabled'] ) ) {
			return array( Errors::issue( 'invalid_operation', 'The form has no enabled preset.', $path ) );
		}
		$model->preset       = array();
		$model->preset_dirty = true;

		return 'Remove preset';
	}

	/**
	 * Validated API-form action conditions from an operation, or a list of issues.
	 */
	private function action_conditions( array $operation, string $path ): array {
		if ( isset( $operation['condition_operator'] ) && ! in_array( $operation['condition_operator'], array( 'and', 'or' ), true ) ) {
			return array( Errors::issue( 'invalid_value', 'condition_operator must be "and" or "or".', "{$path}.condition_operator" ) );
		}
		$rows   = $operation['conditions'] ?? array();
		$issues = Attribute_Rules::check( array( 'type' => 'action_conditions' ), $rows, "{$path}.conditions" );

		return $issues ? $issues : array_values( (array) $rows );
	}

	/**
	 * @return array|null Issue when a block of $type cannot be placed under the parent path.
	 */
	private function placement_issue( array $blocks, array $parent_path, string $type, string $path ) {
		$child = $this->registry->block( $type );

		if ( ! $parent_path ) {
			return ! $child || $child->allowed_under( 'root' )
				? null
				: Errors::issue( 'invalid_parent', "{$type} cannot be placed at the form root.", $path );
		}

		$parent  = Tree::get( $blocks, $parent_path );
		$profile = $this->registry->node_profile( $parent );
		if ( ! $profile || ! $profile->accepts( $type ) || ( $child && ! $child->allowed_under( (string) $parent['blockName'] ) ) ) {
			return Errors::issue( 'invalid_parent', sprintf( '%s cannot be placed inside %s.', $type, $parent['blockName'] ?? 'this block' ), $path );
		}

		return null;
	}

	/**
	 * Setting keys and masked values of an add/update_action. Values are checked by the validator.
	 */
	private function check_action_settings( $profile, array $settings, string $path ): array {
		if ( $profile->is_raw() ) {
			return Raw_Settings::check( $settings, $path );
		}
		$issues = array();
		foreach ( $settings as $key => $value ) {
			if ( null === $profile->rule_for( (string) $key ) ) {
				$issues[] = Errors::issue(
					'unsupported_attribute',
					sprintf( '"%s" is not authorable here. Allowed: %s', $key, implode( ', ', array_keys( $profile->settings() ) ) ),
					"{$path}.{$key}"
				);
			} elseif ( Raw_Settings::MASK === $value ) {
				$issues[] = Errors::issue( 'masked_value', 'This value is hidden when read. Leave the setting out to keep it, or give the real value.', "{$path}.{$key}" );
			}
		}

		return $issues;
	}

	private function check_attribute_names( array $allowed, array $values, string $path ): array {
		$issues = array();

		foreach ( array_keys( $values ) as $key ) {
			if ( ! isset( $allowed[ $key ] ) ) {
				$issues[] = Errors::issue(
					'unsupported_attribute',
					sprintf( '"%s" is not authorable here. Allowed: %s', $key, implode( ', ', array_keys( $allowed ) ) ),
					"{$path}.{$key}"
				);
			}
		}

		return $issues;
	}
}
