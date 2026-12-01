<?php

namespace JFB_Modules\Form_Api\Profiles;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Declares how one block type may be authored.
 *
 * Arguments:
 * - `version`    int, bumped when the authoring contract changes;
 * - `kind`       `field` | `button` | `layout`;
 * - `has_name`   whether the block owns a field name;
 * - `container`  whether the block holds inner blocks;
 * - `scope`      whether children form a separate naming scope (repeater);
 * - `attributes` map of attribute => rule (see Attribute_Rules), rules may add `required`.
 */
final class Block_Profile {

	/**
	 * @var string
	 */
	private $name;

	/**
	 * @var array
	 */
	private $args;

	public function __construct( string $name, array $args ) {
		$this->name = $name;
		$this->args = array_merge(
			array(
				'version'       => 1,
				'kind'          => 'field',
				'has_name'      => false,
				'container'     => false,
				'scope'         => false,
				'attributes'    => array(),
				'description'   => '',
				'required_when' => array(),
				'risks'         => array(),
				'virtual'       => array(),
				'children'      => null,
				'parents'       => null,
			),
			$args
		);
	}

	public function name(): string {
		return $this->name;
	}

	public function version(): int {
		return (int) $this->args['version'];
	}

	public function kind(): string {
		return $this->args['kind'];
	}

	public function has_name(): bool {
		return (bool) $this->args['has_name'];
	}

	public function is_container(): bool {
		return (bool) $this->args['container'];
	}

	public function is_scope(): bool {
		return (bool) $this->args['scope'];
	}

	public function attributes(): array {
		return $this->args['attributes'];
	}

	/**
	 * Attribute => [ other attribute, value ]: required when the other attribute has that value.
	 */
	public function required_when(): array {
		return $this->args['required_when'];
	}

	/**
	 * [ attribute, value, risk ] rows: the plan reports the risk when a changed block has that value.
	 */
	public function risks(): array {
		return $this->args['risks'];
	}

	/**
	 * Attributes kept in the block's saved HTML rather than its comment (for example paragraph text).
	 */
	public function virtual(): array {
		return $this->args['virtual'];
	}

	/**
	 * Whether a block of type $child may be placed directly inside this container.
	 */
	public function accepts( string $child ): bool {
		return $this->is_container() && ( null === $this->args['children'] || in_array( $child, $this->args['children'], true ) );
	}

	/**
	 * Whether this block may be placed under the given parent type ("root" for the form root).
	 */
	public function allowed_under( string $parent_type ): bool {
		return null === $this->args['parents'] || in_array( $parent_type, $this->args['parents'], true );
	}

	public function rule( string $attribute ) {
		return $this->args['attributes'][ $attribute ] ?? null;
	}

	/**
	 * Registered (block.json / PHP) defaults for every attribute of this block type.
	 */
	public function registered_defaults(): array {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( $this->name );

		if ( ! $type ) {
			return array();
		}

		$defaults = array();
		foreach ( (array) $type->attributes as $attribute => $schema ) {
			if ( is_array( $schema ) && array_key_exists( 'default', $schema ) ) {
				$defaults[ $attribute ] = $schema['default'];
			}
		}

		return $defaults;
	}

	/**
	 * Attribute names in registration order (the order the block editor serializes them in).
	 */
	public function registered_order(): array {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( $this->name );

		return $type ? array_keys( (array) $type->attributes ) : array();
	}

	public function is_available(): bool {
		return \WP_Block_Type_Registry::get_instance()->is_registered( $this->name );
	}

	public function to_catalog(): array {
		$defaults   = $this->registered_defaults();
		$attributes = array();

		foreach ( $this->attributes() as $attribute => $rule ) {
			$attributes[ $attribute ] = array_merge(
				Attribute_Rules::schema( $rule ),
				array( 'required' => ! empty( $rule['required'] ) ),
				array_key_exists( $attribute, $defaults ) ? array( 'default' => $defaults[ $attribute ] ) : array()
			);
		}

		return array(
			'type'          => $this->name,
			'version'       => $this->version(),
			'kind'          => $this->kind(),
			'has_name'      => $this->has_name(),
			'container'     => $this->is_container(),
			'scope'         => $this->is_scope(),
			'description'   => $this->args['description'],
			'attributes'    => $attributes,
			'required_when' => $this->required_when(),
			'children'      => $this->args['children'],
			'parents'       => $this->args['parents'],
		);
	}
}
