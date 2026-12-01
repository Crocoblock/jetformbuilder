<?php
/**
 * rename_field: every rewritable reference is updated; opaque references block the rename.
 *
 * Run: wp eval-file tests/integration/form-api/rename-integration.php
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
				'title'   => 'Rename test',
				'fields'  => array(
					array( 'type' => 'number', 'name' => 'qty', 'label' => 'Qty' ),
					array( 'type' => 'email', 'name' => 'email', 'label' => 'Email' ),
					array( 'type' => 'calculated', 'name' => 'total', 'calc_formula' => '%qty% * 2 + %qty%' ),
					array(
						'type'       => 'conditional',
						'conditions' => array(
							array( 'field' => 'qty', 'operator' => 'greater', 'value' => '1' ),
							array( 'field' => 'total', 'operator' => 'not_equal', 'value' => '%qty%' ),
						),
						'fields'     => array( array( 'type' => 'text', 'name' => 'note' ) ),
					),
					array(
						'type'   => 'repeater',
						'name'   => 'rows',
						'fields' => array(
							array( 'type' => 'number', 'name' => 'row_qty' ),
							array( 'type' => 'calculated', 'name' => 'row_total', 'calc_formula' => '%row_qty% * %qty%' ),
						),
					),
					array(
						'type'   => 'repeater',
						'name'   => 'shadow',
						'fields' => array(
							array( 'type' => 'number', 'name' => 'qty' ),
							array( 'type' => 'calculated', 'name' => 'inner', 'calc_formula' => '%qty% + 1' ),
						),
					),
				),
				'actions' => array(
					array(
						'type'       => 'send_email',
						'mail_to'    => 'form',
						'from_field' => 'email',
						'subject'    => 'Order of %qty%',
						'content'    => 'Qty: %qty%',
						'conditions' => array( array( 'field' => 'qty', 'operator' => 'greater', 'value' => '0' ) ),
					),
					array( 'type' => 'insert_post', 'fields_map' => array( 'email' => 'post_title' ) ),
				),
				'preset'  => array( 'source' => 'user', 'map' => array( 'email' => 'user_email' ) ),
			),
		)
	);
	$check( ! is_wp_error( $plan ) && $plan['appliable'], 'setup plan: ' . wp_json_encode( is_wp_error( $plan ) ? $plan->get_error_messages() : $plan['validation']['errors'] ) );
	$form_id = (int) $api->apply( $plan['plan_id'], 'rename-' . wp_generate_password( 12, false ) )['form_id'];
	$posts[] = $form_id;

	$spec   = $api->read( $form_id );
	$rename = $api->plan(
		array(
			'form_id'      => $form_id,
			'base_version' => $spec['version'],
			'operations'   => array(
				array( 'op' => 'rename_field', 'id' => 'name:qty', 'name' => 'quantity' ),
				array( 'op' => 'rename_field', 'id' => 'name:email', 'name' => 'contact_email' ),
			),
		)
	);
	$check( ! is_wp_error( $rename ) && $rename['appliable'], 'rename plan: ' . wp_json_encode( is_wp_error( $rename ) ? $rename->get_error_messages() : $rename['validation']['errors'] ) );
	$api->apply( $rename['plan_id'], 'rename-' . wp_generate_password( 12, false ) );

	$content = get_post_field( 'post_content', $form_id );
	$actions = json_decode( get_post_meta( $form_id, '_jf_actions', true ), true );
	$preset  = json_decode( get_post_meta( $form_id, '_jf_preset', true ), true );

	$check( false !== strpos( $content, '"calc_formula":"%quantity% * 2 + %quantity%"' ), 'root formula rewritten (all occurrences)' );
	$check( false !== strpos( $content, '"field":"quantity"' ), 'conditional block condition rewritten' );
	$check( false !== strpos( $content, '"value":"%quantity%"' ), 'conditional block %field% value rewritten' );
	$check( false !== strpos( $content, '"calc_formula":"%row_qty% * %quantity%"' ), 'repeater formula referencing the root field rewritten' );
	$check( false !== strpos( $content, '"calc_formula":"%qty% + 1"' ), 'shadowing repeater field left alone' );
	$check( 'contact_email' === $actions[0]['settings']['send_email']['from_field'], 'email recipient field rewritten' );
	$check( 'Order of %quantity%' === $actions[0]['settings']['send_email']['subject'] && 'Qty: %quantity%' === $actions[0]['settings']['send_email']['content'], 'email macros rewritten' );
	$check( 'quantity' === $actions[0]['conditions'][0]['field'], 'action condition rewritten' );
	$check( array( 'contact_email' => 'post_title' ) === $actions[1]['settings']['insert_post']['fields_map'], 'insert_post field map rewritten' );
	$check( array( 'contact_email' => array( 'prop' => 'user_email' ) ) === $preset['fields_map'], 'preset map rewritten' );
	$check( $api->validate( $form_id )['valid'], 'form valid after rename' );

	// A reference the API cannot rewrite blocks the rename.
	$opaque = '<!-- wp:jet-forms/hidden-field {"name":"copy","field_value":"manual_input","hidden_value_field":"quantity","vendor_ref":"%quantity%"} /-->';
	wp_update_post( wp_slash( array( 'ID' => $form_id, 'post_content' => $opaque . "\n\n" . $content ) ) );
	$spec    = $api->read( $form_id );
	$blocked = $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'rename_field', 'id' => 'name:quantity', 'name' => 'amount' ) ) ) );
	$codes   = array_column( $blocked['validation']['errors'], 'code' );
	$check( in_array( 'reference_in_opaque_content', $codes, true ), 'opaque reference blocks rename' );

	$duplicate = $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'rename_field', 'id' => 'name:contact_email', 'name' => 'quantity' ) ) ) );
	$check( in_array( 'duplicate_field_name', array_column( $duplicate['validation']['errors'], 'code' ), true ), 'rename to an existing name rejected' );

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
