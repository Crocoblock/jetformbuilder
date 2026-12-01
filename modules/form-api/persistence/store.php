<?php

namespace JFB_Modules\Form_Api\Persistence;

// Own tables and named locks: direct queries are intended; table names are internal constants.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Plans (immutable, short-lived) and operation records (idempotency and status).
 */
final class Store {

	const DB_VERSION        = '1';
	const DB_VERSION_OPTION = 'jfb_form_api_db_version';
	const PLAN_TTL          = 1800;
	const OPERATION_TTL     = 30 * DAY_IN_SECONDS;

	public static function plans_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'jfb_form_api_plans';
	}

	public static function operations_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'jfb_form_api_operations';
	}

	public static function install() {
		if ( self::DB_VERSION === get_option( self::DB_VERSION_OPTION ) ) {
			return;
		}

		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset    = $wpdb->get_charset_collate();
		$plans      = self::plans_table();
		$operations = self::operations_table();

		dbDelta(
			"CREATE TABLE {$plans} (
				plan_id char(32) NOT NULL,
				owner_id bigint(20) unsigned NOT NULL,
				form_id bigint(20) unsigned NOT NULL DEFAULT 0,
				kind varchar(10) NOT NULL,
				base_version varchar(40) NOT NULL DEFAULT '',
				payload longtext NOT NULL,
				created_at int(10) unsigned NOT NULL,
				expires_at int(10) unsigned NOT NULL,
				PRIMARY KEY  (plan_id),
				KEY expires_at (expires_at)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$operations} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				owner_id bigint(20) unsigned NOT NULL,
				key_hash char(64) NOT NULL,
				plan_id char(32) NOT NULL,
				form_id bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(12) NOT NULL,
				payload longtext NOT NULL,
				created_at int(10) unsigned NOT NULL,
				updated_at int(10) unsigned NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY owner_key (owner_id,key_hash),
				KEY form_status (form_id,status)
			) {$charset};"
		);

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	public static function uninstall() {
		global $wpdb;

		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::plans_table() );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::operations_table() );
		delete_option( self::DB_VERSION_OPTION );
	}

	public function save_plan( int $owner_id, int $form_id, string $kind, string $base_version, array $payload ): array {
		global $wpdb;
		self::install();
		$this->purge();

		$plan_id = bin2hex( random_bytes( 16 ) );
		$now     = time();
		$expires = $now + self::PLAN_TTL;

		$wpdb->insert(
			self::plans_table(),
			array(
				'plan_id'      => $plan_id,
				'owner_id'     => $owner_id,
				'form_id'      => $form_id,
				'kind'         => $kind,
				'base_version' => $base_version,
				'payload'      => wp_json_encode( $payload ),
				'created_at'   => $now,
				'expires_at'   => $expires,
			)
		);

		return array(
			'plan_id'    => $plan_id,
			'expires_at' => $expires,
		);
	}

	public function get_plan( string $plan_id ) {
		global $wpdb;
		self::install();

		if ( ! preg_match( '/^[a-f0-9]{32}$/', $plan_id ) ) {
			return null;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . self::plans_table() . ' WHERE plan_id = %s', $plan_id ),
			ARRAY_A
		);
		if ( ! $row ) {
			return null;
		}
		$row['payload'] = json_decode( $row['payload'], true );

		return $row;
	}

	public function find_operation( int $owner_id, string $key_hash ) {
		global $wpdb;
		self::install();

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . self::operations_table() . ' WHERE owner_id = %d AND key_hash = %s', $owner_id, $key_hash ),
			ARRAY_A
		);

		return $row ? $this->decode_operation( $row ) : null;
	}

	/**
	 * Atomic claim of an idempotency key.
	 *
	 * @return int|null Operation ID, or null when the key is already taken.
	 */
	public function insert_operation( int $owner_id, string $key_hash, string $plan_id, int $form_id, array $payload ) {
		global $wpdb;
		self::install();

		$now      = time();
		$inserted = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . self::operations_table() . ' (owner_id, key_hash, plan_id, form_id, status, payload, created_at, updated_at) VALUES (%d, %s, %s, %d, %s, %s, %d, %d)',
				$owner_id,
				$key_hash,
				$plan_id,
				$form_id,
				'pending',
				wp_json_encode( $payload ),
				$now,
				$now
			)
		);

		return 1 === $inserted ? (int) $wpdb->insert_id : null;
	}

	public function update_operation( int $id, array $fields ) {
		global $wpdb;

		if ( isset( $fields['payload'] ) ) {
			$fields['payload'] = wp_json_encode( $fields['payload'] );
		}
		$fields['updated_at'] = time();

		$wpdb->update( self::operations_table(), $fields, array( 'id' => $id ) );
	}

	public function delete_operation( int $id ) {
		global $wpdb;

		$wpdb->delete( self::operations_table(), array( 'id' => $id ) );
	}

	/**
	 * Pending operations on a form older than the given age (any owner).
	 */
	public function stale_pending( int $form_id, int $older_than ): array {
		global $wpdb;
		self::install();

		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM ' . self::operations_table() . " WHERE form_id = %d AND status = 'pending' AND updated_at < %d", $form_id, time() - $older_than ),
			ARRAY_A
		);

		return array_map( array( $this, 'decode_operation' ), (array) $rows );
	}

	private function decode_operation( array $row ): array {
		$row['id']      = (int) $row['id'];
		$row['form_id'] = (int) $row['form_id'];
		$row['payload'] = json_decode( $row['payload'], true );

		return $row;
	}

	/**
	 * Bounded cleanup on each plan creation; never removes pending operations.
	 */
	private function purge() {
		global $wpdb;
		$now = time();

		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::plans_table() . ' WHERE expires_at < %d LIMIT 100', $now - DAY_IN_SECONDS ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::operations_table() . " WHERE status <> 'pending' AND updated_at < %d LIMIT 100", $now - self::OPERATION_TTL ) );
	}
}
