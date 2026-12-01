<?php

namespace JFB_Modules\Form_Api;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Stable error codes of the Form API. Codes are machine contracts; messages are for people.
 */
final class Errors {

	const RETRYABLE = array(
		'lock_unavailable',
		'operation_in_progress',
	);

	const STATUS = array(
		'permission_denied'         => 403,
		'form_not_found'            => 404,
		'plan_not_found'            => 404,
		'operation_not_found'       => 404,
		'revision_not_found'        => 404,
		'draft_not_found'           => 404,
		'version_conflict'          => 409,
		'idempotency_conflict'      => 409,
		'editor_session_active'     => 409,
		'lock_unavailable'          => 409,
		'operation_in_progress'     => 409,
		'live_form_choice_required' => 409,
		'draft_outdated'            => 409,
		'plan_expired'              => 410,
		'plan_not_appliable'        => 422,
		'invalid_input'             => 400,
		'invalid_operation'         => 400,
		'limit_exceeded'            => 413,
		'readback_mismatch'         => 500,
		'interrupted'               => 500,
		'write_failed'              => 500,
	);

	public static function make( string $code, string $message, array $data = array() ): \WP_Error {
		$data = array_merge(
			array(
				'status'    => self::STATUS[ $code ] ?? 400,
				'retryable' => in_array( $code, self::RETRYABLE, true ),
			),
			$data
		);

		return new \WP_Error( $code, $message, $data );
	}

	/**
	 * Validation issue row used inside reports (not a WP_Error).
	 */
	public static function issue( string $code, string $message, string $path, string $severity = 'error' ): array {
		return array(
			'code'     => $code,
			'message'  => $message,
			'path'     => $path,
			'severity' => $severity,
		);
	}
}
