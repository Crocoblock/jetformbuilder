<?php

namespace JFB_Modules\Actions_V2\Insert_Post;

use Jet_Form_Builder\Actions\Action_Handler;
use JFB_Modules\Actions_V2\Insert_Post\Properties\Abstract_Post_Modifier;
use JFB_Modules\Actions_V2\Insert_Post\Properties\Post_Modifier;
use Jet_Form_Builder\Actions\Types\Base;
use Jet_Form_Builder\Classes\Arrayable\Array_Tools;
use Jet_Form_Builder\Classes\Arrayable\Collection_Item_Interface;
use Jet_Form_Builder\Classes\Tools;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Define Base_Type class
 */
class Insert_Post_Action extends Base {

	public function get_name() {
		return __( 'Insert/Update Post', 'jet-form-builder' );
	}

	public function get_id() {
		return 'insert_post';
	}

	public function action_attributes() {
		return array(
			'post_type'    => array(
				'default' => '',
			),
			'post_status'  => array(
				'default' => '',
			),
			'fields_map'   => array(
				'default' => array(),
			),
			'default_meta' => array(
				'default' => array(),
			),
		);
	}

	/**
	 * @param array $request
	 * @param Action_Handler $handler
	 *
	 * @return void
	 */
	public function do_action( array $request, Action_Handler $handler ) {
		$modifiers = array_reverse( $this->get_modifiers() );

		/** @var Abstract_Post_Modifier $modifier */
		foreach ( $modifiers as $modifier ) {
			if ( ! $modifier->is_supported( $this ) ) {
				continue;
			}

			$modifier->before_run( $this );
			$modifier->run();
			break;
		}
	}

	public function get_post_type(): string {
		return $this->settings['post_type'] ?? '';
	}

	public function get_inserted_post_context( $post_id = false ) {
		$post_id = $post_id ?: jet_fb_action_handler()->get_inserted_post_id();

		return jet_fb_action_handler()->get_context(
			'insert_post',
			self::get_context_post_key( $post_id )
		);
	}

	public static function get_context_post_key( $post_id ) {
		return "post-id-{$post_id}";
	}

	public function editor_labels() {
		return array(
			'post_type'    => __( 'Post Type:', 'jet-form-builder' ),
			'post_status'  => __( 'Post Status:', 'jet-form-builder' ),
			'fields_map'   => __( 'Fields Map:', 'jet-form-builder' ),
			'default_meta' => __( 'Default Fields:', 'jet-form-builder' ),
		);
	}

	public function editor_labels_help() {
		return array(
			'fields_map'   => __( 'Set meta fields names or post properties to save appropriate form fields into', 'jet-form-builder' ),
			'default_meta' => __( 'Set default meta values which should be set on post insert/update', 'jet-form-builder' ),
		);
	}

	/**
	 * Regsiter custom action data for the editor
	 *
	 * @return [type] [description]
	 */
	public function action_data() {
		$properties    = array();
		$modifiers     = $this->get_modifiers();
		$reserved_keys = array();

		foreach ( $modifiers as $modifier ) {
			$id                  = $modifier->get_id();
			$modifier_properties = $modifier->properties->all();

			$reserved_keys[ $id ] = array();

			foreach ( $modifier_properties as $property ) {
				if ( $property instanceof Collection_Item_Interface ) {
					$reserved_keys[ $id ][] = $property->get_id();
				}
			}

			$properties[ $id ] = Tools::with_placeholder(
				Array_Tools::to_array( $modifier_properties )
			);
		}

		$post_types = Tools::get_post_types_for_js();

		return array(
			'postTypes'    => $post_types,
			'postMetaKeys' => $this->get_post_meta_keys( array_column( $post_types, 'value' ) ),
			'taxonomies'   => Tools::get_taxonomies_for_modify(),
			'postStatuses' => $this->get_post_statuses_for_options(),
			'properties'   => $properties,
			'reservedKeys' => $reserved_keys,
		);
	}

	private function get_post_meta_keys( array $post_types ): array {
		$meta_boxes = function_exists( 'jet_engine' ) ? jet_engine()->meta_boxes ?? null : null;
		if ( ! is_callable( array( $meta_boxes, 'get_registered_fields' ) ) ) {
			return array();
		}

		$registered_fields = $meta_boxes->get_registered_fields();
		$keys_by_type      = array();

		foreach ( $post_types as $post_type ) {
			$type = get_post_type_object( $post_type );
			if ( ! $type || ! current_user_can( $type->cap->edit_posts ) ) {
				continue;
			}

			$keys = array();
			foreach ( $registered_fields[ $post_type ] ?? array() as $field ) {
				if ( ! empty( $field['name'] )
					&& 'field' === ( $field['object_type'] ?? 'field' )
					&& 'html' !== ( $field['type'] ?? '' ) ) {
					$keys[] = $field['name'];
				}
			}

			$keys = array_unique( $keys, SORT_STRING );
			sort( $keys, SORT_STRING );
			$keys_by_type[ $post_type ] = $keys;
		}

		return $keys_by_type;
	}

	/**
	 * Just add a new element to the end.
	 * When the action is executed, this array is flipped,
	 * which puts the \Jet_Form_Builder\Actions\Methods\Post_Modifier at the end.
	 *
	 * @return Abstract_Post_Modifier[]
	 * @since 2.1.4
	 */
	public function get_modifiers(): array {
		return apply_filters(
			'jet-form-builder/action/insert-post/modifiers',
			array(
				new Post_Modifier(),
			)
		);
	}

	/**
	 * Returns post statuses list for the options
	 *
	 * @return array
	 */
	public function get_post_statuses_for_options() {

		$statuses = get_post_statuses();
		$result   = array();

		foreach ( $statuses as $name => $label ) {
			$result[] = array(
				'value' => $name,
				'label' => $label,
			);
		}

		$result = array_merge(
			$result,
			array(
				array(
					'value' => 'trash',
					'label' => __( 'Move to Trash', 'jet-form-builder' ),
				),
				array(
					'value' => 'from-field',
					'label' => __( 'Get from the form field', 'jet-form-builder' ),
				),
				array(
					'value' => 'keep-current',
					'label' => __( 'Keep current status (when updating post)', 'jet-form-builder' ),
				),
			)
		);

		return Tools::with_placeholder( apply_filters( 'jet-form-builder/actions/insert-post/allowed-post-statuses', $result ) );
	}

}
