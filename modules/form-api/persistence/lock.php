<?php

namespace JFB_Modules\Form_Api\Persistence;

// Own tables and named locks: direct queries are intended; table names are internal constants.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Per-form MySQL named lock. Released explicitly, or by MySQL when the connection ends.
 */
final class Lock {

	/**
	 * @var string|null
	 */
	private $name;

	public function acquire( int $form_id ): bool {
		global $wpdb;

		$name = 'jfb_form_api_' . get_current_blog_id() . '_' . $form_id;
		$got  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );

		if ( '1' !== (string) $got ) {
			return false;
		}
		$this->name = $name;

		return true;
	}

	public function release() {
		global $wpdb;

		if ( null === $this->name ) {
			return;
		}
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->name ) );
		$this->name = null;
	}
}
