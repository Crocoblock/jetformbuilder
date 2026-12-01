<?php

namespace JFB_Modules\Form_Api;

use JFB_Modules\Form_Api\Changes\Planner;
use JFB_Modules\Form_Api\Persistence\Applier;
use JFB_Modules\Form_Api\Persistence\History;
use JFB_Modules\Form_Api\Persistence\Store;
use JFB_Modules\Form_Api\Profiles\Registry;
use JFB_Modules\Form_Api\Spec\Model;
use JFB_Modules\Form_Api\Spec\Reader;
use JFB_Modules\Form_Api\Spec\Version;
use JFB_Modules\Form_Api\Validation\Validator;
use JFB_Modules\Post_Type\Module as Post_Type_Module;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Public PHP facade of the Form API. Every method checks permissions itself and
 * returns an array or a WP_Error with a stable code (see Errors).
 *
 * Usage: `jet_form_builder()->form_api()->read( 123 )`.
 *
 * @since 3.7.0
 */
final class Api {

	const CONTRACT = 'jfb-form-api/1';

	/**
	 * @var Registry
	 */
	private $registry;

	/**
	 * @var Store
	 */
	private $store;

	public function __construct() {
		$this->registry = new Registry();
		$this->store    = new Store();
	}

	public function registry(): Registry {
		return $this->registry;
	}

	public function capabilities(): array {
		global $wp_version;

		return array(
			'contract'     => self::CONTRACT,
			'formspec'     => Reader::SCHEMA,
			'versions'     => array(
				'wordpress'      => $wp_version,
				'jetformbuilder' => defined( 'JET_FORM_BUILDER_VERSION' ) ? JET_FORM_BUILDER_VERSION : null,
				'php'            => PHP_VERSION,
				'profiles'       => $this->registry->fingerprint(),
			),
			'actor'        => array(
				'can_use'    => Access::can_use(),
				'can_create' => Access::can_create(),
			),
			'features'     => array(
				'read'        => true,
				'create'      => true,
				'edit'        => true,
				'restore'     => true,
				'rename'      => true,
				'styles'      => class_exists( '\Crocoblock\Blocks_Style\Registry' ),
				'publish'     => false,
				'live_edit'   => 'confirm',
				'draft_copy'  => true,
				'site_schema' => true,
				'preset_meta' => true,
			),
			'limits'       => array(
				'max_operations'   => Planner::MAX_OPERATIONS,
				'max_blocks'       => Planner::MAX_NODES,
				'max_depth'        => Planner::MAX_DEPTH,
				'max_content'      => Planner::MAX_CONTENT,
				'plan_ttl_seconds' => Store::PLAN_TTL,
			),
			'block_types'  => array_keys( $this->registry->blocks() ),
			'action_types' => array_keys( $this->registry->actions() ),
			'settings'     => array_keys( $this->registry->settings() ),
			'notes'        => array(
				'New forms are created as drafts; publishing is done by a person in WordPress. A plan for a published form (risk changes_live_form) is applied only with a target the user chose: "live" updates the form on the site, "draft_copy" saves the change as a draft copy next to it. A reviewed copy is moved into the form with plan-changes promote_draft_id; the form keeps its ID.',
				'Blocks and actions without a profile are preserved but cannot be edited.',
			),
		);
	}

	public function catalog( array $kinds = array() ): array {
		$kinds   = $kinds ? $kinds : array( 'blocks', 'actions', 'settings', 'conditions', 'styles' );
		$catalog = array();

		if ( in_array( 'blocks', $kinds, true ) ) {
			$catalog['blocks'] = array_values(
				array_map(
					function ( $profile ) {
						return $profile->to_catalog();
					},
					$this->registry->blocks()
				)
			);
		}
		if ( in_array( 'settings', $kinds, true ) ) {
			$catalog['settings'] = array();
			foreach ( $this->registry->settings() as $key => $setting ) {
				$catalog['settings'][ $key ] = Profiles\Attribute_Rules::schema( $setting[2] );
			}
		}
		if ( in_array( 'conditions', $kinds, true ) ) {
			$catalog['conditions'] = array(
				'operators'         => Profiles\Attribute_Rules::CONDITION_OPERATORS,
				'field_macro'       => array(
					'operators' => Profiles\Attribute_Rules::FIELD_MACRO_OPERATORS,
					'value'     => '%field_name%',
					'note'      => 'Compares with the current value of another field in the same scope or at the root, as a string.',
				),
				'render_states'     => Profiles\Attribute_Rules::render_states(),
				'render_state_rule' => 'A render-state row passes when any listed state is current. States are created in the form editor.',
			);
		}
		if ( in_array( 'styles', $kinds, true ) ) {
			$catalog['styles'] = array(
				'blocks'  => Profiles\Styles::catalog( array_keys( $this->registry->blocks() ) ),
				'devices' => array_keys( Profiles\Styles::DEVICES ),
				'values'  => Profiles\Styles::value_rules(),
				'note'    => 'set_styles replaces the whole value of a control; null removes it. Controls in read_only can be changed only in the editor.',
			);
		}
		if ( in_array( 'actions', $kinds, true ) ) {
			$catalog['actions'] = array_values(
				array_map(
					function ( $profile ) {
						return $profile->to_catalog();
					},
					$this->registry->actions()
				)
			);
		}

		return $catalog;
	}

	/**
	 * Site structure for authoring: post types, taxonomies, meta keys, and a title search.
	 *
	 * @return array|\WP_Error
	 */
	public function site_schema( array $input = array() ) {
		if ( ! Access::can_use() ) {
			return Errors::make( 'permission_denied', __( 'Form API access is not allowed for this user.', 'jet-form-builder' ) );
		}

		return Site\Site_Schema::get( $input );
	}

	public function list_forms( array $args = array() ): array {
		$per_page = max( 1, min( 50, (int) ( $args['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$status   = in_array( $args['status'] ?? 'any', array( 'any', 'draft', 'publish', 'pending', 'private' ), true ) ? ( $args['status'] ?? 'any' ) : 'any';

		$query = new \WP_Query(
			array(
				'post_type'      => Post_Type_Module::SLUG,
				'post_status'    => 'any' === $status ? array( 'draft', 'publish', 'pending', 'private' ) : $status,
				's'              => is_string( $args['search'] ?? null ) ? $args['search'] : '',
				'posts_per_page' => $per_page,
				'paged'          => $page,
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'no_found_rows'  => false,
			)
		);

		$forms = array();
		foreach ( $query->posts as $post ) {
			if ( ! Access::can_edit( (int) $post->ID ) ) {
				continue;
			}
			$forms[] = array(
				'form_id'      => (int) $post->ID,
				'title'        => $post->post_title,
				'status'       => $post->post_status,
				'modified_gmt' => $post->post_modified_gmt,
			);
			$copy_of = (int) get_post_meta( (int) $post->ID, Applier::DRAFT_OF_KEY, true );
			if ( $copy_of ) {
				$forms[ count( $forms ) - 1 ]['draft_copy_of'] = $copy_of;
			}
		}

		return array(
			'forms'    => $forms,
			'page'     => $page,
			'has_more' => $page < (int) $query->max_num_pages,
		);
	}

	/**
	 * @return array|\WP_Error FormSpec.
	 */
	public function read( int $form_id ) {
		if ( ! Access::can_edit( $form_id ) ) {
			return Access::form_error();
		}
		$post    = get_post( $form_id );
		$spec    = ( new Reader( $this->registry ) )->project( Model::load( $post ), Version::of_post( $post ) );
		$copy_of = (int) get_post_meta( $form_id, Applier::DRAFT_OF_KEY, true );
		if ( $copy_of ) {
			$spec['draft_copy_of'] = $copy_of;
		}

		return $spec;
	}

	/**
	 * @return array|\WP_Error Validation report of a stored form.
	 */
	public function validate( int $form_id ) {
		if ( ! Access::can_edit( $form_id ) ) {
			return Access::form_error();
		}
		$post = get_post( $form_id );

		return array_merge(
			array(
				'form_id' => $form_id,
				'version' => Version::of_post( $post ),
			),
			( new Validator( $this->registry ) )->validate( Model::load( $post ) )
		);
	}

	/**
	 * @return array|\WP_Error Plan report; `plan_id` is present only when the plan can be applied.
	 */
	public function plan( array $input ) {
		return ( new Planner( $this->registry, $this->store ) )->plan( $input );
	}

	/**
	 * @param string|null $target live|draft_copy; required for a plan that changes a published form.
	 *
	 * @return array|\WP_Error
	 */
	public function apply( string $plan_id, string $idempotency_key, $target = null ) {
		return ( new Applier( $this->registry, $this->store ) )->apply( $plan_id, $idempotency_key, $target );
	}

	/**
	 * @return array|\WP_Error
	 */
	public function operation_status( string $idempotency_key ) {
		if ( ! Access::can_use() ) {
			return Errors::make( 'permission_denied', __( 'Form API access is not allowed for this user.', 'jet-form-builder' ) );
		}

		return ( new Applier( $this->registry, $this->store ) )->status( $idempotency_key );
	}

	/**
	 * @return array|\WP_Error
	 */
	public function versions( int $form_id ) {
		if ( ! Access::can_edit( $form_id ) ) {
			return Access::form_error();
		}

		return array(
			'form_id'  => $form_id,
			'versions' => History::versions( $form_id ),
		);
	}
}
