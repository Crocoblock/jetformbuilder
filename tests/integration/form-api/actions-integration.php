<?php
/**
 * Form API checks for actions (insert_post, redirect_to_page, action conditions) and presets.
 *
 * Run: wp eval-file tests/integration/form-api/actions-integration.php
 * Creates one form and one published page, removes both.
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

$codes = function ( $plan ) {
	return is_wp_error( $plan ) ? array( $plan->get_error_code() ) : array_column( $plan['validation']['errors'], 'code' );
};

$fields = array(
	array( 'type' => 'text', 'name' => 'title', 'label' => 'Title', 'required' => true ),
	array( 'type' => 'textarea', 'name' => 'body', 'label' => 'Body' ),
	array( 'type' => 'email', 'name' => 'email', 'label' => 'Email' ),
	array( 'type' => 'number', 'name' => 'score', 'label' => 'Score' ),
	array( 'type' => 'select', 'name' => 'kind', 'label' => 'Kind', 'options' => array( array( 'value' => 'news', 'label' => 'News' ), array( 'value' => 'tip', 'label' => 'Tip' ) ) ),
);

try {
	$page_id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Form API thanks' ) );
	$posts[] = $page_id;

	$plan = $api->plan(
		array(
			'blueprint' => array(
				'title'   => 'Actions test',
				'fields'  => $fields,
				'actions' => array(
					array(
						'type'               => 'insert_post',
						'post_type'          => 'post',
						'fields_map'         => array( 'title' => 'post_title', 'body' => 'post_content' ),
						'conditions'         => array(
							array( 'field' => 'kind', 'operator' => 'one_of', 'value' => 'news, tip' ),
							array( 'field' => 'score', 'operator' => 'greater', 'value' => '3' ),
						),
						'condition_operator' => 'and',
					),
					array( 'type' => 'redirect_to_page', 'redirect_type' => 'static_page', 'redirect_page' => $page_id ),
				),
				'preset'  => array(
					'source' => 'user',
					'map'    => array( 'email' => 'user_email' ),
				),
			),
		)
	);
	$check( ! is_wp_error( $plan ) && $plan['appliable'], 'actions + preset blueprint: ' . wp_json_encode( is_wp_error( $plan ) ? $plan->get_error_messages() : $plan['validation']['errors'] ) );
	$check( in_array( 'external_effect', $plan['risks'], true ) && ! in_array( 'publishes_content', $plan['risks'], true ), 'insert_post draft is an external effect, not publication' );

	$result  = $api->apply( $plan['plan_id'], 'actions-' . wp_generate_password( 12, false ) );
	$form_id = (int) $result['form_id'];
	$posts[] = $form_id;

	$stored = json_decode( get_post_meta( $form_id, '_jf_actions', true ), true );
	$check( 'draft' === $stored[0]['settings']['insert_post']['post_status'], 'insert_post default status draft' );
	$check( array( 'execute' => true, 'operator' => 'one_of', 'field' => 'kind', 'default' => 'news, tip' ) === $stored[0]['conditions'][0], 'action condition stored in native shape' );
	$check( 'and' === $stored[0]['condition_operator'], 'condition operator stored' );
	$preset = json_decode( get_post_meta( $form_id, '_jf_preset', true ), true );
	$check( array( 'enabled' => true, 'from' => 'user', 'user_from' => 'current_user', 'fields_map' => array( 'email' => array( 'prop' => 'user_email' ) ) ) === $preset, 'preset stored in native shape' );

	$spec = $api->read( $form_id );
	$check( 'user' === $spec['preset']['source'] && 'user_email' === $spec['preset']['map']['email'], 'preset read back' );
	$check( 'greater' === $spec['actions'][0]['conditions'][1]['operator'], 'conditions read back' );
	$check( $api->validate( $form_id )['valid'], 'saved form validates' );

	// Preset "Restrict access": true is the default; an existing false opt-out is shown and kept, never set by the API.
	$preset_with = function ( $restricted ) use ( $form_id, $preset ) {
		$stored = $preset;
		if ( null !== $restricted ) {
			$stored['restricted'] = $restricted;
		}
		update_post_meta( $form_id, '_jf_preset', wp_slash( wp_json_encode( $stored ) ) );
	};
	$set_public = function () use ( $api, $form_id ) {
		$spec = $api->read( $form_id );
		return $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'set_preset', 'preset' => array( 'source' => 'user', 'map' => array( 'email' => 'user_email' ), 'restricted' => false ) ) ) ) );
	};
	$preset_with( true );
	$check( 'user' === ( $api->read( $form_id )['preset']['source'] ?? null ) && ! isset( $api->read( $form_id )['preset']['restricted'] ), 'restricted:true preset is a normal preset' );
	$check( in_array( 'restricted_preset', array_column( $set_public()['validation']['errors'], 'code' ), true ), 'API cannot turn access checks off' );
	$preset_with( false );
	$check( false === ( $api->read( $form_id )['preset']['restricted'] ?? null ), 'existing opt-out shown as restricted:false' );
	$keep = $set_public();
	$check( $keep['appliable'], 're-setting a preset that already opted out is allowed' );
	$api->apply( $keep['plan_id'], 'preset-' . wp_generate_password( 12, false ) );
	$check( false === json_decode( get_post_meta( $form_id, '_jf_preset', true ), true )['restricted'], 'opt-out preserved on rewrite' );
	$preset_with( null );

	// Update conditions (negate), switch to OR, publish → risk; external redirect → risk.
	$edit = $api->plan(
		array(
			'form_id'      => $form_id,
			'base_version' => $spec['version'],
			'operations'   => array(
				array(
					'op'                 => 'update_action',
					'id'                 => 1,
					'settings'           => array( 'post_status' => 'publish' ),
					'conditions'         => array( array( 'field' => 'kind', 'operator' => 'equal', 'value' => 'tip', 'negate' => true ) ),
					'condition_operator' => 'or',
				),
				array( 'op' => 'update_action', 'id' => 2, 'settings' => array( 'redirect_type' => 'custom_url', 'redirect_url' => 'https://example.org/thanks' ) ),
				array( 'op' => 'remove_preset' ),
			),
		)
	);
	$check( ! is_wp_error( $edit ) && $edit['appliable'], 'action edits plan: ' . wp_json_encode( is_wp_error( $edit ) ? $edit->get_error_messages() : $edit['validation']['errors'] ) );
	$check( in_array( 'publishes_content', $edit['risks'], true ) && in_array( 'external_redirect', $edit['risks'], true ), 'publication and external redirect flagged' );
	$api->apply( $edit['plan_id'], 'actions-' . wp_generate_password( 12, false ) );
	$stored = json_decode( get_post_meta( $form_id, '_jf_actions', true ), true );
	$check( false === $stored[0]['conditions'][0]['execute'] && 'or' === $stored[0]['condition_operator'], 'negated condition stored' );
	$check( null === $api->read( $form_id )['preset'], 'preset removed' );

	// Errors.
	$bad = $api->plan(
		array(
			'blueprint' => array(
				'title'   => 'Bad actions',
				'fields'  => array( array( 'type' => 'text', 'name' => 'name', 'default' => 'Anon' ), array( 'type' => 'calculated', 'name' => 'calc', 'calc_formula' => '1' ) ),
				'actions' => array(
					array( 'type' => 'insert_post', 'post_type' => 'attachment', 'fields_map' => array( 'missing' => 'post_title', 'name' => 'post_title' ) ),
					array( 'type' => 'redirect_to_page', 'redirect_type' => 'static_page', 'redirect_page' => 999999999 ),
					array( 'type' => 'save_record', 'conditions' => array( array( 'field' => 'name', 'operator' => 'not_equal', 'value' => 'x' ) ) ),
					array( 'type' => 'send_email', 'mail_to' => 'form', 'from_field' => 'name', 'subject' => 'Hi', 'content' => 'Hi' ),
				),
				'preset'  => array( 'source' => 'user', 'map' => array( 'name' => 'display_name', 'calc' => 'ID' ) ),
			),
		)
	);
	$bad_codes = $codes( $bad );
	foreach ( array( 'invalid_value', 'missing_field_reference', 'duplicate_target', 'default_conflicts_preset', 'invalid_preset_target', 'invalid_field_reference' ) as $code ) {
		$check( in_array( $code, $bad_codes, true ), "error {$code}" );
	}
	$check( 3 <= count( array_keys( $bad_codes, 'invalid_value', true ) ), 'attachment type, missing page and not_equal operator rejected' );

	// Action condition rules by field type and option membership.
	$spec   = $api->read( $form_id );
	$typed  = function ( array $conditions ) use ( $api, $form_id, $spec ) {
		return $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'add_action', 'type' => 'save_record', 'settings' => array(), 'conditions' => $conditions ) ) ) );
	};
	$issue  = function ( $plan, string $code ) {
		return array_values( array_filter( array_merge( $plan['validation']['errors'], $plan['validation']['warnings'] ), function ( $issue ) use ( $code ) {
			return $issue['code'] === $code;
		} ) );
	};
	$wrong = $typed(
		array(
			array( 'field' => 'title', 'operator' => 'greater', 'value' => '3' ),
			array( 'field' => 'kind', 'operator' => 'equal', 'value' => 'blog' ),
			array( 'field' => 'kind', 'operator' => 'one_of', 'value' => 'news, video' ),
		)
	);
	$check( 1 === count( $issue( $wrong, 'incompatible_condition_operator' ) ) && 'error' === $issue( $wrong, 'incompatible_condition_operator' )[0]['severity'], 'greater on a text field rejected' );
	$check( 2 === count( $issue( $wrong, 'unknown_option_value' ) ) && false !== strpos( $issue( $wrong, 'unknown_option_value' )[1]['message'], '"video"' ), 'unknown option values rejected, the missing one named' );
	$right = $typed(
		array(
			array( 'field' => 'score', 'operator' => 'between', 'value' => '1, 5' ),
			array( 'field' => 'kind', 'operator' => 'one_of', 'value' => 'news, tip' ),
			array( 'field' => 'title', 'operator' => 'contain', 'value' => 'urgent' ),
		)
	);
	$check( $right['appliable'] && ! $issue( $right, 'incompatible_condition_operator' ) && ! $issue( $right, 'unknown_option_value' ), 'numeric, option and contain conditions accepted' );

	// Replacing options orphans the existing "news, tip" condition: a warning, not a block.
	$orphan = $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'update_block', 'id' => 'name:kind', 'attrs' => array( 'field_options' => array( array( 'value' => 'news', 'label' => 'News' ), array( 'value' => 'guide', 'label' => 'Guide' ) ) ) ) ) ) );
	$check( $orphan['appliable'] && 1 === count( $issue( $orphan, 'unknown_option_value' ) ) && 'warning' === $issue( $orphan, 'unknown_option_value' )[0]['severity'], 'replacing options warns about the orphaned condition' );

	// Checkbox values are lists: equal never matches.
	$boxes = $api->plan(
		array(
			'blueprint' => array(
				'title'   => 'Checkbox conditions',
				'fields'  => array(
					array( 'type' => 'checkbox', 'name' => 'topics', 'label' => 'Topics', 'options' => array( array( 'value' => '1', 'label' => 'One' ), array( 'value' => '2', 'label' => 'Two' ) ) ),
					array( 'type' => 'radio', 'name' => 'size', 'label' => 'Size', 'options' => array( array( 'value' => '10', 'label' => 'S' ), array( 'value' => '20', 'label' => 'L' ) ) ),
				),
				'actions' => array(
					array( 'type' => 'save_record', 'conditions' => array( array( 'field' => 'topics', 'operator' => 'equal', 'value' => '1' ), array( 'field' => 'size', 'operator' => 'greater', 'value' => '15' ) ) ),
				),
			),
		)
	);
	$check( 1 === count( $issue( $boxes, 'incompatible_condition_operator' ) ) && 'actions[1].conditions[0].operator' === $issue( $boxes, 'incompatible_condition_operator' )[0]['path'], 'checkbox equal rejected; greater on numeric radio options accepted' );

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
