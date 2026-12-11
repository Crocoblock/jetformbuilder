<?php

namespace JFB_Tests\Wpunit;

use Jet_Form_Builder\Classes\Tools;
use Jet_Form_Builder\Exceptions\Action_Exception;
use JFB_Modules\Actions_V2\Register_User\Register_User_Action;
use JFB_Modules\Actions_V2\Update_User\Update_User_Action;
use JFB_Modules\Actions_V2\Update_User\Properties\User_Meta_Property;

/**
 * Update User and Register User never write to the protected meta keys of a user, however the
 * letters of the key are cased or accented, and still write every other key. These tests need
 * no JetEngine.
 */
class RestrictedUserMetaKeysTest extends \Codeception\TestCase\WPTestCase {

	private $user_id;
	private $original_parsers;
	private $original_user_id;
	private $restricted_property;
	private $original_restricted;

	protected function setUp(): void {
		parent::setUp();

		$this->original_parsers    = jet_fb_context()->parsers;
		$this->original_user_id    = get_current_user_id();
		$this->restricted_property = new \ReflectionProperty( User_Meta_Property::class, 'restricted_meta' );
		$this->restricted_property->setAccessible( true );
		$this->original_restricted = $this->restricted_property->getValue();
		$this->restricted_property->setValue( null, null );
		$this->user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
	}

	protected function tearDown(): void {
		$this->restricted_property->setValue( null, $this->original_restricted );
		jet_fb_context()->parsers = $this->original_parsers;
		wp_set_current_user( $this->original_user_id );
		parent::tearDown();
	}

	private function submit( $action, array $request, array $settings ): void {
		jet_fb_action_handler()->response_data = array();
		jet_fb_context()->parsers = array();
		jet_fb_context()->set_parsers( parse_blocks(
			'<!-- wp:jet-forms/hidden-field {"name":"uid"} /-->'
			. '<!-- wp:jet-forms/text-field {"name":"note"} /-->'
			. '<!-- wp:jet-forms/text-field {"name":"login"} /-->'
			. '<!-- wp:jet-forms/text-field {"name":"email"} /-->'
			. '<!-- wp:jet-forms/text-field {"name":"pass"} /-->'
			. '<!-- wp:jet-forms/repeater-field {"name":"rows"} -->'
			. '<!-- wp:jet-forms/text-field {"name":"city"} /-->'
			. '<!-- wp:jet-forms/text-field {"name":"code"} /-->'
			. '<!-- /wp:jet-forms/repeater-field -->'
		) );
		jet_fb_context()->set_request( $request );
		jet_fb_context()->apply_request();

		$action->_id      = 9501;
		$action->settings = $settings;
		jet_fb_action_handler()->save_action( $action, array() );
		jet_fb_action_handler()->process_single_action( $action );
	}

	private function update_user( array $rows, string $top_key = 'contact_rows' ): void {
		wp_set_current_user( $this->user_id );
		$this->submit(
			new Update_User_Action(),
			array( 'uid' => (string) $this->user_id, 'rows' => $rows ),
			array( 'fields_map' => array( 'uid' => 'ID', 'rows' => $top_key ) )
		);
	}

	private function register_user( array $rows, string $top_key = 'contact_rows', array $child_map = array(), array $extra_request = array() ): int {
		wp_set_current_user( 0 );
		$login = 'jfb_restricted_' . wp_generate_password( 8, false );
		$this->submit(
			new Register_User_Action(),
			array_merge(
				array(
					'login' => $login,
					'email' => $login . '@example.test',
					'pass'  => 'a-valid-password',
					'rows'  => $rows,
				),
				$extra_request
			),
			array(
				'fields_map'      => array( 'login' => 'login', 'email' => 'email', 'password' => 'pass' ),
				'meta_fields_map' => array_merge( array( 'rows' => $top_key ), $child_map ),
			)
		);
		$user_id = username_exists( $login );
		$this->assertNotFalse( $user_id );
		return (int) $user_id;
	}

	public function testCaseVariantTopLevelRoleKeyIsRejectedForEitherAction(): void {
		global $wpdb;
		$role_key = $wpdb->get_blog_prefix() . 'capabilities';
		$variant  = strtoupper( $role_key );
		$before   = get_user_meta( $this->user_id, $role_key, true );

		$this->update_user( array( array( 'city' => 'administrator' ) ), $variant );
		$this->assertSame( $before, get_user_meta( $this->user_id, $role_key, true ) );
		$this->assertSame( array( 'subscriber' ), get_userdata( $this->user_id )->roles );

		$registered = $this->register_user( array( array( 'city' => 'administrator' ) ), $variant );
		$this->assertSame( array( 'subscriber' ), get_userdata( $registered )->roles );

		$slashed = str_replace( '_', '\\_', $role_key );
		$this->update_user( array( array( 'city' => 'administrator' ) ), $slashed );
		$this->assertSame( $before, get_user_meta( $this->user_id, $role_key, true ) );

		$slashed_registered = $this->register_user( array( array( 'city' => 'administrator' ) ), $slashed );
		$this->assertSame( array( 'subscriber' ), get_userdata( $slashed_registered )->roles );

		$spaced_registered = $this->register_user( array( array( 'city' => 'administrator' ) ), $role_key . ' ' );
		$this->assertSame( array( 'subscriber' ), get_userdata( $spaced_registered )->roles );
	}

	/**
	 * An accent that core removes from a key (remove_accents()) does not make it another key,
	 * in any locale.
	 */
	public function testAccentedVariantOfRestrictedKeyIsRejectedForEitherAction(): void {
		global $wpdb;

		$role_key = $wpdb->get_blog_prefix() . 'capabilities';
		$variant  = $wpdb->get_blog_prefix() . 'c' . "\xC3\xA1" . 'pabilities';

		foreach ( array( 'en_US', 'de_DE' ) as $locale_name ) {
			$locale = static function () use ( $locale_name ) {
				return $locale_name;
			};
			add_filter( 'locale', $locale );

			try {
				$before = get_user_meta( $this->user_id, $role_key, true );
				$this->update_user( array( array( 'city' => 'administrator' ) ), $variant );
				$this->assertSame( $before, get_user_meta( $this->user_id, $role_key, true ), "Locale {$locale_name}." );
				$this->assertSame( array( 'subscriber' ), get_userdata( $this->user_id )->roles );

				$registered = $this->register_user( array( array( 'city' => 'administrator' ) ), $variant );
				$this->assertSame( array( 'subscriber' ), get_userdata( $registered )->roles, "Locale {$locale_name}." );
			} finally {
				remove_filter( 'locale', $locale );
			}
		}
	}

	public function testNonAsciiKeyThatIsNotRestrictedIsStillWritten(): void {
		wp_set_current_user( $this->user_id );
		$key = "stra\xC3\x9Fe_note_\xD0\xBA\xD0\xBB\xD1\x8E\xD1\x87";
		$this->submit(
			new Update_User_Action(),
			array( 'uid' => (string) $this->user_id, 'note' => 'Hello' ),
			array( 'fields_map' => array( 'uid' => 'ID', 'note' => $key ) )
		);

		$this->assertSame( 'Hello', get_user_meta( $this->user_id, $key, true ) );
	}

	public function testMixedCaseOrdinaryKeyIsStillWritten(): void {
		wp_set_current_user( $this->user_id );
		$this->submit(
			new Update_User_Action(),
			array( 'uid' => (string) $this->user_id, 'note' => 'Hello' ),
			array( 'fields_map' => array( 'uid' => 'ID', 'note' => 'My_Mixed_Case_Note' ) )
		);

		$this->assertSame( 'Hello', get_user_meta( $this->user_id, 'My_Mixed_Case_Note', true ) );
	}

	public function testSubmissionForAnotherUserWritesNothing(): void {
		$other_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		wp_set_current_user( $this->user_id );
		$denial = null;
		try {
			$this->submit(
				new Update_User_Action(),
				array( 'uid' => (string) $other_id, 'rows' => array( array( 'city' => 'Kyiv', 'code' => '01' ) ) ),
				array( 'fields_map' => array( 'uid' => 'ID', 'rows' => 'contact_rows' ) )
			);
		} catch ( Action_Exception $exception ) {
			$denial = $exception;
		}

		$this->assertInstanceOf( Action_Exception::class, $denial, 'The action must refuse to edit another user.' );
		$this->assertSame( 'internal_error', $denial->getMessage() );
		$this->assertSame( '', get_user_meta( $other_id, 'contact_rows', true ) );
		$this->assertSame( array(), get_user_meta( $other_id, 'contact_rows_city', false ) );
	}

	public function testRepeaterValueIsStoredAsSubmitted(): void {
		$this->update_user( array( array( 'city' => 'Kyiv', 'code' => '01' ) ) );

		$this->assertSame(
			array( 'item-0' => array( 'city' => 'Kyiv', 'code' => '01' ) ),
			get_user_meta( $this->user_id, 'contact_rows', true )
		);
	}

	public function testRepeaterItemKeysCanStillBeRenamedThroughTheMap(): void {
		$user_id = $this->register_user(
			array( array( 'city' => 'Kyiv', 'code' => '01' ) ),
			'contact_rows',
			array( 'city' => 'town' )
		);

		$this->assertSame(
			array( 'item-0' => array( 'town' => 'Kyiv', 'code' => '01' ) ),
			get_user_meta( $user_id, 'contact_rows', true )
		);
	}

	/**
	 * A number saved as the mapping of a repeater item (an imported form) has always become the
	 * string key of that item.
	 */
	public function testNumericRepeaterItemMappingStillRenamesTheItem(): void {
		$user_id = $this->register_user(
			array( array( 'city' => 'Kyiv', 'code' => '01' ) ),
			'contact_rows',
			array( 'city' => 1.5, 'code' => 7 )
		);

		$this->assertSame(
			array( 'item-0' => array( '1.5' => 'Kyiv', '7' => '01' ) ),
			get_user_meta( $user_id, 'contact_rows', true )
		);
	}

	public function testKeysAreComparedWithoutAskingTheDatabase(): void {
		global $wpdb;

		$restricted = array( 'session_tokens', 'use_ssl' );
		$queries    = $wpdb->num_queries;

		$this->assertTrue( Tools::meta_key_matches_any( 'SESSION_TOKENS', $restricted ) );
		$this->assertTrue( Tools::meta_key_matches_any( 'use_ssl ', $restricted ) );
		$this->assertTrue( Tools::meta_key_matches_any( "us\xC3\xA9_ssl", $restricted ) );
		$this->assertTrue( Tools::meta_key_matches_any( 'use\\_ssl', $restricted ) );
		$this->assertFalse( Tools::meta_key_matches_any( 'ordinary_key', $restricted ) );
		$this->assertFalse( Tools::meta_key_matches_any( "stra\xC3\x9Fe_note", $restricted ) );
		$this->assertFalse( Tools::meta_key_matches_any( "\xD0\xBA\xD0\xBB\xD1\x8E\xD1\x87", $restricted ) );
		$this->assertFalse( Tools::meta_key_matches_any( "\xD0\xBA\xD0\xBB\xD1\x8E\xD1\x87", array( 42, null ) ) );

		$this->assertSame( $queries, $wpdb->num_queries );
	}

	/**
	 * A key that a site adds to the restricted list with an accent is compared the same way as
	 * the submitted key: both lose accents, case and trailing spaces.
	 */
	public function testRestrictedKeyAddedWithAnAccentStillProtectsTheKey(): void {
		$custom = static function ( $keys ) {
			$keys[] = "pr\xC3\xADvate_note";

			return $keys;
		};
		add_filter( 'jet-form-builder/user-modifier/restricted-meta-keys', $custom );
		$this->restricted_property->setValue( null, null );

		try {
			$list = User_Meta_Property::get_restricted_keys();

			foreach ( array( "pr\xC3\xADvate_note", 'private_note', "PR\xC3\x8DVATE_NOTE " ) as $spelling ) {
				$this->assertTrue( Tools::meta_key_matches_any( $spelling, $list ), $spelling );
				$this->assertTrue( User_Meta_Property::is_restricted_key( $spelling ), $spelling );
			}

			$this->assertFalse( User_Meta_Property::is_restricted_key( 'public_note' ) );

			wp_set_current_user( $this->user_id );
			foreach ( array( "pr\xC3\xADvate_note", 'private_note' ) as $spelling ) {
				$this->submit(
					new Update_User_Action(),
					array( 'uid' => (string) $this->user_id, 'note' => 'Hello' ),
					array( 'fields_map' => array( 'uid' => 'ID', 'note' => $spelling ) )
				);
				$this->assertSame( '', get_user_meta( $this->user_id, $spelling, true ), $spelling );
			}

			$this->submit(
				new Update_User_Action(),
				array( 'uid' => (string) $this->user_id, 'note' => 'Hello' ),
				array( 'fields_map' => array( 'uid' => 'ID', 'note' => 'public_note' ) )
			);
			$this->assertSame( 'Hello', get_user_meta( $this->user_id, 'public_note', true ) );

			$registered = $this->register_user(
				array( array( 'city' => 'Kyiv', 'code' => '01' ) ),
				"pr\xC3\xADvate_note"
			);
			$this->assertSame( '', get_user_meta( $registered, 'private_note', true ) );
			$this->assertSame( '', get_user_meta( $registered, "pr\xC3\xADvate_note", true ) );
		} finally {
			remove_filter( 'jet-form-builder/user-modifier/restricted-meta-keys', $custom );
			$this->restricted_property->setValue( null, null );
		}
	}

	public function testNonScalarKeyIsNeverRestricted(): void {
		$this->assertFalse( User_Meta_Property::is_restricted_key( null ) );
		$this->assertFalse( User_Meta_Property::is_restricted_key( array( 'use_ssl' ) ) );
		$this->assertTrue( User_Meta_Property::is_restricted_key( 'USE_SSL' ) );
	}
}
