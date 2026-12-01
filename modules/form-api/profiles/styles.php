<?php

namespace JFB_Modules\Form_Api\Profiles;

use JFB_Modules\Form_Api\Errors;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Crocoblock Styles values (`crocoblock_styles` block attribute).
 *
 * The style manager compiles the attribute into CSS when the block is rendered, using the
 * controls each block registers on the server (id, type, CSS template). Reading returns the
 * stored values as data. Values are inserted into CSS mostly as they are, so every writable
 * type has a strict grammar (numbers, lengths, colors, CSS keywords) that cannot carry `;`,
 * `}`, quotes or markup. Outside REST/MCP requests the style manager keeps only id, type and
 * template, not option lists, so choose/select accept any CSS keyword; toggle and text
 * controls stay read-only.
 */
final class Styles {

	const ATTRIBUTE = 'crocoblock_styles';

	const CLASS_KEY = '_uniqueClassName';

	/**
	 * Device => storage key (desktop values are stored at the top level).
	 */
	const DEVICES = array(
		'desktop' => null,
		'tablet'  => '__tablet',
		'mobile'  => '__mobile',
	);

	const EDITABLE_TYPES = array( 'color-picker', 'range', 'dimensions', 'typography', 'border', 'choose', 'select' );

	const LENGTH_PATTERN = '/^(?:0|-?(?:\d{1,4}(?:\.\d{1,3})?|\.\d{1,3})(?:px|em|rem|%|vh|vw|vmin|vmax|ch|ex|pt)?)$/D';

	const UNITS = array( 'px', 'em', 'rem', '%', 'vh', 'vw', 'vmin', 'vmax', 'ch', 'ex', 'pt' );

	const KEYWORD_PATTERN = '/^[a-z][a-z-]{0,29}$/D';

	const TYPOGRAPHY = array(
		'family'        => '/^[A-Za-z0-9][A-Za-z0-9 -]{0,59}$/D',
		'weight'        => '/^(?:[1-9]00|normal|bold|lighter|bolder)$/D',
		'transform'     => '/^(?:none|capitalize|uppercase|lowercase)$/D',
		'style'         => '/^(?:normal|italic|oblique)$/D',
		'decoration'    => '/^(?:none|underline|overline|line-through)$/D',
		'lineHeight'    => 'length',
		'letterSpacing' => 'length_unit',
		'size'          => 'length_unit',
	);

	const BORDER_STYLES = array( 'none', 'solid', 'dashed', 'dotted', 'double', 'groove', 'ridge', 'inset', 'outset' );

	const COLOR_PATTERN = '/^(?:#(?:[0-9a-fA-F]{3,4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})|rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*(?:,\s*(?:0|1|0?\.\d{1,3})\s*)?\))$/D';

	const MAX_VALUES = 30;

	/**
	 * @var array Block name => controls (id => type) or null.
	 */
	private static $controls = array();

	/**
	 * @var array Block name => ids of controls whose CSS template has {{UNIT}}.
	 */
	private static $with_unit = array();

	/**
	 * Controls a block registers with the style manager.
	 *
	 * @return array|null id => type; null when the block has no Styles support.
	 */
	public static function controls( string $block_name ) {
		if ( array_key_exists( $block_name, self::$controls ) ) {
			return self::$controls[ $block_name ];
		}
		self::$controls[ $block_name ] = null;

		if ( ! class_exists( '\Crocoblock\Blocks_Style\Registry' ) ) {
			return null;
		}
		$block = \Crocoblock\Blocks_Style\Registry::instance()->get_block( $block_name );
		if ( ! $block ) {
			return null;
		}

		// The style manager keeps render controls in a protected property without a getter.
		try {
			$property = new \ReflectionProperty( $block, 'css_props' );
			$property->setAccessible( true );
			$props = (array) $property->getValue( $block );
		} catch ( \ReflectionException $exception ) {
			return null;
		}

		$controls = array();
		$units    = array();
		foreach ( $props as $id => $prop ) {
			if ( is_string( $id ) && '' !== $id ) {
				$controls[ $id ] = is_string( $prop['type'] ?? null ) ? $prop['type'] : 'text';
				if ( false !== stripos( implode( ' ', array_map( 'strval', (array) ( $prop['css_selector'] ?? array() ) ) ), '{{UNIT}}' ) ) {
					$units[] = $id;
				}
			}
		}
		self::$controls[ $block_name ]  = $controls;
		self::$with_unit[ $block_name ] = $units;

		return $controls;
	}

	/**
	 * Controls per block type for the catalog: writable ones with their type, read-only ids.
	 */
	public static function catalog( array $block_names ): array {
		$catalog = array();
		foreach ( $block_names as $block_name ) {
			$controls = self::controls( $block_name );
			if ( null === $controls ) {
				continue;
			}
			$catalog[ $block_name ] = array(
				'controls'  => array_intersect( $controls, self::EDITABLE_TYPES ),
				'colors'    => array_keys( array_intersect( $controls, array( 'color-picker' ) ) ),
				'read_only' => array_keys( array_diff( $controls, self::EDITABLE_TYPES ) ),
			);
		}

		return $catalog;
	}

	/**
	 * Value grammar per control type, for the catalog.
	 */
	public static function value_rules(): array {
		return array(
			'color-picker' => 'Color: #rgb, #rrggbb, #rrggbbaa, rgb() or rgba().',
			'range'        => 'Number, or { value: number, unit } when the control has units (' . implode( ', ', self::UNITS ) . '). A string like "12px" is accepted too.',
			'dimensions'   => '{ top, right, bottom, left } lengths such as "10px" or "1.5em" (unitless numbers become px).',
			'typography'   => '{ family?, weight?: 100-900|normal|bold, transform?: none|uppercase|lowercase|capitalize, style?: normal|italic|oblique, decoration?: none|underline|overline|line-through, lineHeight?: number or length, letterSpacing?: length with unit, size?: length with unit }. family: letters, digits, spaces and hyphens.',
			'border'       => '{ border?: { width?, style?, color? } or { top|right|bottom|left: { width?, style?, color? } }, radius?: length or { topLeft, topRight, bottomRight, bottomLeft } }. style: ' . implode( '|', self::BORDER_STYLES ) . '.',
			'choose'       => 'A CSS keyword (a-z and "-"), for example left, center, flex-start, column. Use a value the editor offers for this control; other keywords have no effect.',
			'select'       => 'A CSS keyword, as for choose.',
		);
	}

	/**
	 * FormSpec projection: stored values per device, without the generated class name.
	 *
	 * @return array|null
	 */
	public static function project( array $attrs ) {
		$stored = $attrs[ self::ATTRIBUTE ] ?? null;
		if ( ! is_array( $stored ) ) {
			return null;
		}

		$styles = array();
		foreach ( self::DEVICES as $device => $key ) {
			$values = null === $key ? array_diff_key( $stored, array_flip( array_merge( array( self::CLASS_KEY ), array_filter( self::DEVICES ) ) ) ) : ( $stored[ $key ] ?? array() );
			if ( is_array( $values ) && $values ) {
				$styles[ $device ] = $values;
			}
		}

		return $styles ? $styles : null;
	}

	/**
	 * Applies color values to a node.
	 *
	 * @param array    $node          Block node.
	 * @param mixed    $values        { control: color|null }.
	 * @param mixed    $device        desktop|tablet|mobile.
	 * @param string[] $other_classes Class names used by other blocks of the form.
	 *
	 * @return array [ node, issues ]
	 */
	public static function apply( array $node, $values, $device, array $other_classes, string $path ): array {
		$controls = self::controls( (string) $node['blockName'] );
		if ( null === $controls ) {
			return array( $node, array( Errors::issue( 'styles_not_supported', 'This block has no Styles support.', $path ) ) );
		}
		$device = $device ?? 'desktop';
		if ( ! is_string( $device ) || ! array_key_exists( $device, self::DEVICES ) ) {
			return array( $node, array( Errors::issue( 'invalid_value', 'device must be one of: ' . implode( ', ', array_keys( self::DEVICES ) ), "{$path}.device" ) ) );
		}
		if ( ! is_array( $values ) || ! $values || count( $values ) > self::MAX_VALUES || array_values( $values ) === $values ) {
			return array( $node, array( Errors::issue( 'invalid_value', 'styles must be an object { control: value|null } with 1-' . self::MAX_VALUES . ' entries.', "{$path}.styles" ) ) );
		}

		$issues = array();
		$units  = self::$with_unit[ (string) $node['blockName'] ] ?? array();
		foreach ( $values as $control => $value ) {
			$where = "{$path}.styles.{$control}";
			if ( ! isset( $controls[ $control ] ) ) {
				$issues[] = Errors::issue( 'unknown_style_control', 'Unknown style control. Use get-catalog kind "styles".', $where );
			} elseif ( ! in_array( $controls[ $control ], self::EDITABLE_TYPES, true ) ) {
				$issues[] = Errors::issue( 'unsupported_style_control', "\"{$control}\" is a {$controls[ $control ]} control; it is read-only. Change it in the editor.", $where );
			} elseif ( null !== $value ) {
				$normalized = self::normalize( $controls[ $control ], $value, in_array( $control, $units, true ) );
				if ( null === $normalized ) {
					$issues[] = Errors::issue( 'invalid_value', self::value_rules()[ $controls[ $control ] ], $where );
				} else {
					$values[ $control ] = $normalized;
				}
			}
		}
		if ( $issues ) {
			return array( $node, $issues );
		}

		$stored = is_array( $node['attrs'][ self::ATTRIBUTE ] ?? null ) ? $node['attrs'][ self::ATTRIBUTE ] : array();
		$key    = self::DEVICES[ $device ];
		$bucket = null === $key ? $stored : (array) ( $stored[ $key ] ?? array() );
		foreach ( $values as $control => $value ) {
			if ( null === $value ) {
				unset( $bucket[ $control ] );
			} else {
				$bucket[ $control ] = $value;
			}
		}
		if ( null === $key ) {
			$stored = $bucket;
		} elseif ( $bucket ) {
			$stored[ $key ] = $bucket;
		} else {
			unset( $stored[ $key ] );
		}

		// Each styled block needs its own class: CSS is scoped by it.
		$class = $stored[ self::CLASS_KEY ] ?? '';
		if ( ! is_string( $class ) || ! preg_match( '/^cb-[a-z0-9]{8}$/D', $class ) || in_array( $class, $other_classes, true ) ) {
			do {
				$class = 'cb-' . strtolower( wp_generate_password( 8, false, false ) );
			} while ( in_array( $class, $other_classes, true ) );
		}
		unset( $stored[ self::CLASS_KEY ] );
		$stored = array_merge( array( self::CLASS_KEY => $class ), $stored );

		$node['attrs'][ self::ATTRIBUTE ] = $stored;
		$node['__dirty']                  = true;

		return array( $node, array() );
	}

	/**
	 * Checks a value against the grammar of its control type.
	 *
	 * @return mixed|null Value to store, or null when it does not fit.
	 */
	private static function normalize( string $type, $value, bool $has_unit ) {
		switch ( $type ) {
			case 'color-picker':
				return self::color( $value ) ? $value : null;

			case 'choose':
			case 'select':
				return is_string( $value ) && preg_match( self::KEYWORD_PATTERN, $value ) ? $value : null;

			case 'range':
				return self::range( $value, $has_unit );

			case 'dimensions':
				if ( ! is_array( $value ) || array_diff( array_keys( $value ), array( 'top', 'right', 'bottom', 'left', 'isLinked' ) ) || ! array_diff( array_keys( $value ), array( 'isLinked' ) ) ) {
					return null;
				}
				foreach ( $value as $side => $length ) {
					if ( 'isLinked' === $side ? ! is_bool( $length ) : ! self::length( $length ) ) {
						return null;
					}
				}
				return array_map(
					function ( $length ) {
						return is_bool( $length ) ? $length : (string) $length;
					},
					$value
				);

			case 'typography':
				if ( ! is_array( $value ) || ! $value || array_diff( array_keys( $value ), array_keys( self::TYPOGRAPHY ) ) ) {
					return null;
				}
				foreach ( $value as $key => $item ) {
					$rule = self::TYPOGRAPHY[ $key ];
					$item = is_int( $item ) ? (string) $item : $item;
					if ( 'length' === $rule ? ! self::length( $item ) : ( 'length_unit' === $rule ? ! self::length( $item, true ) : ! ( is_string( $item ) && preg_match( $rule, $item ) ) ) ) {
						return null;
					}
					$value[ $key ] = is_int( $value[ $key ] ) || is_float( $value[ $key ] ) ? (string) $value[ $key ] : $value[ $key ];
				}
				return $value;

			case 'border':
				return self::border( $value );
		}

		return null;
	}

	private static function color( $value ): bool {
		return is_string( $value ) && (bool) preg_match( self::COLOR_PATTERN, $value );
	}

	private static function length( $value, bool $unit_required = false ): bool {
		if ( is_int( $value ) || is_float( $value ) ) {
			$value = (string) $value;
		}
		if ( ! is_string( $value ) || ! preg_match( self::LENGTH_PATTERN, $value ) ) {
			return false;
		}

		return ! $unit_required || '0' === $value || (bool) preg_match( '/[a-z%]$/', $value );
	}

	private static function range( $value, bool $has_unit ) {
		if ( is_string( $value ) && preg_match( '/^(-?\d{1,5}(?:\.\d{1,3})?)([a-z%]*)$/D', $value, $parts ) ) {
			$value = '' === $parts[2] ? $parts[1] : array(
				'value' => $parts[1],
				'unit'  => $parts[2],
			);
		}
		if ( is_array( $value ) ) {
			$keys = array_keys( $value );
			sort( $keys );
			if ( array( 'unit', 'value' ) !== $keys ) {
				return null;
			}
			if ( ! $has_unit || ! in_array( $value['unit'], self::UNITS, true ) || ! is_numeric( $value['value'] ) || abs( (float) $value['value'] ) > 99999 ) {
				return null;
			}
			return array(
				'value' => 0 + $value['value'],
				'unit'  => $value['unit'],
			);
		}
		if ( ( is_int( $value ) || is_float( $value ) || ( is_string( $value ) && is_numeric( $value ) ) ) && abs( (float) $value ) <= 99999 ) {
			return $has_unit
				? array(
					'value' => 0 + $value,
					'unit'  => 'px',
				)
				: 0 + $value;
		}

		return null;
	}

	private static function border( $value ) {
		if ( ! is_array( $value ) || ! $value || array_diff( array_keys( $value ), array( 'border', 'radius' ) ) ) {
			return null;
		}

		$side = function ( $props ) {
			return is_array( $props ) && $props && ! array_diff( array_keys( $props ), array( 'width', 'style', 'color' ) )
				&& ( ! isset( $props['width'] ) || self::length( $props['width'], true ) )
				&& ( ! isset( $props['style'] ) || in_array( $props['style'], self::BORDER_STYLES, true ) )
				&& ( ! isset( $props['color'] ) || self::color( $props['color'] ) );
		};

		if ( isset( $value['border'] ) ) {
			$border = $value['border'];
			$sides  = array( 'top', 'right', 'bottom', 'left' );
			if ( ! is_array( $border ) ) {
				return null;
			}
			if ( array_intersect( array_keys( $border ), $sides ) ) {
				if ( array_diff( array_keys( $border ), $sides ) || in_array( false, array_map( $side, $border ), true ) ) {
					return null;
				}
			} elseif ( ! $side( $border ) ) {
				return null;
			}
		}
		if ( isset( $value['radius'] ) ) {
			$radius  = $value['radius'];
			$corners = array( 'topLeft', 'topRight', 'bottomRight', 'bottomLeft' );
			if ( is_array( $radius ) ) {
				if ( ! $radius || array_diff( array_keys( $radius ), $corners ) ) {
					return null;
				}
				foreach ( $radius as $corner ) {
					if ( ! self::length( $corner, true ) ) {
						return null;
					}
				}
			} elseif ( ! self::length( $radius, true ) ) {
				return null;
			}
		}

		return $value;
	}
}
