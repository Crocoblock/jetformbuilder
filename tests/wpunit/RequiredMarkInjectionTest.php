<?php

namespace JFB_Tests\Wpunit;

use Jet_Form_Builder\Classes\Tools;

/**
 * The required-field mark is printed inside every required label of the form.
 * The form block can sit in post content that a visitor wrote (an Insert/Update
 * Post action that maps a WYSIWYG field to post_content), so the mark may come
 * from a visitor. The frontend script reads the data-* attributes of the form
 * markup as its own settings, hence the mark must stay plain text with simple
 * inline formatting. Block delimiters of the plugin must not be kept in the
 * value of a WYSIWYG field either.
 */
class RequiredMarkInjectionTest extends \Codeception\TestCase\WPTestCase {

	/**
	 * Submitted value with literal backslashes: two before "-block", four before
	 * each u003c / u003e.
	 */
	const REPORT_VALUE = <<<'VALUE'
<p>My summer in the mountains was great.</p><!-- wp:jet-forms/form\\-block {"form_id":12,"required_mark":"\\\\u003ctextarea name='m2' data-jfb-sync='1' data-value='alert(document.domain)/*%zz%*/'\\\\u003e\\\\u003c/textarea\\\\u003e"} /-->
VALUE;

	private $form_id;

	protected function setUp(): void {
		parent::setUp();

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );

		$this->form_id = wp_insert_post(
			array(
				'post_type'    => 'jet-form-builder',
				'post_status'  => 'publish',
				'post_title'   => 'Contact',
				'post_content' => wp_slash(
					'<!-- wp:jet-forms/text-field {"name":"your_name","label":"Name","required":true} /-->' . "\n" .
					'<!-- wp:jet-forms/checkbox-field {"name":"consent","label":"Privacy","required":true,"field_options":[{"label":"Yes","value":"yes"}]} /-->' . "\n" .
					'<!-- wp:jet-forms/text-field {"name":"optional","label":"Optional"} /-->'
				),
			)
		);

		wp_set_current_user( 0 );
	}

	protected function tearDown(): void {
		wp_set_current_user( 0 );

		parent::tearDown();
	}

	private function dom( string $html ): \DOMXPath {
		$dom = new \DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8"?><body>' . $html . '</body>' );
		libxml_clear_errors();

		return new \DOMXPath( $dom );
	}

	/**
	 * Renders the form block the way core renders post content.
	 */
	private function render_block_with_mark( $mark ): string {
		$attrs = wp_json_encode(
			(object) array(
				'form_id'       => $this->form_id,
				'required_mark' => $mark,
			)
		);

		return do_blocks( '<!-- wp:jet-forms/form-block ' . $attrs . ' /-->' );
	}

	/**
	 * Inner HTML of the required marks of the rendered form.
	 *
	 * @return string[]
	 */
	private function marks( string $html ): array {
		$marks = array();

		foreach ( $this->dom( $html )->query( '//*[contains(concat(" ",@class," ")," jet-form-builder__required ")]' ) as $node ) {
			$inner = '';

			foreach ( $node->childNodes as $child ) {
				$inner .= $node->ownerDocument->saveHTML( $child );
			}

			$marks[] = $inner;
		}

		return $marks;
	}

	/**
	 * Number of elements the script takes for fields in a form rendered with
	 * the default mark.
	 */
	private function own_field_markers(): int {
		$html = (string) jet_fb_render_form( array( 'form_id' => $this->form_id ) );

		return $this->dom( $html )->query( '//*[@data-jfb-sync]' )->length;
	}

	private function assertNoScriptSettings( string $html, string $context = '' ): void {
		$xpath = $this->dom( $html );

		$this->assertLessThanOrEqual( $this->own_field_markers(), $xpath->query( '//*[@data-jfb-sync]' )->length, $context . ': extra field marker' );
		$this->assertSame( 0, $xpath->query( '//*[contains(concat(" ",@class," ")," jet-form-builder__required ")]//*[@data-value or @data-formula or @data-jfb-sync or @name or @id]' )->length, $context . ': settings in the mark' );
		$this->assertSame( 0, $xpath->query( '//*[contains(concat(" ",@class," ")," jet-form-builder__required ")]//*[self::textarea or self::button]' )->length, $context . ': form control in the mark' );
		$this->assertSame( 0, $xpath->query( '//textarea[@data-value or @data-jfb-sync] | //*[@data-value="alert(1)/*%zz%*/"]' )->length, $context . ': formula of the visitor' );
	}

	public function gadgetProvider(): array {
		return array(
			'textarea with sync and formula' => array( "<textarea name='m2' data-jfb-sync='1' data-value='alert(1)/*%zz%*/'></textarea>" ),
			'textarea in a span'             => array( "<span><textarea data-jfb-sync='1' data-value='alert(1)/*%zz%*/'></textarea></span>" ),
			'button with sync'               => array( "<button data-jfb-sync='1' data-value='alert(1)/*%zz%*/'>x</button>" ),
			'plain element with sync'        => array( "<span data-jfb-sync='1' data-value='alert(1)/*%zz%*/'>*</span>" ),
			'upper case attributes'          => array( "<TEXTAREA NAME='m2' DATA-JFB-SYNC='1' DATA-VALUE='alert(1)/*%zz%*/'></TEXTAREA>" ),
			'formula attribute'              => array( "<span data-formula='alert(1)/*%zz%*/'>*</span>" ),
			'plugin wrapper class'           => array( "<div class='jet-form-builder-row' data-jfb-conditional='[]'>*</div>" ),
			'unclosed element'               => array( "<span data-jfb-sync='1' data-value='alert(1)/*%zz%*/'>*" ),
		);
	}

	/**
	 * @dataProvider gadgetProvider
	 */
	public function testMarkFromBlockAttributeCannotCarryScriptSettings( string $mark ): void {
		$html = $this->render_block_with_mark( $mark );

		$this->assertStringContainsString( 'name="your_name"', $html, 'the form was not rendered' );
		$this->assertNoScriptSettings( $html, 'block' );
	}

	/**
	 * @dataProvider gadgetProvider
	 */
	public function testMarkFromRenderArgumentCannotCarryScriptSettings( string $mark ): void {
		$html = (string) jet_fb_render_form(
			array(
				'form_id'       => $this->form_id,
				'required_mark' => $mark,
			)
		);

		$this->assertStringContainsString( 'name="your_name"', $html, 'the form was not rendered' );
		$this->assertNoScriptSettings( $html, 'render argument' );
	}

	public function testMarkFromShortcodeCannotCarryScriptSettings(): void {
		$html = do_shortcode(
			'[jet_fb_form form_id="' . $this->form_id . '" required_mark="<span data-jfb-sync=\'1\' data-value=\'alert(1)/*%zz%*/\'>*</span>"]'
		);

		$this->assertStringContainsString( 'name="your_name"', $html, 'the form was not rendered' );
		$this->assertNoScriptSettings( $html, 'shortcode' );
	}

	public function testOtherFieldsKeepTheirOwnScriptSettings(): void {
		$html = $this->render_block_with_mark( "<span data-jfb-sync='1'>*</span>" );

		// Fields of the form itself still carry the marker the script needs.
		$this->assertGreaterThan( 0, $this->dom( $html )->query( '//input[@data-jfb-sync]' )->length );
	}

	/**
	 * Core rebuilds tags in wp_kses() differently between versions (attribute
	 * order, " />" or "/>"). Tags are compared by their set of attributes.
	 */
	private static function normalize_html( string $html ): string {
		return (string) preg_replace_callback(
			'/<([a-z][a-z0-9-]*)((?:\s[^>]*?)?)\s*(\/?)>/i',
			static function ( $tag ) {
				preg_match_all( '/([^\s=\/]+)(?:="([^"]*)")?/', $tag[2], $found, PREG_SET_ORDER );

				$attributes = array();

				foreach ( $found as $attribute ) {
					$attributes[] = $attribute[0];
				}

				sort( $attributes );

				return '<' . $tag[1] . ( $attributes ? ' ' . implode( ' ', $attributes ) : '' ) . $tag[3] . '>';
			},
			$html
		);
	}

	private function assertSameHtml( string $expected, string $actual, string $message = '' ): void {
		$this->assertSame( self::normalize_html( $expected ), self::normalize_html( $actual ), $message );
	}

	public function legitimateMarkProvider(): array {
		return array(
			'asterisk'            => array( '*', '*' ),
			'word'                => array( '(required)', '(required)' ),
			'text with entity'    => array( '&nbsp;*', "\u{a0}*" ),
			'span with class'     => array( '<span class="star">*</span>', '<span class="star">*</span>' ),
			'span with style'     => array( '<span style="color:red">*</span>', '<span style="color:red">*</span>' ),
			'abbr with title'     => array( '<abbr title="required">*</abbr>', '<abbr title="required">*</abbr>' ),
			'icon element'        => array( '<i class="fa fa-asterisk"></i>', '<i class="fa fa-asterisk"></i>' ),
			'strong'              => array( '<strong>*</strong>', '<strong>*</strong>' ),
			'image'               => array( '<img src="https://example.com/star.png" alt="required">', '<img src="https://example.com/star.png" alt="required">' ),
			'class of the plugin'   => array( '<span class="jfb-star">*</span>', '<span class="jfb-star">*</span>' ),
			'plugin and own class'  => array( '<span class="jet-form-builder__required-icon my-star">*</span>', '<span class="jet-form-builder__required-icon my-star">*</span>' ),
			'prefix jet-fb-'        => array( '<i class="jet-fb-icon fa fa-star"></i>', '<i class="jet-fb-icon fa fa-star"></i>' ),
			'structural class'      => array( '<span class="jet-form-builder-page jet-form-builder-repeater__row">*</span>', '<span class="jet-form-builder-page jet-form-builder-repeater__row">*</span>' ),
			'tooltip data attr'   => array( '<span data-tooltip="Required">*</span>', '<span data-tooltip="Required">*</span>' ),
		);
	}

	/**
	 * @dataProvider legitimateMarkProvider
	 */
	public function testLegitimateMarkIsKept( string $mark, string $expected ): void {
		$marks = $this->marks( $this->render_block_with_mark( $mark ) );

		// Two required fields, the optional one has no mark.
		$this->assertCount( 2, $marks );
		$this->assertSameHtml( $expected, $marks[0] );
		$this->assertSameHtml( $expected, $marks[1] );
	}

	public function testPluginClassesStayButSettingsOnTheSameElementGo(): void {
		$mark = Tools::sanitize_required_mark( '<span class="jfb-star jet-form-builder-row" id="x" name="y" data-jfb-sync="1" data-value="alert(1)/*%zz%*/" data-formula="1">*</span>' );

		$this->assertSame( '<span class="jfb-star jet-form-builder-row">*</span>', $mark );
	}

	public function testDataHtmlStillRemovesPluginClassesByDefault(): void {
		$this->assertSame( '<span>x</span>', Tools::sanitize_data_html( '<span class="jfb-x">x</span>' ) );
	}

	public function testDefaultMarkIsUnchanged(): void {
		$html = (string) jet_fb_render_form( array( 'form_id' => $this->form_id ) );

		$this->assertSame( array( '*', '*' ), $this->marks( $html ) );
	}

	public function testEmptyAndNonStringMarkDoNotFail(): void {
		foreach ( array( '', null, 5 ) as $mark ) {
			$html = (string) jet_fb_render_form(
				array(
					'form_id'       => $this->form_id,
					'required_mark' => $mark,
				)
			);

			$this->assertStringContainsString( 'jet-form-builder', $html );
			$this->assertNoScriptSettings( $html, 'value ' . wp_json_encode( $mark ) );
		}
	}

	public function testHelperIsIdempotent(): void {
		$once  = Tools::sanitize_required_mark( '<span class="star" data-jfb-sync="1">*</span><textarea>x</textarea>' );
		$twice = Tools::sanitize_required_mark( $once );

		$this->assertSame( $once, $twice );
		$this->assertStringNotContainsString( 'data-jfb-sync', $once );
		$this->assertStringNotContainsString( '<textarea', $once );
	}

	/**
	 * A value the visitor submitted, as the request parser and the field
	 * parser of the given type clean it, stored the way a public
	 * Insert/Update Post action stores it.
	 */
	private function store_as_guest( string $submitted, string $field = 'wysiwyg' ): string {
		wp_set_current_user( 0 );

		$value = Tools::sanitize_recursive( array( 'f' => $submitted ) )['f'];

		if ( 'wysiwyg' === $field ) {
			$value = Tools::sanitize_wysiwyg( $value );
		}

		$post_id = wp_insert_post(
			array(
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_title'   => 'Story',
				'post_content' => $value,
			)
		);

		$this->assertNotEmpty( $post_id );

		return (string) get_post_field( 'post_content', $post_id, 'raw' );
	}

	private function blocks_named( string $content, string $namespace ): array {
		$found = array();
		$walk  = function ( array $blocks ) use ( &$walk, &$found, $namespace ) {
			foreach ( $blocks as $block ) {
				if ( 0 === strpos( (string) $block['blockName'], $namespace ) ) {
					$found[] = $block;
				}
				$walk( $block['innerBlocks'] );
			}
		};
		$walk( parse_blocks( $content ) );

		return $found;
	}

	public function delimiterProvider(): array {
		$mark = "<textarea name='m2' data-jfb-sync='1' data-value='alert(1)/*%zz%*/'></textarea>";
		$json = static function ( int $slashes ) use ( $mark ) {
			// Backslashes of the JSON escapes, as many as the submission carries.
			$u = str_repeat( '\\', $slashes ) . 'u003c';
			$g = str_repeat( '\\', $slashes ) . 'u003e';

			return '"required_mark":"' . $u . "textarea name='m2' data-jfb-sync='1' data-value='alert(1)/*%zz%*/'" . $g . $u . '/textarea' . $g . '"';
		};
		$cases = array();

		foreach ( array( 0, 1, 2, 3, 4, 8 ) as $slashes ) {
			foreach ( array( 0, 1, 2, 3, 4 ) as $name_slashes ) {
				$name = 'form' . str_repeat( '\\', $name_slashes ) . '-block';

				$cases[ "json $slashes, name $name_slashes" ] = array( '<p>Story</p><!-- wp:jet-forms/' . $name . ' {"form_id":12,' . $json( $slashes ) . '} /-->' );
			}
		}

		return $cases + array(
			'closing delimiter'        => array( '<!-- wp:jet-forms/form-block {"form_id":12} --><!-- /wp:jet-forms/form-block -->' ),
			'extra spaces'             => array( "<!--    wp:jet-forms/form-block\n{\"form_id\":12} /-->" ),
			'upper case'               => array( '<!-- WP:JET-FORMS/FORM-BLOCK {"form_id":12} /-->' ),
			'split by a removed part'  => array( '<!<!-- x -->-- wp:jet-forms/form-block {"form_id":12} /-->' ),
			'split twice'              => array( '<!<!<!-- a -->-- b -->-- wp:jet-forms/form-block {"form_id":12} /-->' ),
			'encoded delimiter'        => array( '&lt;!-- wp:jet-forms/form-block {"form_id":12} /--&gt;' ),
			'tag inside the name'      => array( '<!-- wp:jet-forms/form<script></script>-block {"form_id":12} /-->' ),
			'unclosed comment'         => array( '<!-- wp:jet-forms/form-block {"form_id":12} /' ),
			'other block of the plugin' => array( '<!-- wp:jet-forms/text-field {"name":"x","label":"<img src=x>"} /-->' ),
			'submission of the report' => array( self::REPORT_VALUE ),
		);
	}

	/**
	 * @dataProvider delimiterProvider
	 */
	public function testPluginBlockDelimiterIsNotStored( string $submitted ): void {
		foreach ( array( 'wysiwyg', 'text' ) as $field ) {
			$stored = $this->store_as_guest( $submitted, $field );

			$this->assertSame( array(), $this->blocks_named( $stored, 'jet-forms/' ), $field . ' field stored a block of the plugin: ' . $stored );

			// Whatever is stored must not render a form with a visitor's attributes.
			$this->assertStringNotContainsString( 'data-jfb-sync=', do_blocks( $stored ), $field );
		}
	}

	public function testStoredVisitorContentDoesNotReachTheMarkOfAnotherForm(): void {
		$stored = $this->store_as_guest( str_replace( '"form_id":12', '"form_id":' . $this->form_id, self::REPORT_VALUE ) );

		$this->assertNoScriptSettings( do_blocks( $stored ), 'stored content' );
		$this->assertStringContainsString( 'My summer in the mountains', $stored );
	}

	public function testOrdinaryContentOfTheEditorIsKept(): void {
		$content = '<p>My <strong>summer</strong> in the <a href="https://example.com/">mountains</a>.</p><ul><li>one</li></ul><!--more--><p>Rest</p><!--nextpage--><p>Page 2</p>';

		$this->assertSame( $content, $this->store_as_guest( $content ) );
	}

	public function testBlocksOfOtherPluginsAndCoreAreKept(): void {
		$content = "<!-- wp:paragraph -->\n<p>Hello</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:acme/box {\"title\":\"a\\u003cb\"} -->\n<div>Box</div>\n<!-- /wp:acme/box -->";
		$stored  = $this->store_as_guest( $content );

		$this->assertCount( 1, $this->blocks_named( $stored, 'core/paragraph' ) );
		$this->assertCount( 1, $this->blocks_named( $stored, 'acme/box' ) );
	}

	public function testShortcodeLikeTextIsStillStored(): void {
		$this->assertSame( '<p>[gallery]</p>', $this->store_as_guest( '<p>[gallery]</p>' ) );
	}
}
