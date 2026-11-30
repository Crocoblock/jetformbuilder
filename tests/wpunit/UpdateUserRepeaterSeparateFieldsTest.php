<?php

namespace JFB_Tests\Wpunit;

use JFB_Modules\Actions_V2\Register_User\Register_User_Action;
use JFB_Modules\Actions_V2\Update_User\Update_User_Action;
use JFB_Modules\Actions_V2\Update_User\Properties\User_Meta_Property;

/**
 * A form submission keeps JetEngine's separate user repeater fields in sync.
 */
class UpdateUserRepeaterSeparateFieldsTest extends \Codeception\TestCase\WPTestCase {

	private $original_boxes;
	private $data;
	private $user_id;
	private $original_parsers;
	private $original_user_id;
	private $restricted_property;
	private $original_restricted;
	private $restriction_filter;

	protected function setUp(): void {
		parent::setUp();

		$this->assertTrue( function_exists( 'jet_engine' ) );
		$this->data           = jet_engine()->meta_boxes->data;
		$this->original_boxes = $this->data->get_raw();
		$this->original_parsers = jet_fb_context()->parsers;
		$this->original_user_id = get_current_user_id();
		$this->restricted_property = new \ReflectionProperty( User_Meta_Property::class, 'restricted_meta' );
		$this->restricted_property->setAccessible( true );
		$this->original_restricted = $this->restricted_property->getValue();
		$this->restricted_property->setValue( null, null );
		$this->user_id        = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->set_schema( true );

		// JetEngine loads the user-meta class while registering a user metabox.
		if ( ! class_exists( '\\Jet_Engine_CPT_User_Meta' ) ) {
			jet_engine()->meta_boxes->register_instances();
		}

		$this->assertTrue( class_exists( '\\Jet_Engine_CPT_User_Meta' ) );
	}

	protected function tearDown(): void {
		if ( $this->restriction_filter ) {
			remove_filter( 'jet-form-builder/user-modifier/restricted-meta-keys', $this->restriction_filter );
		}
		$this->restricted_property->setValue( null, $this->original_restricted );
		$this->data->raw = $this->original_boxes;
		jet_fb_context()->parsers = $this->original_parsers;
		wp_set_current_user( $this->original_user_id );
		parent::tearDown();
	}

	private function set_schema( bool $save_separate, string $top_key = 'contact_rows', array $children = array( 'city', 'code' ), array $nested_child = array() ): void {
		$fields = array();
		foreach ( $children as $child ) {
			$fields[] = array( 'name' => $child, 'type' => 'text' );
		}
		if ( ! empty( $nested_child ) ) {
			$fields[] = $nested_child;
		}
		$this->data->raw = array(
			'jfb-user-repeater-test' => array(
				'id'          => 'jfb-user-repeater-test',
				'args'        => array(
					'name'        => 'JFB repeater test',
					'object_type' => 'user',
				),
				'meta_fields' => array(
					array(
						'name'                   => $top_key,
						'type'                   => 'repeater',
						'repeater_save_separate' => $save_separate,
						'repeater-fields'        => $fields,
					),
				),
			),
		);
	}

	private function submit( $action, array $request, array $settings, string $nested_repeater_block = '' ): void {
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
			. $nested_repeater_block
			. '<!-- /wp:jet-forms/repeater-field -->'
		) );
		jet_fb_context()->set_request( $request );
		jet_fb_context()->apply_request();

		$action->_id       = 9301;
		$action->settings  = $settings;
		jet_fb_action_handler()->save_action( $action, array() );
		jet_fb_action_handler()->process_single_action( $action );
	}

	private function update_user( array $rows, string $top_key = 'contact_rows', array $child_map = array(), string $nested_repeater_block = '' ): void {
		wp_set_current_user( $this->user_id );
		$fields_map = array_merge( array( 'uid' => 'ID', 'rows' => $top_key ), $child_map );
		$this->submit(
			new Update_User_Action(),
			array( 'uid' => (string) $this->user_id, 'rows' => $rows ),
			array( 'fields_map' => $fields_map ),
			$nested_repeater_block
		);
	}

	private function register_user( array $rows, string $top_key = 'contact_rows', array $child_map = array() ): int {
		wp_set_current_user( 0 );
		$login = 'jfb_repeater_' . wp_generate_password( 8, false );
		$this->submit(
			new Register_User_Action(),
			array(
				'login' => $login,
				'email' => $login . '@example.test',
				'pass'  => 'a-valid-password',
				'rows'  => $rows,
			),
			array(
				'fields_map'     => array( 'login' => 'login', 'email' => 'email', 'password' => 'pass' ),
				'meta_fields_map' => array_merge( array( 'rows' => $top_key ), $child_map ),
			)
		);
		$user_id = username_exists( $login );
		$this->assertNotFalse( $user_id );
		return (int) $user_id;
	}

	public function testUpdateReplacesAndClearsSeparateValues(): void {
		$this->update_user( array(
			array( 'city' => 'Kyiv', 'code' => '01' ),
			array( 'city' => 'Lviv', 'code' => '02' ),
		) );

		$this->assertSame(
			array(
				'item-0' => array( 'city' => 'Kyiv', 'code' => '01' ),
				'item-1' => array( 'city' => 'Lviv', 'code' => '02' ),
			),
			get_user_meta( $this->user_id, 'contact_rows', true )
		);
		$this->assertSame( array( 'Kyiv', 'Lviv' ), get_user_meta( $this->user_id, 'contact_rows_city', false ) );
		$this->assertSame( array( '01', '02' ), get_user_meta( $this->user_id, 'contact_rows_code', false ) );
		delete_user_meta( $this->user_id, 'contact_rows_city' );
		$this->update_user( array(
			array( 'city' => 'Kyiv', 'code' => '01' ),
			array( 'city' => 'Lviv', 'code' => '02' ),
		) );
		$this->assertSame( array( 'Kyiv', 'Lviv' ), get_user_meta( $this->user_id, 'contact_rows_city', false ) );
		global $wpdb;
		$ids_before = $wpdb->get_col( $wpdb->prepare(
			"SELECT umeta_id FROM $wpdb->usermeta WHERE user_id = %d AND meta_key IN (%s, %s) ORDER BY umeta_id",
			$this->user_id,
			'contact_rows_city',
			'contact_rows_code'
		) );
		$this->update_user( array(
			array( 'city' => 'Kyiv', 'code' => '01' ),
			array( 'city' => 'Lviv', 'code' => '02' ),
		) );
		$this->assertSame( $ids_before, $wpdb->get_col( $wpdb->prepare(
			"SELECT umeta_id FROM $wpdb->usermeta WHERE user_id = %d AND meta_key IN (%s, %s) ORDER BY umeta_id",
			$this->user_id,
			'contact_rows_city',
			'contact_rows_code'
		) ) );

		$this->update_user( array( array( 'city' => 'Odesa', 'code' => '03' ) ) );
		$this->assertSame( array( 'Odesa' ), get_user_meta( $this->user_id, 'contact_rows_city', false ) );
		$this->assertSame( array( '03' ), get_user_meta( $this->user_id, 'contact_rows_code', false ) );

		$this->update_user( array() );
		$this->assertSame( '', get_user_meta( $this->user_id, 'contact_rows', true ) );
		$this->assertSame( array(), get_user_meta( $this->user_id, 'contact_rows_city', false ) );
		$this->assertSame( array(), get_user_meta( $this->user_id, 'contact_rows_code', false ) );
	}

	public function testRegisterUserCreatesSeparateValues(): void {
		$user_id = $this->register_user( array(
			array( 'city' => 'Kyiv', 'code' => '01' ),
			array( 'city' => 'Lviv', 'code' => '02' ),
		) );
		$this->assertSame( array( 'Kyiv', 'Lviv' ), get_user_meta( $user_id, 'contact_rows_city', false ) );
		$this->assertSame( array( '01', '02' ), get_user_meta( $user_id, 'contact_rows_code', false ) );
		$this->assertSame( array(
			'item-0' => array( 'city' => 'Kyiv', 'code' => '01' ),
			'item-1' => array( 'city' => 'Lviv', 'code' => '02' ),
		), get_user_meta( $user_id, 'contact_rows', true ) );
		$this->assertSame( array( 'subscriber' ), get_userdata( $user_id )->roles );
		$single_user_id = $this->register_user( array( array( 'city' => 'Odesa', 'code' => '03' ) ) );
		$this->assertSame( array( 'Odesa' ), get_user_meta( $single_user_id, 'contact_rows_city', false ) );
		$this->assertSame( array( '03' ), get_user_meta( $single_user_id, 'contact_rows_code', false ) );

		$empty_user_id = $this->register_user( array() );
		$this->assertSame( '', get_user_meta( $empty_user_id, 'contact_rows', true ) );
		$this->assertSame( array(), get_user_meta( $empty_user_id, 'contact_rows_city', false ) );
		$this->assertSame( array( 'subscriber' ), get_userdata( $empty_user_id )->roles );
	}

	public function testRawSchemaIsNormalizedForLegacyStorage(): void {
		$field = $this->data->get_raw()['jfb-user-repeater-test']['meta_fields'][0];
		$field['repeater-fields'][] = array(
			'name'            => 'nested',
			'type'            => 'repeater',
			'repeater-fields' => array( array( 'name' => 'leaf', 'type' => 'text' ) ),
		);
		$method = new \ReflectionMethod( '\\JFB_Compatibility\\Jet_Engine\\User_Repeater_Separate_Fields', 'normalize_field' );
		$method->setAccessible( true );
		$normalized = $method->invoke( null, $field );
		$this->assertSame( array( 'city', 'code', 'nested' ), array_keys( $normalized['fields'] ) );
		$this->assertSame( array( 'leaf' ), array_keys( $normalized['fields']['nested']['fields'] ) );
		$this->assertSame( array( 'city', 'code' ), array_column( $this->data->get_raw()['jfb-user-repeater-test']['meta_fields'][0]['repeater-fields'], 'name' ) );
	}

	public function testJetEngineRawFieldsFilterControlsTheEffectiveSchema(): void {
		$this->set_schema( false );
		$filter = static function ( $fields ) {
			$fields[0]['repeater_save_separate'] = true;
			return $fields;
		};
		add_filter( 'jet-engine/meta-boxes/raw-fields', $filter );
		try {
			$this->update_user( array( array( 'city' => 'Kyiv', 'code' => '01' ) ) );
			$this->assertSame( array( 'Kyiv' ), get_user_meta( $this->user_id, 'contact_rows_city', false ) );
			$this->assertFalse( $this->data->get_raw()['jfb-user-repeater-test']['meta_fields'][0]['repeater_save_separate'] );
		} finally {
			remove_filter( 'jet-engine/meta-boxes/raw-fields', $filter );
		}
	}

	public function testCapabilityCollisionDoesNotChangeRolesForEitherAction(): void {
		global $wpdb;
		$top_key  = rtrim( $wpdb->get_blog_prefix(), '_' );
		$role_key = $wpdb->get_blog_prefix() . 'capabilities';
		$this->set_schema( true, $top_key, array( 'capabilities', 'code' ) );
		$rows = array( array( 'city' => 'administrator', 'code' => 'safe' ) );

		$before = get_user_meta( $this->user_id, $role_key, true );
		$this->update_user( $rows, $top_key, array( 'city' => 'capabilities' ) );
		$this->assertSame( $before, get_user_meta( $this->user_id, $role_key, true ) );
		$this->assertSame( array( 'safe' ), get_user_meta( $this->user_id, $top_key . '_code', false ) );
		$this->assertSame( 'administrator', get_user_meta( $this->user_id, $top_key, true )['item-0']['capabilities'] );
		$this->update_user( array(), $top_key );
		$this->assertSame( $before, get_user_meta( $this->user_id, $role_key, true ) );
		$this->assertSame( array(), get_user_meta( $this->user_id, $top_key . '_code', false ) );

		$registered = $this->register_user( $rows, $top_key, array( 'city' => 'capabilities' ) );
		$this->assertSame( array( 'subscriber' ), get_userdata( $registered )->roles );
		$this->assertSame( array( 'safe' ), get_user_meta( $registered, $top_key . '_code', false ) );
		$this->assertSame( 'administrator', get_user_meta( $registered, $top_key, true )['item-0']['capabilities'] );
		$empty_registered = $this->register_user( array(), $top_key );
		$this->assertSame( array( 'subscriber' ), get_userdata( $empty_registered )->roles );

		$upper_top = strtoupper( $top_key );
		$this->set_schema( true, $upper_top, array( 'capabilities', 'code' ) );
		$this->update_user( $rows, $upper_top, array( 'city' => 'capabilities' ) );
		$this->assertSame( $before, get_user_meta( $this->user_id, $role_key, true ) );
		$this->assertSame( array( 'safe' ), get_user_meta( $this->user_id, $upper_top . '_code', false ) );
		$this->update_user( array(), $upper_top );
		$this->assertSame( $before, get_user_meta( $this->user_id, $role_key, true ) );
		$upper_registered = $this->register_user( $rows, $upper_top, array( 'city' => 'capabilities' ) );
		$this->assertSame( array( 'subscriber' ), get_userdata( $upper_registered )->roles );
		$upper_empty_registered = $this->register_user( array(), $upper_top );
		$this->assertSame( array( 'subscriber' ), get_userdata( $upper_empty_registered )->roles );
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

	public function testFilteredRestrictionProtectsDerivedKeyForEitherAction(): void {
		$blocked_key = 'contact_rows_city';
		$this->restriction_filter = static function ( $keys ) use ( $blocked_key ) {
			$keys[] = $blocked_key;
			return $keys;
		};
		add_filter( 'jet-form-builder/user-modifier/restricted-meta-keys', $this->restriction_filter );
		$this->restricted_property->setValue( null, null );
		add_user_meta( $this->user_id, $blocked_key, 'previous' );

		$this->update_user( array( array( 'city' => 'Kyiv', 'code' => '01' ) ) );
		$this->assertSame( array( 'previous' ), get_user_meta( $this->user_id, $blocked_key, false ) );
		$this->assertSame( array( '01' ), get_user_meta( $this->user_id, 'contact_rows_code', false ) );
		$this->assertSame( 'Kyiv', get_user_meta( $this->user_id, 'contact_rows', true )['item-0']['city'] );
		$this->update_user( array() );
		$this->assertSame( array( 'previous' ), get_user_meta( $this->user_id, $blocked_key, false ) );
		$this->assertSame( array(), get_user_meta( $this->user_id, 'contact_rows_code', false ) );

		$registered = $this->register_user( array( array( 'city' => 'Lviv', 'code' => '02' ) ) );
		$this->assertSame( array(), get_user_meta( $registered, $blocked_key, false ) );
		$this->assertSame( array( '02' ), get_user_meta( $registered, 'contact_rows_code', false ) );
		$this->assertSame( 'Lviv', get_user_meta( $registered, 'contact_rows', true )['item-0']['city'] );
		$preseed = static function ( $user_id ) use ( $blocked_key ) {
			add_user_meta( $user_id, $blocked_key, 'previous' );
		};
		add_action( 'user_register', $preseed );
		try {
			$empty_registered = $this->register_user( array() );
			$this->assertSame( array( 'previous' ), get_user_meta( $empty_registered, $blocked_key, false ) );
		} finally {
			remove_action( 'user_register', $preseed );
		}
	}

	public function testJetEngineKeyFilterIsCheckedAfterTransformation(): void {
		global $wpdb;
		$role_key = $wpdb->get_blog_prefix() . 'capabilities';
		$filter = static function ( $key, $path ) use ( $role_key ) {
			return 'city' === end( $path ) ? strtoupper( $role_key ) . ' ' : $key;
		};
		add_filter( 'jet-engine/repeater/separate-field-key', $filter, 10, 2 );
		$before = get_user_meta( $this->user_id, $role_key, true );
		try {
			$this->update_user( array( array( 'city' => 'administrator', 'code' => 'safe' ) ) );
			$this->assertSame( $before, get_user_meta( $this->user_id, $role_key, true ) );
			$this->assertSame( array( 'safe' ), get_user_meta( $this->user_id, 'contact_rows_code', false ) );
		} finally {
			remove_filter( 'jet-engine/repeater/separate-field-key', $filter, 10 );
		}
	}

	public function testDisabledSeparateOptionKeepsOrdinaryMetaOnly(): void {
		$this->set_schema( false );
		$this->update_user( array( array( 'city' => 'Kyiv', 'code' => '01' ) ) );
		$this->assertSame( array( 'Kyiv' ), array_column( get_user_meta( $this->user_id, 'contact_rows', true ), 'city' ) );
		$this->assertSame( array(), get_user_meta( $this->user_id, 'contact_rows_city', false ) );
	}

	public function testUnrelatedMetaRetainsItsValue(): void {
		$this->data->raw = array(
			'jfb-no-user-repeater' => array(
				'args'        => array( 'object_type' => 'post' ),
				'meta_fields' => array(),
			),
		);
		wp_set_current_user( $this->user_id );
		$this->submit(
			new Update_User_Action(),
			array( 'uid' => (string) $this->user_id, 'note' => 'Kept & quoted "value"' ),
			array( 'fields_map' => array( 'uid' => 'ID', 'note' => 'ordinary_note' ) )
		);
		$this->assertSame( 'Kept & quoted "value"', get_user_meta( $this->user_id, 'ordinary_note', true ) );
	}

	/**
	 * D1 regression: update_user_meta() returns false on a resubmission that a registered
	 * sanitize_user_meta_{key} callback normalizes to a value identical to what is already
	 * stored. Before the fix, User_Meta_Property::do_after() used that false return value
	 * (together with a stale non-matching get_user_meta() comparison) to decide whether to
	 * call User_Repeater_Separate_Fields::sync() at all, so the second submission silently
	 * skipped the sync and separate rows went missing/stale.
	 */
	public function testUnchangedResubmissionWithSanitizeCallbackStillSyncsSeparateFields(): void {
		$sanitize = static function ( $value ) {
			// A no-op sanitizer that still runs through sanitize_meta()'s comparison path,
			// matching JetEngine's own sanitize_repeater_value()/register_meta() contract.
			return $value;
		};
		add_filter( 'sanitize_user_meta_contact_rows', $sanitize );
		try {
			$rows = array(
				array( 'city' => 'Kyiv', 'code' => '01' ),
				array( 'city' => 'Lviv', 'code' => '02' ),
			);
			$this->update_user( $rows );
			$this->assertSame( array( 'Kyiv', 'Lviv' ), get_user_meta( $this->user_id, 'contact_rows_city', false ) );
			$this->assertSame( array( '01', '02' ), get_user_meta( $this->user_id, 'contact_rows_code', false ) );

			// Simulate a stale/manually-cleared separate row before the unchanged resubmission.
			delete_user_meta( $this->user_id, 'contact_rows_city' );
			$this->assertSame( array(), get_user_meta( $this->user_id, 'contact_rows_city', false ) );

			// Resubmit the exact same rows: update_user_meta() now returns false because
			// sanitize_meta() leaves the value identical to what is already stored.
			$this->update_user( $rows );
			$this->assertSame( array( 'Kyiv', 'Lviv' ), get_user_meta( $this->user_id, 'contact_rows_city', false ) );
			$this->assertSame( array( '01', '02' ), get_user_meta( $this->user_id, 'contact_rows_code', false ) );
		} finally {
			remove_filter( 'sanitize_user_meta_contact_rows', $sanitize );
		}
	}

	/**
	 * A registered sanitizer that mutates the submitted value (strips HTML tags) must have
	 * its sanitized output, not the raw submission, reflected in both the top-level meta and
	 * the derived separate-field rows.
	 */
	public function testMutatingSanitizeCallbackSyncsSanitizedValueNotRawSubmission(): void {
		$sanitize = static function ( $value ) {
			if ( is_array( $value ) ) {
				foreach ( $value as $item_key => $item ) {
					if ( is_array( $item ) && isset( $item['city'] ) ) {
						$value[ $item_key ]['city'] = wp_strip_all_tags( $item['city'] );
					}
				}
			}
			return $value;
		};
		add_filter( 'sanitize_user_meta_contact_rows', $sanitize );
		try {
			$rows = array(
				array( 'city' => '<b>Kyiv</b>', 'code' => '01' ),
			);
			$this->update_user( $rows );

			$this->assertSame( 'Kyiv', get_user_meta( $this->user_id, 'contact_rows', true )['item-0']['city'] );
			$this->assertSame( array( 'Kyiv' ), get_user_meta( $this->user_id, 'contact_rows_city', false ) );
			$this->assertSame( array( '01' ), get_user_meta( $this->user_id, 'contact_rows_code', false ) );
		} finally {
			remove_filter( 'sanitize_user_meta_contact_rows', $sanitize );
		}
	}

	/**
	 * When an `update_user_metadata` short-circuit filter rejects the write outright, the
	 * separate-field rows must reflect what is genuinely stored in usermeta (unchanged),
	 * never the content of the rejected submission.
	 */
	public function testRejectedMetadataWriteDoesNotOverwriteSeparateFieldsWithRejectedSubmission(): void {
		$this->update_user( array( array( 'city' => 'Kyiv', 'code' => '01' ) ) );
		$this->assertSame( array( 'Kyiv' ), get_user_meta( $this->user_id, 'contact_rows_city', false ) );
		$this->assertSame( array( '01' ), get_user_meta( $this->user_id, 'contact_rows_code', false ) );

		$reject = static function () {
			return false;
		};
		add_filter( 'update_user_metadata', $reject, 10, 0 );
		try {
			$this->update_user( array( array( 'city' => 'Odesa', 'code' => '99' ) ) );

			// The top-level value was never actually written, so the separate rows must still
			// mirror the previously-stored rows, not the rejected submission's content.
			$this->assertSame( array( 'Kyiv' ), get_user_meta( $this->user_id, 'contact_rows_city', false ) );
			$this->assertSame( array( '01' ), get_user_meta( $this->user_id, 'contact_rows_code', false ) );
		} finally {
			remove_filter( 'update_user_metadata', $reject, 10 );
		}
	}

	/**
	 * D1 sibling test (Register User): confirm sync() still executes when `user_register`
	 * pre-seeds the mapped meta key before Register_User_Action's own update_user_meta()
	 * call runs, so update_user_meta()'s return value cannot be used as a "did it change"
	 * proxy there either.
	 */
	public function testRegisterUserSyncsSeparateFieldsWhenMetaKeyIsPreseeded(): void {
		$rows   = array( array( 'city' => 'Kyiv', 'code' => '01' ) );
		$preseed = static function ( $user_id ) use ( $rows ) {
			update_user_meta( $user_id, 'contact_rows', array( 'item-0' => $rows[0] ) );
		};
		add_action( 'user_register', $preseed );
		try {
			$user_id = $this->register_user( $rows );
			$this->assertSame( array( 'Kyiv' ), get_user_meta( $user_id, 'contact_rows_city', false ) );
			$this->assertSame( array( '01' ), get_user_meta( $user_id, 'contact_rows_code', false ) );
		} finally {
			remove_action( 'user_register', $preseed );
		}
	}

	/**
	 * A mutating sanitizer registered on the metadata key before wp_insert_user() runs must
	 * have its sanitized output reflected in the new user's separate-field rows, not the
	 * pre-sanitize value built by Register_User_Action's repeater-flattening loop.
	 */
	public function testRegisterUserMutatingSanitizeCallbackSyncsSanitizedValue(): void {
		$sanitize = static function ( $value ) {
			if ( is_array( $value ) ) {
				foreach ( $value as $item_key => $item ) {
					if ( is_array( $item ) && isset( $item['city'] ) ) {
						$value[ $item_key ]['city'] = wp_strip_all_tags( $item['city'] );
					}
				}
			}
			return $value;
		};
		add_filter( 'sanitize_user_meta_contact_rows', $sanitize );
		try {
			$user_id = $this->register_user( array(
				array( 'city' => '<b>Kyiv</b>', 'code' => '01' ),
			) );

			$this->assertSame( 'Kyiv', get_user_meta( $user_id, 'contact_rows', true )['item-0']['city'] );
			$this->assertSame( array( 'Kyiv' ), get_user_meta( $user_id, 'contact_rows_city', false ) );
			$this->assertSame( array( '01' ), get_user_meta( $user_id, 'contact_rows_code', false ) );
		} finally {
			remove_filter( 'sanitize_user_meta_contact_rows', $sanitize );
		}
	}

	/**
	 * D1 provider-B variant: a value containing a character normalized by WordPress's own
	 * unslashing/sanitize_meta() comparison (an apostrophe), with a registered sanitizer that
	 * leaves the slashed/unslashed forms identical on resubmission - a different trigger
	 * path through update_metadata() than the sanitize_callback case above, but the same
	 * root cause (the false-on-unchanged return value).
	 */
	public function testUnchangedResubmissionWithSlashedValueStillSyncsSeparateFields(): void {
		$sanitize = static function ( $value ) {
			return $value;
		};
		add_filter( 'sanitize_user_meta_contact_rows', $sanitize );
		try {
			$rows = array(
				array( 'city' => "O'Reilly", 'code' => '01' ),
			);
			$this->update_user( $rows );
			$this->assertSame( array( "O'Reilly" ), get_user_meta( $this->user_id, 'contact_rows_city', false ) );

			delete_user_meta( $this->user_id, 'contact_rows_city' );
			$this->update_user( $rows );
			$this->assertSame( array( "O'Reilly" ), get_user_meta( $this->user_id, 'contact_rows_city', false ) );
		} finally {
			remove_filter( 'sanitize_user_meta_contact_rows', $sanitize );
		}
	}

	/**
	 * A literal backslash in a submitted repeater leaf value must survive the
	 * read-back-and-resync round trip byte-for-byte: get_user_meta() returns an
	 * already-unslashed value, but add_user_meta() internally calls wp_unslash() again
	 * before storing, which would otherwise silently strip backslashes a second time.
	 */
	public function testBackslashLeafValueRoundTripsExactlyForUpdateUser(): void {
		$this->update_user( array(
			array( 'city' => 'C:\\temp', 'code' => '01' ),
			array( 'city' => '\\\\server\\share', 'code' => '02' ),
		) );

		$this->assertSame( array( 'C:\\temp', '\\\\server\\share' ), get_user_meta( $this->user_id, 'contact_rows_city', false ) );
		$this->assertSame( array( '01', '02' ), get_user_meta( $this->user_id, 'contact_rows_code', false ) );
		$this->assertSame(
			array(
				'item-0' => array( 'city' => 'C:\\temp', 'code' => '01' ),
				'item-1' => array( 'city' => '\\\\server\\share', 'code' => '02' ),
			),
			get_user_meta( $this->user_id, 'contact_rows', true )
		);
	}

	/**
	 * Same backslash-fidelity requirement for the Register User action path, which writes
	 * separate fields through the same User_Repeater_Separate_Fields::sync() entry point.
	 */
	public function testBackslashLeafValueRoundTripsExactlyForRegisterUser(): void {
		$user_id = $this->register_user( array(
			array( 'city' => 'C:\\temp', 'code' => '01' ),
			array( 'city' => '\\\\server\\share', 'code' => '02' ),
		) );

		$this->assertSame( array( 'C:\\temp', '\\\\server\\share' ), get_user_meta( $user_id, 'contact_rows_city', false ) );
		$this->assertSame( array( '01', '02' ), get_user_meta( $user_id, 'contact_rows_code', false ) );
	}

	/**
	 * An array-valued leaf (e.g. a multi-value child field) containing a backslash in one of
	 * its elements must round-trip every element exactly, since wp_slash()/wp_unslash() both
	 * recurse into arrays.
	 */
	public function testBackslashInsideArrayValuedLeafRoundTripsExactly(): void {
		$this->update_user( array(
			array( 'city' => array( 'C:\\temp', 'plain', '\\\\server\\share' ), 'code' => '01' ),
		) );

		$stored = get_user_meta( $this->user_id, 'contact_rows_city', false );
		$this->assertSame( array( array( 'C:\\temp', 'plain', '\\\\server\\share' ) ), $stored );
	}

	/**
	 * Repair/resubmission case: resubmitting the same backslash-containing rows a second time
	 * must not re-delete/re-add the already-correct row (umeta_id stability, matching the
	 * existing stability assertions in testUpdateReplacesAndClearsSeparateValues()), and the
	 * comparison routine must not mistake a corrupted stored value for "in sync" - it must
	 * keep repairing the row until the exact backslash-containing value is stored.
	 */
	public function testUnchangedResubmissionWithBackslashValueStaysInSyncAndStable(): void {
		$rows = array(
			array( 'city' => 'C:\\temp', 'code' => '01' ),
		);
		$this->update_user( $rows );
		$this->assertSame( array( 'C:\\temp' ), get_user_meta( $this->user_id, 'contact_rows_city', false ) );

		global $wpdb;
		$ids_before = $wpdb->get_col( $wpdb->prepare(
			"SELECT umeta_id FROM $wpdb->usermeta WHERE user_id = %d AND meta_key IN (%s, %s) ORDER BY umeta_id",
			$this->user_id,
			'contact_rows_city',
			'contact_rows_code'
		) );

		$this->update_user( $rows );

		$this->assertSame( array( 'C:\\temp' ), get_user_meta( $this->user_id, 'contact_rows_city', false ) );
		$this->assertSame( $ids_before, $wpdb->get_col( $wpdb->prepare(
			"SELECT umeta_id FROM $wpdb->usermeta WHERE user_id = %d AND meta_key IN (%s, %s) ORDER BY umeta_id",
			$this->user_id,
			'contact_rows_city',
			'contact_rows_code'
		) ), 'Resubmitting an identical backslash-containing value must not re-delete/re-add the row.' );
	}

	/**
	 * D2 regression: any top-level value that is not an array, or is an empty array
	 * (e.g. -1 from Repeater_Field_Parser::get_response() when the repeater block has no
	 * inner template, or false/'invalid'/0/'0' from any other source), means "no rows" per
	 * JetEngine's own Jet_Engine_CPT_User_Meta::_save_repeater_separate_fields() contract,
	 * and must clear pre-existing separate rows rather than leaving them untouched.
	 */
	public function testInvalidOrEmptyTopLevelValueClearsSeparateFields(): void {
		$restricted = \JFB_Modules\Actions_V2\Update_User\Properties\User_Meta_Property::get_restricted_keys();

		foreach ( array( -1, false, 'invalid', 0, '0', array() ) as $invalid_value ) {
			add_user_meta( $this->user_id, 'contact_rows_city', 'Kyiv' );
			add_user_meta( $this->user_id, 'contact_rows_code', '01' );
			$this->assertNotSame( array(), get_user_meta( $this->user_id, 'contact_rows_city', false ) );

			\JFB_Compatibility\Jet_Engine\User_Repeater_Separate_Fields::sync(
				$this->user_id,
				'contact_rows',
				$invalid_value,
				$restricted
			);

			$this->assertSame(
				array(),
				get_user_meta( $this->user_id, 'contact_rows_city', false ),
				'Value ' . var_export( $invalid_value, true ) . ' must clear separate rows.'
			);
			$this->assertSame(
				array(),
				get_user_meta( $this->user_id, 'contact_rows_code', false ),
				'Value ' . var_export( $invalid_value, true ) . ' must clear separate rows.'
			);
		}
	}

	/**
	 * D5 regression: a raw schema field whose object_type marks it as a layout element
	 * (Tab/Accordion/Endpoint) must never be treated as a repeater field to mirror, even if
	 * it retained stale type:'repeater' + repeater_save_separate:true metadata. JetEngine's
	 * own prepare_meta_fields() (post.php:254) excludes such fields before they ever reach
	 * its save/delete routines.
	 */
	public function testLayoutElementObjectTypeIsNeverSynced(): void {
		$this->data->raw = array(
			'jfb-user-repeater-test' => array(
				'id'          => 'jfb-user-repeater-test',
				'args'        => array(
					'name'        => 'JFB repeater test',
					'object_type' => 'user',
				),
				'meta_fields' => array(
					array(
						'name'                   => 'contact_rows',
						'type'                   => 'repeater',
						'object_type'            => 'tab',
						'repeater_save_separate' => true,
						'repeater-fields'        => array(
							array( 'name' => 'city', 'type' => 'text' ),
							array( 'name' => 'code', 'type' => 'text' ),
						),
					),
				),
			),
		);

		$this->update_user( array( array( 'city' => 'Kyiv', 'code' => '01' ) ) );

		$this->assertSame( array(), get_user_meta( $this->user_id, 'contact_rows_city', false ) );
		$this->assertSame( array(), get_user_meta( $this->user_id, 'contact_rows_code', false ) );
	}

	/**
	 * A repeater row containing an inner (nested) repeater value is stored without
	 * a fatal error, the combined value keeps its first-level keys exactly as
	 * today (a nested value is kept verbatim, not renamed or recursed into), and
	 * the schema-known first-level leaves of that row are still mirrored into
	 * their separate-field rows.
	 *
	 * This intentionally does not assert whether nested-leaf separate rows
	 * (e.g. a "contact_rows_nested_leaf"-style key) are created: that is a
	 * separate, known gap tracked for its own fix and must not be locked in
	 * here as either present or absent.
	 */
	public function testNestedRepeaterSubmissionStoresCombinedValueAndTopLevelLeafRows(): void {
		$this->set_schema( true, 'contact_rows', array( 'city', 'code' ), array(
			'name'            => 'nested',
			'type'            => 'repeater',
			'repeater-fields' => array( array( 'name' => 'leaf', 'type' => 'text' ) ),
		) );

		$nested_block = '<!-- wp:jet-forms/repeater-field {"name":"nested"} -->'
			. '<!-- wp:jet-forms/text-field {"name":"leaf"} /-->'
			. '<!-- /wp:jet-forms/repeater-field -->';

		$this->update_user(
			array(
				array(
					'city'   => 'Kyiv',
					'code'   => '01',
					'nested' => array(
						array( 'leaf' => 'A' ),
						array( 'leaf' => 'B' ),
					),
				),
			),
			'contact_rows',
			array(),
			$nested_block
		);

		$this->assertSame(
			array(
				'item-0' => array(
					'city'   => 'Kyiv',
					'code'   => '01',
					'nested' => array(
						array( 'leaf' => 'A' ),
						array( 'leaf' => 'B' ),
					),
				),
			),
			get_user_meta( $this->user_id, 'contact_rows', true )
		);
		$this->assertSame( array( 'Kyiv' ), get_user_meta( $this->user_id, 'contact_rows_city', false ) );
		$this->assertSame( array( '01' ), get_user_meta( $this->user_id, 'contact_rows_code', false ) );
	}

	/**
	 * A subsequent flat submission of the same repeater, after an earlier nested
	 * submission left a nested child declared in the schema, still produces
	 * exactly the flat separate-field rows for the newly submitted data - no
	 * residue from the earlier nested submission and no fatal error.
	 */
	public function testFlatRepeaterSeparateValuesStayUnaffectedByANestedSubmission(): void {
		$this->set_schema( true, 'contact_rows', array( 'city', 'code' ), array(
			'name'            => 'nested',
			'type'            => 'repeater',
			'repeater-fields' => array( array( 'name' => 'leaf', 'type' => 'text' ) ),
		) );

		$nested_block = '<!-- wp:jet-forms/repeater-field {"name":"nested"} -->'
			. '<!-- wp:jet-forms/text-field {"name":"leaf"} /-->'
			. '<!-- /wp:jet-forms/repeater-field -->';

		$this->update_user(
			array(
				array(
					'city'   => 'Kyiv',
					'code'   => '01',
					'nested' => array( array( 'leaf' => 'A' ) ),
				),
			),
			'contact_rows',
			array(),
			$nested_block
		);
		$this->assertSame( array( 'Kyiv' ), get_user_meta( $this->user_id, 'contact_rows_city', false ) );

		$this->update_user( array(
			array( 'city' => 'Lviv', 'code' => '02' ),
		) );

		$this->assertSame(
			array(
				'item-0' => array( 'city' => 'Lviv', 'code' => '02' ),
			),
			get_user_meta( $this->user_id, 'contact_rows', true )
		);
		$this->assertSame( array( 'Lviv' ), get_user_meta( $this->user_id, 'contact_rows_city', false ) );
		$this->assertSame( array( '02' ), get_user_meta( $this->user_id, 'contact_rows_code', false ) );
	}
}
