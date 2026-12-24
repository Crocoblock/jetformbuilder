<?php

namespace JFB_Tests\Wpunit;

use Jet_Form_Builder\Classes\Tools;
use Jet_Form_Builder\Request\Request_Tools;

/**
 * HTML a visitor submits can be saved as post content next to a form. The
 * browser repeats a formatting element left open before the form inside it,
 * so the attributes the form script reads as its own settings must not be
 * stored, wherever the element is. Block delimiters of the plugin must not
 * appear once the post is saved either. Ordinary post markup stays.
 */
class SubmittedHtmlScriptAttributesTest extends \Codeception\TestCase\WPTestCase {

	const OPEN_ELEMENT = '<div><b data-jfb-sync="1" data-field-name="x" data-value="%q%+(window.probe=1)">text</div>[jet_fb_form form_id="6"]';

	protected function tearDown(): void {
		$_POST = array();
		wp_set_current_user( 0 );

		parent::tearDown();
	}

	/**
	 * Goes the way of a submission: request, field parser, saved post.
	 */
	private function store( string $submitted, bool $wysiwyg = false ): string {
		$_POST = array( 'body' => wp_slash( $submitted ) );
		$value = Request_Tools::get_request()['body'];

		if ( $wysiwyg ) {
			$value = Tools::sanitize_wysiwyg( $value );
		}

		$post_id = wp_insert_post(
			array(
				'post_title'   => 'Submitted',
				'post_content' => $value,
				'post_status'  => 'publish',
			)
		);

		return get_post( $post_id )->post_content;
	}

	private function assertNoSettings( string $html ): void {
		$tags = new \WP_HTML_Tag_Processor( $html );

		while ( $tags->next_tag() ) {
			foreach ( (array) $tags->get_attribute_names_with_prefix( '' ) as $name ) {
				$this->assertDoesNotMatchRegularExpression( '/^data-(jfb|value|formula|dynamic-value|field-name|switch-on|validation-)/', $name, $html );
				$this->assertStringNotContainsStringIgnoringCase( 'JFB_FIELD::', (string) $tags->get_attribute( $name ), $html );
			}
		}
	}

	public function settingsProvider(): array {
		$slash = '\\';

		return array(
			'open field element'       => array( self::OPEN_ELEMENT ),
			'upper case'               => array( '<B DATA-JFB-SYNC="1" DATA-VALUE="1">text' ),
			'no value, no quotes'      => array( '<i data-jfb-sync data-value=1>text' ),
			'single quotes'            => array( "<u data-jfb-sync='1' data-value='%q%+1'>text" ),
			'open wrapper'             => array( '<b class="jet-form-builder-row" data-value="[]" data-validation-rules="[]" data-validation-type="advanced">text' ),
			'calculated wrapper'       => array( '<em class="jet-form-builder__calculated-field" data-formula="1">text' ),
			'condition'                => array( '<strong data-jfb-conditional="[]" data-jfb-func="show">text' ),
			'hidden field value'       => array( '<b data-dynamic-value="[]">text' ),
			'macro element'            => array( '<b data-jfb-macro="x">text' ),
			'macro in an attribute'    => array( '<a href="https://example.com/?JFB_FIELD::x" title="JFB_FIELD::x">text' ),
			'macro with an entity'     => array( '<a title="JFB&#95;FIELD&#58;:x">text' ),
			'macro with a backslash'   => array( '<a title="JFB_' . $slash . 'FIELD::x">text' ),
			'name with a backslash'    => array( '<b data-' . $slash . 'jfb-sync="1" data-val' . $slash . 'ue="1">text' ),
			'slash before the name'    => array( '<b/data-jfb-sync="1"/data-value="1">text' ),
			'no closing bracket'       => array( 'text <b data-jfb-sync="1" data-value="1"' ),
			'escaped quote'            => array( '<b title="a' . $slash . '" data-jfb-sync="1" data-value="1" lang="' . $slash . '"">text' ),
			'split by a removed block' => array( '<b data-<!-- wp:jet-forms/x /-->jfb-sync="1" data-value="1">text' ),
			'encoded tag'              => array( '&lt;b data-jfb-sync="1" data-value="1"&gt;text' ),
		);
	}

	/**
	 * @dataProvider settingsProvider
	 */
	public function testSettingsOfTheFormScriptAreNotStored( string $submitted ): void {
		foreach ( array( false, true ) as $wysiwyg ) {
			$stored = $this->store( $submitted, $wysiwyg );

			$this->assertNoSettings( $stored );
			$this->assertStringContainsString( 'text', $stored );
		}
	}

	public function testNestedValuesAreCleaned(): void {
		$_POST = array( 'repeater' => wp_slash( array( array( 'body' => self::OPEN_ELEMENT ) ) ) );

		$this->assertNoSettings( Request_Tools::get_request()['repeater'][0]['body'] );
	}

	public function delimiterProvider(): array {
		$cases = array();

		foreach ( array( 1, 2, 3, 4 ) as $count ) {
			$s = str_repeat( '\\', $count );

			$cases[ "$count before wp" ]         = array( '<!-- ' . $s . 'wp:jet-forms/form-block {"form_id":1} /-->' );
			$cases[ "$count inside wp" ]         = array( '<!-- w' . $s . 'p:jet-forms/form-block {"form_id":1} /-->' );
			$cases[ "$count before the colon" ]  = array( '<!-- wp' . $s . ':jet-forms/form-block {"form_id":1} /-->' );
			$cases[ "$count after the colon" ]   = array( '<!-- wp:' . $s . 'jet-forms/form-block {"form_id":1} /-->' );
			$cases[ "$count before the space" ]  = array( '<!--' . $s . ' wp:jet-forms/form-block {"form_id":1} /-->' );
			$cases[ "$count in the opening" ]    = array( '<!-' . $s . '- wp:jet-forms/form-block {"form_id":1} /-->' );
			$cases[ "$count after the bracket" ] = array( '<' . $s . '!-- wp:jet-forms/form-block {"form_id":1} /-->' );
			$cases[ "$count closing before" ]    = array( '<!-- x --' . $s . '><!-- wp:jet-forms/form-block {"form_id":1} /-->' );
		}

		return $cases;
	}

	/**
	 * @dataProvider delimiterProvider
	 */
	public function testDelimiterWithBackslashesIsNotStored( string $delimiter ): void {
		foreach ( array( false, true ) as $wysiwyg ) {
			$stored = $this->store( '<p>text</p>' . $delimiter, $wysiwyg );

			foreach ( parse_blocks( $stored ) as $block ) {
				$this->assertStringStartsNotWith( 'jet-forms/', (string) $block['blockName'], $stored );
			}
		}
	}

	public function ordinaryProvider(): array {
		return array(
			'gallery block'        => array( "<!-- wp:gallery {\"ids\":[1]} -->\n<figure id=\"g\" class=\"wp-block-gallery\"><img src=\"https://example.com/a.jpg\" alt=\"a\" data-id=\"1\" data-link=\"https://example.com/\" class=\"wp-image-1\" /></figure>\n<!-- /wp:gallery -->" ),
			'more and next page'   => array( '<p>One</p><!--more--><p>Two</p><!--nextpage--><p>Three</p>' ),
			'id, name and class'   => array( '<h2 id="part" class="jet-form-builder-title">Part</h2><a name="x" href="#part">up</a>' ),
			'site data attributes' => array( '<span data-tooltip="t" data-src="a.jpg" data-type="x" data-values="1" data-formulas="2">x</span>' ),
			'names in text'        => array( '<p>Use data-jfb-sync="1" and data-value="2" and JFB_FIELD::x</p>' ),
			'names in a value'     => array( '<span title="data-jfb-sync data-value=1">x</span>' ),
			'shortcode'            => array( '<p>[gallery ids="1"]</p>' ),
			'open formatting'      => array( '<p>a <b class="k">b</p>' ),
			'block with slashes'   => array( "<!-- wp:paragraph {\"a\":\"b\"} -->\n<p>x</p>\n<!-- /wp:paragraph -->" ),
		);
	}

	/**
	 * The value is the one core kses gives: nothing else is changed.
	 *
	 * @dataProvider ordinaryProvider
	 */
	public function testOrdinaryMarkupIsKept( string $html ): void {
		$expected = wp_kses_post( $html );

		$this->assertSame( $expected, $this->store( $html ) );
		$this->assertSame( $expected, $this->store( $html, true ) );
	}

	public function testOnlyTheSettingsAreRemovedFromTheTag(): void {
		$this->assertSame(
			wp_kses_post( '<b class="k" title="t" data-id="5">x</b>' ),
			Tools::sanitize( '<b class="k" data-jfb-sync="1" title="t" data-value="1" data-id="5">x</b>' )
		);
	}

	/**
	 * "&#x5B;" must not become "[": the text would run as a shortcode.
	 */
	public function testKeptAttributesAreNotDecoded(): void {
		$kept = 'title="&#x5B;demo&#x5D; &lt;b&gt; &quot;q&quot; &amp;amp;" class=\'a "b"\' hidden data-id="a=b / c"';

		$this->assertSame(
			"<a $kept>x</a>",
			Tools::remove_script_attributes( "<a data-jfb-sync $kept data-value=\"3\">x</a>" )
		);
		$this->assertSame(
			"<a $kept>x</a>",
			Tools::strip_macro_attributes( "<a $kept data-jfb-macro=\"3\">x</a>" )
		);
	}

	public function testEncodedShortcodeStaysText(): void {
		add_shortcode(
			'jfb_demo',
			static function () {
				return 'EXECUTED';
			}
		);

		// Before 7.2 wp_kses() itself can decode the brackets.
		$encoded = wp_kses_post( '<a title="&#x5B;jfb_demo&#x5D;">albums</a>' );
		$stored  = $this->store( '<a title="&#x5B;jfb_demo&#x5D;" data-value="3">albums</a>' );
		$output  = do_shortcode( $stored );

		remove_shortcode( 'jfb_demo' );

		$this->assertSame( $encoded, $stored );

		if ( false === strpos( $encoded, '[' ) ) {
			$this->assertStringNotContainsString( 'EXECUTED', $output );
		}
	}

	private function longValues( int $size ): array {
		return array(
			'attribute'          => '<p>a</p><div data-info="' . str_repeat( 'x', $size ) . '">b</div><p>c</p>',
			'attribute, slashes' => '<p>a</p><div data-info="' . str_repeat( '/ ', $size ) . '">b</div><p>c</p>',
			'comment'            => '<p>a</p><!--' . str_repeat( 'x', $size ) . '--><p>c</p>',
			'comment, dashes'    => '<p>a</p><!--' . str_repeat( ' - x', $size ) . '--><p>c</p>',
			'open comments'      => '<p>a</p>' . str_repeat( '<!--x-->', (int) ( $size / 8 ) ) . '<p>c</p>',
			'many attributes'    => '<p>a</p><b' . str_repeat( ' data-x="1"', (int) ( $size / 100 ) ) . '>b</b>',
			'many tags'          => str_repeat( '<b class="k">x</b>', (int) ( $size / 20 ) ),
		);
	}

	/**
	 * A long value must not be lost to the limits of the regex engine.
	 * The methods are called directly: wp_kses() has limits of its own.
	 */
	public function testLongValueIsKept(): void {
		foreach ( $this->longValues( 400000 ) as $name => $html ) {
			// assertTrue: a diff of values this long is useless.
			$this->assertTrue( $html === Tools::remove_plugin_block_delimiters( $html ), "$name, delimiters" );
			$this->assertTrue( $html === Tools::remove_script_attributes( $html ), "$name, attributes" );
		}
	}

	/**
	 * The size is one the regex parser of wp_kses() can process.
	 */
	public function testLongSubmittedValueIsKept(): void {
		foreach ( $this->longValues( 20000 ) as $name => $html ) {
			$expected = wp_kses_post( $html );

			$this->assertNotEmpty( $expected, $name );
			$this->assertTrue( $expected === Tools::sanitize( $html ), "$name, text" );
			$this->assertTrue( $expected === Tools::sanitize_wysiwyg( $html ), "$name, wysiwyg" );
		}
	}

	public function testSettingsNextToLongAttributeAreRemoved(): void {
		$long = str_repeat( 'x', 400000 );
		$html = Tools::remove_script_attributes( '<b data-info="' . $long . '" data-jfb-sync="1" data-value="1">text</b>' );

		$this->assertTrue( '<b data-info="' . $long . '">text</b>' === $html );
	}

	public function failedKsesProvider(): array {
		return array(
			'text'  => array( '<p>text</p>', str_repeat( 'x>', 5000 ) ),
			'image' => array( '<img src="text.jpg">', str_repeat( 'x>', 5000 ) ),
		);
	}

	/**
	 * The regex parser of wp_kses() gives null when it fails.
	 *
	 * @dataProvider failedKsesProvider
	 */
	public function testValueIsKeptAsTextWhenKsesFails( string $before, string $comment ): void {
		// Used by default before WordPress 7.2.
		add_filter( 'wp_kses_force_legacy_parser', '__return_true', 99 );

		$limit = ini_set( 'pcre.backtrack_limit', '1000' );
		$html  = $before . '<!--' . $comment . '--><b data-value="1">';

		try {
			$kses   = wp_kses_post( $html );
			$values = array( Tools::sanitize( $html ), Tools::sanitize_wysiwyg( $html ) );
		} finally {
			ini_set( 'pcre.backtrack_limit', $limit );
		}

		$this->assertNull( $kses );

		foreach ( $values as $value ) {
			$this->assertStringContainsString( 'text', $value );
			$this->assertStringNotContainsString( '<', $value );
		}
	}

	/**
	 * A shortcode in a comment does not run. It must not start to when the
	 * comment is kept as text.
	 *
	 * @dataProvider failedKsesProvider
	 */
	public function testShortcodeStaysTextWhenKsesFails( string $before, string $comment ): void {
		$runs = 0;

		add_filter( 'wp_kses_force_legacy_parser', '__return_true', 99 );
		add_shortcode(
			'jfb_demo',
			static function () use ( &$runs ) {
				$runs++;

				return '';
			}
		);

		$limit = ini_set( 'pcre.backtrack_limit', '1000' );
		$html  = $before . '<!-- [jfb_demo] &#91;jfb_demo&#93; ' . $comment . '-->';

		try {
			$values = array( Tools::sanitize( $html ), Tools::sanitize_wysiwyg( $html ) );
		} finally {
			ini_set( 'pcre.backtrack_limit', $limit );
		}

		foreach ( $values as $value ) {
			$this->assertStringContainsString( 'jfb_demo', $value );

			// The second pass runs what the first one decodes.
			do_shortcode( do_shortcode( $value ) );
		}

		remove_shortcode( 'jfb_demo' );

		$this->assertSame( 0, $runs );
	}

	/**
	 * An empty result is not always a failure of the parser.
	 */
	public function testDisallowedMarkupIsNotKeptAsText(): void {
		foreach ( array( '<unknown></unknown>', '<style>p { color: red; }</style>', '<script>text</script>', '' ) as $html ) {
			foreach ( array( '__return_true', '__return_false' ) as $legacy ) {
				add_filter( 'wp_kses_force_legacy_parser', $legacy, 99 );

				$expected = wp_kses_post( $html );

				$this->assertSame( $expected, Tools::sanitize( $html ) );
				$this->assertSame( $expected, Tools::sanitize_wysiwyg( $html ) );

				remove_filter( 'wp_kses_force_legacy_parser', $legacy, 99 );
			}
		}
	}

	/**
	 * A filter of the site can reject a value: it must not come back as text.
	 */
	public function testValueRejectedByTheSiteStaysEmpty(): void {
		$reject = static function ( $content ) {
			return false === strpos( (string) $content, 'forbidden' ) ? $content : '';
		};

		add_filter( 'pre_kses', $reject, 5 );

		foreach ( array( '__return_true', '__return_false' ) as $legacy ) {
			add_filter( 'wp_kses_force_legacy_parser', $legacy, 99 );

			$this->assertSame( '', Tools::sanitize( '<p>forbidden</p>' ) );
			$this->assertSame( '', Tools::sanitize_wysiwyg( '<p>forbidden</p>' ) );
			$this->assertSame( '<p>allowed</p>', Tools::sanitize( '<p>allowed</p>' ) );

			remove_filter( 'wp_kses_force_legacy_parser', $legacy, 99 );
		}

		remove_filter( 'pre_kses', $reject, 5 );
	}

	public function customSanitizerProvider(): array {
		return array(
			'setting with a bracket'   => array( '<span data-value="5 > 3" title="tooltip">example</span>', '<span title="tooltip">example</span>' ),
			'bracket before a setting' => array( '<b title=">" data-jfb-sync="1" data-value="code">x', '<b title=">">x' ),
			'single quotes'            => array( "<b title='>\"' data-value='1'>x</b>", "<b title='>\"'>x</b>" ),
			'nothing to remove'        => array( '<span title="5 > 3" class="k">x</span>', '<span title="5 > 3" class="k">x</span>' ),
			'quote is not closed'      => array( '<b data-value="1" title="a>x</b>', '<b title ="a>x</b>' ),
			'tag is not closed'        => array( 'text <b data-jfb-sync data-value="1" title="t"', 'text <b title="t"' ),
			'not a tag'                => array( '5 < 6 and 7 > 3, a<3', '5 < 6 and 7 > 3, a<3' ),
			'attribute without quotes' => array( '<b title=a"b data-value=1>x</b>', '<b title=a"b>x</b>' ),
		);
	}

	/**
	 * A site can replace wp_kses_post(): ">" is not encoded then.
	 *
	 * @dataProvider customSanitizerProvider
	 */
	public function testOutputOfCustomSanitizer( string $html, string $expected ): void {
		$callback = static function () {
			return 'strval';
		};

		add_filter( 'jet-form-builder/sanitize-string/callback', $callback );

		$value = Tools::sanitize( $html );

		remove_filter( 'jet-form-builder/sanitize-string/callback', $callback );

		$this->assertSame( $expected, $value );
	}

	public function testSelfClosingTagKeepsItsForm(): void {
		$this->assertSame( '<br /><img src="a.jpg" />', Tools::remove_script_attributes( '<br /><img src="a.jpg" data-value="1" />' ) );
		$this->assertSame( '<br/>', Tools::remove_script_attributes( '<br/>' ) );
	}

	/**
	 * Markup of the form author is printed through this method.
	 */
	public function testPrintedTemplateKeepsSettings(): void {
		$html = '<span data-jfb-macro="name">x</span>';

		$this->assertSame( $html, Tools::esc_template_string( $html ) );
	}
}
