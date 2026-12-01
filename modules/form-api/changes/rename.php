<?php

namespace JFB_Modules\Form_Api\Changes;

use JFB_Modules\Form_Api\Errors;
use JFB_Modules\Form_Api\Profiles\Attribute_Rules;
use JFB_Modules\Form_Api\Profiles\Registry;
use JFB_Modules\Form_Api\Spec\Model;
use JFB_Modules\Form_Api\Spec\Tree;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Renames a field and rewrites every reference the API understands:
 * calculated formulas, conditional block conditions, action conditions, action field
 * references and field maps, `%field%` macros in action texts, and the preset map.
 *
 * If the old name appears anywhere the API cannot rewrite safely (opaque blocks or actions,
 * attributes or settings outside profiles), the rename is refused and the places are listed.
 */
final class Rename {

	/**
	 * @var Registry
	 */
	private $registry;

	public function __construct( Registry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * @return string|array Summary, or issues.
	 */
	public function apply( Model $model, array $operation, string $path ) {
		$node_path = $model->locate( $operation['id'] ?? null );
		if ( null === $node_path ) {
			return array( Errors::issue( 'node_not_found', 'Field not found.', "{$path}.id" ) );
		}

		$node    = Tree::get( $model->blocks, $node_path );
		$profile = $this->registry->node_profile( $node );
		if ( ! $profile || ! $profile->has_name() ) {
			return array( Errors::issue( 'invalid_operation', 'Only profiled fields can be renamed.', "{$path}.id" ) );
		}

		$new_name = $operation['name'] ?? null;
		if ( ! is_string( $new_name ) || ! preg_match( Attribute_Rules::FIELD_NAME_PATTERN, $new_name ) ) {
			return array( Errors::issue( 'invalid_value', 'name must be a lowercase field name.', "{$path}.name" ) );
		}
		$old = (string) ( $node['attrs']['name'] ?? $profile->registered_defaults()['name'] ?? '' );
		if ( $old === $new_name ) {
			return array( Errors::issue( 'invalid_operation', 'The field already has this name.', "{$path}.name" ) );
		}

		$scope_path = $this->scope_path( $model->blocks, $node_path );
		$blocked    = $this->opaque_references( $model, $old, $node['__id'] );
		if ( $blocked ) {
			return array(
				Errors::issue(
					'reference_in_opaque_content',
					"\"{$old}\" is referenced where the API cannot rewrite it safely: " . implode( ', ', array_slice( $blocked, 0, 10 ) ) . '. Rename it in the editor instead.',
					"{$path}.id"
				),
			);
		}

		$node['attrs']['name'] = $new_name;
		$node['__dirty']       = true;
		$model->blocks         = Tree::replace( $model->blocks, $node_path, $node );

		$scope_root    = null === $scope_path ? $model->blocks : Tree::get( $model->blocks, $scope_path )['innerBlocks'];
		$rewritten     = $this->rewrite_blocks( $scope_root, $old, $new_name, null !== $scope_path );
		$model->blocks = null === $scope_path
			? $rewritten
			: Tree::replace( $model->blocks, $scope_path, array_merge( Tree::get( $model->blocks, $scope_path ), array( 'innerBlocks' => $rewritten ) ) );

		if ( null === $scope_path ) {
			$this->rewrite_actions( $model, $old, $new_name );
			$this->rewrite_preset( $model, $old, $new_name );
		}

		return sprintf( 'Rename field "%s" to "%s" and update its references', $old, $new_name );
	}

	/**
	 * Index path of the closest scope container (repeater) around the node, or null for the root scope.
	 */
	private function scope_path( array $blocks, array $node_path ) {
		for ( $length = count( $node_path ) - 1; $length > 0; $length-- ) {
			$ancestor_path = array_slice( $node_path, 0, $length );
			$profile       = $this->registry->block( Tree::get( $blocks, $ancestor_path )['blockName'] );
			if ( $profile && $profile->is_scope() ) {
				return $ancestor_path;
			}
		}

		return null;
	}

	/**
	 * Formulas and conditions inside the scope. Nested repeaters with their own field of the same
	 * name shadow the outer one; inside a repeater scope, only that repeater is rewritten.
	 */
	private function rewrite_blocks( array $blocks, string $old, string $new_name, bool $in_scope ): array {
		foreach ( $blocks as $index => $node ) {
			$profile = $this->registry->node_profile( $node );
			$attrs   = $node['attrs'] ?? array();
			$changed = false;

			if ( $profile && is_string( $attrs['calc_formula'] ?? null ) && false !== strpos( $attrs['calc_formula'], "%{$old}%" ) ) {
				$attrs['calc_formula'] = str_replace( "%{$old}%", "%{$new_name}%", $attrs['calc_formula'] );
				$changed               = true;
			}
			if ( $profile && $profile->rule( 'conditions' ) && is_array( $attrs['conditions'] ?? null ) ) {
				foreach ( $attrs['conditions'] as $row_index => $row ) {
					if ( is_array( $row ) && ( $row['field'] ?? null ) === $old ) {
						$attrs['conditions'][ $row_index ]['field'] = $new_name;
						$changed                                    = true;
					}
					if ( is_array( $row ) && ( $row['value'] ?? null ) === "%{$old}%" ) {
						$attrs['conditions'][ $row_index ]['value'] = "%{$new_name}%";
						$changed                                    = true;
					}
				}
			}
			if ( $changed ) {
				$node['attrs']   = $attrs;
				$node['__dirty'] = true;
			}

			$shadowed = $profile && $profile->is_scope() && $this->declares( $node['innerBlocks'] ?? array(), $old );
			if ( ! $shadowed && ! ( $profile && $profile->is_scope() && $in_scope ) ) {
				$node['innerBlocks'] = $this->rewrite_blocks( $node['innerBlocks'] ?? array(), $old, $new_name, $in_scope );
			}
			$blocks[ $index ] = $node;
		}

		return $blocks;
	}

	private function declares( array $blocks, string $name ): bool {
		foreach ( $blocks as $node ) {
			if ( ( $node['attrs']['name'] ?? null ) === $name ) {
				return true;
			}
		}

		return false;
	}

	private function rewrite_actions( Model $model, string $old, string $new_name ) {
		foreach ( $model->actions as $index => $action ) {
			$type    = (string) ( $action['type'] ?? '' );
			$profile = $this->registry->action( $type );
			if ( ! $profile ) {
				continue;
			}
			$settings = (array) ( $action['settings'][ $type ] ?? array() );
			$before   = wp_json_encode( array( $settings, $action['conditions'] ?? array() ) );

			foreach ( $profile->settings_for( $settings ) as $setting => $rule ) {
				if ( isset( $settings[ $setting ] ) ) {
					$settings[ $setting ] = \JFB_Modules\Form_Api\Profiles\Action_Rules::rename_refs( $rule, $settings[ $setting ], $old, $new_name );
				}
			}
			foreach ( $profile->macro_settings() as $setting ) {
				if ( is_string( $settings[ $setting ] ?? null ) ) {
					$settings[ $setting ] = str_replace( "%{$old}%", "%{$new_name}%", $settings[ $setting ] );
				}
			}
			foreach ( (array) ( $action['conditions'] ?? array() ) as $row_index => $row ) {
				if ( is_array( $row ) && ( $row['field'] ?? null ) === $old ) {
					$action['conditions'][ $row_index ]['field'] = $new_name;
				}
			}

			$action['settings'][ $type ] = $settings;
			if ( wp_json_encode( array( $settings, $action['conditions'] ?? array() ) ) !== $before ) {
				$model->actions[ $index ] = $action;
				$model->actions_dirty     = true;
			}
		}
	}

	private function rewrite_preset( Model $model, string $old, string $new_name ) {
		$map = $model->preset['fields_map'] ?? null;
		if ( ! is_array( $map ) || ! array_key_exists( $old, $map ) ) {
			return;
		}

		$renamed = array();
		foreach ( $map as $field => $rule ) {
			$renamed[ $field === $old ? $new_name : $field ] = $rule;
		}
		$model->preset['fields_map'] = $renamed;
		$model->preset_dirty         = true;
	}

	/**
	 * Places outside the rewritable profile that mention the field name.
	 *
	 * @return string[]
	 */
	private function opaque_references( Model $model, string $old, string $self_id ): array {
		$places   = array();
		$mentions = function ( $data ) use ( $old ) {
			$json = wp_json_encode( $data );
			return false !== strpos( $json, "%{$old}%" ) || false !== strpos( $json, '"' . $old . '"' );
		};

		Tree::walk(
			$model->blocks,
			function ( $node ) use ( &$places, $mentions, $self_id ) {
				$profile = null === $node['blockName'] ? null : $this->registry->node_profile( $node );
				$attrs   = $node['attrs'] ?? array();

				if ( ! $profile ) {
					if ( $mentions( array( $attrs, $node['innerHTML'] ?? '' ) ) ) {
						$places[] = 'block ' . $node['__id'];
					}
					return;
				}
				$other = array_diff_key( $attrs, $profile->attributes() );
				if ( $node['__id'] !== $self_id && $mentions( $other ) ) {
					$places[] = 'block ' . $node['__id'] . ' (attributes outside the profile)';
				}
			}
		);

		foreach ( $model->actions as $action ) {
			$type    = (string) ( $action['type'] ?? '' );
			$profile = $this->registry->action( $type );
			$id      = (int) ( $action['id'] ?? 0 );

			if ( ! $profile ) {
				if ( $mentions( $action ) ) {
					$places[] = "action #{$id} ({$type})";
				}
				continue;
			}
			$stored = (array) ( $action['settings'][ $type ] ?? array() );
			$other  = array_diff_key( $stored, $profile->settings_for( $stored ), $profile->fixed() );
			if ( $mentions( $other ) || ( null === Action_Conditions::to_authoring( (array) ( $action['conditions'] ?? array() ) ) && $mentions( $action['conditions'] ) ) ) {
				$places[] = "action #{$id} (settings outside the profile)";
			}
		}

		$preset = Preset::to_authoring( $model->preset );
		if ( ! empty( $preset['opaque'] ) && $mentions( $model->preset ) ) {
			$places[] = 'preset';
		}

		return $places;
	}
}
