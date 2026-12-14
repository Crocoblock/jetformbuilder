<?php

namespace JFB_Tests\Wpunit;

use JFB_Modules\Actions_V2\Insert_Post\Insert_Post_Action;

/**
 * Insert/Update Post can take the post author from a form field. The
 * submitted value is visitor data: the post goes to another user only when
 * the form author set that user (a hidden field computed on the server, or
 * an option typed into a select, radio or checkbox) or the submitter may
 * edit posts of other users.
 */
class PostAuthorFromFieldTest extends \Codeception\TestCase\WPTestCase {

	private $admin_id;
	private $subscriber_id;

	protected function setUp(): void {
		parent::setUp();

		$this->admin_id      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
	}

	protected function tearDown(): void {
		wp_set_current_user( 0 );

		parent::tearDown();
	}

	private function block( string $name, array $attrs ): string {
		return '<!-- wp:jet-forms/' . $name . ' ' . wp_json_encode( (object) $attrs ) . ' /-->';
	}

	private function hidden( array $attrs = array() ): string {
		return $this->block( 'hidden-field', array_merge( array( 'name' => 'author' ), $attrs ) );
	}

	private function current_user_hidden(): string {
		return $this->hidden( array( 'field_value' => 'user_id' ) );
	}

	/**
	 * Runs Insert Post as the current user and returns the author of the new post.
	 */
	private function submit( string $author_field, string $sent ): int {
		jet_fb_action_handler()->response_data = array();

		$blocks = $this->block( 'text-field', array( 'name' => 'title' ) ) . $author_field;

		jet_fb_context()->set_parsers( parse_blocks( $blocks ) );
		jet_fb_context()->set_request( array( 'title' => 'Author test', 'author' => $sent ) );
		jet_fb_context()->apply_request();

		$action      = new Insert_Post_Action();
		$action->_id = 9500;

		jet_fb_action_handler()->save_action( $action, array() );

		$action->settings = array(
			'post_type'   => 'post',
			'post_status' => 'draft',
			'fields_map'  => array(
				'title'  => 'post_title',
				'author' => 'post_author',
			),
		);

		jet_fb_action_handler()->process_single_action( $action );

		return (int) get_post_field( 'post_author', jet_fb_action_handler()->get_inserted_post_id() );
	}

	/**
	 * A guest sends an administrator's ID in a hidden field that should
	 * hold the current user.
	 */
	public function testGuestCannotAttributePostToAnotherUser(): void {
		$this->assertSame( 0, $this->submit( $this->current_user_hidden(), (string) $this->admin_id ) );
		$this->assertSame( 0, $this->submit( $this->hidden(), (string) $this->admin_id ) );
		$this->assertSame( 0, $this->submit( $this->block( 'text-field', array( 'name' => 'author' ) ), (string) $this->admin_id ) );
	}

	/**
	 * Backward compatibility: an empty author, a zero and an ID typed
	 * together with spaces leave the post without an author.
	 */
	public function testEmptyAuthorKeepsDefault(): void {
		$this->assertSame( 0, $this->submit( $this->current_user_hidden(), '' ) );
		$this->assertSame( 0, $this->submit( $this->hidden(), '0' ) );
	}

	/**
	 * A text that is not a user ID is not an author.
	 */
	public function testNotNumericAuthorIsIgnored(): void {
		wp_set_current_user( $this->subscriber_id );

		$this->assertSame( $this->subscriber_id, $this->submit( $this->hidden(), 'admin' ) );
		$this->assertSame( $this->subscriber_id, $this->submit( $this->hidden(), '1 OR 1' ) );
	}

	/**
	 * Backward compatibility: a signed-in user's own ID from the "Current
	 * User ID" hidden field is used.
	 */
	public function testCurrentUserIsUsed(): void {
		wp_set_current_user( $this->subscriber_id );

		$this->assertSame( $this->subscriber_id, $this->submit( $this->current_user_hidden(), (string) $this->subscriber_id ) );
		$this->assertSame( $this->subscriber_id, $this->submit( $this->hidden(), (string) $this->subscriber_id ) );
	}

	/**
	 * A signed-in user without the right to edit others' posts changes the
	 * value of the hidden field.
	 */
	public function testSubscriberCannotAttributePostToAnotherUser(): void {
		wp_set_current_user( $this->subscriber_id );

		$this->assertSame( $this->subscriber_id, $this->submit( $this->current_user_hidden(), (string) $this->admin_id ) );
		$this->assertSame( $this->subscriber_id, $this->submit( $this->hidden(), (string) $this->admin_id ) );
	}

	/**
	 * Backward compatibility: the form author sets the user in a hidden
	 * field, for a guest as well.
	 */
	public function testHiddenFieldWithAuthorValueIsUsed(): void {
		$hidden = $this->hidden(
			array(
				'field_value'  => 'manual_input',
				'hidden_value' => (string) $this->admin_id,
			)
		);

		$this->assertSame( $this->admin_id, $this->submit( $hidden, (string) $this->admin_id ) );

		wp_set_current_user( $this->subscriber_id );

		$this->assertSame( $this->admin_id, $this->submit( $hidden, (string) $this->admin_id ) );
		// Another value than the one the form author set.
		$this->assertSame( $this->subscriber_id, $this->submit( $hidden, '1' ) );
	}

	/**
	 * Backward compatibility: users typed into a select as options can be
	 * picked, but no other.
	 */
	public function testOfferedAuthorOptionIsUsed(): void {
		$select = $this->block(
			'select-field',
			array(
				'name'          => 'author',
				'field_options' => array(
					array( 'value' => (string) $this->admin_id, 'label' => 'Admin' ),
					array( 'value' => (string) $this->subscriber_id, 'label' => 'Member' ),
				),
			)
		);

		$other = self::factory()->user->create( array( 'role' => 'editor' ) );

		$this->assertSame( $this->admin_id, $this->submit( $select, (string) $this->admin_id ) );
		$this->assertSame( 0, $this->submit( $select, (string) $other ) );
	}

	/**
	 * Backward compatibility: a user who may edit others' posts chooses any
	 * author, from any field.
	 */
	public function testEditorMayChooseAuthor(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( $this->admin_id, $this->submit( $this->block( 'text-field', array( 'name' => 'author' ) ), (string) $this->admin_id ) );
		$this->assertSame( $this->subscriber_id, $this->submit( $this->current_user_hidden(), (string) $this->subscriber_id ) );
	}

	/**
	 * The jet-form-builder/insert-post/allow-field-author filter restores
	 * the old behaviour for a site that needs it.
	 */
	public function testFilterAllowsAuthor(): void {
		add_filter( 'jet-form-builder/insert-post/allow-field-author', '__return_true' );

		try {
			$this->assertSame( $this->admin_id, $this->submit( $this->hidden(), (string) $this->admin_id ) );
		} finally {
			remove_filter( 'jet-form-builder/insert-post/allow-field-author', '__return_true' );
		}
	}
}
