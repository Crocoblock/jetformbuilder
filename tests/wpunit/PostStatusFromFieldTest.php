<?php

namespace JFB_Tests\Wpunit;

use JFB_Modules\Actions_V2\Insert_Post\Insert_Post_Action;

/**
 * Insert/Update Post can take the post status from a form field. The
 * submitted value is visitor data: a select, radio or checkbox with options
 * the author typed in may only set one of those options, a hidden field may
 * only set the value the server computes for it, any field may only set a
 * registered, non-internal status, and a status that publishes the post
 * needs the right to publish posts unless the form author offered it.
 */
class PostStatusFromFieldTest extends \Codeception\TestCase\WPTestCase {

	protected function tearDown(): void {
		wp_set_current_user( 0 );

		parent::tearDown();
	}

	private function block( string $name, array $attrs ): string {
		return '<!-- wp:jet-forms/' . $name . ' ' . wp_json_encode( (object) $attrs ) . ' /-->';
	}

	private function select( array $values ): string {
		return $this->block(
			'select-field',
			array(
				'name'          => 'status',
				'field_options' => array_map(
					static function ( $value ) {
						return array( 'value' => $value, 'label' => ucfirst( $value ) );
					},
					$values
				),
			)
		);
	}

	/**
	 * Runs Insert Post as a guest and returns the status of the new post.
	 */
	private function submit( string $status_field, string $sent, string $setting = 'from-field' ): string {
		jet_fb_action_handler()->response_data = array();

		$blocks = $this->block( 'text-field', array( 'name' => 'title' ) ) . $status_field;

		jet_fb_context()->set_parsers( parse_blocks( $blocks ) );
		jet_fb_context()->set_request( array( 'title' => 'Status test', 'status' => $sent ) );
		jet_fb_context()->apply_request();

		$action      = new Insert_Post_Action();
		$action->_id = 9400;

		jet_fb_action_handler()->save_action( $action, array() );

		$action->settings = array(
			'post_type'   => 'post',
			'post_status' => $setting,
			'fields_map'  => array(
				'title'  => 'post_title',
				'status' => 'post_status',
			),
		);

		jet_fb_action_handler()->process_single_action( $action );

		return (string) get_post_status( jet_fb_action_handler()->get_inserted_post_id() );
	}

	public function testNotOfferedStatusIsIgnored(): void {
		$this->assertSame( 'draft', $this->submit( $this->select( array( 'draft', 'pending' ) ), 'publish' ) );
		$this->assertSame( 'draft', $this->submit( $this->select( array( 'draft', 'pending' ) ), 'private' ) );
	}

	public function testUnknownStatusIsIgnored(): void {
		$hidden = $this->block( 'hidden-field', array( 'name' => 'status' ) );

		$this->assertSame( 'draft', $this->submit( $hidden, 'no-such-status' ) );
		$this->assertSame( 'draft', $this->submit( $hidden, 'inherit' ) );
	}

	/**
	 * Backward compatibility: an offered option is used.
	 */
	public function testOfferedStatusIsUsed(): void {
		$this->assertSame( 'pending', $this->submit( $this->select( array( 'draft', 'pending' ) ), 'pending' ) );
		$this->assertSame( 'publish', $this->submit( $this->select( array( 'pending', 'publish' ) ), 'publish' ) );
	}

	private function hidden( string $value = '' ): string {
		return $this->block(
			'hidden-field',
			'' === $value
				? array( 'name' => 'status' )
				: array(
					'name'         => 'status',
					'field_value'  => 'manual_input',
					'hidden_value' => $value,
				)
		);
	}

	/**
	 * Backward compatibility: a rendered hidden field with the status the
	 * form author set keeps working, for a guest as well.
	 */
	public function testHiddenFieldWithAuthorValueIsUsed(): void {
		$this->assertSame( 'publish', $this->submit( $this->hidden( 'publish' ), 'publish' ) );
		$this->assertSame( 'pending', $this->submit( $this->hidden( 'pending' ), 'pending' ) );
		$this->assertSame( 'draft', $this->submit( $this->hidden( 'draft' ), 'draft' ) );
	}

	/**
	 * A guest changes the value of a hidden field in the browser.
	 */
	public function testHiddenFieldWithOtherValueIsIgnored(): void {
		$this->assertSame( 'draft', $this->submit( $this->hidden( 'draft' ), 'publish' ) );
		$this->assertSame( 'draft', $this->submit( $this->hidden( 'draft' ), 'future' ) );
		$this->assertSame( 'draft', $this->submit( $this->hidden( 'draft' ), 'pending' ) );
		$this->assertSame( 'draft', $this->submit( $this->hidden( 'draft' ), 'trash' ) );
	}

	/**
	 * A hidden field without a value from the server, and a text field,
	 * cannot publish for a guest. Other statuses keep working.
	 */
	public function testPublishFromOtherFieldNeedsCapability(): void {
		$text = $this->block( 'text-field', array( 'name' => 'status' ) );

		$this->assertSame( 'draft', $this->submit( $this->hidden(), 'publish' ) );
		$this->assertSame( 'draft', $this->submit( $this->hidden(), 'future' ) );
		$this->assertSame( 'draft', $this->submit( $text, 'publish' ) );
		$this->assertSame( 'pending', $this->submit( $text, 'pending' ) );
		$this->assertSame( 'trash', $this->submit( $this->hidden(), 'trash' ) );
	}

	/**
	 * Backward compatibility: a user who may publish posts keeps the old
	 * behaviour for fields that are not tied to the form author's value.
	 */
	public function testPublishFromOtherFieldIsUsedWithCapability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 'publish', $this->submit( $this->hidden(), 'publish' ) );
		$this->assertSame( 'publish', $this->submit( $this->block( 'text-field', array( 'name' => 'status' ) ), 'publish' ) );
		$this->assertSame( 'publish', $this->submit( $this->hidden( 'draft' ), 'publish' ) );
	}

	/**
	 * A subscriber cannot publish posts either.
	 */
	public function testSubscriberCannotPublishFromHiddenField(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( 'draft', $this->submit( $this->hidden( 'draft' ), 'publish' ) );
		$this->assertSame( 'draft', $this->submit( $this->hidden(), 'publish' ) );
	}

	/**
	 * A hidden field that reads the URL parameter is not a value of the
	 * form author: the request that submits the form can carry it.
	 */
	public function testHiddenFieldFromQueryVarIsNotTrusted(): void {
		$hidden = $this->block(
			'hidden-field',
			array(
				'name'          => 'status',
				'field_value'   => 'query_var',
				'query_var_key' => 'jfb_status',
			)
		);

		$_GET['jfb_status'] = 'publish';

		try {
			$this->assertSame( 'draft', $this->submit( $hidden, 'publish' ) );
		} finally {
			unset( $_GET['jfb_status'] );
		}
	}

	/**
	 * Backward compatibility: a status set in the action settings is not
	 * limited.
	 */
	public function testStatusFromSettingsIsUsed(): void {
		$this->assertSame( 'publish', $this->submit( $this->block( 'text-field', array( 'name' => 'other' ) ), '', 'publish' ) );
	}

	/**
	 * The jet-form-builder/insert-post/allow-field-status filter restores the
	 * old behaviour for a site that needs it.
	 */
	public function testFilterAllowsStatus(): void {
		add_filter( 'jet-form-builder/insert-post/allow-field-status', '__return_true' );

		try {
			$this->assertSame( 'publish', $this->submit( $this->select( array( 'draft' ) ), 'publish' ) );
		} finally {
			remove_filter( 'jet-form-builder/insert-post/allow-field-status', '__return_true' );
		}
	}
}
