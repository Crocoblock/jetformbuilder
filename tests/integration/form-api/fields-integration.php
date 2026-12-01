<?php
/**
 * Form API checks for field profiles beyond the basic set: hidden, temporal, color, range,
 * calculated (formulas, references, cycles), phone, switcher, wysiwyg, media.
 *
 * Run: wp eval-file tests/integration/form-api/fields-integration.php
 * Plans only, except one created form that is removed at the end.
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

$plan_fields = function ( array $fields ) use ( $api ) {
	return $api->plan(
		array(
			'blueprint' => array(
				'title'  => 'Fields test',
				'fields' => $fields,
			),
		)
	);
};

$error_codes = function ( $plan ) {
	return is_wp_error( $plan ) ? array( $plan->get_error_code() ) : array_column( $plan['validation']['errors'], 'code' );
};

try {
	$all = array(
		array( 'type' => 'number', 'name' => 'price', 'label' => 'Price', 'min' => 0 ),
		array( 'type' => 'number', 'name' => 'qty', 'label' => 'Qty', 'min' => 1, 'max' => 10 ),
		array( 'type' => 'calculated', 'name' => 'subtotal', 'label' => 'Subtotal', 'calc_formula' => '%price% * %qty%', 'precision' => 2 ),
		array( 'type' => 'calculated', 'name' => 'total', 'label' => 'Total', 'calc_formula' => 'Math.round(%subtotal% * 1.2)', 'calc_suffix' => ' UAH' ),
		array( 'type' => 'hidden', 'name' => 'campaign', 'field_value' => 'manual_input', 'hidden_value' => 'autumn' ),
		array( 'type' => 'hidden', 'name' => 'ref', 'field_value' => 'query_var', 'query_var_key' => 'ref' ),
		array( 'type' => 'date', 'name' => 'visit_date', 'label' => 'Date', 'min' => '2026-01-01', 'max' => '2026-12-31' ),
		array( 'type' => 'time', 'name' => 'visit_time', 'label' => 'Time', 'default' => '09:30' ),
		array( 'type' => 'datetime', 'name' => 'starts_at', 'label' => 'Starts' ),
		array( 'type' => 'color', 'name' => 'favourite', 'label' => 'Color', 'default' => '#1e90ff' ),
		array( 'type' => 'range', 'name' => 'rating', 'label' => 'Rating', 'min' => 1, 'max' => 5, 'step' => 1, 'suffix' => ' stars' ),
		array( 'type' => 'phone', 'name' => 'phone', 'label' => 'Phone', 'default_country' => 'ua', 'save_format' => 'international' ),
		array( 'type' => 'switcher', 'name' => 'agree', 'label' => 'I agree', 'value_active' => 'yes', 'required' => true ),
		array( 'type' => 'wysiwyg', 'name' => 'bio', 'label' => 'Bio', 'rows' => 6 ),
		array( 'type' => 'media', 'name' => 'photo', 'label' => 'Photo', 'max_files' => 2, 'max_size' => 2.5, 'allowed_mimes' => array( 'image/jpeg', 'image/png' ), 'allowed_user_cap' => 'all', 'value_format' => 'id' ),
		array( 'type' => 'select', 'name' => 'plan', 'label' => 'Plan', 'default' => 'pro', 'options' => array( array( 'value' => 'free', 'label' => 'Free' ), array( 'value' => 'pro', 'label' => 'Pro' ) ) ),
		array(
			'type'   => 'repeater',
			'name'   => 'lines',
			'label'  => 'Lines',
			'fields' => array(
				array( 'type' => 'number', 'name' => 'line_qty', 'label' => 'Qty' ),
				array( 'type' => 'calculated', 'name' => 'line_total', 'label' => 'Line total', 'calc_formula' => '%line_qty% * %price%' ),
			),
		),
	);

	$plan = $plan_fields( $all );
	$check( ! is_wp_error( $plan ) && $plan['appliable'], 'all field families plan: ' . wp_json_encode( is_wp_error( $plan ) ? $plan->get_error_messages() : $plan['validation']['errors'] ) );
	$check( array() === $plan['risks'], 'no risks for a logged-in-only media field' );

	$result = $api->apply( $plan['plan_id'], 'fields-' . wp_generate_password( 12, false ) );
	$check( ! is_wp_error( $result ), 'all field families apply' );
	$posts[] = (int) $result['form_id'];
	$spec    = $api->read( (int) $result['form_id'] );
	$types   = array_column( $spec['blocks'], 'type' );
	$check( 18 === count( $spec['blocks'] ) && ! array_filter( array_column( $spec['blocks'], 'opaque' ) ), 'every block profiled after readback' );
	$check( in_array( 'jet-forms/calculated-field', $types, true ) && in_array( 'jet-forms/media-field', $types, true ), 'calculated and media saved' );
	$check( $api->validate( (int) $result['form_id'] )['valid'], 'saved form validates' );

	// A comma inside an option value cannot be matched by conditions ("a, b" lists).
	$comma = $plan_fields( array( array( 'type' => 'select', 'name' => 'pick', 'options' => array( array( 'value' => 'a, b', 'label' => 'A and B' ) ) ) ) );
	$check( in_array( 'invalid_value', $error_codes( $comma ), true ), 'option value with a comma rejected' );

	// Formula errors.
	$bad = $plan_fields(
		array(
			array( 'type' => 'calculated', 'name' => 'a', 'calc_formula' => '%missing% + 1' ),
			array( 'type' => 'calculated', 'name' => 'b', 'calc_formula' => '%b% + 1' ),
			array( 'type' => 'calculated', 'name' => 'c', 'calc_formula' => '%d% > 2' ),
		)
	);
	$codes = $error_codes( $bad );
	foreach ( array( 'missing_field_reference', 'formula_cycle', 'unsupported_formula' ) as $code ) {
		$check( in_array( $code, $codes, true ), "formula error {$code}" );
	}

	$cycle = $plan_fields(
		array(
			array( 'type' => 'calculated', 'name' => 'x', 'calc_formula' => '%y% + 1' ),
			array( 'type' => 'calculated', 'name' => 'y', 'calc_formula' => '%x% * 2' ),
		)
	);
	$check( in_array( 'formula_cycle', $error_codes( $cycle ), true ), 'two-field cycle detected' );

	$scoped = $plan_fields(
		array(
			array(
				'type'   => 'repeater',
				'name'   => 'rows',
				'fields' => array( array( 'type' => 'number', 'name' => 'inner' ) ),
			),
			array( 'type' => 'calculated', 'name' => 'outer', 'calc_formula' => '%inner% * 2' ),
		)
	);
	$check( in_array( 'missing_field_reference', $error_codes( $scoped ), true ), 'root formula cannot read a repeater-row field' );

	// Conditional requirements, values, defaults, risks.
	$checks_plan = $plan_fields(
		array(
			array( 'type' => 'hidden', 'name' => 'h1', 'field_value' => 'manual_input' ),
			array( 'type' => 'hidden', 'name' => 'h2', 'field_value' => 'query_var' ),
			array( 'type' => 'hidden', 'name' => 'h3', 'field_value' => 'post_meta' ),
			array( 'type' => 'date', 'name' => 'd1', 'default' => '2026-02-30' ),
			array( 'type' => 'date', 'name' => 'd2', 'min' => '2026-12-01', 'max' => '2026-01-01' ),
			array( 'type' => 'color', 'name' => 'c1', 'default' => 'blue' ),
			array( 'type' => 'select', 'name' => 's1', 'default' => 'nope', 'options' => array( array( 'value' => 'a', 'label' => 'A' ) ) ),
			array( 'type' => 'media', 'name' => 'm1', 'allowed_mimes' => array( 'image/svg+xml' ) ),
		)
	);
	$codes = $error_codes( $checks_plan );
	$check( 1 === count( array_keys( $codes, 'missing_attribute', true ) ), 'hidden query_var requires its key (manual_input may stay empty for a preset)' );
	$check( count( array_keys( $codes, 'invalid_value', true ) ) >= 4, 'post_meta source, impossible date, bad color and svg rejected' );
	$check( in_array( 'invalid_range', $codes, true ), 'date min after max rejected' );
	$check( in_array( 'invalid_default', $codes, true ), 'select default must be an option' );

	$risky = $plan_fields( array( array( 'type' => 'media', 'name' => 'upload', 'allowed_user_cap' => 'any_user', 'insert_attachment' => true ) ) );
	$check( $risky['appliable'] && array( 'public_upload', 'creates_media' ) === $risky['risks'], 'guest upload and media creation reported as risks' );

	// Number default: a decimal string inside min/max.
	$check( $plan_fields( array( array( 'type' => 'number', 'name' => 'guests', 'min' => 1, 'max' => 5, 'default' => '1' ) ) )['appliable'], 'number default accepted' );
	$check( array( 'invalid_default' ) === $error_codes( $plan_fields( array( array( 'type' => 'number', 'name' => 'guests', 'min' => 1, 'max' => 5, 'default' => '9' ) ) ) ), 'number default outside min/max rejected' );
	$check( array( 'invalid_value' ) === $error_codes( $plan_fields( array( array( 'type' => 'number', 'name' => 'guests', 'default' => 'one' ) ) ) ), 'non-numeric number default rejected' );

	// Options may carry a number for calculated fields (rendered as data-calculate).
	$priced = $plan_fields( array( array( 'type' => 'select', 'name' => 'ticket', 'options' => array( array( 'value' => 'vip', 'label' => 'VIP', 'calculate' => '120' ), array( 'value' => 'std', 'label' => 'Standard', 'calculate' => '12.5' ) ) ) ) );
	$check( $priced['appliable'] && '120' === $priced['result']['blocks'][0]['attrs']['field_options'][0]['calculate'], 'option calculate value accepted' );
	$check( array( 'invalid_value' ) === $error_codes( $plan_fields( array( array( 'type' => 'select', 'name' => 'ticket', 'options' => array( array( 'value' => 'vip', 'label' => 'VIP', 'calculate' => '1;x' ) ) ) ) ) ), 'non-numeric calculate rejected' );

	// Option sources: published posts or terms (P-03).
	$page_id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Option source page', 'post_name' => 'option-source-page' ) );
	$posts[] = $page_id;
	$sourced = $plan_fields(
		array(
			array( 'type' => 'select', 'name' => 'page', 'field_options_from' => 'posts', 'field_options_post_type' => 'page', 'value_from_key' => 'post_name' ),
			array( 'type' => 'checkbox', 'name' => 'tags', 'field_options_from' => 'terms', 'field_options_tax' => 'category' ),
		)
	);
	$check( ! empty( $sourced['plan_id'] ), 'posts and terms option sources plan: ' . wp_json_encode( $error_codes( $sourced ) ) );
	$sourced_id = (int) $api->apply( $sourced['plan_id'], 'fields-' . wp_generate_password( 12, false ) )['form_id'];
	$posts[]    = $sourced_id;
	$check( 'posts' === $api->read( $sourced_id )['blocks'][0]['attrs']['field_options_from'], 'option source read back as an attribute' );
	wp_update_post( array( 'ID' => $sourced_id, 'post_status' => 'publish' ) ); // The form block renders published forms only.
	$html = do_blocks( '<!-- wp:jet-forms/form-block {"form_id":' . $sourced_id . '} /-->' );
	$check( (bool) preg_match( '/<option[^>]*value="option-source-page"[^>]*>\s*Option source page/', $html ), 'rendered select lists the page with its slug as value' );

	$bad_source = $plan_fields(
		array(
			array( 'type' => 'select', 'name' => 'a', 'field_options_from' => 'posts', 'field_options_post_type' => 'jet-form-builder' ),
			array( 'type' => 'select', 'name' => 'b', 'field_options_from' => 'terms', 'field_options_tax' => 'nav_menu' ),
			array( 'type' => 'select', 'name' => 'c', 'field_options_from' => 'posts', 'value_from_key' => 'slug' ),
			array( 'type' => 'select', 'name' => 'd', 'field_options_from' => 'meta_field' ),
			array( 'type' => 'select', 'name' => 'e', 'field_options_from' => 'posts', 'options' => array( array( 'value' => 'x', 'label' => 'X' ) ) ),
		)
	);
	$codes = $error_codes( $bad_source );
	$check( 4 === count( array_keys( $codes, 'invalid_value', true ) ) && in_array( 'unsupported_option_source', $codes, true ), 'private post type and taxonomy, wrong value key, unknown source and a manual list on a source rejected: ' . wp_json_encode( $codes ) );

	// Calculated: "0" is empty() for the native renderer; precision follows toFixed() (0-100).
	$check( array( 'unsupported_formula' ) === $error_codes( $plan_fields( array( array( 'type' => 'calculated', 'name' => 'c', 'calc_formula' => '0' ) ) ) ), 'formula "0" rejected' );
	$check( $plan_fields( array( array( 'type' => 'calculated', 'name' => 'c', 'calc_formula' => '0.0', 'precision' => 100 ) ) )['appliable'], 'formula "0.0" and precision 100 accepted' );
	$check( ! $plan_fields( array( array( 'type' => 'calculated', 'name' => 'c', 'calc_formula' => '1', 'precision' => 101 ) ) )['appliable'], 'precision 101 rejected' );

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
