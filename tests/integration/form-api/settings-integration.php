<?php
/**
 * Form settings (_jf_args, _jf_messages) through set_setting / unset_setting and blueprints.
 *
 * Run: wp eval-file tests/integration/form-api/settings-integration.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$checks = 0;
$posts  = array();

$check = function ( $condition, string $message ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( 'FAILED: ' . $message );
	}
	++$checks;
};

$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ids' ) );
wp_set_current_user( (int) $admins[0] );
$api = jet_form_builder()->form_api();

try {
	$plan = $api->plan(
		array(
			'blueprint' => array(
				'title'    => 'Settings test',
				'fields'   => array( array( 'type' => 'text', 'name' => 'name' ) ),
				'settings' => array(
					'submit_type'      => 'ajax',
					'fields_layout'    => 'row',
					'messages.success' => 'Thanks! We got it.',
				),
			),
		)
	);
	$check( ! is_wp_error( $plan ) && $plan['appliable'], 'settings blueprint plans' );
	$form_id = (int) $api->apply( $plan['plan_id'], 'settings-' . wp_generate_password( 12, false ) )['form_id'];
	$posts[] = $form_id;

	$args     = json_decode( get_post_meta( $form_id, '_jf_args', true ), true );
	$messages = json_decode( get_post_meta( $form_id, '_jf_messages', true ), true );
	$check( 'ajax' === $args['submit_type'] && 'row' === $args['fields_layout'], 'args stored' );
	$check( 'Thanks! We got it.' === $messages['success'], 'message stored' );

	// Unknown keys written by JetFormBuilder itself are preserved.
	$args['vendor_flag'] = 'keep';
	update_post_meta( $form_id, '_jf_args', wp_slash( wp_json_encode( $args ) ) );

	$spec = $api->read( $form_id );
	$check( 'row' === $spec['settings']['fields_layout'] && null === $spec['settings']['required_mark'], 'settings read back' );

	$edit = $api->plan(
		array(
			'form_id'      => $form_id,
			'base_version' => $spec['version'],
			'operations'   => array(
				array( 'op' => 'set_setting', 'key' => 'submit_type', 'value' => 'reload' ),
				array( 'op' => 'unset_setting', 'key' => 'fields_layout' ),
				array( 'op' => 'set_setting', 'key' => 'required_mark', 'value' => '*' ),
			),
		)
	);
	$check( ! is_wp_error( $edit ) && $edit['appliable'], 'settings edit plans' );
	$api->apply( $edit['plan_id'], 'settings-' . wp_generate_password( 12, false ) );
	$args = json_decode( get_post_meta( $form_id, '_jf_args', true ), true );
	$check( 'reload' === $args['submit_type'] && ! isset( $args['fields_layout'] ) && '*' === $args['required_mark'], 'settings updated' );
	$check( 'keep' === $args['vendor_flag'], 'unknown args key preserved' );

	$spec = $api->read( $form_id );
	$bad  = $api->plan(
		array(
			'form_id'      => $form_id,
			'base_version' => $spec['version'],
			'operations'   => array(
				array( 'op' => 'set_setting', 'key' => 'submit_type', 'value' => 'teleport' ),
				array( 'op' => 'set_setting', 'key' => 'vendor_flag', 'value' => 'x' ),
			),
		)
	);
	$codes = array_column( $bad['validation']['errors'], 'code' );
	$check( in_array( 'invalid_value', $codes, true ) && in_array( 'unsupported_setting', $codes, true ), 'invalid value and unknown key rejected' );
	$check( isset( $api->catalog( array( 'settings' ) )['settings']['messages.success'] ), 'settings in catalog' );

	echo "OK: {$checks} checks passed\n";
} catch ( Throwable $error ) {
	echo $error->getMessage(), "\n", $error->getFile(), ':', $error->getLine(), "\n";
	$checks = -1;
} finally {
	foreach ( $posts as $post_id ) {
		foreach ( wp_get_post_revisions( $post_id ) as $revision ) {
			wp_delete_post_revision( $revision->ID );
		}
		wp_delete_post( $post_id, true );
	}
}

if ( $checks < 0 ) {
	exit( 1 );
}
