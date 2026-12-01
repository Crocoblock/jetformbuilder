<?php

namespace JFB_Modules\Form_Api\Spec;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Pure helpers over a list of parsed blocks (`parse_blocks()` shape) addressed by index paths.
 *
 * Internal keys on nodes: `__id` (address used in FormSpec), `__dirty` (attributes changed),
 * `__children_dirty` (inner block list changed).
 */
final class Tree {

	/**
	 * Assigns path-based IDs: "b0", "b0.2", ... Whitespace-only root fragments are dropped,
	 * because the serializer joins root blocks with blank lines itself.
	 */
	public static function from_parsed( array $parsed ): array {
		$blocks = array();

		foreach ( $parsed as $block ) {
			if ( null === $block['blockName'] && '' === trim( $block['innerHTML'] ?? '' ) ) {
				continue;
			}
			$blocks[] = $block;
		}

		return self::assign_ids( $blocks, 'b' );
	}

	private static function assign_ids( array $blocks, string $prefix ): array {
		foreach ( $blocks as $index => $block ) {
			$id                              = 'b' === $prefix ? "b{$index}" : "{$prefix}.{$index}";
			$blocks[ $index ]['__id']        = $id;
			$blocks[ $index ]['innerBlocks'] = self::assign_ids( $block['innerBlocks'] ?? array(), $id );
		}

		return $blocks;
	}

	/**
	 * @return int[]|null Index path of the node with this ID.
	 */
	public static function find( array $blocks, string $id ) {
		foreach ( $blocks as $index => $block ) {
			if ( ( $block['__id'] ?? null ) === $id ) {
				return array( $index );
			}
			$inner = self::find( $block['innerBlocks'] ?? array(), $id );
			if ( null !== $inner ) {
				return array_merge( array( $index ), $inner );
			}
		}

		return null;
	}

	public static function get( array $blocks, array $path ): array {
		$index = array_shift( $path );
		$node  = $blocks[ $index ];

		return $path ? self::get( $node['innerBlocks'], $path ) : $node;
	}

	public static function replace( array $blocks, array $path, array $node ): array {
		$index = array_shift( $path );

		if ( $path ) {
			$blocks[ $index ]['innerBlocks'] = self::replace( $blocks[ $index ]['innerBlocks'], $path, $node );
		} else {
			$blocks[ $index ] = $node;
		}

		return $blocks;
	}

	/**
	 * @return array [ blocks, removed node ]
	 */
	public static function remove( array $blocks, array $path ): array {
		$index = array_shift( $path );

		if ( $path ) {
			list( $inner, $removed )         = self::remove( $blocks[ $index ]['innerBlocks'], $path );
			$blocks[ $index ]['innerBlocks'] = $inner;
			if ( 1 === count( $path ) ) {
				$blocks[ $index ]['__children_dirty'] = true;
			}

			return array( $blocks, $removed );
		}

		$removed = $blocks[ $index ];
		array_splice( $blocks, $index, 1 );

		return array( $blocks, $removed );
	}

	/**
	 * Inserts under the parent path (empty array = root) at index (null = append).
	 */
	public static function insert( array $blocks, array $parent_path, $index, array $node ): array {
		if ( ! $parent_path ) {
			$position = null === $index ? count( $blocks ) : max( 0, min( (int) $index, count( $blocks ) ) );
			array_splice( $blocks, $position, 0, array( $node ) );

			return $blocks;
		}

		$parent                     = self::get( $blocks, $parent_path );
		$parent['innerBlocks']      = self::insert( $parent['innerBlocks'], array(), $index, $node );
		$parent['__children_dirty'] = true;

		return self::replace( $blocks, $parent_path, $parent );
	}

	/**
	 * Depth-first walk. Callback receives ( node, path, ancestors ).
	 */
	public static function walk( array $blocks, callable $callback, array $path = array(), array $ancestors = array() ) {
		foreach ( $blocks as $index => $block ) {
			$current = array_merge( $path, array( $index ) );
			$callback( $block, $current, $ancestors );
			self::walk( $block['innerBlocks'] ?? array(), $callback, $current, array_merge( $ancestors, array( $block ) ) );
		}
	}

	public static function depth( array $blocks ): int {
		$max = 0;
		foreach ( $blocks as $block ) {
			$max = max( $max, 1 + self::depth( $block['innerBlocks'] ?? array() ) );
		}

		return $max;
	}

	public static function count( array $blocks ): int {
		$total = 0;
		foreach ( $blocks as $block ) {
			$total += 1 + self::count( $block['innerBlocks'] ?? array() );
		}

		return $total;
	}

	public static function has_dirty( array $node ): bool {
		if ( ! empty( $node['__dirty'] ) || ! empty( $node['__children_dirty'] ) ) {
			return true;
		}
		foreach ( $node['innerBlocks'] ?? array() as $child ) {
			if ( self::has_dirty( $child ) ) {
				return true;
			}
		}

		return false;
	}
}
