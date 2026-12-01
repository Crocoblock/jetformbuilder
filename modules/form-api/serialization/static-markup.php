<?php

namespace JFB_Modules\Form_Api\Serialization;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Saved HTML of the WordPress core blocks the Form API can author, exactly as the block
 * editor's save() produces it for plain content.
 *
 * A stored block is authorable only when it is canonical: its HTML re-renders identically
 * from its attributes and text. Blocks with formatting, custom classes or other settings
 * stay opaque and are preserved untouched.
 */
final class Static_Markup {

	const TEXT    = 'text';
	const VOID    = 'void';
	const WRAPPER = 'wrapper';

	const BLOCKS = array(
		'core/paragraph' => array( self::TEXT, array() ),
		'core/heading'   => array( self::TEXT, array( 'level' ) ),
		'core/separator' => array( self::VOID, array() ),
		'core/group'     => array( self::WRAPPER, array() ),
		'core/columns'   => array( self::WRAPPER, array() ),
		'core/column'    => array( self::WRAPPER, array() ),
	);

	public static function handles( $name ): bool {
		return is_string( $name ) && isset( self::BLOCKS[ $name ] );
	}

	/**
	 * Attributes the stored comment may carry for the block to stay authorable.
	 */
	public static function allowed_attributes( string $name ): array {
		return self::BLOCKS[ $name ][1];
	}

	/**
	 * @return string|null Plain text of a canonical text block.
	 */
	public static function text( array $node ) {
		$html = trim( (string) ( $node['innerHTML'] ?? '' ) );

		if ( ! preg_match( '/^<(p|h[1-6])[^>]*>(.*)<\/\1>$/sD', $html, $match ) || false !== strpos( $match[2], '<' ) ) {
			return null;
		}

		return html_entity_decode( $match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Value of an attribute kept in HTML: the planned value if set, otherwise the stored text.
	 */
	public static function virtual_value( array $node, string $attribute ) {
		if ( array_key_exists( $attribute, $node['attrs'] ?? array() ) ) {
			return $node['attrs'][ $attribute ];
		}

		return 'content' === $attribute ? self::text( $node ) : null;
	}

	public static function is_canonical( array $node ): bool {
		$name = $node['blockName'];

		if ( array_diff( array_keys( $node['attrs'] ?? array() ), self::allowed_attributes( $name ) ) ) {
			return false;
		}

		$type = self::BLOCKS[ $name ][0];
		if ( self::TEXT === $type ) {
			$text = self::text( $node );
			return null !== $text && trim( self::text_html( $name, $node['attrs'] ?? array(), $text ) ) === trim( $node['innerHTML'] );
		}

		$stored = trim( implode( '', array_filter( (array) ( $node['innerContent'] ?? array() ), 'is_string' ) ) );
		if ( self::VOID === $type ) {
			return self::separator_html() === $stored;
		}

		return self::open_tag( $name ) . '</div>' === preg_replace( '/>\s+</', '><', $stored );
	}

	/**
	 * @return array [ innerHTML, innerContent ] for a block with the given number of inner blocks.
	 */
	public static function render( string $name, array $attrs, $text, int $children ): array {
		$type = self::BLOCKS[ $name ][0];

		if ( self::TEXT === $type ) {
			$html = "\n" . self::text_html( $name, $attrs, (string) $text ) . "\n";
			return array( $html, array( $html ) );
		}
		if ( self::VOID === $type ) {
			$html = "\n" . self::separator_html() . "\n";
			return array( $html, array( $html ) );
		}

		$open  = "\n" . self::open_tag( $name );
		$close = "</div>\n";
		if ( 0 === $children ) {
			return array( $open . $close, array( $open . $close ) );
		}

		$content = array( $open );
		for ( $index = 0; $index < $children; $index++ ) {
			if ( $index > 0 ) {
				$content[] = "\n\n";
			}
			$content[] = null;
		}
		$content[] = $close;

		return array( $open . str_repeat( "\n\n", $children - 1 ) . $close, $content );
	}

	private static function text_html( string $name, array $attrs, string $text ): string {
		// The editor's rich text escapes "&" and "<"; "<" is never accepted in authored text.
		$escaped = str_replace( '&', '&amp;', $text );

		if ( 'core/heading' === $name ) {
			$level = (int) ( $attrs['level'] ?? 2 );
			return "<h{$level} class=\"wp-block-heading\">{$escaped}</h{$level}>";
		}

		return "<p>{$escaped}</p>";
	}

	private static function separator_html(): string {
		return '<hr class="wp-block-separator has-alpha-channel-opacity"/>';
	}

	private static function open_tag( string $name ): string {
		$class = array(
			'core/group'   => 'wp-block-group',
			'core/columns' => 'wp-block-columns',
			'core/column'  => 'wp-block-column',
		)[ $name ];

		return "<div class=\"{$class}\">";
	}
}
