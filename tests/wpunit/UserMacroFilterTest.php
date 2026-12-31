<?php

namespace JFB_Tests\Wpunit;

use Jet_Form_Builder\Classes\Filters\Filters_Manager;

/**
 * The `user` macro filter (%field|user(property)%) prints a property or meta
 * of a user. Login secrets have no place in an e-mail, and a value that is
 * not text must not break the submission.
 */
class UserMacroFilterTest extends \Codeception\TestCase\WPTestCase {

	private $user_id;

	protected function setUp(): void {
		parent::setUp();

		$this->user_id = self::factory()->user->create(
			array(
				'user_login'   => 'macro_user',
				'user_email'   => 'macro@lab.example',
				'display_name' => 'Macro User',
			)
		);
		update_user_meta( $this->user_id, 'billing_phone', '0600000123' );
	}

	private function user( string $filter ): string {
		return Filters_Manager::instance()->apply( (string) $this->user_id, array( $filter ) );
	}

	public function testOrdinaryPropertiesAndMetaAreReturned(): void {
		$this->assertSame( 'macro_user', $this->user( 'user' ) );
		$this->assertSame( 'macro@lab.example', $this->user( 'user(user_email)' ) );
		$this->assertSame( 'Macro User', $this->user( 'user(display_name)' ) );
		$this->assertSame( '0600000123', $this->user( 'user(billing_phone)' ) );
		$this->assertSame( (string) $this->user_id, $this->user( 'user(ID)' ) );
		$this->assertSame( '', $this->user( 'user(no_such_meta)' ) );
	}

	public function testUnknownUserReturnsTheValue(): void {
		$this->assertSame( '999999', Filters_Manager::instance()->apply( '999999', array( 'user(user_email)' ) ) );
	}

	public function testLoginSecretsAreNotReturned(): void {
		global $wpdb;
		$wpdb->update( $wpdb->users, array( 'user_activation_key' => '1:key' ), array( 'ID' => $this->user_id ) );
		update_user_meta( $this->user_id, 'session_tokens', 'token' );
		clean_user_cache( $this->user_id );

		foreach ( array( 'user_pass', 'user_activation_key', 'session_tokens' ) as $property ) {
			$this->assertSame( '', $this->user( 'user(' . $property . ')' ), $property );
		}
	}

	public function testSiteCanChangeTheRestrictedList(): void {
		$filter = function ( $properties ) {
			$properties[] = 'billing_phone';

			return $properties;
		};
		add_filter( 'jet-form-builder/content-filters/user/restricted-properties', $filter );

		try {
			$this->assertSame( '', $this->user( 'user(billing_phone)' ) );
			$this->assertSame( 'macro@lab.example', $this->user( 'user(user_email)' ) );
		} finally {
			remove_filter( 'jet-form-builder/content-filters/user/restricted-properties', $filter );
		}
	}

	/**
	 * WordPress gives the same value by an old name of a property too. The
	 * restriction works for both names, whichever one the site has listed.
	 */
	public function testRestrictionCoversOldNamesOfProperties(): void {
		global $wpdb;

		$prefix = $wpdb->get_blog_prefix();
		$names  = array(
			'user_firstname'             => 'first_name',
			'user_lastname'              => 'last_name',
			'user_description'           => 'description',
			'user_level'                 => $prefix . 'user_level',
			$prefix . 'usersettings'     => $prefix . 'user-settings',
			$prefix . 'usersettingstime' => $prefix . 'user-settings-time',
		);

		foreach ( $names as $old => $key ) {
			update_user_meta( $this->user_id, $key, '7' );
			$this->assertSame( '7', $this->user( 'user(' . $old . ')' ), $old );
			$this->assertSame( '7', $this->user( 'user(' . $key . ')' ), $key );

			foreach ( array( $old, $key ) as $listed ) {
				$filter = function ( $properties ) use ( $listed ) {
					$properties[] = $listed;

					return $properties;
				};
				add_filter( 'jet-form-builder/content-filters/user/restricted-properties', $filter );

				try {
					$this->assertSame( '', $this->user( 'user(' . $old . ')' ), $old . ', listed ' . $listed );
					$this->assertSame( '', $this->user( 'user(' . $key . ')' ), $key . ', listed ' . $listed );
					$this->assertSame( 'macro@lab.example', $this->user( 'user(user_email)' ) );
				} finally {
					remove_filter( 'jet-form-builder/content-filters/user/restricted-properties', $filter );
				}
			}
		}
	}

	public function testMetaThatIsNotTextGivesEmptyString(): void {
		update_user_meta( $this->user_id, 'list', array( 'a', 'b' ) );

		$this->assertSame( '', $this->user( 'user(list)' ) );
	}
}
