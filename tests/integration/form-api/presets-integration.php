<?php
/**
 * Form API checks for presets with an ID from the URL (user, term, form record), the
 * plan explanation and the native access checks at render time.
 *
 * Run: wp eval-file tests/integration/form-api/presets-integration.php
 */

use Jet_Form_Builder\Classes\Http\Http_Tools;
use Jet_Form_Builder\Presets\Preset_Manager;

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$checks  = 0;
$created = array(
	'posts'   => array(),
	'users'   => array(),
	'records' => array(),
);

$check = function ( $condition, string $message ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( 'FAILED: ' . $message );
	}
	++$checks;
};

$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ids' ) );
$admin  = (int) $admins[0];
wp_set_current_user( $admin );
$api   = jet_form_builder()->form_api();
$codes = function ( $plan ) {
	return is_wp_error( $plan ) ? array( $plan->get_error_code() ) : array_column( array_merge( $plan['validation']['errors'], $plan['validation']['warnings'] ), 'code' );
};
$key   = function () {
	return 'preset-' . wp_generate_password( 16, false );
};
$set   = function ( int $form_id, array $preset ) use ( $api ) {
	$spec = $api->read( $form_id );

	return $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'set_preset', 'preset' => $preset ) ) ) );
};
$stored = function ( int $form_id ) {
	return json_decode( (string) get_post_meta( $form_id, '_jf_preset', true ), true );
};
// Value JetFormBuilder itself resolves for a field, as a given user, with given GET parameters.
$resolve = function ( int $form_id, string $field, int $user_id, array $get ) {
	wp_set_current_user( $user_id );
	$_GET     = $get;
	$_REQUEST = $get;
	$query    = new ReflectionProperty( Http_Tools::class, 'query' );
	$query->setAccessible( true );
	$query->setValue( null, null );

	$value = Preset_Manager::instance()->set_form_id( $form_id )->get_field_value( array( 'name' => $field, 'type' => 'text-field' ) );

	$_GET     = array();
	$_REQUEST = array();
	$query->setValue( null, null );

	return $value;
};

try {
	$plan    = $api->plan(
		array(
			'blueprint' => array(
				'title'  => 'Presets test',
				'fields' => array(
					array( 'type' => 'email', 'name' => 'email', 'label' => 'Email' ),
					array( 'type' => 'text', 'name' => 'nickname', 'label' => 'Name' ),
				),
			),
		)
	);
	$form_id            = (int) $api->apply( $plan['plan_id'], $key() )['form_id'];
	$created['posts'][] = $form_id;

	$alice = wp_insert_user( array( 'user_login' => 'jfb_preset_a_' . wp_generate_password( 6, false ), 'user_email' => 'alice-' . wp_generate_password( 6, false ) . '@example.test', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	$bob   = wp_insert_user( array( 'user_login' => 'jfb_preset_b_' . wp_generate_password( 6, false ), 'user_email' => 'bob-' . wp_generate_password( 6, false ) . '@example.test', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	$created['users'] = array( $alice, $bob );
	$alice_email      = get_userdata( $alice )->user_email;

	// User from the URL.
	$user = $set( $form_id, array( 'source' => 'user', 'from' => 'query_var', 'query_var' => 'uid', 'map' => array( 'email' => 'user_email' ) ) );
	$check( ! is_wp_error( $user ) && $user['appliable'], 'user query_var preset plans: ' . wp_json_encode( $codes( $user ) ) );
	$check( in_array( 'preset_from_url', $user['risks'], true ) && ! in_array( 'preset_access_check_off', $user['risks'], true ), 'risk preset_from_url' );
	$explain = $user['preset_explanation'] ?? array();
	$check( 'on' === ( $explain['access_check'] ?? null ) && array( 'email ← user_email' ) === ( $explain['fields'] ?? null ), 'explanation: access on, field map' );
	$check( false !== strpos( $explain['summary'], '?uid=' ) && false !== strpos( implode( ' ', $explain['check_by_hand'] ), 'private window' ), 'explanation: URL parameter and manual checks' );
	$api->apply( $user['plan_id'], $key() );
	$check( array( 'enabled' => true, 'from' => 'user', 'user_from' => 'query_var', 'fields_map' => array( 'email' => array( 'prop' => 'user_email' ) ), 'query_var' => 'uid' ) === $stored( $form_id ), 'user preset stored natively' );
	$check( 'query_var' === ( $api->read( $form_id )['preset']['from'] ?? null ), 'user preset read back' );

	$check( $alice_email === $resolve( $form_id, 'email', $admin, array( 'uid' => $alice ) ), 'runtime: administrator gets the user from the URL' );
	$check( $alice_email === $resolve( $form_id, 'email', $alice, array( 'uid' => $alice ) ), 'runtime: the user gets their own data' );
	$check( '' === $resolve( $form_id, 'email', $bob, array( 'uid' => $alice ) ), 'runtime: another subscriber gets nothing' );
	$check( '' === $resolve( $form_id, 'email', 0, array( 'uid' => $alice ) ), 'runtime: a guest gets nothing' );
	wp_set_current_user( $admin );

	// Property kinds must fit the target field (P-02).
	$mismatch = $set( $form_id, array( 'source' => 'user', 'map' => array( 'nickname' => 'user_email', 'email' => 'display_name' ) ) );
	$targets  = array_values( array_filter( $mismatch['validation']['errors'], function ( $issue ) {
		return 'invalid_preset_target' === $issue['code'];
	} ) );
	$check( 2 === count( $targets ) && false !== strpos( $targets[0]['message'], 'text email' ), 'email into a text field and a name into an email field rejected, allowed targets named: ' . wp_json_encode( $targets ) );
	$check( $set( $form_id, array( 'source' => 'post', 'map' => array( 'nickname' => 'post_title' ) ) )['appliable'], 'post title into a text field accepted' );
	wp_set_current_user( $admin );

	// Queried user (author archive).
	$queried = $set( $form_id, array( 'source' => 'user', 'from' => 'queried_user', 'map' => array( 'nickname' => 'display_name' ) ) );
	$check( $queried['appliable'] && ! in_array( 'preset_from_url', $queried['risks'], true ), 'queried_user preset without URL risk' );

	// Term from the URL needs a registered taxonomy.
	$term = $set( $form_id, array( 'source' => 'term', 'from' => 'query_var', 'query_var' => 'cat_id', 'taxonomy' => 'category', 'map' => array( 'nickname' => 'name' ) ) );
	$check( $term['appliable'] && in_array( 'preset_from_url', $term['risks'], true ), 'term query_var preset plans' );
	$check( false !== strpos( $term['preset_explanation']['who_sees'], '"category"' ), 'term explanation names the taxonomy' );
	$api->apply( $term['plan_id'], $key() );
	$check( 'category' === ( $stored( $form_id )['term_taxonomy'] ?? null ) && 'query_var' === $stored( $form_id )['term_from'], 'term preset stored natively' );
	$check( 'category' === ( $api->read( $form_id )['preset']['taxonomy'] ?? null ), 'term taxonomy read back' );
	$check( in_array( 'invalid_value', $codes( $set( $form_id, array( 'source' => 'term', 'from' => 'query_var', 'query_var' => 'cat_id', 'map' => array( 'nickname' => 'name' ) ) ) ), true ), 'term from URL without taxonomy rejected' );
	$check( in_array( 'invalid_value', $codes( $set( $form_id, array( 'source' => 'term', 'from' => 'query_var', 'query_var' => 'cat_id', 'taxonomy' => 'no_such_tax', 'map' => array( 'nickname' => 'name' ) ) ) ), true ), 'unknown taxonomy rejected' );
	$check( in_array( 'invalid_value', $codes( $set( $form_id, array( 'source' => 'post', 'from' => 'current_post', 'query_var' => 'pid', 'map' => array( 'nickname' => 'post_title' ) ) ) ), true ), 'query_var without from: query_var rejected' );

	// Form record.
	$record = $set( $form_id, array( 'source' => 'form_record', 'query_var' => 'record' ) );
	$check( $record['appliable'] && in_array( 'preset_without_records', $codes( $record ), true ), 'form record preset warns when the form saves no records: ' . wp_json_encode( is_wp_error( $record ) ? $record->get_error_messages() : $record['validation'] ) );
	$check( false !== strpos( implode( ' ', $record['preset_explanation']['dangers'] ), 'matched by name' ), 'record explanation: matched by name' );
	$check( in_array( 'invalid_value', $codes( $set( $form_id, array( 'source' => 'form_record', 'query_var' => 'record', 'map' => array( 'email' => 'email' ) ) ) ), true ), 'form record with a map rejected' );
	$spec  = $api->read( $form_id );
	$both  = $api->plan(
		array(
			'form_id'      => $form_id,
			'base_version' => $spec['version'],
			'operations'   => array(
				array( 'op' => 'add_action', 'type' => 'save_record', 'settings' => array() ),
				array( 'op' => 'set_preset', 'preset' => array( 'source' => 'form_record', 'query_var' => 'record' ) ),
			),
		)
	);
	$check( $both['appliable'] && ! in_array( 'preset_without_records', $codes( $both ), true ), 'no warning with Save Form Record: ' . wp_json_encode( $codes( $both ) ) );
	$api->apply( $both['plan_id'], $key() );
	$check( array( 'enabled' => true, 'from' => 'form_record', 'record_query_var' => 'record' ) === $stored( $form_id ), 'form record preset stored natively' );
	$check( array( 'source' => 'form_record', 'from' => 'query_var', 'query_var' => 'record' ) === $api->read( $form_id )['preset'], 'form record preset read back' );

	global $wpdb;
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'jet_fb_records' ) ) ) {
		$now = current_time( 'mysql' );
		$wpdb->insert( $wpdb->prefix . 'jet_fb_records', array( 'form_id' => $form_id, 'user_id' => $alice, 'from_content_id' => 0, 'from_content_type' => 'post', 'status' => 'success', 'created_at' => $now ) );
		$record_id            = (int) $wpdb->insert_id;
		$created['records'][] = $record_id;
		$wpdb->insert( $wpdb->prefix . 'jet_fb_records_fields', array( 'record_id' => $record_id, 'field_name' => 'email', 'field_value' => 'saved@example.test', 'field_type' => 'text-field', 'field_attrs' => '{}' ) );

		$check( 'saved@example.test' === $resolve( $form_id, 'email', $admin, array( 'record' => $record_id ) ), 'runtime: administrator gets the record' );
		$check( 'saved@example.test' === $resolve( $form_id, 'email', $alice, array( 'record' => $record_id ) ), 'runtime: the author of the record gets it' );
		$check( '' === $resolve( $form_id, 'email', $bob, array( 'record' => $record_id ) ), 'runtime: another subscriber gets nothing' );
		$check( '' === $resolve( $form_id, 'email', 0, array( 'record' => $record_id ) ), 'runtime: a guest gets nothing' );
		wp_set_current_user( $admin );
	}

	// An existing opt-out is reported loudly and kept.
	$opted                 = $stored( $form_id );
	$opted['restricted']   = false;
	update_post_meta( $form_id, '_jf_preset', wp_slash( wp_json_encode( $opted ) ) );
	$keep = $set( $form_id, array( 'source' => 'form_record', 'query_var' => 'rid', 'restricted' => false ) );
	$check( $keep['appliable'] && in_array( 'preset_access_check_off', $keep['risks'], true ), 'kept opt-out reported as a risk' );
	$check( 'off' === $keep['preset_explanation']['access_check'] && 'Everyone who opens the page.' === $keep['preset_explanation']['who_sees'], 'explanation: access off, everyone sees' );

	// Removing the preset is explained too.
	$spec   = $api->read( $form_id );
	$remove = $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'remove_preset' ) ) ) );
	$check( 0 === strpos( $remove['preset_explanation']['summary'] ?? '', 'No preset' ), 'remove_preset explained' );

	// Plans without a preset change carry no explanation.
	$title = $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'set_title', 'title' => 'Presets test 2' ) ) ) );
	$check( ! isset( $title['preset_explanation'] ), 'no explanation without a preset change' );

	echo "OK: {$checks} checks passed\n";
} catch ( Throwable $error ) {
	echo $error->getMessage(), "\n", $error->getFile(), ':', $error->getLine(), "\n";
	$checks = -1;
} finally {
	wp_set_current_user( $admin );
	global $wpdb;
	foreach ( $created['records'] as $record_id ) {
		$wpdb->delete( $wpdb->prefix . 'jet_fb_records_fields', array( 'record_id' => $record_id ) );
		$wpdb->delete( $wpdb->prefix . 'jet_fb_records', array( 'id' => $record_id ) );
	}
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
