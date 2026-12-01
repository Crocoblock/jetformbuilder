<?php

namespace JFB_Modules\Form_Api\Serialization;

use JFB_Modules\Form_Api\Profiles\Registry;
use JFB_Modules\Form_Api\Spec\Tree;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Canonical block markup, matching what the block editor saves:
 * - root blocks joined with a blank line;
 * - attributes equal to their registered default are omitted (as Gutenberg does);
 * - profiled containers save only inner blocks ( "\n" child "\n\n" child "\n" );
 * - untouched nodes keep their parsed attributes and inner content as they were.
 */
final class Serializer {

	/**
	 * @var Registry
	 */
	private $registry;

	public function __construct( Registry $registry ) {
		$this->registry = $registry;
	}

	public function content( array $blocks ): string {
		return implode( "\n\n", array_map( array( $this, 'block' ), $blocks ) );
	}

	public function block( array $node ): string {
		return serialize_block( $this->prepare( $node ) );
	}

	/**
	 * Converts an internal node into a plain parsed-block array ready for `serialize_block()`.
	 */
	public function prepare( array $node ): array {
		$profile  = $this->registry->node_profile( $node );
		$children = array_map( array( $this, 'prepare' ), $node['innerBlocks'] ?? array() );
		$static   = $profile && Static_Markup::handles( $node['blockName'] );
		$text     = null;

		if ( $profile && ! empty( $node['__dirty'] ) ) {
			foreach ( $profile->virtual() as $attribute ) {
				$text = Static_Markup::virtual_value( $node, $attribute );
				unset( $node['attrs'][ $attribute ] );
			}
			$node['attrs'] = $this->order_attributes(
				$profile->registered_order(),
				$this->clean_attributes( $profile->registered_defaults(), $node['attrs'] ?? array() )
			);
		}

		if ( $static && ( ! empty( $node['__dirty'] ) || ! empty( $node['__children_dirty'] ) ) ) {
			list( $node['innerHTML'], $node['innerContent'] ) = Static_Markup::render( $node['blockName'], $node['attrs'], $text ?? Static_Markup::text( $node ), count( $children ) );
		} elseif ( ! empty( $node['__children_dirty'] ) ) {
			$node['innerContent'] = $this->container_content( count( $children ) );
			$node['innerHTML']    = '';
		}

		return array(
			'blockName'    => $node['blockName'],
			'attrs'        => $node['attrs'] ?? array(),
			'innerBlocks'  => $children,
			'innerHTML'    => $node['innerHTML'] ?? '',
			'innerContent' => $node['innerContent'] ?? array(),
		);
	}

	public function clean_attributes( array $defaults, array $attrs ): array {
		foreach ( $attrs as $attribute => $value ) {
			if ( null === $value ) {
				unset( $attrs[ $attribute ] );
				continue;
			}
			if ( array_key_exists( $attribute, $defaults ) && wp_json_encode( $defaults[ $attribute ] ) === wp_json_encode( $value ) ) {
				unset( $attrs[ $attribute ] );
			}
		}

		return $attrs;
	}

	/**
	 * Registered attributes first, in registration order; unknown stored attributes keep their place after them.
	 */
	public function order_attributes( array $order, array $attrs ): array {
		$ordered = array();
		foreach ( $order as $attribute ) {
			if ( array_key_exists( $attribute, $attrs ) ) {
				$ordered[ $attribute ] = $attrs[ $attribute ];
				unset( $attrs[ $attribute ] );
			}
		}

		return $ordered + $attrs;
	}

	private function container_content( int $children ): array {
		if ( 0 === $children ) {
			return array();
		}

		$content = array( "\n" );
		for ( $index = 0; $index < $children; $index++ ) {
			if ( $index > 0 ) {
				$content[] = "\n\n";
			}
			$content[] = null;
		}
		$content[] = "\n";

		return $content;
	}

	/**
	 * Checks that parsing the produced content gives back exactly the intended tree.
	 *
	 * @return string[] Paths that differ; empty when the round trip is exact.
	 */
	public function round_trip_differences( array $blocks, string $content ): array {
		$expected = array_map( array( $this, 'prepare' ), $blocks );
		$actual   = Tree::from_parsed( parse_blocks( $content ) );

		return $this->compare( $expected, $actual, 'blocks' );
	}

	private function compare( array $expected, array $actual, string $path ): array {
		if ( count( $expected ) !== count( $actual ) ) {
			return array( $path );
		}

		$differences = array();
		foreach ( $expected as $index => $node ) {
			$other   = $actual[ $index ];
			$current = "{$path}[{$index}]";

			if ( $node['blockName'] !== $other['blockName']
				|| wp_json_encode( $node['attrs'] ) !== wp_json_encode( $other['attrs'] )
				|| trim( (string) $node['innerHTML'] ) !== trim( (string) $other['innerHTML'] ) ) {
				$differences[] = $current;
				continue;
			}
			$differences = array_merge(
				$differences,
				$this->compare( $node['innerBlocks'], $other['innerBlocks'] ?? array(), "{$current}.children" )
			);
		}

		return $differences;
	}
}
