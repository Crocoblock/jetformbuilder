<?php
/**
 * Form API checks for published forms: the explicit apply target, draft copies and moving a
 * reviewed copy back into the form (promote).
 *
 * Run: wp eval-file tests/integration/form-api/live-edit-integration.php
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
$api  = jet_form_builder()->form_api();
$code = function ( $result ) {
	return is_wp_error( $result ) ? $result->get_error_code() : null;
};
$key  = function () {
	return 'live-' . wp_generate_password( 16, false );
};
$edit = function ( int $form_id, array $operations ) use ( $api ) {
	$spec = $api->read( $form_id );

	return $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => $operations ) );
};
$names = function ( int $form_id ) {
	$found = array();
	foreach ( parse_blocks( get_post_field( 'post_content', $form_id ) ) as $block ) {
		if ( isset( $block['attrs']['name'] ) ) {
			$found[] = $block['attrs']['name'];
		}
	}
	return $found;
};

try {
	$plan    = $api->plan(
		array(
			'blueprint' => array(
				'title'   => 'Live edit test',
				'fields'  => array( array( 'type' => 'text', 'name' => 'first', 'label' => 'First' ) ),
				'actions' => array( array( 'type' => 'save_record' ) ),
			),
		)
	);
	$form_id = (int) $api->apply( $plan['plan_id'], $key() )['form_id'];
	$posts[] = $form_id;

	// A draft needs no target.
	$draft_plan = $edit( $form_id, array( array( 'op' => 'update_block', 'id' => 'name:first', 'attrs' => array( 'label' => 'First name' ) ) ) );
	$check( ! isset( $draft_plan['apply_targets'] ) && ! in_array( 'changes_live_form', $draft_plan['risks'], true ), 'draft plan has no apply targets' );
	$check( 'committed' === ( $api->apply( $draft_plan['plan_id'], $key() )['status'] ?? null ), 'draft plan applies without a target' );

	wp_update_post( array( 'ID' => $form_id, 'post_status' => 'publish' ) );
	$published = $api->read( $form_id );

	// A published form needs an explicit choice.
	$live_plan = $edit(
		$form_id,
		array(
			array( 'op' => 'set_title', 'title' => 'Live edit test v2' ),
			array( 'op' => 'add_block', 'type' => 'jet-forms/text-field', 'attrs' => array( 'name' => 'second', 'label' => 'Second' ) ),
		)
	);
	$check( array( 'live', 'draft_copy' ) === ( $live_plan['apply_targets'] ?? null ), 'live plan lists both targets' );
	$retry_key = $key();
	$refused   = $api->apply( $live_plan['plan_id'], $retry_key );
	$check( 'live_form_choice_required' === $code( $refused ) && array( 'live', 'draft_copy' ) === ( $refused->get_error_data()['targets'] ?? null ), 'apply without target refused with the choices' );
	$check( 'invalid_input' === $code( $api->apply( $live_plan['plan_id'], $key(), 'publish' ) ), 'unknown target rejected' );
	$check( $published['version'] === $api->read( $form_id )['version'], 'refused apply changed nothing' );

	// Draft copy: the form stays as it is.
	$copied  = $api->apply( $live_plan['plan_id'], $retry_key, 'draft_copy' ); // The refused key was not consumed.
	$copy_id = (int) ( $copied['form_id'] ?? 0 );
	$posts[] = $copy_id;
	$check( 'committed' === ( $copied['status'] ?? null ) && $copy_id && $copy_id !== $form_id && $form_id === ( $copied['draft_copy_of'] ?? null ), 'draft copy created: ' . wp_json_encode( $copied ) );
	$check( false !== strpos( (string) ( $copied['editor_url'] ?? '' ), 'post=' . $copy_id ), 'draft copy has its editor link' );
	$check( $copied === $api->apply( $live_plan['plan_id'], $retry_key, 'draft_copy' ), 'same key returns the same copy' );
	$check( $published['version'] === $api->read( $form_id )['version'] && 'publish' === get_post_status( $form_id ), 'original untouched and published' );
	$check( 'draft' === get_post_status( $copy_id ) && 'Live edit test v2 (draft copy)' === get_the_title( $copy_id ), 'copy is a draft with a marked title' );
	$check( array( 'first', 'second' ) === $names( $copy_id ) && array( 'first' ) === $names( $form_id ), 'copy holds the change' );
	$check( get_post_meta( $form_id, '_jf_actions', true ) === get_post_meta( $copy_id, '_jf_actions', true ), 'form settings copied' );
	$check( $form_id === ( $api->read( $copy_id )['draft_copy_of'] ?? null ), 'read marks the copy' );
	$listed = wp_list_pluck( $api->list_forms( array( 'search' => 'Live edit test' ) )['forms'], 'draft_copy_of', 'form_id' );
	$check( $form_id === ( $listed[ $copy_id ] ?? null ) && ! isset( $listed[ $form_id ] ), 'list-forms marks the copy' );

	// The copy is a draft, so it can be refined without a target.
	$refine = $edit( $copy_id, array( array( 'op' => 'add_block', 'type' => 'jet-forms/text-field', 'attrs' => array( 'name' => 'third', 'label' => 'Third' ) ) ) );
	$check( 'committed' === ( $api->apply( $refine['plan_id'], $key() )['status'] ?? null ), 'copy refined' );

	// Guards of promote.
	$spec = $api->read( $form_id );
	$check( 'draft_not_found' === $code( $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'promote_draft_id' => $form_id ) ) ), 'a form that is not a copy cannot be promoted' );
	$check( 'invalid_input' === $code( $api->plan( array( 'promote_draft_id' => $copy_id ) ) ), 'promote needs the original form' );

	// Promote: the copy replaces the form's content under the same ID.
	$promote = $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'promote_draft_id' => $copy_id ) );
	$check( ! is_wp_error( $promote ) && $promote['appliable'] && 'promote' === $promote['kind'], 'promote plan: ' . wp_json_encode( is_wp_error( $promote ) ? $promote->get_error_messages() : $promote['validation'] ) );
	$check( array( 'live' ) === ( $promote['apply_targets'] ?? null ) && in_array( 'changes_live_form', $promote['risks'], true ), 'promote of a published form offers only live' );
	$check( 'Live edit test v2' === $promote['result']['title'], 'promote restores the original title' );
	$check( 'live_form_choice_required' === $code( $api->apply( $promote['plan_id'], $key() ) ), 'promote needs the live target' );
	$check( 'invalid_input' === $code( $api->apply( $promote['plan_id'], $key(), 'draft_copy' ) ), 'promote cannot make another copy' );
	$moved = $api->apply( $promote['plan_id'], $key(), 'live' );
	$check( 'committed' === ( $moved['status'] ?? null ) && $form_id === $moved['form_id'] && $copy_id === ( $moved['draft_copy_trashed'] ?? null ), 'promote committed: ' . wp_json_encode( $moved ) );
	$check( array( 'first', 'second', 'third' ) === $names( $form_id ) && 'Live edit test v2' === get_the_title( $form_id ) && 'publish' === get_post_status( $form_id ), 'form holds the copy, keeps its status' );
	$check( 'trash' === get_post_status( $copy_id ), 'copy in the trash' );
	$check( ! empty( $moved['previous_revision_id'] ) && 'Live edit test' === get_post( $moved['previous_revision_id'] )->post_title, 'previous state kept as a revision' );
	$check( $api->validate( $form_id )['valid'], 'promoted form validates' );

	// The form changed after the copy was made: promote refused.
	$second  = $edit( $form_id, array( array( 'op' => 'remove_block', 'id' => 'name:third' ) ) );
	$copy2   = (int) $api->apply( $second['plan_id'], $key(), 'draft_copy' )['form_id'];
	$posts[] = $copy2;
	$direct  = $edit( $form_id, array( array( 'op' => 'set_title', 'title' => 'Changed meanwhile' ) ) );
	$api->apply( $direct['plan_id'], $key(), 'live' );
	$spec = $api->read( $form_id );
	$check( 'draft_outdated' === $code( $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'promote_draft_id' => $copy2 ) ) ), 'outdated copy cannot be promoted' );

	// The copy changed between planning and apply.
	$third   = $edit( $form_id, array( array( 'op' => 'remove_block', 'id' => 'name:third' ) ) );
	$copy3   = (int) $api->apply( $third['plan_id'], $key(), 'draft_copy' )['form_id'];
	$posts[] = $copy3;
	$spec    = $api->read( $form_id );
	$late    = $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'promote_draft_id' => $copy3 ) );
	wp_update_post( array( 'ID' => $copy3, 'post_title' => 'Edited by hand (draft copy)' ) );
	$check( 'version_conflict' === $code( $api->apply( $late['plan_id'], $key(), 'live' ) ), 'copy edited after planning: version_conflict' );
	$check( 'Changed meanwhile' === get_the_title( $form_id ) && 'draft' === get_post_status( $copy3 ), 'nothing moved' );

	// Restore on a published form is live too.
	$versions = $api->versions( $form_id )['versions'];
	$restore  = $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'restore_revision_id' => $versions[ count( $versions ) - 1 ]['revision_id'] ) );
	$check( in_array( 'changes_live_form', $restore['risks'], true ) && array( 'live', 'draft_copy' ) === ( $restore['apply_targets'] ?? null ), 'restore of a published form needs a target' );

	$check( 'confirm' === $api->capabilities()['features']['live_edit'], 'capabilities advertise the confirmation' );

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
