<?php
/**
 * Beta acceptance cases not covered by the other suites:
 * A06 conflict on a meta-only change, A09 opaque action secrets, A10 plans and keys of another actor,
 * expired plans and profile changes after planning.
 *
 * Run: wp eval-file tests/integration/form-api/acceptance-integration.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$checks  = 0;
$created = array(
	'posts' => array(),
	'users' => array(),
);

$check = function ( $condition, string $message ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( 'FAILED: ' . $message );
	}
	++$checks;
};

$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ids' ) );
wp_set_current_user( (int) $admins[0] );
$api  = jet_form_builder()->form_api();
$code = function ( $result ) {
	return is_wp_error( $result ) ? $result->get_error_code() : null;
};
$key  = function () {
	return 'acc-' . wp_generate_password( 16, false );
};

try {
	$plan    = $api->plan(
		array(
			'blueprint' => array(
				'title'   => 'Acceptance test',
				'fields'  => array( array( 'type' => 'email', 'name' => 'email', 'label' => 'Email' ) ),
				'actions' => array( array( 'type' => 'save_record' ) ),
			),
		)
	);
	$form_id = (int) $api->apply( $plan['plan_id'], $key() )['form_id'];
	$created['posts'][] = $form_id;

	// A09: secrets of an action (the webhook URL) are never returned and stay byte-identical.
	$actions   = json_decode( get_post_meta( $form_id, '_jf_actions', true ), true );
	$secret    = 'https://hooks.example.test/T0KEN-' . wp_generate_password( 12, false );
	$actions[] = array(
		'id'       => 99,
		'type'     => 'call_webhook',
		'settings' => array( 'call_webhook' => array( 'webhook_url' => $secret ) ),
		'events'   => array(),
	);
	update_post_meta( $form_id, '_jf_actions', wp_slash( wp_json_encode( $actions ) ) );
	$spec = $api->read( $form_id );
	$check( false === strpos( wp_json_encode( $spec ), 'T0KEN' ), 'webhook secret not exposed by read' );
	$check( JFB_Modules\Form_Api\Profiles\Raw_Settings::MASK === ( $spec['actions'][1]['settings']['webhook_url'] ?? null ) && 'call_webhook' === $spec['actions'][1]['type'], 'webhook URL masked by read' );
	$edit = $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'update_action', 'id' => (int) $spec['actions'][0]['id'], 'settings' => array( 'save_spam' => true ) ) ) ) );
	$check( false === strpos( wp_json_encode( $edit ), 'T0KEN' ), 'webhook secret not exposed by plan' );
	$api->apply( $edit['plan_id'], $key() );
	$after = json_decode( get_post_meta( $form_id, '_jf_actions', true ), true );
	$check( $secret === ( $after[1]['settings']['call_webhook']['webhook_url'] ?? null ), 'webhook URL preserved through an edit of another action' );
	$check( false === strpos( wp_json_encode( $api->versions( $form_id ) ), 'T0KEN' ), 'webhook secret not exposed by list-versions' );

	// A06: a meta-only change after planning makes the plan stale; the change is kept.
	$spec  = $api->read( $form_id );
	$plan  = $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'set_title', 'title' => 'Should not apply' ) ) ) );
	$args  = json_decode( (string) get_post_meta( $form_id, '_jf_args', true ), true );
	$args  = is_array( $args ) ? $args : array();
	$args['submit_type'] = 'ajax' === ( $args['submit_type'] ?? '' ) ? 'reload' : 'ajax';
	update_post_meta( $form_id, '_jf_args', wp_slash( wp_json_encode( $args ) ) );
	$check( 'version_conflict' === $code( $api->apply( $plan['plan_id'], $key() ) ), 'meta change after planning: version_conflict' );
	$check( 'Acceptance test' === get_the_title( $form_id ) && $args['submit_type'] === json_decode( get_post_meta( $form_id, '_jf_args', true ), true )['submit_type'], 'concurrent meta change kept, title untouched' );

	// A10: another administrator cannot use this plan or see this key.
	$spec      = $api->read( $form_id );
	$own_plan  = $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'set_title', 'title' => 'Owned' ) ) ) );
	$own_key   = $key();
	$other_id  = wp_insert_user( array( 'user_login' => 'jfb_acc_admin_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	$created['users'][] = $other_id;
	wp_set_current_user( $other_id );
	$check( 'plan_not_found' === $code( $api->apply( $own_plan['plan_id'], $key() ) ), 'plan of another user cannot be applied' );
	wp_set_current_user( (int) $admins[0] );
	$api->apply( $own_plan['plan_id'], $own_key );
	wp_set_current_user( $other_id );
	$check( 'operation_not_found' === $code( $api->operation_status( $own_key ) ), 'operation of another user is not visible' );
	wp_set_current_user( (int) $admins[0] );
	$check( 'committed' === ( $api->operation_status( $own_key )['status'] ?? null ), 'owner sees the operation' );

	// Expired plan.
	global $wpdb;
	$spec    = $api->read( $form_id );
	$expired = $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'set_title', 'title' => 'Late' ) ) ) );
	$wpdb->update( JFB_Modules\Form_Api\Persistence\Store::plans_table(), array( 'expires_at' => time() - 1 ), array( 'plan_id' => $expired['plan_id'] ) );
	$check( 'plan_expired' === $code( $api->apply( $expired['plan_id'], $key() ) ), 'expired plan rejected' );

	// Profiles changed after planning (for example a plugin added a profile).
	$late = $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'set_title', 'title' => 'Late' ) ) ) );
	$api->registry()->register_block( 'core/spacer', array( 'kind' => 'layout' ) ); // Only registered block types count.
	$check( 'plan_expired' === $code( $api->apply( $late['plan_id'], $key() ) ), 'plan rejected after profiles changed' );
	$check( 'Owned' === get_the_title( $form_id ), 'rejected plans changed nothing' );

	// A11: new forms are drafts; a change to a published form is live and the plan says so.
	$spec  = $api->read( $form_id );
	$draft = $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'set_title', 'title' => 'Draft edit' ) ) ) );
	$check( 'draft' === get_post_status( $form_id ) && ! in_array( 'changes_live_form', $draft['risks'], true ), 'draft edit has no live-form risk' );
	wp_update_post( array( 'ID' => $form_id, 'post_status' => 'publish' ) );
	$spec = $api->read( $form_id );
	$live = $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'set_title', 'title' => 'Live edit' ) ) ) );
	$check( in_array( 'changes_live_form', $live['risks'], true ), 'edit of a published form reports changes_live_form' );

	echo "OK: {$checks} checks passed\n";
} catch ( Throwable $error ) {
	echo $error->getMessage(), "\n", $error->getFile(), ':', $error->getLine(), "\n";
	$checks = -1;
} finally {
	wp_set_current_user( (int) $admins[0] );
	foreach ( $created['posts'] as $post_id ) {
		foreach ( wp_get_post_revisions( $post_id ) as $revision ) {
			wp_delete_post_revision( $revision->ID );
		}
		wp_delete_post( $post_id, true );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $created['users'] as $user_id ) {
		wp_delete_user( $user_id );
	}
}

if ( $checks < 0 ) {
	exit( 1 );
}
