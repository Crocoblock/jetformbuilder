<?php
/**
 * Form API checks for the site reference (get-site-schema) and presets that read meta
 * (meta:<key>) or post terms (terms:<taxonomy>), including the value JetFormBuilder
 * itself puts into the field at render time.
 *
 * Run: wp eval-file tests/integration/form-api/site-schema-integration.php
 */

use Jet_Form_Builder\Classes\Http\Http_Tools;
use Jet_Form_Builder\Presets\Preset_Manager;
use JFB_Modules\Form_Api\Abilities\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$checks  = 0;
$created = array(
	'posts' => array(),
	'users' => array(),
	'terms' => array(),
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
$api    = jet_form_builder()->form_api();
$suffix = strtolower( wp_generate_password( 6, false ) );
$codes  = function ( $plan ) {
	return is_wp_error( $plan ) ? array( $plan->get_error_code() ) : array_column( array_merge( $plan['validation']['errors'], $plan['validation']['warnings'] ), 'code' );
};
$key    = function () {
	return 'schema-' . wp_generate_password( 16, false );
};
$set    = function ( int $form_id, array $preset ) use ( $api ) {
	$spec = $api->read( $form_id );

	return $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'set_preset', 'preset' => $preset ) ) ) );
};
$stored = function ( int $form_id ) {
	return json_decode( (string) get_post_meta( $form_id, '_jf_preset', true ), true );
};
$keys   = function ( array $list ) {
	return array_column( $list, 'source', 'key' );
};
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

register_post_meta( 'page', "jfb_reg_{$suffix}", array( 'single' => true, 'type' => 'string', 'description' => 'Registered test key' ) );

try {
	// The ability exists and is in the list the MCP server exposes.
	$check( in_array( 'jet-form-builder/get-site-schema', Abilities::names(), true ) && wp_get_ability( 'jet-form-builder/get-site-schema' ), 'ability registered and listed' );
	$check( true === ( $api->capabilities()['features']['site_schema'] ?? null ) && true === ( $api->capabilities()['features']['preset_meta'] ?? null ), 'capabilities announce site_schema and preset_meta' );

	// Content with meta: one registered key, one in use, one private-looking, one protected.
	$page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => "JFB schema page {$suffix}" ) );
	$created['posts'][] = $page;
	update_post_meta( $page, "jfb_used_{$suffix}", 'VALUE-POST-' . $suffix );
	update_post_meta( $page, "jfb_api_token_{$suffix}", 'TOKEN-' . $suffix );
	update_post_meta( $page, "_jfb_hidden_{$suffix}", 'HIDDEN-' . $suffix );
	$draft = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => "JFB schema draft {$suffix}" ) );
	$created['posts'][] = $draft;

	$term = wp_insert_term( "JFB schema term {$suffix}", 'category' );
	$term = (int) $term['term_id'];
	$created['terms'][] = $term;
	update_term_meta( $term, "jfb_term_{$suffix}", 'VALUE-TERM-' . $suffix );

	$alice = wp_insert_user( array( 'user_login' => 'jfb_schema_a_' . $suffix, 'user_email' => "a-{$suffix}@example.test", 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	$bob   = wp_insert_user( array( 'user_login' => 'jfb_schema_b_' . $suffix, 'user_email' => "b-{$suffix}@example.test", 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	$created['users'] = array( $alice, $bob );
	update_user_meta( $alice, "jfb_city_{$suffix}", 'VALUE-USER-' . $suffix );
	update_user_meta( $alice, "jfb_card_last4_{$suffix}", '4242' );

	$schema = $api->site_schema( array() );
	$check( ! is_wp_error( $schema ), 'schema returned' );
	$types = array_column( $schema['post_types'], null, 'name' );
	$check( isset( $types['page'] ) && ! isset( $types['attachment'] ) && ! isset( $types['jet-form-builder'] ), 'public post types listed without attachments and forms' );
	$page_keys = $keys( $types['page']['meta'] );
	$check( 'registered' === ( $page_keys[ "jfb_reg_{$suffix}" ] ?? null ), 'registered page meta listed' );
	$check( 'in_use' === ( $page_keys[ "jfb_used_{$suffix}" ] ?? null ), 'meta in use listed' );
	$check( ! isset( $page_keys[ "jfb_api_token_{$suffix}" ] ) && ! isset( $page_keys[ "_jfb_hidden_{$suffix}" ] ), 'private-looking and protected keys not listed' );
	$check( in_array( 'category', $types['post']['taxonomies'] ?? array(), true ), 'post type lists its taxonomies' );
	$taxonomies = array_column( $schema['taxonomies'], null, 'name' );
	$check( 'in_use' === ( $keys( $taxonomies['category']['meta'] )[ "jfb_term_{$suffix}" ] ?? null ) && ! isset( $taxonomies['post_format'] ), 'term meta listed, post_format hidden' );
	$user_keys = $keys( $schema['user']['meta'] );
	$check( isset( $user_keys[ "jfb_city_{$suffix}" ] ) && ! isset( $user_keys[ "jfb_card_last4_{$suffix}" ] ), 'user meta listed, card data hidden' );
	$check( ! isset( $user_keys['session_tokens'] ) && ! isset( $user_keys[ $GLOBALS['wpdb']->prefix . 'capabilities' ] ) && ! isset( $user_keys['rich_editing'] ), 'user internals not listed' );
	$json = wp_json_encode( $schema );
	$check( false === strpos( $json, 'VALUE-' ) && false === strpos( $json, 'TOKEN-' ), 'no stored values in the output' );

	$only = $api->site_schema( array( 'sections' => array( 'post_types' ), 'post_type' => 'page' ) );
	$check( array( 'page' ) === array_column( $only['post_types'], 'name' ) && ! isset( $only['taxonomies'] ) && ! isset( $only['user'] ), 'narrowed to one post type' );
	$check( 'invalid_input' === $api->site_schema( array( 'post_type' => 'jet-form-builder' ) )->get_error_code(), 'forms are not a schema post type' );

	// Find by title: published only.
	$found = $api->site_schema( array( 'find' => array( 'in' => 'page', 'search' => "JFB schema {$suffix}" ) ) );
	$check( array( $page ) === array_column( $found['found']['items'], 'id' ) && ! isset( $found['post_types'] ), 'find returns the published page only' );
	$found = $api->site_schema( array( 'find' => array( 'in' => 'category', 'search' => "JFB schema term {$suffix}" ) ) );
	$check( array( $term ) === array_column( $found['found']['items'], 'id' ) && 'term' === $found['found']['kind'], 'find returns the term' );
	$check( 'invalid_input' === $api->site_schema( array( 'find' => array( 'in' => 'jet-form-builder' ) ) )->get_error_code(), 'find in forms refused' );

	wp_set_current_user( $alice );
	$check( 'permission_denied' === $api->site_schema( array() )->get_error_code(), 'subscriber refused' );
	$check( true !== wp_get_ability( 'jet-form-builder/get-site-schema' )->check_permissions( array() ), 'ability permission refused for a subscriber' );
	wp_set_current_user( $admin );

	// Presets with meta.
	$plan    = $api->plan(
		array(
			'blueprint' => array(
				'title'  => 'Site schema test',
				'fields' => array(
					array( 'type' => 'text', 'name' => 'info', 'label' => 'Info' ),
					array( 'type' => 'email', 'name' => 'email', 'label' => 'Email' ),
					array( 'type' => 'select', 'name' => 'cats', 'label' => 'Categories', 'options' => array( array( 'value' => '1', 'label' => 'One' ) ) ),
				),
			),
		)
	);
	$form_id            = (int) $api->apply( $plan['plan_id'], $key() )['form_id'];
	$created['posts'][] = $form_id;

	$post = $set( $form_id, array( 'source' => 'post', 'from' => 'query_var', 'query_var' => 'pid', 'map' => array( 'info' => "meta:jfb_used_{$suffix}" ) ) );
	$check( ! is_wp_error( $post ) && $post['appliable'] && in_array( 'preset_reads_meta', $post['risks'], true ), 'post meta preset plans with risk preset_reads_meta: ' . wp_json_encode( $codes( $post ) ) );
	$check( ! in_array( 'unknown_meta_key', $codes( $post ), true ), 'known key gives no warning' );
	$dangers = implode( ' ', $post['preset_explanation']['dangers'] );
	$check( false !== strpos( $dangers, "jfb_used_{$suffix}" ) && false !== strpos( implode( ' ', $post['preset_explanation']['check_by_hand'] ), 'meta field' ), 'explanation names the meta key and a manual check' );
	$api->apply( $post['plan_id'], $key() );
	$check( array( 'prop' => 'post_meta', 'key' => "jfb_used_{$suffix}" ) === ( $stored( $form_id )['fields_map']['info'] ?? null ), 'stored natively as post_meta + key' );
	$check( "meta:jfb_used_{$suffix}" === ( $api->read( $form_id )['preset']['map']['info'] ?? null ), 'read back as meta:<key>' );
	$check( 'VALUE-POST-' . $suffix === $resolve( $form_id, 'info', $admin, array( 'pid' => $page ) ), 'runtime: administrator gets the post meta value' );
	$check( '' === $resolve( $form_id, 'info', $bob, array( 'pid' => $page ) ), 'runtime: a subscriber gets nothing for someone else\'s post' );
	wp_set_current_user( $admin );

	$user = $set( $form_id, array( 'source' => 'user', 'from' => 'query_var', 'query_var' => 'uid', 'map' => array( 'info' => "meta:jfb_city_{$suffix}" ) ) );
	$check( $user['appliable'], 'user meta preset plans' );
	$api->apply( $user['plan_id'], $key() );
	$check( array( 'prop' => 'user_meta', 'key' => "jfb_city_{$suffix}" ) === ( $stored( $form_id )['fields_map']['info'] ?? null ), 'stored natively as user_meta + key' );
	$check( 'VALUE-USER-' . $suffix === $resolve( $form_id, 'info', $alice, array( 'uid' => $alice ) ), 'runtime: the user gets their own meta' );
	$check( '' === $resolve( $form_id, 'info', $bob, array( 'uid' => $alice ) ), 'runtime: another subscriber gets nothing' );
	wp_set_current_user( $admin );

	$term_plan = $set( $form_id, array( 'source' => 'term', 'from' => 'query_var', 'query_var' => 'tid', 'taxonomy' => 'category', 'map' => array( 'info' => "meta:jfb_term_{$suffix}" ) ) );
	$check( $term_plan['appliable'] && ! in_array( 'unknown_meta_key', $codes( $term_plan ), true ), 'term meta preset plans' );
	$api->apply( $term_plan['plan_id'], $key() );
	$check( 'VALUE-TERM-' . $suffix === $resolve( $form_id, 'info', $admin, array( 'tid' => $term ) ), 'runtime: administrator gets the term meta value' );
	wp_set_current_user( $admin );

	// Refusals and warnings.
	$check( in_array( 'sensitive_meta_key', $codes( $set( $form_id, array( 'source' => 'user', 'map' => array( 'info' => 'meta:session_tokens' ) ) ) ), true ), 'session_tokens refused' );
	$check( in_array( 'sensitive_meta_key', $codes( $set( $form_id, array( 'source' => 'post', 'map' => array( 'info' => "meta:jfb_api_token_{$suffix}" ) ) ) ), true ), 'token key refused' );
	$check( in_array( 'invalid_value', $codes( $set( $form_id, array( 'source' => 'post', 'map' => array( 'info' => 'meta:bad key' ) ) ) ), true ), 'bad key form refused' );
	$check( in_array( 'invalid_value', $codes( $set( $form_id, array( 'source' => 'user', 'map' => array( 'cats' => 'terms:category' ) ) ) ), true ), 'terms: only for posts' );
	$unknown = $set( $form_id, array( 'source' => 'post', 'map' => array( 'info' => "meta:jfb_nope_{$suffix}" ) ) );
	$check( $unknown['appliable'] && in_array( 'unknown_meta_key', $codes( $unknown ), true ), 'unknown key: warning, still appliable' );

	// Post terms.
	$terms = $set( $form_id, array( 'source' => 'post', 'map' => array( 'cats' => 'terms:category' ) ) );
	$check( $terms['appliable'], 'post terms into a select plans: ' . wp_json_encode( $codes( $terms ) ) );
	$api->apply( $terms['plan_id'], $key() );
	$check( array( 'prop' => 'post_terms', 'key' => 'category' ) === ( $stored( $form_id )['fields_map']['cats'] ?? null ), 'post terms stored natively' );
	$check( in_array( 'invalid_preset_target', $codes( $set( $form_id, array( 'source' => 'post', 'map' => array( 'email' => 'terms:category' ) ) ) ), true ), 'post terms into an email field refused' );
	$check( in_array( 'invalid_value', $codes( $set( $form_id, array( 'source' => 'post', 'map' => array( 'cats' => 'terms:no_such_tax' ) ) ) ), true ), 'unknown taxonomy refused' );

	// Presets saved in the editor.
	$native = array( 'enabled' => true, 'from' => 'post', 'post_from' => 'current_post', 'fields_map' => array( 'info' => array( 'prop' => 'post_title', 'key' => '' ) ) );
	update_post_meta( $form_id, '_jf_preset', wp_slash( wp_json_encode( $native ) ) );
	$check( array( 'info' => 'post_title' ) === ( $api->read( $form_id )['preset']['map'] ?? null ), 'editor leftover empty key accepted' );
	$native['fields_map']['info'] = array( 'prop' => 'post_meta', 'key' => '_secret_token' );
	update_post_meta( $form_id, '_jf_preset', wp_slash( wp_json_encode( $native ) ) );
	$check( ! empty( $api->read( $form_id )['preset']['opaque'] ), 'editor preset with a private key is opaque (kept, not editable)' );

	echo "OK: {$checks} checks passed\n";
} catch ( Throwable $error ) {
	echo $error->getMessage(), "\n", $error->getFile(), ':', $error->getLine(), "\n";
	$checks = -1;
} finally {
	wp_set_current_user( $admin );
	unregister_post_meta( 'page', "jfb_reg_{$suffix}" );
	foreach ( $created['posts'] as $post_id ) {
		foreach ( wp_get_post_revisions( $post_id ) as $revision ) {
			wp_delete_post_revision( $revision->ID );
		}
		wp_delete_post( $post_id, true );
	}
	foreach ( $created['terms'] as $term_id ) {
		wp_delete_term( $term_id, 'category' );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $created['users'] as $user_id ) {
		wp_delete_user( $user_id );
	}
}

if ( $checks < 0 ) {
	exit( 1 );
}
