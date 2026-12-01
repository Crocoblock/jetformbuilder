<?php
/**
 * Form API integration checks against an installed WordPress site.
 *
 * Run: wp eval-file tests/integration/form-api/api-integration.php
 *
 * Creates disposable forms and users and removes them at the end. Does not touch other forms.
 */

use JFB_Modules\Form_Api\Persistence\Applier;
use JFB_Modules\Form_Api\Persistence\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$checks  = 0;
$created = array( 'posts' => array(), 'users' => array() );

$check = function ( $condition, string $message ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( 'FAILED: ' . $message );
	}
	++$checks;
};

$ok = function ( $result, string $message ) use ( $check ) {
	$check( ! is_wp_error( $result ), $message . ( is_wp_error( $result ) ? ' — ' . $result->get_error_code() . ': ' . $result->get_error_message() : '' ) );

	return $result;
};

$code = function ( $result ) {
	return is_wp_error( $result ) ? $result->get_error_code() : null;
};

$key = function () {
	return 'test-' . wp_generate_password( 16, false );
};

$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ids' ) );
wp_set_current_user( (int) $admins[0] );
$api = jet_form_builder()->form_api();

try {
	// Capabilities and catalog.
	$capabilities = $api->capabilities();
	$check( 'jfb-form-api/1' === $capabilities['contract'], 'contract version' );
	$check( in_array( 'jet-forms/text-field', $capabilities['block_types'], true ), 'text field profiled' );
	$catalog = $api->catalog();
	$check( count( $catalog['blocks'] ) >= 8 && count( $catalog['actions'] ) >= 2, 'catalog lists profiles' );

	// Create from blueprint.
	$plan = $ok(
		$api->plan(
			array(
				'blueprint' => array(
					'title'   => 'Form API test',
					'fields'  => array(
						array( 'type' => 'text', 'name' => 'full_name', 'label' => 'Name', 'required' => true ),
						array( 'type' => 'email', 'name' => 'email', 'label' => 'Email', 'required' => true ),
						array( 'type' => 'repeater', 'name' => 'items', 'label' => 'Items', 'fields' => array( array( 'type' => 'number', 'name' => 'qty', 'label' => 'Qty', 'min' => 1 ) ) ),
					),
					'actions' => array( array( 'type' => 'save_record' ) ),
				),
			)
		),
		'blueprint plan'
	);
	$check( true === $plan['appliable'] && isset( $plan['plan_id'] ), 'blueprint plan appliable' );
	$check( 0 === count( get_posts( array( 'post_type' => 'jet-form-builder', 'post_status' => 'any', 'title' => 'Form API test', 'fields' => 'ids' ) ) ), 'planning writes nothing' );

	$create_key = $key();
	$created_result = $ok( $api->apply( $plan['plan_id'], $create_key ), 'apply create' );
	$form_id        = (int) $created_result['form_id'];
	$created['posts'][] = $form_id;
	$check( 'draft' === get_post_status( $form_id ), 'created as draft' );

	$retry = $ok( $api->apply( $plan['plan_id'], $create_key ), 'retry same key' );
	$check( $retry['form_id'] === $form_id, 'retry returns same form' );
	$check( 'idempotency_conflict' === $code( $api->apply( str_repeat( 'a', 32 ), $create_key ) ), 'same key, other plan → conflict' );
	$status = $ok( $api->operation_status( $create_key ), 'status by key' );
	$check( 'committed' === $status['status'] && $status['form_id'] === $form_id, 'status committed' );

	// Seed opaque content next to profiled blocks, plus an unknown attribute on a profiled block.
	$opaque  = "<!-- wp:html -->\n<div class=\"keep\">opaque html</div>\n<!-- /wp:html -->";
	$content = get_post_field( 'post_content', $form_id );
	$content = str_replace( '"name":"full_name"', '"name":"full_name","vendor_flag":"x1"', $content );
	wp_update_post( wp_slash( array( 'ID' => $form_id, 'post_content' => $opaque . "\n\n" . $content ) ) );

	$spec = $ok( $api->read( $form_id ), 'read' );
	$check( 'core/html' === $spec['blocks'][0]['type'] && ! empty( $spec['blocks'][0]['opaque'] ), 'opaque block reported' );
	$check( in_array( 'vendor_flag', $spec['blocks'][1]['other_attrs'], true ), 'unknown attribute reported by name only' );
	$check( null === $spec['blocks'][1]['attrs']['minlength'], 'unset invalid default shown as null' );

	// Edit: label, add into repeater, move, remove, actions.
	$edit = $ok(
		$api->plan(
			array(
				'form_id'      => $form_id,
				'base_version' => $spec['version'],
				'operations'   => array(
					array( 'op' => 'update_block', 'id' => 'name:email', 'attrs' => array( 'label' => 'Your email', 'placeholder' => 'me@example.com' ) ),
					array( 'op' => 'add_block', 'parent' => 'name:items', 'type' => 'jet-forms/text-field', 'ref' => 'note', 'attrs' => array( 'name' => 'note', 'label' => 'Note' ) ),
					array( 'op' => 'move_block', 'id' => 'note', 'parent' => 'name:items', 'index' => 0 ),
					array( 'op' => 'add_block', 'type' => 'jet-forms/textarea-field', 'attrs' => array( 'name' => 'message', 'label' => 'Message' ), 'index' => 3 ),
					array( 'op' => 'update_action', 'id' => 1, 'settings' => array( 'save_spam' => true ) ),
					array( 'op' => 'add_action', 'type' => 'send_email', 'settings' => array( 'mail_to' => 'form', 'from_field' => 'email', 'subject' => 'Thanks %full_name%', 'content' => 'We got it.' ) ),
				),
			)
		),
		'edit plan'
	);
	$check( true === $edit['appliable'], 'edit appliable: ' . wp_json_encode( $edit['validation']['errors'] ?? array() ) );
	$check( in_array( 'external_effect', $edit['risks'], true ), 'email flagged as external effect' );
	$ok( $api->apply( $edit['plan_id'], $key() ), 'apply edit' );

	$after   = get_post_field( 'post_content', $form_id );
	$actions = json_decode( get_post_meta( $form_id, '_jf_actions', true ), true );
	$check( 0 === strpos( $after, $opaque ), 'opaque html preserved byte for byte' );
	$check( false !== strpos( $after, '"vendor_flag":"x1"' ), 'unknown attribute preserved' );
	$check( false !== strpos( $after, '"label":"Your email"' ), 'label updated' );
	$items = array_values( array_filter( $parsed_after = parse_blocks( $after ), function ( $block ) { return 'jet-forms/repeater-field' === $block['blockName']; } ) );
	$check( 'note' === ( $items[0]['innerBlocks'][0]['attrs']['name'] ?? null ), 'child inserted first in repeater' );
	$check( true === $actions[0]['settings']['save_record']['save_spam'] && 'send_email' === $actions[1]['type'], 'actions updated' );
	$check( 'text/plain' === $actions[1]['settings']['send_email']['content_type'], 'fixed email settings written' );
	$parsed = parse_blocks( $after );
	$check( 'core/html' === $parsed[0]['blockName'], 'content parses' );

	// Validation errors make a plan non-appliable.
	$spec = $ok( $api->read( $form_id ), 'read 2' );
	$bad  = $ok(
		$api->plan(
			array(
				'form_id'      => $form_id,
				'base_version' => $spec['version'],
				'operations'   => array(
					array( 'op' => 'add_block', 'type' => 'jet-forms/text-field', 'attrs' => array( 'name' => 'email', 'label' => 'Dup' ) ),
					array( 'op' => 'add_action', 'type' => 'send_email', 'settings' => array( 'mail_to' => 'form', 'subject' => 'x', 'content' => 'y' ) ),
					array( 'op' => 'update_block', 'id' => 'name:full_name', 'attrs' => array( 'vendor_flag' => 'no' ) ),
					array( 'op' => 'add_block', 'parent' => 'b0', 'type' => 'jet-forms/text-field', 'attrs' => array( 'name' => 'inside' ) ),
					array( 'op' => 'remove_block', 'id' => 'b0' ),
				),
			)
		),
		'invalid plan returns report'
	);
	$codes = array_column( $bad['validation']['errors'], 'code' );
	$check( false === $bad['appliable'] && ! isset( $bad['plan_id'] ), 'invalid plan not appliable' );
	foreach ( array( 'duplicate_field_name', 'missing_setting', 'unsupported_attribute', 'invalid_parent', 'opaque_block' ) as $expected ) {
		$check( in_array( $expected, $codes, true ), "error {$expected} reported" );
	}

	// Stale version at plan and at apply.
	$check( 'version_conflict' === $code( $api->plan( array( 'form_id' => $form_id, 'base_version' => 'v1:stale', 'operations' => array( array( 'op' => 'set_title', 'title' => 'X' ) ) ) ) ), 'stale base_version rejected' );
	$title_plan = $ok( $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'set_title', 'title' => 'Renamed' ) ) ) ), 'title plan' );
	wp_update_post( array( 'ID' => $form_id, 'post_title' => 'Changed by someone else' ) );
	$check( 'version_conflict' === $code( $api->apply( $title_plan['plan_id'], $key() ) ), 'concurrent change rejected at apply' );

	// Open editor blocks apply.
	$spec       = $ok( $api->read( $form_id ), 'read 3' );
	$title_plan = $ok( $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'set_title', 'title' => 'Renamed' ) ) ) ), 'title plan 2' );
	update_post_meta( $form_id, '_edit_lock', time() . ':1' );
	$editor_key = $key();
	$locked = $api->apply( $title_plan['plan_id'], $editor_key );
	$check( 'editor_session_active' === $code( $locked ), 'open editor refuses apply' );
	$check( $locked->get_error_data()['expires_in'] > 0 && 1 === $locked->get_error_data()['user_id'] && false !== strpos( $locked->get_error_message(), 'same plan_id and idempotency_key' ), 'editor error tells who, how long and how to retry' );
	$copy = $api->apply( $title_plan['plan_id'], $key(), 'draft_copy' );
	$check( ! is_wp_error( $copy ) && $copy['draft_copy_of'] === $form_id, 'a draft copy is not blocked by the editor' );
	$created['posts'][] = (int) $copy['form_id'];
	delete_post_meta( $form_id, '_edit_lock' );
	$ok( $api->apply( $title_plan['plan_id'], $editor_key ), 'same key works after the editor closed' );
	$check( 'Renamed' === get_the_title( $form_id ), 'title applied' );

	// A lock held by another connection (another PHP process) makes apply retryable, not fatal.
	$spec       = $ok( $api->read( $form_id ), 'read before lock test' );
	$lock_plan  = $ok( $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'set_title', 'title' => 'Locked out' ) ) ) ), 'lock plan' );
	global $wpdb;
	list( $db_host, $db_port, $db_socket ) = $wpdb->parse_db_host( DB_HOST );
	$other                                 = mysqli_init();
	$check( $other->real_connect( $db_host, DB_USER, DB_PASSWORD, DB_NAME, $db_port ? (int) $db_port : null, $db_socket ), 'second DB connection' );
	$lock_name = 'jfb_form_api_' . get_current_blog_id() . '_' . $form_id;
	$check( '1' === (string) $other->query( "SELECT GET_LOCK('{$lock_name}', 0)" )->fetch_row()[0], 'other connection holds the form lock' );
	$lock_key = $key();
	$locked   = $api->apply( $lock_plan['plan_id'], $lock_key );
	$check( 'lock_unavailable' === $code( $locked ) && true === $locked->get_error_data()['retryable'], 'apply reports lock_unavailable as retryable' );
	$other->query( "SELECT RELEASE_LOCK('{$lock_name}')" );
	$other->close();
	$ok( $api->apply( $lock_plan['plan_id'], $lock_key ), 'same key succeeds after the lock is released' );
	$check( 'Locked out' === get_the_title( $form_id ), 'title applied after retry' );

	// History and restore.
	$versions = $ok( $api->versions( $form_id ), 'versions' );
	$check( count( $versions['versions'] ) >= 3, 'revisions recorded' );
	$with_meta = array_values( array_filter( $versions['versions'], function ( $row ) { return $row['includes_meta']; } ) );
	$oldest    = end( $with_meta );
	$spec      = $ok( $api->read( $form_id ), 'read 4' );
	$restore   = $ok( $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'restore_revision_id' => $oldest['revision_id'] ) ), 'restore plan' );
	$check( true === $restore['appliable'], 'restore appliable' );
	$ok( $api->apply( $restore['plan_id'], $key() ), 'apply restore' );
	$check( 'Form API test' === get_the_title( $form_id ), 'title restored' );
	$restored_actions = json_decode( get_post_meta( $form_id, '_jf_actions', true ), true );
	$check( 1 === count( $restored_actions ), 'actions restored from snapshot' );

	// Interrupted operation is reconciled by the next apply on the same form.
	$spec      = $ok( $api->read( $form_id ), 'read 5' );
	$crash     = $ok( $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'set_title', 'title' => 'Half written' ) ) ) ), 'crash plan' );
	$store     = new Store();
	$crash_key = $key();
	$before    = array(
		'post_title'   => get_the_title( $form_id ),
		'post_content' => get_post_field( 'post_content', $form_id ),
		'meta'         => JFB_Modules\Form_Api\Spec\Model::read_meta( $form_id ),
	);
	$op_id = $store->insert_operation( get_current_user_id(), Applier::key_hash( $crash_key ), $crash['plan_id'], $form_id, array( 'before' => $before ) );
	global $wpdb;
	$wpdb->update( Store::operations_table(), array( 'updated_at' => time() - 600 ), array( 'id' => $op_id ) );
	wp_update_post( array( 'ID' => $form_id, 'post_content' => 'partial' ) ); // simulated half write.
	$check( 'interrupted' === $code( $api->operation_status( $crash_key ) ), 'stale pending reported as interrupted' );
	$check( $before['post_content'] === get_post_field( 'post_content', $form_id ), 'pre-apply state restored' );

	// Abilities and permissions.
	$ability = wp_get_ability( 'jet-form-builder/get-form' );
	$check( $ability instanceof WP_Ability, 'ability registered' );
	$check( 10 === count( JFB_Modules\Form_Api\Abilities\Abilities::names() ), 'ten abilities' );
	$read = $ability->execute( array( 'form_id' => $form_id ) );
	$check( ! is_wp_error( $read ) && $read['form_id'] === $form_id, 'ability executes' );
	$check( is_wp_error( $ability->execute( array( 'form_id' => 'x' ) ) ), 'ability validates input' );

	$editor_id = wp_insert_user( array( 'user_login' => 'jfb_api_editor_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
	$created['users'][] = $editor_id;
	wp_set_current_user( $editor_id );
	$check( is_wp_error( $ability->execute( array( 'form_id' => $form_id ) ) ), 'non-admin denied by ability' );
	$check( 'form_not_found' === $code( $api->read( $form_id ) ), 'non-admin denied by API' );
	$check( 'permission_denied' === $code( $api->plan( array( 'blueprint' => array( 'title' => 'x', 'fields' => array( array( 'type' => 'text', 'name' => 'a' ) ) ) ) ) ), 'non-admin cannot create' );
	wp_set_current_user( (int) $admins[0] );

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
