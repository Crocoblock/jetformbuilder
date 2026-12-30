<?php

namespace JFB_Tests\Wpunit;

use JFB_Modules\Security\Wp_Nonce\Module as Wp_Nonce_Module;

/**
 * The form prints the address of the request in the hidden field
 * _wp_http_referer. The visitor chooses that address, so it must not be
 * expanded as a shortcode by do_shortcode() that WordPress runs over the page
 * after the form is rendered. The value sent by the browser must stay the same.
 */
class RefererFieldShortcodeTest extends \Codeception\TestCase\WPTestCase {

	const TAG = 'jfb_referer_probe';

	/**
	 * @var array Attributes of every run of the shortcode.
	 */
	private $runs = array();

	/**
	 * @var string|null
	 */
	private $request_uri;

	/**
	 * @var string|null
	 */
	private $query_string;

	protected function setUp(): void {
		parent::setUp();

		$this->runs         = array();
		$this->request_uri  = $_SERVER['REQUEST_URI'] ?? null;
		$this->query_string = $_SERVER['QUERY_STRING'] ?? null;

		add_shortcode(
			self::TAG,
			function ( $atts ) {
				$this->runs[] = $atts;

				return '';
			}
		);
	}

	protected function tearDown(): void {
		remove_shortcode( self::TAG );
		unset( $_REQUEST['_wp_http_referer'] );

		foreach ( array(
			'REQUEST_URI'  => $this->request_uri,
			'QUERY_STRING' => $this->query_string,
		) as $key => $value ) {
			if ( null === $value ) {
				unset( $_SERVER[ $key ] );
			} else {
				$_SERVER[ $key ] = $value;
			}
		}

		parent::tearDown();
	}

	private function open_url( string $uri ): void {
		$_SERVER['REQUEST_URI']  = $uri;
		$_SERVER['QUERY_STRING'] = (string) wp_parse_url( 'http://localhost' . $uri, PHP_URL_QUERY );
	}

	private function create_form(): int {
		return (int) wp_insert_post(
			array(
				'post_type'    => 'jet-form-builder',
				'post_status'  => 'publish',
				'post_title'   => 'Referer field',
				'post_content' => wp_slash( '<!-- wp:jet-forms/text-field {"name":"x","label":"X"} /-->' ),
			)
		);
	}

	private function render_page( string $path ): string {
		$form_id = $this->create_form();

		if ( 'shortcode' === $path ) {
			$content = '[jet_fb_form form_id="' . $form_id . '" submit_type="ajax"]';
		} else {
			$content = '<!-- wp:jet-forms/form-block ' . wp_json_encode( array( 'form_id' => $form_id ) ) . ' /-->';
		}

		$html = apply_filters( 'the_content', $content );

		// Themes and page builders can run the shortcodes once more.
		return do_shortcode( $html );
	}

	/**
	 * Value the browser sends for the field.
	 */
	private function submitted_referer( string $html ): string {
		$document = new \DOMDocument();
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		@$document->loadHTML( '<?xml encoding="UTF-8">' . $html );

		$fields = ( new \DOMXPath( $document ) )->query( '//input[@name="_wp_http_referer"]' );
		$this->assertSame( 1, $fields->length );

		return $fields->item( 0 )->getAttribute( 'value' );
	}

	public function shortcodeAddressProvider(): array {
		$tag       = self::TAG;
		$addresses = array(
			'encoded brackets in names' => "/contact/?x%5B%5B{$tag}%2F%5D=1&y%5D%2F%2F=1",
			'raw brackets in names'     => "/contact/?x[[{$tag}/]=1&y]//=1",
			'slashes before the tag'    => "/contact/?a//=1&x%5B%5B{$tag}%2F%5D=1&y%5D=1",
			'full address in a name'    => "/contact/?x%5B%5B{$tag}%2F%5D=1&y%5Dhttp%3A%2F%2Fe=1",
			'attributes'                => "/contact/?x%5B%5B{$tag}%2F%C2%A0to%3Da@example.test%C2%A0%5D=1&y%5D%2F%2F=1",
		);
		$cases     = array();

		foreach ( $addresses as $name => $uri ) {
			$cases[ $name . ', block' ]     = array( 'block', $uri );
			$cases[ $name . ', shortcode' ] = array( 'shortcode', $uri );
		}

		return $cases;
	}

	/**
	 * @dataProvider shortcodeAddressProvider
	 */
	public function testShortcodeInRequestAddressIsNotRun( string $path, string $uri ): void {
		$this->open_url( $uri );

		$expected = $this->submitted_referer( wp_referer_field( false ) );
		$html     = $this->render_page( $path );

		$this->assertSame( array(), $this->runs );
		$this->assertStringContainsString( '[' . self::TAG, $expected );
		$this->assertSame( $expected, $this->submitted_referer( $html ) );
	}

	public function testBracketsOfRefererFieldArePrintedAsEntities(): void {
		$this->open_url( '/contact/?x%5B%5B' . self::TAG . '%2F%5D=1&y%5D%2F%2F=1' );

		$field = ( new Wp_Nonce_Module() )->get_nonce_field();

		$this->assertStringContainsString( '_wp_http_referer', $field );
		$this->assertStringNotContainsString( '[', $field );
		$this->assertStringNotContainsString( ']', $field );
	}

	public function ordinaryAddressProvider(): array {
		return array(
			'no query'             => array( '/contact/' ),
			'several parameters'   => array( '/contact/?a=1&b=two%20words' ),
			'array parameter'      => array( '/contact/?a[]=1&a[]=2&f%5Bcolor%5D=red' ),
			'cyrillic'             => array( '/contact/?city=%D0%9A%D0%B8%D1%97%D0%B2&n=%D1%82%D0%B5%D1%81%D1%82' ),
			'address in parameter' => array( '/contact/?back=https%3A%2F%2Fexample.test%2F%3Fa%3D1%26b%3D2' ),
			'double slash'         => array( '/contact//?a=1' ),
			'quotes'               => array( '/contact/?q=%22a%22%27b%27' ),
		);
	}

	/**
	 * @dataProvider ordinaryAddressProvider
	 */
	public function testOrdinaryAddressIsPrintedAsBefore( string $uri ): void {
		$this->open_url( $uri );

		$field = ( new Wp_Nonce_Module() )->get_nonce_field();

		$this->assertStringEndsWith( wp_referer_field( false ), $field );
	}

	public function testArrayParametersWithDoubleSlashAreReadBack(): void {
		$this->open_url( '/contact/?a%5Bx%5D=1&b%5B%5D=2&u//=3' );

		$referer                      = $this->submitted_referer( $this->render_page( 'block' ) );
		$_REQUEST['_wp_http_referer'] = wp_slash( $referer );

		$this->assertSame( $referer, wp_get_raw_referer() );

		wp_parse_str( (string) wp_parse_url( 'http://localhost' . $referer, PHP_URL_QUERY ), $query );

		$this->assertSame( array( 'x' => '1' ), $query['a'] );
		$this->assertSame( array( '2' ), $query['b'] );
		$this->assertSame( '3', $query['u//'] );
	}

	public function testShortcodeOfPageAuthorStillRuns(): void {
		$this->open_url( '/contact/?x%5B%5B' . self::TAG . '%2F%5D=1&y%5D%2F%2F=1' );

		$form_id = $this->create_form();

		apply_filters(
			'the_content',
			'[' . self::TAG . ' by="author"]<!-- wp:jet-forms/form-block ' . wp_json_encode( array( 'form_id' => $form_id ) ) . ' /-->'
		);

		$this->assertSame( array( array( 'by' => 'author' ) ), $this->runs );
	}
}
