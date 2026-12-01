<?php
/**
 * Form API checks for every official action profile (users, posts, terms, email, webhook, hook,
 * services, JetEngine and JetBooking), the security refusals and risks, secrets, preset
 * suggestions and stored-format checks, and the pre-publish review.
 *
 * Run: wp eval-file tests/integration/form-api/actions-all-integration.php
 */

use Jet_Form_Builder\Classes\Http\Http_Tools;
use Jet_Form_Builder\Presets\Preset_Manager;
use JFB_Modules\Form_Api\Profiles\Raw_Settings;
use JFB_Modules\Form_Api\Profiles\Registry;
use JFB_Modules\Form_Api\Review\Review;
use JFB_Modules\Form_Api\Site\Site_Schema;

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
$admin  = (int) $admins[0];
wp_set_current_user( $admin );
$api    = jet_form_builder()->form_api();
$suffix = strtolower( wp_generate_password( 6, false ) );
$codes  = function ( $plan ) {
	return is_wp_error( $plan ) ? array( $plan->get_error_code() ) : array_column( array_merge( $plan['validation']['errors'], $plan['validation']['warnings'] ), 'code' );
};
$errors = function ( $plan ) {
	return is_wp_error( $plan ) ? array( $plan->get_error_code() ) : array_column( $plan['validation']['errors'], 'code' );
};
$key    = function () {
	return 'actions-' . wp_generate_password( 16, false );
};
$new    = function ( array $fields, array $actions = array(), $preset = null ) use ( $api ) {
	$blueprint = array(
		'title'   => 'Actions test',
		'fields'  => $fields,
		'actions' => $actions,
	);
	if ( $preset ) {
		$blueprint['preset'] = $preset;
	}

	return $api->plan( array( 'blueprint' => $blueprint ) );
};
$ops    = function ( int $form_id, array $operations ) use ( $api ) {
	return $api->plan( array( 'form_id' => $form_id, 'base_version' => $api->read( $form_id )['version'], 'operations' => $operations ) );
};
$stored = function ( int $form_id ) {
	return json_decode( (string) get_post_meta( $form_id, '_jf_actions', true ), true );
};
$resolve = function ( int $form_id, string $field, int $user_id ) {
	wp_set_current_user( $user_id );
	$query = new ReflectionProperty( Http_Tools::class, 'query' );
	$query->setAccessible( true );
	$query->setValue( null, null );
	$value = Preset_Manager::instance()->set_form_id( $form_id )->get_field_value( array( 'name' => $field, 'type' => 'text-field' ) );
	$query->setValue( null, null );

	return $value;
};
$login  = array( 'type' => 'text', 'name' => 'login', 'label' => 'Login' );
$email  = array( 'type' => 'email', 'name' => 'email', 'label' => 'Email' );
$pass   = array( 'type' => 'password', 'name' => 'pw', 'label' => 'Password' );

try {
	// Catalog: every registered official action has a strict profile.
	$catalog = array_column( $api->catalog( array( 'actions' ) )['actions'], null, 'type' );
	foreach ( array( 'register_user', 'update_user', 'insert_term', 'insert_post', 'send_email', 'call_webhook', 'call_hook', 'mailchimp', 'getresponse', 'active_campaign', 'verification', 'update_options' ) as $type ) {
		$check( 'strict' === ( $catalog[ $type ]['profile'] ?? null ) && '' !== ( $catalog[ $type ]['label'] ?? '' ), "{$type} has a strict profile and a label" );
	}
	$check( array( 'webhook_url' ) === $catalog['call_webhook']['secrets'], 'webhook URL declared secret' );

	// Only official plugins: excluding a plugin folder hides its actions.
	$only_core = function () {
		return array( 'jetformbuilder' );
	};
	add_filter( 'jet-form-builder/form-api/official-action-plugins', $only_core );
	$core_registry = new Registry();
	$check( null !== $core_registry->action( 'register_user' ) && null === $core_registry->action( 'insert_custom_content_type' ) && null === $core_registry->action( 'generate_pdf' ), 'actions of plugins outside the official list are not authorable' );
	remove_filter( 'jet-form-builder/form-api/official-action-plugins', $only_core );

	// Register User with a password field.
	$register_action = array(
		'type'                  => 'register_user',
		'fields_map'            => array( 'login' => 'login', 'email' => 'email', 'password' => 'pw' ),
		'meta_fields_map'       => array( 'phone' => "jfb_phone_{$suffix}", 'interests' => "jfb_interests_{$suffix}" ),
		'single_value_as_array' => array( 'interests' => true ),
		'user_role'             => array( 'subscriber' ),
		'log_in'                => true,
	);
	$fields   = array( $login, $email, $pass, array( 'type' => 'tel', 'name' => 'phone', 'label' => 'Phone' ), array( 'type' => 'checkbox', 'name' => 'interests', 'label' => 'Interests', 'options' => array( array( 'value' => 'a', 'label' => 'A' ), array( 'value' => 'b', 'label' => 'B' ) ) ) );
	$register = $new( $fields, array( $register_action ) );
	$check( ! is_wp_error( $register ) && $register['appliable'], 'registration form plans: ' . wp_json_encode( $codes( $register ) ) );
	$check( ! array_diff( array( 'creates_users', 'logs_users_in', 'external_effect' ), $register['risks'] ), 'register risks: ' . wp_json_encode( $register['risks'] ) );
	$check( ! in_array( 'privileged_role', $register['risks'], true ), 'subscriber is not a privileged role' );
	$register_applied   = $api->apply( $register['plan_id'], $key() );
	$register_id        = (int) $register_applied['form_id'];
	$created['posts'][] = $register_id;
	$saved              = $stored( $register_id )[0]['settings']['register_user'] ?? array();
	$check( array( 'login' => 'login', 'email' => 'email', 'password' => 'pw' ) === $saved['fields_map'] && array( 'subscriber' ) === $saved['user_role'] && true === $saved['log_in'], 'register_user stored in the editor shape' );
	$check( 'password' === ( $api->read( $register_id )['blocks'][2]['attrs']['field_type'] ?? null ), 'password field stored' );

	$refusals = array(
		'administrator role'       => array( array_merge( $register_action, array( 'user_role' => array( 'administrator' ) ) ), 'forbidden_role' ),
		'capabilities meta key'    => array( array_merge( $register_action, array( 'meta_fields_map' => array( 'phone' => 'wp_capabilities' ) ) ), 'sensitive_meta_key' ),
		'internal meta key'        => array( array_merge( $register_action, array( 'meta_fields_map' => array( 'phone' => '_jf_actions' ) ) ), 'forbidden_meta_key' ),
		'login not mapped'         => array( array_merge( $register_action, array( 'fields_map' => array( 'email' => 'email', 'password' => 'pw' ) ) ), 'missing_setting' ),
		'unknown fields_map key'   => array( array_merge( $register_action, array( 'fields_map' => array( 'login' => 'login', 'email' => 'email', 'password' => 'pw', 'role' => 'login' ) ) ), 'invalid_value' ),
		'missing field'            => array( array_merge( $register_action, array( 'meta_fields_map' => array( 'nope' => 'x_key' ) ) ), 'missing_field_reference' ),
	);
	foreach ( $refusals as $label => $case ) {
		$check( in_array( $case[1], $errors( $new( $fields, array( $case[0] ) ) ), true ), "register_user refuses {$label} ({$case[1]})" );
	}
	$editor_role = $new( $fields, array( array_merge( $register_action, array( 'user_role' => array( 'editor' ) ) ) ) );
	$check( $editor_role['appliable'] && in_array( 'privileged_role', $editor_role['risks'], true ), 'editor role allowed with the risk privileged_role' );

	// Meta written by the registration form is in the site reference, with the stored format.
	$user_keys = array_column( Site_Schema::keys( 'user', '' ), null, 'key' );
	$check( 'form_action' === ( $user_keys[ "jfb_phone_{$suffix}" ]['source'] ?? null ) && 'list' === ( $user_keys[ "jfb_interests_{$suffix}" ]['stored_as']['format'] ?? null ), 'keys written by forms listed with their format: ' . wp_json_encode( $user_keys[ "jfb_interests_{$suffix}" ] ?? null ) );

	// Update User: profile edit form with a mirrored preset.
	$edit_fields = array(
		array( 'type' => 'hidden', 'name' => 'user_id', 'field_value' => 'user_id' ),
		array( 'type' => 'text', 'name' => 'first_name', 'label' => 'First name' ),
		$email,
		array( 'type' => 'tel', 'name' => 'phone', 'label' => 'Phone' ),
		array( 'type' => 'checkbox', 'name' => 'interests', 'label' => 'Interests', 'options' => array( array( 'value' => 'a', 'label' => 'A' ), array( 'value' => 'b', 'label' => 'B' ) ) ),
		array( 'type' => 'text', 'name' => 'nick', 'label' => 'Nickname' ),
	);
	$update_action = array(
		'type'       => 'update_user',
		'fields_map' => array( 'user_id' => 'ID', 'first_name' => 'first_name', 'email' => 'email', 'phone' => "jfb_phone_{$suffix}", 'interests' => "jfb_interests_{$suffix}", 'nick' => 'nickname' ),
	);
	$update = $new( $edit_fields, array( $update_action ) );
	$check( $update['appliable'] && in_array( 'changes_users', $update['risks'], true ), 'update_user plans: ' . wp_json_encode( $codes( $update ) ) );
	$suggest = $update['preset_suggestion']['preset'] ?? array();
	$check(
		'user' === ( $suggest['source'] ?? null ) && 'current_user' === ( $suggest['from'] ?? null )
		&& array( 'first_name' => 'first_name', 'email' => 'user_email', 'phone' => "meta:jfb_phone_{$suffix}", 'interests' => "meta:jfb_interests_{$suffix}", 'nick' => 'nickname' ) === $suggest['map'],
		'preset suggested from the Update User map: ' . wp_json_encode( $suggest )
	);
	$check( in_array( 'forbidden_target', $errors( $new( $edit_fields, array( array_merge( $update_action, array( 'fields_map' => array( 'user_id' => 'ID', 'nick' => 'role' ) ) ) ) ) ), true ), 'role from a field refused' );
	$check( in_array( 'missing_setting', $errors( $new( $edit_fields, array( array_merge( $update_action, array( 'fields_map' => array( 'first_name' => 'first_name' ) ) ) ) ) ), true ), 'update_user without ID refused' );
	$pw_update = $new( array_merge( $edit_fields, array( $pass ) ), array( array_merge( $update_action, array( 'fields_map' => array( 'user_id' => 'ID', 'pw' => 'password' ) ) ) ) );
	$check( in_array( 'password_without_old_password', $pw_update['risks'], true ), 'password change without the old password is a risk' );

	// Apply the edit form with the suggested preset; JetFormBuilder fills the fields at render.
	$with_preset = $new( $edit_fields, array( $update_action ), $suggest );
	$check( $with_preset['appliable'] && ! array_intersect( array( 'preset_format_mismatch', 'invalid_preset_target' ), $codes( $with_preset ) ), 'suggested preset plans cleanly: ' . wp_json_encode( $codes( $with_preset ) ) );
	$edit_id            = (int) $api->apply( $with_preset['plan_id'], $key() )['form_id'];
	$created['posts'][] = $edit_id;
	$member             = wp_insert_user( array( 'user_login' => "jfb_act_{$suffix}", 'user_email' => "act-{$suffix}@example.test", 'user_pass' => wp_generate_password(), 'role' => 'subscriber', 'nickname' => "Nick {$suffix}", 'first_name' => 'Ann' ) );
	$created['users'][] = $member;
	update_user_meta( $member, "jfb_phone_{$suffix}", '+380 111' );
	$check( '+380 111' === $resolve( $edit_id, 'phone', $member ) && "Nick {$suffix}" === $resolve( $edit_id, 'nick', $member ) && 'Ann' === $resolve( $edit_id, 'first_name', $member ), 'runtime: meta, nickname and first name prefilled for the current user' );
	wp_set_current_user( $admin );

	// Stored formats against target fields.
	$text_list = $ops( $edit_id, array( array( 'op' => 'set_preset', 'preset' => array( 'source' => 'user', 'map' => array( 'nick' => "meta:jfb_interests_{$suffix}" ) ) ) ) );
	$check( in_array( 'preset_format_mismatch', $errors( $text_list ), true ), 'a stored list into a text field refused' );
	$hidden = $ops( $edit_id, array( array( 'op' => 'set_preset', 'preset' => array( 'source' => 'user', 'map' => array( 'user_id' => 'ID' ) ) ) ) );
	$check( in_array( 'preset_ignored', $errors( $hidden ), true ), 'a hidden field with its own value source is reported: the preset would be ignored' );
	$check( in_array( 'invalid_preset_target', $errors( $ops( $edit_id, array( array( 'op' => 'set_preset', 'preset' => array( 'source' => 'user', 'map' => array( 'email' => 'roles' ) ) ) ) ) ), true ), 'roles into an email field refused' );
	$je_media = null;
	foreach ( Site_Schema::keys( 'user', '' ) as $item ) {
		if ( 'jetengine' === ( $item['source'] ?? '' ) && 'media' === ( $item['stored_as']['format'] ?? '' ) && 'id' === ( $item['stored_as']['value_format'] ?? '' ) ) {
			$je_media = $item['key'];
			break;
		}
	}
	if ( $je_media ) {
		$media_plan = $ops( $edit_id, array( array( 'op' => 'add_block', 'type' => 'jet-forms/media-field', 'attrs' => array( 'name' => 'logo_up', 'label' => 'Logo' ) ), array( 'op' => 'set_preset', 'preset' => array( 'source' => 'user', 'map' => array( 'logo_up' => "meta:{$je_media}" ) ) ) ) );
		$check( in_array( 'preset_format_mismatch', $errors( $media_plan ), true ), 'JetEngine media stored as ID does not fill a URL media field' );
		$media_ok = $ops( $edit_id, array( array( 'op' => 'add_block', 'type' => 'jet-forms/media-field', 'attrs' => array( 'name' => 'logo_up', 'label' => 'Logo', 'insert_attachment' => true, 'value_format' => 'id', 'allowed_user_cap' => 'all' ) ), array( 'op' => 'set_preset', 'preset' => array( 'source' => 'user', 'map' => array( 'logo_up' => "meta:{$je_media}" ) ) ) ) );
		$check( ! in_array( 'preset_format_mismatch', $codes( $media_ok ), true ) && ! in_array( 'invalid_preset_target', $codes( $media_ok ), true ), 'JetEngine media ID fills a media field with insert_attachment and value_format id' );
	}

	// Insert/Update Post: full map and the mirrored preset.
	$post_fields = array(
		array( 'type' => 'hidden', 'name' => 'post_id', 'field_value' => 'query_var', 'query_var_key' => 'post_id' ),
		array( 'type' => 'text', 'name' => 'title', 'label' => 'Title' ),
		array( 'type' => 'checkbox', 'name' => 'cats', 'label' => 'Categories', 'field_options_from' => 'terms', 'field_options_tax' => 'category' ),
		array( 'type' => 'media', 'name' => 'photo', 'label' => 'Photo', 'insert_attachment' => true, 'value_format' => 'id', 'allowed_user_cap' => 'all' ),
		array( 'type' => 'number', 'name' => 'price', 'label' => 'Price' ),
	);
	$post_action = array(
		'type'        => 'insert_post',
		'post_type'   => 'post',
		'post_status' => 'pending',
		'fields_map'  => array( 'post_id' => 'ID', 'title' => 'post_title', 'cats' => 'jet_tax__category', 'photo' => '_thumbnail_id', 'price' => "jfb_price_{$suffix}" ),
		'default_meta' => array( array( 'key' => 'source', 'value' => 'form' ) ),
	);
	$post_plan = $new( $post_fields, array( $post_action ) );
	$check( $post_plan['appliable'] && ! array_diff( array( 'updates_posts', 'creates_terms' ), $post_plan['risks'] ), 'insert_post with ID, terms, thumbnail and meta plans: ' . wp_json_encode( $codes( $post_plan ) ) );
	$post_suggest = $post_plan['preset_suggestion']['preset'] ?? array();
	$check( array( 'title' => 'post_title', 'cats' => 'terms:category', 'photo' => 'post_thumb', 'price' => "meta:jfb_price_{$suffix}" ) === ( $post_suggest['map'] ?? null ) && 'query_var' === $post_suggest['from'], 'post preset suggested: ' . wp_json_encode( $post_suggest ) );
	$check( in_array( 'forbidden_meta_key', $errors( $new( $post_fields, array( array_merge( $post_action, array( 'fields_map' => array( 'title' => '_wp_page_template' ) ) ) ) ) ), true ), 'internal post meta refused' );
	$check( in_array( 'invalid_value', $errors( $new( $post_fields, array( array_merge( $post_action, array( 'fields_map' => array( 'cats' => 'jet_tax__nav_menu' ) ) ) ) ) ), true ), 'menu taxonomy refused' );
	$check( in_array( 'status_from_visitor', $new( $post_fields, array( array_merge( $post_action, array( 'post_status' => 'from-field' ) ) ) )['risks'], true ), 'status from the visitor is a risk' );
	$thumb_url = $new( array( array( 'type' => 'media', 'name' => 'photo', 'label' => 'Photo' ) ), array(), array( 'source' => 'post', 'map' => array( 'photo' => 'post_thumb' ) ) );
	$check( in_array( 'invalid_preset_target', $errors( $thumb_url ), true ), 'thumbnail ID into a URL media field refused' );

	// Insert/Update Term.
	$term_fields = array( array( 'type' => 'text', 'name' => 'tname', 'label' => 'Name' ) );
	$check( $new( $term_fields, array( array( 'type' => 'insert_term', 'taxonomy' => 'jet_tax__category', 'fields_map' => array( 'tname' => 'name' ) ) ) )['appliable'], 'insert_term plans' );
	$check( in_array( 'invalid_value', $errors( $new( $term_fields, array( array( 'type' => 'insert_term', 'taxonomy' => 'jet_tax__nav_menu', 'fields_map' => array( 'tname' => 'name' ) ) ) ) ), true ), 'insert_term into menus refused' );
	$check( in_array( 'missing_setting', $errors( $new( $term_fields, array( array( 'type' => 'insert_term', 'taxonomy' => 'jet_tax__category', 'fields_map' => array( 'tname' => 'slug' ) ) ) ) ), true ), 'insert_term without a name refused' );

	// Send Email: custom recipients, HTML and attachments.
	$mail = $new( array( $email, array( 'type' => 'media', 'name' => 'cv', 'label' => 'CV' ) ), array( array( 'type' => 'send_email', 'mail_to' => 'custom', 'custom_email' => 'ops@example.com, boss@example.com', 'subject' => 'New %email%', 'content_type' => 'text/html', 'content' => '<p>From %email%</p>', 'attachments' => array( 'cv' ) ) ) );
	$check( $mail['appliable'], 'HTML email to custom addresses with an attachment plans: ' . wp_json_encode( $codes( $mail ) ) );
	$check( in_array( 'invalid_value', $errors( $new( array( $email ), array( array( 'type' => 'send_email', 'mail_to' => 'custom', 'custom_email' => '%email%', 'subject' => 'x', 'content' => 'x' ) ) ) ), true ), 'macro as a custom address refused' );
	$check( in_array( 'invalid_value', $errors( $new( array( $email ), array( array( 'type' => 'send_email', 'mail_to' => 'admin', 'subject' => 'x', 'content' => '<script>x()</script>' ) ) ) ), true ), 'script in email content refused' );

	// Call Webhook: fixed URL, masked when read.
	$hook_url = "https://example.com/hooks/T0KEN-{$suffix}";
	$check( in_array( 'invalid_value', $errors( $new( array( $email ), array( array( 'type' => 'call_webhook', 'webhook_url' => 'https://example.com/%email%' ) ) ) ), true ), 'webhook URL with a field macro refused' );
	$webhook = $new( array( $email ), array( array( 'type' => 'call_webhook', 'webhook_url' => $hook_url, 'webhook_timeout' => '10' ) ) );
	$check( $webhook['appliable'] && in_array( 'sends_all_data_external', $webhook['risks'], true ), 'webhook plans with the risk sends_all_data_external' );
	$hook_id            = (int) $api->apply( $webhook['plan_id'], $key() )['form_id'];
	$created['posts'][] = $hook_id;
	$read               = $api->read( $hook_id );
	$check( Raw_Settings::MASK === $read['actions'][0]['settings']['webhook_url'] && false === strpos( wp_json_encode( $read ), 'T0KEN' ), 'webhook URL masked when read' );
	$check( in_array( 'masked_value', $errors( $ops( $hook_id, array( array( 'op' => 'update_action', 'id' => $read['actions'][0]['id'], 'settings' => array( 'webhook_url' => Raw_Settings::MASK ) ) ) ) ), true ), 'the mask cannot be written back' );
	$timeout = $ops( $hook_id, array( array( 'op' => 'update_action', 'id' => $read['actions'][0]['id'], 'settings' => array( 'webhook_timeout' => '20' ) ) ) );
	$api->apply( $timeout['plan_id'], $key() );
	$check( $hook_url === $stored( $hook_id )[0]['settings']['call_webhook']['webhook_url'] && '20' === $stored( $hook_id )[0]['settings']['call_webhook']['webhook_timeout'], 'webhook URL kept when another setting changes' );

	// Call Hook, services, JetEngine and JetBooking shapes.
	$check( in_array( 'invalid_value', $errors( $new( array( $email ), array( array( 'type' => 'call_hook', 'hook_name' => 'Bad Name!' ) ) ) ), true ), 'hook name with spaces refused' );
	$check( in_array( 'runs_custom_code', $new( array( $email ), array( array( 'type' => 'call_hook', 'hook_name' => 'crm-sync' ) ) )['risks'], true ), 'call_hook risk runs_custom_code' );
	$check( $new( array( $email ), array( array( 'type' => 'mailchimp', 'use_global' => true, 'list_id' => 'a1b2c3', 'tags' => array( 'lead' ), 'fields_map' => array( 'email' => 'email' ) ) ) )['appliable'], 'mailchimp with global settings plans' );
	$verify = $new( array( $email ), array( array( 'type' => 'save_record' ), array( 'type' => 'verification', 'mail_to' => 'email', 'lifespan' => '4' ) ) );
	$check( $verify['appliable'], 'verification plans' );
	$verify_id          = (int) $api->apply( $verify['plan_id'], $key() )['form_id'];
	$created['posts'][] = $verify_id;
	$check( 'verification' === $stored( $verify_id )[0]['type'], 'verification is stored first' );
	$check( in_array( 'invalid_operation', $errors( $ops( $verify_id, array( array( 'op' => 'add_action', 'type' => 'verification', 'settings' => array( 'mail_to' => 'email' ) ) ) ) ), true ), 'second verification refused' );
	if ( isset( $catalog['apartment_booking'] ) ) {
		$booking_fields = array( array( 'type' => 'number', 'name' => 'apartment' ), array( 'type' => 'text', 'name' => 'dates' ), array( 'type' => 'number', 'name' => 'guests' ) );
		$check( $new( $booking_fields, array( array( 'type' => 'apartment_booking', 'booking_apartment_field' => 'apartment', 'booking_dates_field' => 'dates', 'db_columns_map_guests' => 'guests' ) ) )['appliable'], 'apartment_booking with a dynamic column key plans' );
		$check( in_array( 'unsupported_attribute', $errors( $new( $booking_fields, array( array( 'type' => 'update_booking', 'booking_field_id' => 'apartment', 'booking_field_user_id' => 'guests' ) ) ) ), true ), 'update_booking cannot write user_id' );
	}
	if ( isset( $catalog['delete_custom_content_type'] ) && JFB_Modules\Form_Api\Profiles\Action_Rules::ccts() ) {
		$cct = JFB_Modules\Form_Api\Profiles\Action_Rules::ccts()[0];
		$del = $new( array( array( 'type' => 'number', 'name' => 'item' ) ), array( array( 'type' => 'delete_custom_content_type', 'settings' => array( 'type' => $cct, 'item_id' => 'item', 'permission' => 'anybody' ) ) ) );
		$check( $del['appliable'] && in_array( 'anyone_deletes', $del['risks'], true ), 'CCT delete by anybody plans with the risk anyone_deletes: ' . wp_json_encode( $codes( $del ) ) );
		$check( in_array( 'invalid_value', $errors( $new( array( array( 'type' => 'number', 'name' => 'item' ) ), array( array( 'type' => 'delete_custom_content_type', 'settings' => array( 'type' => 'no_such_cct', 'item_id' => 'item' ) ) ) ) ), true ), 'unknown CCT refused' );
	}

	// Rename rewrites every kind of action map.
	$rename = $ops( $register_id, array( array( 'op' => 'rename_field', 'id' => 'name:login', 'name' => 'username' ), array( 'op' => 'rename_field', 'id' => 'name:phone', 'name' => 'mobile' ) ) );
	$check( $rename['appliable'], 'rename of fields used in Register User maps plans: ' . wp_json_encode( $codes( $rename ) ) );
	$api->apply( $rename['plan_id'], $key() );
	$saved = $stored( $register_id )[0]['settings']['register_user'];
	$check( 'username' === $saved['fields_map']['login'] && isset( $saved['meta_fields_map']['mobile'] ) && ! isset( $saved['meta_fields_map']['phone'] ), 'target_map values and meta_map keys renamed' );

	// Pre-publish review.
	$review = Review::for_form( $register_id );
	$titles = implode( ' | ', array_column( $review['items'], 'title' ) );
	$lines  = implode( ' ', array_merge( ...array_column( $review['items'], 'lines' ) ) );
	$check( $review['needs_review'] && false !== strpos( $titles, 'Register User' ) && false !== strpos( $lines, 'guests' ), 'review lists Register User with the guest warning: ' . $titles );
	$check( false !== strpos( $titles, 'Password field' ), 'review lists the password field' );
	$check( count( $review['history'] ) >= 2, 'review keeps the change history' );
	// The check happens in the chat: the apply result carries the checklist and the reminder.
	$chat_titles = implode( ' | ', array_column( (array) ( $register_applied['checklist'] ?? array() ), 'title' ) );
	$check( false !== strpos( $chat_titles, 'Register User' ) && 'danger' === ( $register_applied['checklist'][0]['level'] ?? '' ), 'apply result lists the checklist, danger first: ' . $chat_titles );
	$check( false !== strpos( $register_applied['next_step'] ?? '', 'before publishing' ) && false !== strpos( $register_applied['next_step'], 'Preview' ), 'apply result tells the agent to ask for the check before publishing' );
	$check( false !== strpos( $register['next_step'] ?? '', 'before publishing' ), 'plan tells the agent to mention the check when offering to save' );
	// The editor UI is kept but switched off.
	$check( ! Review::editor_ui() && ! has_filter( 'display_post_states', array( Review::class, 'post_state' ) ) && ! has_action( 'enqueue_block_editor_assets', array( Review::class, 'enqueue' ) ), 'editor check UI is off by default' );
	$check( ! empty( Review::post_state( array(), get_post( $register_id ) )['jfb_form_api_review'] ), 'editor UI code is kept (forms list label)' );
	wp_update_post( array( 'ID' => $register_id, 'post_status' => 'publish' ) );
	$check( ! Review::needs_review( $register_id ) && ! empty( Review::state( $register_id )['reviewed']['at'] ), 'publishing completes the review' );
	$hook_review = Review::for_form( $hook_id );
	$check( false !== strpos( wp_json_encode( $hook_review ), 'example.com' ), 'review shows the webhook host to the person who publishes' );

	echo "OK: {$checks} checks passed\n";
} catch ( Throwable $error ) {
	echo $error->getMessage(), "\n", $error->getFile(), ':', $error->getLine(), "\n";
	$checks = -1;
} finally {
	wp_set_current_user( $admin );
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
