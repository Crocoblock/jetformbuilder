<?php

namespace JFB_Modules\Form_Api\Spec;

use Jet_Form_Builder\Classes\Tools;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Mutable working copy of a form used while planning changes.
 */
final class Model {

	const META_PREFIX = '_jf_';

	/**
	 * @var int|null
	 */
	public $form_id;

	/**
	 * @var string
	 */
	public $title = '';

	/**
	 * @var string
	 */
	public $status = 'draft';

	/**
	 * @var array Parsed blocks with internal keys, see Tree.
	 */
	public $blocks = array();

	/**
	 * @var array Decoded `_jf_actions` rows.
	 */
	public $actions = array();

	/**
	 * @var array Raw stored values of `_jf_*` meta, key => string.
	 */
	public $meta = array();

	/**
	 * @var array Decoded `_jf_preset`.
	 */
	public $preset = array();

	/**
	 * @var bool
	 */
	public $preset_dirty = false;

	/**
	 * @var array meta key => decoded object, for settings meta changed by the plan.
	 */
	public $settings_meta = array();

	/**
	 * @var bool
	 */
	public $actions_dirty = false;

	/**
	 * @var bool
	 */
	public $title_dirty = false;

	/**
	 * @var array Plan-local aliases: ref => node ID.
	 */
	public $refs = array();

	/**
	 * @var int
	 */
	private $new_nodes = 0;

	public static function blank(): self {
		return new self();
	}

	public static function load( \WP_Post $post ): self {
		return self::from_state(
			(int) $post->ID,
			(string) $post->post_title,
			(string) $post->post_status,
			(string) $post->post_content,
			self::read_meta( (int) $post->ID )
		);
	}

	public static function from_state( int $form_id, string $title, string $status, string $content, array $meta ): self {
		$model          = new self();
		$model->form_id = $form_id;
		$model->title   = $title;
		$model->status  = $status;
		$model->blocks  = Tree::from_parsed( parse_blocks( $content ) );
		$model->meta    = $meta;
		$model->actions = self::decode_actions( $meta['_jf_actions'] ?? '' );
		$preset         = '' === ( $meta['_jf_preset'] ?? '' ) ? array() : Tools::decode_json( $meta['_jf_preset'] );
		$model->preset  = is_array( $preset ) ? $preset : array();

		return $model;
	}

	/**
	 * Form-owned meta (`_jf_*`) as raw strings, sorted by key.
	 */
	public static function read_meta( int $post_id ): array {
		$meta = array();

		foreach ( get_post_meta( $post_id ) as $key => $values ) {
			if ( 0 === strpos( $key, self::META_PREFIX ) ) {
				$meta[ $key ] = (string) ( $values[0] ?? '' );
			}
		}
		ksort( $meta );

		return $meta;
	}

	public static function decode_actions( string $raw ): array {
		$actions = '' === $raw ? array() : Tools::decode_json( $raw );

		return is_array( $actions ) ? array_values( $actions ) : array();
	}

	/**
	 * Decoded JSON object of a settings meta key (changed copy if the plan touched it).
	 */
	public function settings_object( string $meta_key ): array {
		if ( isset( $this->settings_meta[ $meta_key ] ) ) {
			return $this->settings_meta[ $meta_key ];
		}
		$decoded = '' === ( $this->meta[ $meta_key ] ?? '' ) ? array() : Tools::decode_json( $this->meta[ $meta_key ] );

		return is_array( $decoded ) ? $decoded : array();
	}

	public function next_node_id(): string {
		++$this->new_nodes;

		return "n{$this->new_nodes}";
	}

	/**
	 * Resolves "b0.1", a plan-local ref, or "name:email" (root scope first match) to an index path.
	 */
	public function locate( $target ) {
		if ( ! is_string( $target ) || '' === $target ) {
			return null;
		}
		if ( isset( $this->refs[ $target ] ) ) {
			$target = $this->refs[ $target ];
		}
		if ( 0 === strpos( $target, 'name:' ) ) {
			$name  = substr( $target, 5 );
			$found = null;
			Tree::walk(
				$this->blocks,
				function ( $node, $path ) use ( $name, &$found ) {
					if ( null === $found && ( $node['attrs']['name'] ?? null ) === $name && 0 === strpos( (string) $node['blockName'], 'jet-forms/' ) ) {
						$found = $path;
					}
				}
			);

			return $found;
		}

		return Tree::find( $this->blocks, $target );
	}

	public function action_index( $id ) {
		foreach ( $this->actions as $index => $action ) {
			if ( isset( $action['id'] ) && (int) $action['id'] === (int) $id ) {
				return $index;
			}
		}

		return null;
	}

	public function next_action_id(): int {
		$max = 0;
		foreach ( $this->actions as $action ) {
			$max = max( $max, (int) ( $action['id'] ?? 0 ) );
		}

		return $max + 1;
	}

	/**
	 * Meta values that would be written for this model (only changed keys).
	 */
	public function meta_writes(): array {
		$writes = array();

		if ( $this->actions_dirty ) {
			$writes['_jf_actions'] = Tools::encode_json( array_values( $this->actions ) );
		}
		foreach ( $this->settings_meta as $meta_key => $values ) {
			$writes[ $meta_key ] = Tools::encode_json( $values ? $values : new \stdClass() );
		}
		if ( $this->preset_dirty ) {
			$writes['_jf_preset'] = Tools::encode_json( $this->preset ? $this->preset : new \stdClass() );
		}

		return $writes;
	}
}
