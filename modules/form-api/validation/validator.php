<?php

namespace JFB_Modules\Form_Api\Validation;

use JFB_Modules\Form_Api\Changes\Action_Conditions;
use JFB_Modules\Form_Api\Changes\Preset;
use JFB_Modules\Form_Api\Site\Site_Schema;
use JFB_Modules\Form_Api\Errors;
use JFB_Modules\Form_Api\Profiles\Attribute_Rules;
use JFB_Modules\Form_Api\Profiles\Registry;
use JFB_Modules\Form_Api\Serialization\Static_Markup;
use JFB_Modules\Form_Api\Spec\Model;
use JFB_Modules\Form_Api\Spec\Tree;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Validates a whole form model against profiles.
 *
 * Problems in nodes/actions changed by the current plan are errors; the same problems in
 * untouched parts are warnings, so a plan is never blocked by pre-existing content.
 * `coverage` lists what was not analyzed (opaque blocks and actions).
 */
final class Validator {

	const MAX_SOURCE_OPTIONS = 200;

	/**
	 * @var Registry
	 */
	private $registry;

	public function __construct( Registry $registry ) {
		$this->registry = $registry;
	}

	public function validate( Model $model, array $touched_actions = array() ): array {
		$issues   = array();
		$coverage = array();
		$scopes   = array();
		$fields   = array();
		$buttons  = 0;
		$formulas = array();
		$risks    = array();
		$watchers = array();
		$roots    = array();
		$choices  = array();

		Tree::walk(
			$model->blocks,
			function ( $node, $path, $ancestors ) use ( &$issues, &$coverage, &$scopes, &$fields, &$buttons, &$formulas, &$risks, &$watchers, &$roots, &$choices ) {
				$name    = $node['blockName'];
				$profile = null === $name ? null : $this->registry->node_profile( $node );
				$dirty   = ! empty( $node['__dirty'] ) || 0 === strpos( (string) ( $node['__id'] ?? '' ), 'n' );
				$where   = 'blocks[' . ( $node['__id'] ?? implode( '.', $path ) ) . ']';

				if ( null === $name ) {
					$coverage[] = array(
						'path'   => $where,
						'reason' => 'classic content is preserved but not analyzed',
					);
					return;
				}

				$scope = $this->scope_key( $ancestors );

				if ( ! $profile ) {
					if ( 0 === strpos( $name, 'jet-forms/' ) && is_string( $node['attrs']['name'] ?? null ) ) {
						$scopes[ $scope ][ $node['attrs']['name'] ][] = array( $where, false );
						if ( 'root' === $scope ) {
							$fields[ $node['attrs']['name'] ] = true;
						}
					}
					if ( 'jet-forms/submit-field' === $name ) {
						++$buttons;
					}
					$coverage[] = array(
						'path'   => $where,
						'reason' => "{$name} has no authoring profile; preserved as is",
					);
					return;
				}

				if ( 'button' === $profile->kind() ) {
					++$buttons;
				}

				$attrs    = $node['attrs'] ?? array();
				$defaults = $profile->registered_defaults();

				foreach ( $profile->attributes() as $attribute => $rule ) {
					if ( in_array( $attribute, $profile->virtual(), true ) ) {
						$attrs[ $attribute ] = Static_Markup::virtual_value( $node, $attribute );
					}
					$value = array_key_exists( $attribute, $attrs ) ? $attrs[ $attribute ] : ( $defaults[ $attribute ] ?? null );
					if ( ! array_key_exists( $attribute, $attrs ) ) {
						if ( ! empty( $rule['required'] ) && $dirty ) {
							$issues[] = Errors::issue( 'missing_attribute', "\"{$attribute}\" is required.", "{$where}.attrs.{$attribute}" );
						}
						continue;
					}
					foreach ( Attribute_Rules::check( $rule, $value, "{$where}.attrs.{$attribute}" ) as $issue ) {
						$issues[] = $this->severity( $issue, $dirty );
					}
				}

				$issues = array_merge( $issues, $this->cross_attribute_checks( $attrs, $where, $dirty ) );

				foreach ( $profile->required_when() as $attribute => $condition ) {
					list( $other, $expected ) = $condition;
					$current                  = $attrs[ $other ] ?? $defaults[ $other ] ?? null;
					if ( $current === $expected && '' === (string) ( $attrs[ $attribute ] ?? '' ) ) {
						$issues[] = $this->severity(
							Errors::issue( 'missing_attribute', "\"{$attribute}\" is required when \"{$other}\" is \"{$expected}\".", "{$where}.attrs.{$attribute}" ),
							$dirty
						);
					}
				}

				if ( isset( $attrs['field_options'], $attrs['default'] ) && '' !== $attrs['default'] && is_array( $attrs['field_options'] )
					&& ! in_array( $attrs['default'], array_column( $attrs['field_options'], 'value' ), true ) ) {
					$issues[] = $this->severity( Errors::issue( 'invalid_default', 'Default must be one of the option values.', "{$where}.attrs.default" ), $dirty );
				}

				if ( $profile->rule( 'conditions' ) && is_array( $attrs['conditions'] ?? null ) ) {
					$watchers[] = array(
						'where'  => $where,
						'scope'  => $scope,
						'fields' => Attribute_Rules::condition_references( $attrs['conditions'] ),
						'rows'   => $attrs['conditions'],
						'dirty'  => $dirty,
					);
				}

				if ( $dirty ) {
					foreach ( $profile->risks() as $risk ) {
						list( $attribute, $value, $label ) = $risk;
						if ( ( $attrs[ $attribute ] ?? null ) === $value ) {
							$risks[] = $label;
						}
					}
				}

				if ( $profile->has_name() ) {
					$field_name                        = (string) ( $attrs['name'] ?? $defaults['name'] ?? '' );
					$scopes[ $scope ][ $field_name ][] = array( $where, $dirty );
					if ( is_array( $attrs['field_options'] ?? null ) && 'manual_input' === ( $attrs['field_options_from'] ?? 'manual_input' ) ) {
						$choices[ $scope ][ $field_name ] = array_map( 'strval', array_column( $attrs['field_options'], 'value' ) );
					}
					if ( 'root' === $scope ) {
						$fields[ $field_name ] = (string) ( $attrs['field_type'] ?? $defaults['field_type'] ?? $name );
						$roots[ $field_name ]  = array( $name, array_key_exists( 'default', $attrs ) && '' !== $attrs['default'], $attrs, self::inner_names( $node ) );
					}
					if ( is_string( $attrs['calc_formula'] ?? null ) ) {
						$parsed = Formula::parse( $attrs['calc_formula'] );
						if ( $parsed['valid'] ) {
							$formulas[] = array(
								'where'      => $where,
								'scope'      => $scope,
								'name'       => $field_name,
								'references' => $parsed['references'],
								'dirty'      => $dirty,
							);
						}
					}
				}

				$from = $attrs['field_options_from'] ?? 'manual_input';
				if ( isset( $attrs['field_options'] ) && 'manual_input' !== $from && $dirty ) {
					$issues[] = Errors::issue( 'unsupported_option_source', 'Options come from a source for this field; a manual list cannot be set. Set field_options_from to manual_input first.', "{$where}.attrs.field_options" );
				}
				if ( in_array( $from, array( 'posts', 'terms' ), true ) && $profile->rule( 'field_options_from' ) ) {
					$issues = array_merge( $issues, $this->option_source_issues( $attrs, $from, $where, $dirty ) );
				}
			}
		);

		foreach ( $scopes as $scope => $names ) {
			foreach ( $names as $field_name => $places ) {
				if ( count( $places ) < 2 ) {
					continue;
				}
				$any_dirty = (bool) array_filter( array_column( $places, 1 ) );
				foreach ( $places as $place ) {
					$issues[] = Errors::issue(
						'duplicate_field_name',
						"Field name \"{$field_name}\" is used more than once in the same scope.",
						"{$place[0]}.attrs.name",
						$any_dirty ? 'error' : 'warning'
					);
				}
			}
		}

		$issues = array_merge( $issues, $this->validate_formulas( $formulas, $scopes ) );
		foreach ( $watchers as $watcher ) {
			foreach ( array_unique( $watcher['fields'] ) as $field ) {
				if ( ! isset( $scopes[ $watcher['scope'] ][ $field ] ) && ! isset( $scopes['root'][ $field ] ) ) {
					$issues[] = $this->severity(
						Errors::issue( 'missing_field_reference', "Condition uses field \"{$field}\", which is not in this scope or at the root.", "{$watcher['where']}.attrs.conditions" ),
						$watcher['dirty']
					);
				}
			}
			foreach ( $watcher['rows'] as $index => $row ) {
				$field = is_array( $row ) && is_string( $row['field'] ?? null ) ? $row['field'] : null;
				$known = $choices[ $watcher['scope'] ][ $field ] ?? $choices['root'][ $field ] ?? null;
				if ( null === $known || ! in_array( $row['operator'] ?? null, array( 'equal', 'not_equal', 'one_of', 'not_one_of' ), true ) || ! is_string( $row['value'] ?? null ) || 0 === strpos( $row['value'], '%' ) ) {
					continue;
				}
				$issue = $this->option_issue( $row['value'], $row['operator'], $field, $known, "{$watcher['where']}.attrs.conditions[{$index}].value" );
				if ( $issue ) {
					$issues[] = $this->severity( $issue, $watcher['dirty'] );
				}
			}
		}
		$issues = array_merge( $issues, $this->validate_actions( $model, $fields, $touched_actions, $coverage, $risks, $roots, $choices['root'] ?? array() ) );
		$issues = array_merge( $issues, $this->validate_preset( $model, $roots, $coverage, $risks, $fields ) );

		$issues = array_merge( $issues, $this->trailing_break_issues( $model ) );

		if ( 0 === $buttons ) {
			$issues[] = Errors::issue( 'missing_submit', 'The form has no submit button.', 'blocks', 'warning' );
		}

		$errors   = array_values( array_filter( $issues, array( $this, 'is_error' ) ) );
		$warnings = array_values( array_filter( $issues, array( $this, 'is_warning' ) ) );

		return array(
			'valid'    => ! $errors,
			'errors'   => $errors,
			'warnings' => $warnings,
			'coverage' => $coverage,
			'risks'    => array_values( array_unique( $risks ) ),
		);
	}

	/**
	 * Formula references must resolve in the field's own scope or at the root; calculated
	 * fields must not depend on themselves, directly or through other calculated fields.
	 */
	private function validate_formulas( array $formulas, array $scopes ): array {
		$issues = array();
		$graph  = array();
		$keys   = array();

		foreach ( $formulas as $formula ) {
			$keys[ $formula['scope'] . ':' . $formula['name'] ] = $formula;
		}

		foreach ( $formulas as $formula ) {
			$key           = $formula['scope'] . ':' . $formula['name'];
			$graph[ $key ] = array();

			foreach ( $formula['references'] as $reference ) {
				if ( isset( $scopes[ $formula['scope'] ][ $reference ] ) ) {
					$target = $formula['scope'] . ':' . $reference;
				} elseif ( isset( $scopes['root'][ $reference ] ) ) {
					$target = 'root:' . $reference;
				} else {
					$issues[] = $this->severity(
						Errors::issue( 'missing_field_reference', "Formula references %{$reference}%, which is not a field in this scope or at the root.", "{$formula['where']}.attrs.calc_formula" ),
						$formula['dirty']
					);
					continue;
				}
				if ( isset( $keys[ $target ] ) ) {
					$graph[ $key ][] = $target;
				}
			}
		}

		$state = array();
		$visit = function ( $key, array $trail ) use ( &$visit, &$state, $graph ) {
			if ( 'done' === ( $state[ $key ] ?? null ) ) {
				return null;
			}
			if ( 'open' === ( $state[ $key ] ?? null ) ) {
				return array_merge( array_slice( $trail, array_search( $key, $trail, true ) ), array( $key ) );
			}
			$state[ $key ] = 'open';
			foreach ( $graph[ $key ] as $next ) {
				$cycle = $visit( $next, array_merge( $trail, array( $key ) ) );
				if ( $cycle ) {
					return $cycle;
				}
			}
			$state[ $key ] = 'done';

			return null;
		};

		foreach ( array_keys( $graph ) as $key ) {
			$cycle = $visit( $key, array() );
			if ( $cycle ) {
				$names    = array_map(
					function ( $node ) {
						return substr( $node, strrpos( $node, ':' ) + 1 );
					},
					$cycle
				);
				$issues[] = Errors::issue( 'formula_cycle', 'Calculated fields depend on each other in a loop: ' . implode( ' → ', $names ) . '.', "{$keys[ $key ]['where']}.attrs.calc_formula" );
				break;
			}
		}

		return $issues;
	}

	/**
	 * Names of the fields inside a block (repeater rows).
	 */
	private static function inner_names( array $node ): array {
		$names = array();
		Tree::walk(
			$node['innerBlocks'] ?? array(),
			function ( $child ) use ( &$names ) {
				if ( is_string( $child['attrs']['name'] ?? null ) ) {
					$names[] = $child['attrs']['name'];
				}
			}
		);

		return $names;
	}

	private function validate_preset( Model $model, array $roots, array &$coverage, array &$risks, array $fields = array() ): array {
		$preset = Preset::to_authoring( $model->preset );
		if ( null === $preset ) {
			return array();
		}
		if ( ! empty( $preset['opaque'] ) ) {
			$coverage[] = array(
				'path'   => 'preset',
				'reason' => 'preset uses settings outside the authoring profile; preserved as is',
			);
			return array();
		}

		$issues = Preset::check( $preset, 'preset' );
		$risks  = array_merge( $risks, Preset::risks( $preset ) );
		foreach ( $preset['map'] ?? array() as $field => $prop ) {
			if ( ! isset( $roots[ $field ] ) ) {
				$issues[] = Errors::issue( 'missing_field_reference', "Preset maps \"{$field}\", which is not a root field.", "preset.map.{$field}" );
				continue;
			}
			list( $type, $has_default, $target_attrs, $inner ) = array_pad( $roots[ $field ], 4, array() );
			$is_meta = is_string( $prop ) && 0 === strpos( $prop, 'meta:' );
			if ( 'jet-forms/calculated-field' === $type || ( ! $is_meta && 'jet-forms/repeater-field' === $type ) ) {
				$issues[] = Errors::issue( 'invalid_preset_target', "{$type} cannot be prefilled by this preset value" . ( 'jet-forms/repeater-field' === $type ? ' (a repeater takes meta:<key> of a repeater field)' : '' ) . '.', "preset.map.{$field}" );
			} elseif ( 'jet-forms/text-field' === $type && 'password' === ( $fields[ $field ] ?? '' ) ) {
				$issues[] = Errors::issue( 'invalid_preset_target', 'Password fields are never prefilled.', "preset.map.{$field}" );
			} else {
				$allowed = Preset::target_issue( (string) $prop, $type, is_string( $fields[ $field ] ?? null ) ? $fields[ $field ] : '', (array) $target_attrs );
				if ( null !== $allowed ) {
					$issues[] = Errors::issue( 'invalid_preset_target', "\"{$prop}\" does not fit field \"{$field}\". It can fill: {$allowed}.", "preset.map.{$field}" );
				}
			}
			if ( $is_meta ) {
				$subtypes = 'term' === $preset['source'] && 'query_var' === $preset['from'] ? array( (string) ( $preset['taxonomy'] ?? '' ) ) : array();
				$stored   = Site_Schema::meta_format( substr( $prop, 5 ), $preset['source'], $subtypes );
				$problem  = Preset::stored_issue( $stored ?? array( 'format' => 'unknown' ), $type, (array) $target_attrs, (array) $inner );
				if ( $problem ) {
					$issues[] = Errors::issue( 'preset_format_mismatch', "\"{$field}\" ← {$prop}: {$problem[1]}", "preset.map.{$field}", $problem[0] );
				}
			}
			if ( 'jet-forms/hidden-field' === $type && ( 'manual_input' !== ( $target_attrs['field_value'] ?? 'post_id' ) || '' !== (string) ( $target_attrs['hidden_value'] ?? '' ) ) ) {
				$issues[] = Errors::issue( 'preset_ignored', "A hidden field takes the preset only when its own value is empty: set field_value \"manual_input\" and leave hidden_value empty on \"{$field}\".", "preset.map.{$field}" );
			}
			if ( $has_default ) {
				$issues[] = Errors::issue( 'default_conflicts_preset', "Field \"{$field}\" has a literal default and a preset value; keep one.", "preset.map.{$field}" );
			}
		}

		$issues = array_map(
			function ( $issue ) use ( $model ) {
				return $this->severity( $issue, $model->preset_dirty );
			},
			$issues
		);
		// Always a warning: the key may be filled later, and keys in use are sampled.
		foreach ( Preset::meta_keys( $preset ) as $key ) {
			if ( ! Preset::parse_prop( $preset['source'], "meta:{$key}" ) ) {
				continue;
			}
			$subtypes = 'term' === $preset['source'] && 'query_var' === $preset['from'] ? array( (string) ( $preset['taxonomy'] ?? '' ) ) : array();
			if ( ! Site_Schema::is_known_key( $key, $preset['source'], $subtypes ) ) {
				$issues[] = Errors::issue( 'unknown_meta_key', "No {$preset['source']} on this site has the meta key \"{$key}\" registered or in use. Check the name with get-site-schema or confirm it with the user.", 'preset.map', 'warning' );
			}
		}
		// Always a warning: the action can be added later.
		if ( 'form_record' === $preset['source'] && ! in_array( 'save_record', array_column( $model->actions, 'type' ), true ) ) {
			$issues[] = Errors::issue( 'preset_without_records', 'A form record preset reads records of this form, but the form has no Save Form Record action.', 'preset', 'warning' );
		}

		return $issues;
	}

	/**
	 * JetFormBuilder treats a page break that is the very last root block as the label of the last
	 * page. Anything after it (the editor's empty paragraph, for example) turns it into a real break,
	 * which adds an empty page after the submit button.
	 */
	private function trailing_break_issues( Model $model ): array {
		$last_break = null;
		foreach ( $model->blocks as $index => $node ) {
			if ( 'jet-forms/form-break-field' === $node['blockName'] ) {
				$last_break = $index;
			}
		}
		if ( null === $last_break ) {
			return array();
		}
		$submit_before = false;
		foreach ( array_slice( $model->blocks, 0, $last_break ) as $node ) {
			$submit_before = $submit_before || 'jet-forms/submit-field' === $node['blockName'];
		}
		$path = "blocks[{$model->blocks[ $last_break ]['__id']}]";
		if ( count( $model->blocks ) - 1 === $last_break ) {
			// Valid for JetFormBuilder (it only labels the last page), but shown as a Next button in the editor.
			return $submit_before
				? array( Errors::issue( 'trailing_page_break', 'The last block is a page break after the submit button. JetFormBuilder does not render it (it only names the last page in the progress bar), but the editor shows it as a Next button, and any block added after it creates an empty page. Remove it unless the last page label is needed.', $path, 'warning' ) )
				: array();
		}
		foreach ( array_slice( $model->blocks, $last_break + 1 ) as $node ) {
			if ( 'core/paragraph' !== $node['blockName'] || '' !== trim( wp_strip_all_tags( (string) ( $node['innerHTML'] ?? '' ) ) ) ) {
				return array();
			}
		}

		return $submit_before
			? array( Errors::issue( 'empty_last_page', 'The last page break is followed only by empty paragraphs, after the submit button: it adds an empty page. Remove the break and the empty paragraphs.', $path, 'warning' ) )
			: array();
	}

	/**
	 * Posts/terms option sources: the value key must fit the source; very long lists are reported,
	 * because JetFormBuilder renders every published post or term as an option.
	 */
	private function option_source_issues( array $attrs, string $from, string $where, bool $dirty ): array {
		$issues = array();
		$key    = (string) ( $attrs['value_from_key'] ?? '' );
		$keys   = 'posts' === $from ? array( '', 'post_title', 'post_name' ) : array( '', 'name', 'slug' );
		if ( ! in_array( $key, $keys, true ) ) {
			$issues[] = $this->severity( Errors::issue( 'invalid_value', "value_from_key for {$from} must be one of: \"" . implode( '", "', $keys ) . '" (empty = ID).', "{$where}.attrs.value_from_key" ), $dirty );
		}

		if ( 'posts' === $from ) {
			$type  = (string) ( $attrs['field_options_post_type'] ?? 'post' );
			$count = post_type_exists( $type ) ? (int) ( wp_count_posts( $type )->publish ?? 0 ) : 0;
		} else {
			$tax   = (string) ( $attrs['field_options_tax'] ?? 'category' );
			$count = taxonomy_exists( $tax ) ? (int) wp_count_terms( array( 'taxonomy' => $tax, 'hide_empty' => false ) ) : 0;
		}
		if ( $count > self::MAX_SOURCE_OPTIONS ) {
			$issues[] = Errors::issue( 'large_option_source', "The source has {$count} items; every one becomes an option. Consider a narrower post type or taxonomy.", "{$where}.attrs.field_options_from", 'warning' );
		}

		return $issues;
	}

	/**
	 * A condition literal that is not one of the field's option values never matches.
	 * An error when the condition was changed by the plan; a warning otherwise, which is also
	 * how a plan that replaces options reports the conditions it orphans.
	 */
	private function option_issue( string $value, string $operator, string $field, array $known, string $path ) {
		$values  = in_array( $operator, array( 'one_of', 'not_one_of' ), true ) ? array_map( 'trim', explode( ',', $value ) ) : array( $value );
		$missing = array_values( array_diff( $values, $known ) );

		return $missing
			? Errors::issue( 'unknown_option_value', "Field \"{$field}\" has no option \"" . implode( '", "', $missing ) . '"; the condition never matches it.', $path )
			: null;
	}

	/**
	 * Operator rules by field type for action conditions (JetFormBuilder compares raw submitted values).
	 *
	 * @return array|null Issue or null.
	 */
	private function operator_issue( array $row, string $block, array $known, string $path ) {
		$operator = $row['operator'];
		$type     = str_replace( 'jet-forms/', '', $block );

		if ( in_array( $block, array( 'jet-forms/repeater-field', 'jet-forms/media-field' ), true ) ) {
			return Errors::issue( 'incompatible_condition_operator', "A {$type} value cannot be tested by an action condition.", "{$path}.field" );
		}
		if ( 'jet-forms/checkbox-field' === $block && in_array( $operator, array( 'equal', 'greater', 'less', 'between' ), true ) ) {
			return Errors::issue( 'incompatible_condition_operator', "A checkbox field holds a list of values; \"{$operator}\" never matches it. Use one_of or contain.", "{$path}.operator" );
		}
		if ( in_array( $operator, array( 'greater', 'less', 'between' ), true ) ) {
			$numeric = in_array( $block, array( 'jet-forms/number-field', 'jet-forms/range-field', 'jet-forms/calculated-field', 'jet-forms/hidden-field' ), true )
				|| ( $known && ! array_filter(
					$known,
					function ( $value ) {
						return ! is_numeric( $value );
					}
				) );
			if ( ! $numeric ) {
				return Errors::issue( 'incompatible_condition_operator', "\"{$operator}\" compares numbers, but \"{$row['field']}\" is a {$type} field. Use a number, range, calculated or hidden field, or options with numeric values.", "{$path}.operator" );
			}
		}

		return null;
	}

	private function validate_actions( Model $model, array $fields, array $touched, array &$coverage, array &$risks, array $roots = array(), array $choices = array() ): array {
		$issues = array();

		foreach ( $model->actions as $index => $action ) {
			$type    = (string) ( $action['type'] ?? '' );
			$profile = $this->registry->action( $type );
			$id      = (int) ( $action['id'] ?? 0 );
			$where   = "actions[{$id}]";
			$dirty   = in_array( $id, $touched, true );

			if ( ! $profile ) {
				$coverage[] = array(
					'path'   => $where,
					'reason' => "action \"{$type}\" has no authoring profile; preserved as is",
				);
				continue;
			}

			$settings = (array) ( $action['settings'][ $type ] ?? array() );

			if ( $profile->is_raw() ) {
				$coverage[] = array(
					'path'   => $where,
					'reason' => "action \"{$type}\" has no strict profile; settings are stored as given and listed in the pre-publish check",
				);
				if ( $dirty ) {
					$issues  = array_merge( $issues, \JFB_Modules\Form_Api\Profiles\Raw_Settings::check( $settings, "{$where}.settings" ) );
					$risks[] = 'unprofiled_action';
				}
			}

			foreach ( $profile->settings_for( $settings ) as $setting => $rule ) {
				if ( ! array_key_exists( $setting, $settings ) ) {
					if ( ! empty( $rule['required'] ) ) {
						$issues[] = $this->severity( Errors::issue( 'missing_setting', "\"{$setting}\" is required.", "{$where}.settings.{$setting}" ), $dirty );
					}
					continue;
				}
				foreach ( Attribute_Rules::check( $rule, $settings[ $setting ], "{$where}.settings.{$setting}" ) as $issue ) {
					$issues[] = $this->severity( $issue, $dirty );
				}
				if ( 'field_ref' !== $rule['type'] ) {
					foreach ( \JFB_Modules\Form_Api\Profiles\Action_Rules::field_refs( $rule, $settings[ $setting ] ) as $mapped ) {
						if ( ! isset( $fields[ $mapped ] ) ) {
							$issues[] = $this->severity( Errors::issue( 'missing_field_reference', "Field \"{$mapped}\" does not exist at the form root.", "{$where}.settings.{$setting}" ), $dirty );
						}
					}
				}
				if ( 'field_ref' === $rule['type'] && is_string( $settings[ $setting ] ) && '' !== $settings[ $setting ] && ! isset( $fields[ $settings[ $setting ] ] ) ) {
					$issues[] = $this->severity(
						Errors::issue( 'missing_field_reference', "Field \"{$settings[ $setting ]}\" does not exist at the form root.", "{$where}.settings.{$setting}" ),
						$dirty
					);
				} elseif ( 'field_ref' === $rule['type'] && isset( $rule['field_type'] ) && is_string( $settings[ $setting ] ) && $rule['field_type'] !== $fields[ $settings[ $setting ] ] ) {
					$issues[] = $this->severity(
						Errors::issue( 'invalid_field_reference', "Field \"{$settings[ $setting ]}\" must be a {$rule['field_type']} field.", "{$where}.settings.{$setting}" ),
						$dirty
					);
				}
			}

			foreach ( $profile->required_when() as $setting => $condition ) {
				list( $other, $expected ) = $condition;
				if ( ( $settings[ $other ] ?? null ) === $expected && empty( $settings[ $setting ] ) ) {
					$issues[] = $this->severity(
						Errors::issue( 'missing_setting', "\"{$setting}\" is required when \"{$other}\" is \"{$expected}\".", "{$where}.settings.{$setting}" ),
						$dirty
					);
				}
			}

			$conditions = Action_Conditions::to_authoring( (array) ( $action['conditions'] ?? array() ) );
			if ( null === $conditions ) {
				$coverage[] = array(
					'path'   => "{$where}.conditions",
					'reason' => 'conditions use settings outside the authoring profile; preserved as is',
				);
			} else {
				foreach ( Attribute_Rules::check( array( 'type' => 'action_conditions' ), $conditions, "{$where}.conditions" ) as $issue ) {
					$issues[] = $this->severity( $issue, $dirty );
				}
				foreach ( $conditions as $index => $row ) {
					if ( is_string( $row['field'] ?? null ) && ! isset( $fields[ $row['field'] ] ) ) {
						$issues[] = $this->severity( Errors::issue( 'missing_field_reference', "Condition uses field \"{$row['field']}\", which is not a root field.", "{$where}.conditions[{$index}].field" ), $dirty );
						continue;
					}
					if ( ! isset( $roots[ $row['field'] ], $row['operator'] ) || ! is_string( $row['value'] ?? null ) ) {
						continue;
					}
					$known = $choices[ $row['field'] ] ?? array();
					$issue = $this->operator_issue( $row, $roots[ $row['field'] ][0], $known, "{$where}.conditions[{$index}]" );
					if ( $issue ) {
						$issues[] = $this->severity( $issue, $dirty );
					} elseif ( $known && in_array( $row['operator'], array( 'equal', 'one_of' ), true ) ) {
						$issue = $this->option_issue( $row['value'], $row['operator'], $row['field'], $known, "{$where}.conditions[{$index}].value" );
						if ( $issue ) {
							$issues[] = $this->severity( $issue, $dirty );
						}
					}
				}
			}

			if ( $dirty ) {
				foreach ( $profile->risks() as $risk ) {
					list( $setting, $value, $label ) = $risk;
					$current                         = '*' === $setting ? $settings : ( $settings[ $setting ] ?? null );
					if ( '__return_true' === $value || ( $value instanceof \Closure ? ( null !== $current && $value( $current ) ) : $current === $value ) ) {
						$risks[] = $label;
					}
				}
			}

			foreach ( $profile->macro_settings() as $setting ) {
				if ( ! is_string( $settings[ $setting ] ?? null ) ) {
					continue;
				}
				preg_match_all( '/%([a-z][a-z0-9_]{0,63})%/', $settings[ $setting ], $matches );
				foreach ( array_unique( $matches[1] ) as $macro ) {
					if ( ! isset( $fields[ $macro ] ) ) {
						$issues[] = Errors::issue( 'unknown_macro', "Macro %{$macro}% does not match a root field; it may be a non-field macro.", "{$where}.settings.{$setting}", 'warning' );
					}
				}
			}
		}

		return $issues;
	}

	private function cross_attribute_checks( array $attrs, string $where, bool $dirty ): array {
		$issues = array();
		$pairs  = array(
			array( 'minlength', 'maxlength' ),
			array( 'min', 'max' ),
		);

		foreach ( $pairs as $pair ) {
			list( $low, $high ) = $pair;
			if ( ! isset( $attrs[ $low ], $attrs[ $high ] ) || '' === $attrs[ $low ] || '' === $attrs[ $high ] ) {
				continue;
			}
			$numeric  = is_numeric( $attrs[ $low ] ) && is_numeric( $attrs[ $high ] );
			$inverted = $numeric ? $attrs[ $low ] > $attrs[ $high ] : ( is_string( $attrs[ $low ] ) && is_string( $attrs[ $high ] ) && strcmp( $attrs[ $low ], $attrs[ $high ] ) > 0 );
			if ( $inverted ) {
				$issues[] = $this->severity( Errors::issue( 'invalid_range', "\"{$low}\" must not exceed \"{$high}\".", "{$where}.attrs.{$low}" ), $dirty );
			}
		}

		if ( 'password' === ( $attrs['field_type'] ?? '' ) && '' !== (string) ( $attrs['default'] ?? '' ) ) {
			$issues[] = $this->severity( Errors::issue( 'invalid_default', 'A password field cannot have a default value.', "{$where}.attrs.default" ), $dirty );
		}

		$default = $attrs['default'] ?? '';
		if ( is_numeric( $default ) && ( ( is_numeric( $attrs['min'] ?? null ) && $default < $attrs['min'] ) || ( is_numeric( $attrs['max'] ?? null ) && $default > $attrs['max'] ) ) ) {
			$issues[] = $this->severity( Errors::issue( 'invalid_default', 'Default must be between min and max.', "{$where}.attrs.default" ), $dirty );
		}

		return $issues;
	}

	/**
	 * Naming scope: the closest repeater-like ancestor, or the root.
	 */
	private function scope_key( array $ancestors ): string {
		for ( $index = count( $ancestors ) - 1; $index >= 0; $index-- ) {
			$profile = $this->registry->block( $ancestors[ $index ]['blockName'] );
			if ( $profile && $profile->is_scope() ) {
				return (string) $ancestors[ $index ]['__id'];
			}
		}

		return 'root';
	}

	private function severity( array $issue, bool $dirty ): array {
		$issue['severity'] = $dirty ? 'error' : 'warning';

		return $issue;
	}

	private function is_error( array $issue ): bool {
		return 'error' === $issue['severity'];
	}

	private function is_warning( array $issue ): bool {
		return 'warning' === $issue['severity'];
	}
}
