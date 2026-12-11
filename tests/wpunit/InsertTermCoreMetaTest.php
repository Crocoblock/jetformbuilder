<?php

namespace JFB_Tests\Wpunit;

use Jet_Form_Builder\Exceptions\Action_Exception;
use JFB_Modules\Actions_V2\Insert_Term\Insert_Term_Action;

/**
 * Insert/Update Term writes the mapped term meta as submitted and only for visitors who may
 * edit terms. These tests need no JetEngine.
 */
class InsertTermCoreMetaTest extends \Codeception\TestCase\WPTestCase {

	private $taxonomy = 'category';
	private $original_parsers;
	private $original_user_id;

	protected function setUp(): void {
		parent::setUp();

		$this->original_parsers = jet_fb_context()->parsers;
		$this->original_user_id = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	protected function tearDown(): void {
		jet_fb_context()->parsers = $this->original_parsers;
		wp_set_current_user( $this->original_user_id );
		parent::tearDown();
	}

	private function submit( array $request, array $settings ): void {
		jet_fb_action_handler()->response_data = array();
		jet_fb_context()->parsers = array();
		jet_fb_context()->set_parsers( parse_blocks(
			'<!-- wp:jet-forms/hidden-field {"name":"term_id"} /-->'
			. '<!-- wp:jet-forms/text-field {"name":"name"} /-->'
			. '<!-- wp:jet-forms/text-field {"name":"note"} /-->'
			. '<!-- wp:jet-forms/repeater-field {"name":"rows"} -->'
			. '<!-- wp:jet-forms/text-field {"name":"city"} /-->'
			. '<!-- wp:jet-forms/text-field {"name":"code"} /-->'
			. '<!-- /wp:jet-forms/repeater-field -->'
		) );
		jet_fb_context()->set_request( $request );
		jet_fb_context()->apply_request();

		$action           = new Insert_Term_Action();
		$action->_id      = 9601;
		$action->settings = array_merge( array( 'taxonomy' => $this->taxonomy ), $settings );
		jet_fb_action_handler()->save_action( $action, array() );
		jet_fb_action_handler()->process_single_action( $action );
	}

	public function testOrdinaryTermMetaIsStoredAsSubmitted(): void {
		$note = 'Q&A "quoted" \'text\' Київ';
		$name = 'jfb-term-' . wp_generate_password( 8, false );

		$this->submit(
			array( 'name' => $name, 'note' => $note ),
			array( 'fields_map' => array( 'name' => 'name', 'note' => 'ordinary_note' ) )
		);

		$term = get_term_by( 'name', $name, $this->taxonomy );
		$this->assertNotFalse( $term );
		$this->assertSame( $note, get_term_meta( $term->term_id, 'ordinary_note', true ) );
	}

	public function testRepeaterValueIsStoredAsSubmitted(): void {
		$name = 'jfb-term-' . wp_generate_password( 8, false );

		$this->submit(
			array( 'name' => $name, 'rows' => array( array( 'city' => 'Kyiv', 'code' => '01' ) ) ),
			array( 'fields_map' => array( 'name' => 'name', 'rows' => 'contact_rows' ) )
		);

		$term = get_term_by( 'name', $name, $this->taxonomy );
		$this->assertNotFalse( $term );
		$this->assertSame(
			array( 'item-0' => array( 'city' => 'Kyiv', 'code' => '01' ) ),
			get_term_meta( $term->term_id, 'contact_rows', true )
		);
	}

	public function testVisitorWithoutTermCapabilityCreatesNeitherTermNorMeta(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$name = 'jfb-term-' . wp_generate_password( 8, false );

		$denial = null;
		try {
			$this->submit(
				array( 'name' => $name, 'rows' => array( array( 'city' => 'Kyiv', 'code' => '01' ) ) ),
				array( 'fields_map' => array( 'name' => 'name', 'rows' => 'contact_rows' ) )
			);
		} catch ( Action_Exception $exception ) {
			$denial = $exception;
		}

		$this->assertInstanceOf( Action_Exception::class, $denial, 'The action must refuse a visitor who may not manage the taxonomy.' );
		$this->assertSame( 'failed', $denial->getMessage() );
		$this->assertFalse( get_term_by( 'name', $name, $this->taxonomy ) );
	}
}
