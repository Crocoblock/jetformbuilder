<?php

namespace JFB_Modules\Form_Api\Spec;

use JFB_Modules\Form_Api\Changes\Action_Conditions;
use JFB_Modules\Form_Api\Changes\Preset;
use JFB_Modules\Form_Api\Profiles\Attribute_Rules;
use JFB_Modules\Form_Api\Profiles\Registry;
use JFB_Modules\Form_Api\Profiles\Styles;
use JFB_Modules\Form_Api\Serialization\Static_Markup;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Projects a Model into the public FormSpec (`jfb-formspec/2`).
 *
 * Profiled blocks expose their authorable attributes (stored value or registered default)
 * and the names of other stored attributes. Everything else is opaque: type and children only.
 * Settings of actions without a profile are never returned.
 */
final class Reader {

	const SCHEMA = 'jfb-formspec/2';

	/**
	 * @var Registry
	 */
	private $registry;

	public function __construct( Registry $registry ) {
		$this->registry = $registry;
	}

	public function project( Model $model, string $version ): array {
		$opaque_meta = array_values(
			array_diff( array_keys( $model->meta ), array( '_jf_actions', '_jf_preset', '_jf_args', '_jf_messages' ) )
		);

		return array(
			'schema'      => self::SCHEMA,
			'form_id'     => $model->form_id,
			'version'     => $version,
			'title'       => $model->title,
			'status'      => $model->status,
			'blocks'      => array_map( array( $this, 'node' ), $model->blocks ),
			'actions'     => array_map( array( $this, 'action' ), $model->actions ),
			'preset'      => Preset::to_authoring( $model->preset ),
			'settings'    => $this->settings( $model ),
			'opaque_meta' => $opaque_meta,
		);
	}

	public function settings( Model $model ): array {
		$values = array();
		foreach ( $this->registry->settings() as $key => $setting ) {
			list( $meta_key, $meta_path ) = $setting;
			$values[ $key ]               = $model->settings_object( $meta_key )[ $meta_path ] ?? null;
		}

		return $values;
	}

	public function node( array $block ): array {
		$profile = $this->registry->node_profile( $block );
		$attrs   = $block['attrs'] ?? array();

		if ( null === $block['blockName'] ) {
			return array(
				'id'     => $block['__id'],
				'type'   => 'core/freeform',
				'opaque' => true,
			);
		}

		if ( ! $profile ) {
			return array(
				'id'       => $block['__id'],
				'type'     => $block['blockName'],
				'opaque'   => true,
				'name'     => is_string( $attrs['name'] ?? null ) ? $attrs['name'] : null,
				'children' => array_map( array( $this, 'node' ), $block['innerBlocks'] ?? array() ),
			);
		}

		// Unset attributes show their registered default when it is a valid value, otherwise null.
		$defaults = $profile->registered_defaults();
		$values   = array();
		foreach ( $profile->attributes() as $attribute => $rule ) {
			if ( in_array( $attribute, $profile->virtual(), true ) ) {
				$values[ $attribute ] = Static_Markup::virtual_value( $block, $attribute );
			} elseif ( array_key_exists( $attribute, $attrs ) ) {
				$values[ $attribute ] = $attrs[ $attribute ];
			} elseif ( array_key_exists( $attribute, $defaults ) && ! Attribute_Rules::check( $rule, $defaults[ $attribute ], '' ) ) {
				$values[ $attribute ] = $defaults[ $attribute ];
			} else {
				$values[ $attribute ] = null;
			}
		}

		$node   = array(
			'id'          => $block['__id'],
			'type'        => $block['blockName'],
			'attrs'       => $values,
			'other_attrs' => array_values( array_diff( array_keys( $attrs ), array_keys( $profile->attributes() ), array( Styles::ATTRIBUTE ) ) ),
		);
		$styles = Styles::project( $attrs );
		if ( null !== $styles ) {
			$node['styles'] = $styles;
		}

		if ( $profile->is_container() ) {
			$node['children'] = array_map( array( $this, 'node' ), $block['innerBlocks'] ?? array() );
		}

		return $node;
	}

	public function action( array $action ): array {
		$type    = (string) ( $action['type'] ?? '' );
		$profile = $this->registry->action( $type );
		$row     = array(
			'id'      => (int) ( $action['id'] ?? 0 ),
			'type'    => $type,
			'enabled' => ! array_key_exists( 'is_execute', $action ) || false !== $action['is_execute'],
		);

		if ( ! $profile ) {
			$row['opaque'] = true;

			return $row;
		}

		$stored   = (array) ( $action['settings'][ $type ] ?? array() );
		$settings = array();
		if ( $profile->is_raw() ) {
			// Stored shape as is; secret-looking values masked.
			$settings       = \JFB_Modules\Form_Api\Profiles\Raw_Settings::mask( $stored );
			$row['profile'] = 'raw';
		}
		$masked = $profile->mask( $stored );
		foreach ( array_keys( $profile->settings_for( $stored ) ) as $setting ) {
			if ( array_key_exists( $setting, $stored ) ) {
				$settings[ $setting ] = $masked[ $setting ];
			}
		}

		$conditions = Action_Conditions::to_authoring( (array) ( $action['conditions'] ?? array() ) );

		$row['settings']           = $settings;
		$row['conditions']         = null === $conditions ? array( 'opaque' => true ) : $conditions;
		$row['condition_operator'] = in_array( $action['condition_operator'] ?? 'and', array( 'and', 'or' ), true ) ? ( $action['condition_operator'] ?? 'and' ) : 'and';

		return $row;
	}
}
