<?php

namespace JFB_Tests\Wpunit;

use JFB_Compatibility\Jet_Popup\Jet_Popup;

/**
 * Frontend scripts start only on a <form> tag that has the data-form-id
 * attribute. These tests pin both sides of that contract: every form printed
 * by the plugin has the attribute, and the author of a post without the
 * unfiltered_html capability cannot add it to the <form> of another block.
 */
class FormMarkupIdentityTest extends \Codeception\TestCase\WPTestCase {

	/**
	 * @var int
	 */
	private $form_id;

	public function setUp(): void {
		parent::setUp();

		$this->login_as( 'administrator' );

		$this->form_id = wp_insert_post(
			array(
				'post_type'    => 'jet-form-builder',
				'post_status'  => 'publish',
				'post_title'   => 'Form',
				'post_content' => wp_slash( $this->block( 'jet-forms/text-field', array( 'name' => 'q' ) ) ),
			)
		);

		jet_fb_live()->set_form_id( false );
	}

	public function tearDown(): void {
		jet_fb_live()->set_form_id( false );
		wp_set_current_user( 0 );
		kses_init();

		parent::tearDown();
	}

	public function testBlockPrintsFormId() {
		$this->assert_plugin_form(
			do_blocks( $this->block( 'jet-forms/form-block', array( 'form_id' => $this->form_id ) ) )
		);
	}

	public function testShortcodePrintsFormId() {
		$this->assert_plugin_form(
			do_shortcode( sprintf( '[jet_fb_form form_id="%d"]', $this->form_id ) )
		);
	}

	public function testRenderFunctionPrintsFormId() {
		$this->assert_plugin_form(
			jet_fb_render_form( array( 'form_id' => $this->form_id ) )
		);
	}

	/**
	 * @dataProvider search_block_attributes
	 *
	 * @param array $attrs
	 */
	public function testContributorCannotAddFormIdToSearchForm( array $attrs ) {
		$this->login_as( 'contributor' );

		$post_id = wp_insert_post(
			array(
				'post_status'  => 'pending',
				'post_title'   => 'Post',
				'post_content' => wp_slash(
					$this->block(
						'core/search',
						array_merge(
							array(
								'label'      => 'Search',
								'buttonText' => 'Go',
								'className'  => 'jet-form-builder',
							),
							$attrs
						)
					)
				),
			)
		);

		$forms = $this->get_forms( do_blocks( get_post( $post_id )->post_content ) );

		$this->assertNotEmpty( $forms, 'The Search block must print its form.' );

		foreach ( $forms as $form ) {
			$this->assertFalse( $form->hasAttribute( 'data-form-id' ) );
		}
	}

	public function search_block_attributes(): array {
		$break_out = 'x" data-form-id="1';
		$form_tag  = '</form><form class="jet-form-builder" data-form-id="1">';

		return array(
			'plain'                => array( array() ),
			'attribute in label'   => array( array( 'label' => '<span data-form-id="1">*</span>' ) ),
			'form tag in label'    => array( array( 'label' => $form_tag ) ),
			'form tag in button'   => array( array( 'buttonText' => $form_tag ) ),
			'quote in class'       => array( array( 'className' => 'jet-form-builder ' . $break_out ) ),
			'quote in anchor'      => array( array( 'anchor' => $break_out ) ),
			'quote in placeholder' => array( array( 'placeholder' => $break_out ) ),
			'quote in style'       => array(
				array( 'style' => array( 'spacing' => array( 'margin' => array( 'top' => $break_out ) ) ) ),
			),
			'query'                => array(
				array(
					'query' => array(
						'_jet_engine_booking_form_id' => '1',
						'data-form-id'                => $break_out,
					),
				),
			),
			'unknown attribute'    => array( array( 'data-form-id' => '1' ) ),
		);
	}

	/**
	 * The script for forms in a JetPopup starts them on its own, so it has to
	 * prepare the form (check its origin, clean foreign elements) before that.
	 */
	public function testPopupScriptPreparesFormBeforeStart() {
		$popup  = ( new \ReflectionClass( Jet_Popup::class ) )->newInstanceWithoutConstructor();
		$method = new \ReflectionMethod( Jet_Popup::class, 'get_popup_reinit_script' );
		$method->setAccessible( true );

		$script  = $method->invoke( $popup );
		$prepare = strpos( $script, 'prepareForm( form )' );
		$start   = strpos( $script, 'observable.observe( form )' );

		$this->assertNotFalse( $prepare );
		$this->assertNotFalse( $start );
		$this->assertLessThan( $start, $prepare );
		$this->assertStringContainsString(
			'prepareForm',
			file_get_contents( jet_form_builder()->plugin_dir( 'assets/build/frontend/main.js' ) ),
			'The built script must export the function.'
		);
	}

	private function assert_plugin_form( string $html ) {
		$forms = $this->get_forms( $html );

		$this->assertCount( 1, $forms );
		$this->assertStringContainsString( 'jet-form-builder', $forms[0]->getAttribute( 'class' ) );
		$this->assertSame( (string) $this->form_id, $forms[0]->getAttribute( 'data-form-id' ) );
	}

	/**
	 * @param string $html
	 *
	 * @return \DOMElement[]
	 */
	private function get_forms( string $html ): array {
		$dom      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );

		$dom->loadHTML( '<?xml encoding="utf-8"?><body>' . $html . '</body>' );

		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return iterator_to_array( $dom->getElementsByTagName( 'form' ), false );
	}

	private function block( string $name, array $attrs ): string {
		return sprintf( '<!-- wp:%s %s /-->', $name, serialize_block_attributes( $attrs ) );
	}

	private function login_as( string $role ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		kses_init();
	}
}
