<?php

namespace JFB_Tests\Wpunit;

use Jet_Form_Builder\Form_Messages\Builder;
use Jet_Form_Builder\Form_Messages\Manager;
use Jet_Form_Builder\Form_Messages\Message_Content_Processor;

/**
 * A page builder can render the form inside a shortcode callback (Elementor
 * Element Cache wraps a dynamic widget into its own shortcode). The whole
 * content then goes through do_shortcode() once more, which ends with
 * unescape_invalid_shortcodes(), and the_content runs do_shortcode() again.
 * Brackets of a message that came from the request must survive both passes
 * as text.
 */
class StatusMessageElementCacheShortcodeTest extends \Codeception\TestCase\WPTestCase {

	const MARKER = 'JFB_SHORTCODE_EXECUTED';

	/**
	 * @var int
	 */
	private $probe_calls = 0;

	public function setUp(): void {
		parent::setUp();

		$this->probe_calls = 0;

		add_shortcode(
			'jfb_status_probe',
			function () {
				++$this->probe_calls;

				return self::MARKER;
			}
		);
	}

	public function tearDown(): void {
		remove_shortcode( 'jfb_status_probe' );
		remove_shortcode( 'jfb_status_wrapper' );
		$_GET = array();

		parent::tearDown();
	}

	public function statusProvider(): array {
		return array(
			'unknown status'          => array( '[jfb_status_probe]' ),
			'dynamic success'         => array( 'dsuccess|[jfb_status_probe]' ),
			'dynamic error'           => array( 'derror|[jfb_status_probe]' ),
			'with attributes'         => array( '[jfb_status_probe a="1" b=\'2\']' ),
			'enclosing'               => array( '[jfb_status_probe]text[/jfb_status_probe]' ),
			'escaped brackets'        => array( '[[jfb_status_probe]]' ),
			'decimal entities'        => array( '&#91;jfb_status_probe&#93;' ),
			'padded decimal entities' => array( '&#091;jfb_status_probe&#093;' ),
			'core caption'            => array( '[caption width="100" caption="JFB_CAPTION"]x[/caption]' ),
			'core audio'              => array( "[audio src='https://example.invalid/jfb.mp3']" ),
		);
	}

	/**
	 * @dataProvider statusProvider
	 */
	public function testStatusFromQueryStaysTextAfterNestedShortcodePass( string $status ): void {
		$html = $this->render_through_nested_pass( $this->render_status( $status ) );

		$this->assertSame( 0, $this->probe_calls );
		$this->assertStringNotContainsString( self::MARKER, $html );
		$this->assertStringNotContainsString( 'wp-caption', $html );
		$this->assertStringNotContainsString( 'wp-audio-shortcode', $html );
		$this->assertStringNotContainsString( '<audio', $html );

		// The text must come out exactly as it was sent: a pass that removes
		// a pair of brackets (`[[tag]]` -> `[tag]`) changes it without
		// running any shortcode.
		$this->assertSame(
			html_entity_decode( $this->get_status_body( $status ), ENT_QUOTES, 'UTF-8' ),
			$this->get_visible_text( $html )
		);
	}

	public function testVisibleTextIsKept(): void {
		$html = $this->render_through_nested_pass(
			$this->render_status( 'dsuccess|Saved [jfb_status_probe] ok' )
		);

		$this->assertSame( 'Saved [jfb_status_probe] ok', $this->get_visible_text( $html ) );
		$this->assertStringContainsString( 'jet-form-builder-message--success', $html );
	}

	/**
	 * Backward compatibility: plain text of a dynamic message.
	 */
	public function testPlainDynamicMessageIsUnchanged(): void {
		$html = $this->render_through_nested_pass(
			$this->render_status( 'dsuccess|Thank you, your order #42 is saved' )
		);

		$this->assertStringContainsString( 'Thank you, your order #42 is saved', $html );
		$this->assertStringContainsString( 'jet-form-builder-message--success', $html );
	}

	/**
	 * The query string reaches the builder the same way as on a real request.
	 */
	public function testStatusReadFromGetParameter(): void {
		$_GET['status'] = wp_slash( '[jfb_status_probe]' );

		$builder = new Status_Element_Cache_Builder( new Manager() );
		$html    = $this->render_through_nested_pass( $builder->get_rendered_messages() );

		$this->assertSame( 0, $this->probe_calls );
		$this->assertStringNotContainsString( self::MARKER, $html );
	}

	/**
	 * Backward compatibility: a shortcode written by the form author in a
	 * registered message still runs (once, in the form message pipeline).
	 */
	public function testShortcodeOfRegisteredMessageTemplateStillRuns(): void {
		$html = $this->render_status(
			'success',
			array( 'success' => 'Done [jfb_status_probe]' )
		);

		$this->assertSame( 1, $this->probe_calls );
		$this->assertStringContainsString( self::MARKER, $html );
	}

	/**
	 * A runtime value of a macro in a registered message must stay text too.
	 */
	public function testMacroValueInRegisteredMessageStaysText(): void {
		$content = ( new Message_Content_Processor() )->prepare_trusted(
			'Result: %field%',
			array( 'field' => '[jfb_status_probe]' )
		);

		$html = $this->render_through_nested_pass( '<div>' . $content . '</div>' );

		$this->assertSame( 0, $this->probe_calls );
		$this->assertStringNotContainsString( self::MARKER, $html );
		$this->assertStringContainsString(
			'Result: [jfb_status_probe]',
			html_entity_decode( $html, ENT_QUOTES, 'UTF-8' )
		);
	}

	/**
	 * The status without the `dsuccess|` / `derror|` prefix.
	 */
	private function get_status_body( string $status ): string {
		return (string) preg_replace( '/^(dsuccess|derror)\|/', '', $status );
	}

	/**
	 * Text of the message as a browser shows it.
	 */
	private function get_visible_text( string $html ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) );
	}

	private function render_status( string $status, array $types = array() ): string {
		$manager         = new Manager();
		$manager->_types = $types;
		$builder         = new Status_Element_Cache_Builder( $manager );

		return $builder->set_form_status( $status )->get_rendered_messages();
	}

	/**
	 * Models Elementor Element Cache: the rendered widget is returned by a
	 * shortcode callback, do_shortcode() runs over the content and the_content
	 * runs do_shortcode() once more.
	 */
	private function render_through_nested_pass( string $message_html ): string {
		add_shortcode(
			'jfb_status_wrapper',
			static function () use ( $message_html ) {
				return $message_html;
			}
		);

		$inner = do_shortcode( '[jfb_status_wrapper]' );

		return do_shortcode( $inner );
	}
}

class Status_Element_Cache_Builder extends Builder {

	/**
	 * @var Manager
	 */
	private $test_manager;

	public function __construct( Manager $manager ) {
		$this->test_manager = $manager;
	}

	public function get_manager( $data = array() ) {
		return $this->test_manager;
	}
}
