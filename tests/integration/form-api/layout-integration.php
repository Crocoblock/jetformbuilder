<?php
/**
 * Form API checks for layout profiles: core paragraph/heading/separator/group/columns,
 * conditional blocks with conditions, form heading, page breaks and progress bar.
 *
 * Run: wp eval-file tests/integration/form-api/layout-integration.php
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

$plan_items = function ( array $items ) use ( $api ) {
	return $api->plan( array( 'blueprint' => array( 'title' => 'Layout test', 'fields' => $items ) ) );
};
$codes      = function ( $plan ) {
	return is_wp_error( $plan ) ? array( $plan->get_error_code() ) : array_column( $plan['validation']['errors'], 'code' );
};
$find       = function ( array $nodes, string $type ) use ( &$find ) {
	foreach ( $nodes as $node ) {
		if ( $type === $node['type'] ) {
			return $node;
		}
		$inner = $find( $node['children'] ?? array(), $type );
		if ( $inner ) {
			return $inner;
		}
	}
	return null;
};

try {
	$plan = $plan_items(
		array(
			array( 'type' => 'form_heading', 'label' => 'Booking', 'desc' => 'Two short steps' ),
			array( 'type' => 'progress_bar' ),
			array( 'type' => 'heading', 'text' => 'About you', 'level' => 3 ),
			array( 'type' => 'paragraph', 'text' => 'Fields marked * are required & checked.' ),
			array(
				'type'    => 'columns',
				'columns' => array(
					array( array( 'type' => 'text', 'name' => 'first_name', 'label' => 'First name' ) ),
					array( array( 'type' => 'text', 'name' => 'last_name', 'label' => 'Last name' ) ),
				),
			),
			array( 'type' => 'radio', 'name' => 'contact', 'label' => 'Contact by', 'options' => array( array( 'value' => 'mail', 'label' => 'Mail' ), array( 'value' => 'phone', 'label' => 'Phone' ) ) ),
			array(
				'type'       => 'conditional',
				'function'   => 'show',
				'conditions' => array( array( 'field' => 'contact', 'operator' => 'equal', 'value' => 'phone' ) ),
				'fields'     => array( array( 'type' => 'tel', 'name' => 'phone', 'label' => 'Phone' ) ),
			),
			array( 'type' => 'separator' ),
			array( 'type' => 'page_break', 'label' => 'Next', 'add_prev' => true, 'prev_label' => 'Back' ),
			array(
				'type'   => 'group',
				'fields' => array( array( 'type' => 'textarea', 'name' => 'notes', 'label' => 'Notes' ) ),
			),
		)
	);
	$check( ! is_wp_error( $plan ) && $plan['appliable'], 'layout blueprint plans: ' . wp_json_encode( is_wp_error( $plan ) ? $plan->get_error_messages() : $plan['validation']['errors'] ) );
	$result  = $api->apply( $plan['plan_id'], 'layout-' . wp_generate_password( 12, false ) );
	$form_id = (int) $result['form_id'];
	$posts[] = $form_id;
	$content = get_post_field( 'post_content', $form_id );
	$check( false !== strpos( $content, "<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">About you</h3>\n<!-- /wp:heading -->" ), 'heading markup' );
	$check( false !== strpos( $content, '<p>Fields marked * are required &amp; checked.</p>' ), 'paragraph markup escapes &' );
	$check( false !== strpos( $content, '<div class="wp-block-columns"><!-- wp:column -->' ), 'columns markup' );

	$spec      = $api->read( $form_id );
	$paragraph = $find( $spec['blocks'], 'core/paragraph' );
	$check( 'Fields marked * are required & checked.' === $paragraph['attrs']['content'], 'paragraph text read back' );
	$conditional = $find( $spec['blocks'], 'jet-forms/conditional-block' );
	$check( 'show' === $conditional['attrs']['func_type'] && 'phone' === $conditional['children'][0]['attrs']['name'], 'conditional read back with child' );
	$check( $api->validate( $form_id )['valid'], 'saved layout validates' );

	// A formatted paragraph stays opaque; editing next to it preserves it.
	$rich    = "<!-- wp:paragraph -->\n<p>Keep <strong>bold</strong> text</p>\n<!-- /wp:paragraph -->";
	wp_update_post( wp_slash( array( 'ID' => $form_id, 'post_content' => $rich . "\n\n" . $content ) ) );
	$spec = $api->read( $form_id );
	$check( ! empty( $spec['blocks'][0]['opaque'] ), 'formatted paragraph is opaque' );

	$edit = $api->plan(
		array(
			'form_id'      => $form_id,
			'base_version' => $spec['version'],
			'operations'   => array(
				array( 'op' => 'update_block', 'id' => 'b4', 'attrs' => array( 'content' => 'All fields are optional.' ) ),
				array( 'op' => 'update_block', 'id' => 'b3', 'attrs' => array( 'level' => 2 ) ),
				array( 'op' => 'update_block', 'id' => $find( $spec['blocks'], 'jet-forms/conditional-block' )['id'], 'attrs' => array( 'func_type' => 'hide' ) ),
			),
		)
	);
	$check( ! is_wp_error( $edit ) && $edit['appliable'], 'edit paragraph, heading level, conditional function: ' . wp_json_encode( is_wp_error( $edit ) ? $edit->get_error_messages() : $edit['validation']['errors'] ) );
	$api->apply( $edit['plan_id'], 'layout-' . wp_generate_password( 12, false ) );
	$after = get_post_field( 'post_content', $form_id );
	$check( 0 === strpos( $after, $rich ), 'formatted paragraph preserved' );
	$check( false !== strpos( $after, "<!-- wp:paragraph -->\n<p>All fields are optional.</p>\n<!-- /wp:paragraph -->" ), 'paragraph text updated' );
	$check( false !== strpos( $after, "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">About you</h2>" ), 'heading level 2 (default omitted)' );
	$check( false !== strpos( $after, '"func_type":"hide"' ), 'conditional function updated' );

	$spec   = $api->read( $form_id );
	$opaque = $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'update_block', 'id' => 'b0', 'attrs' => array( 'content' => 'x' ) ) ) ) );
	$check( in_array( 'opaque_block', $codes( $opaque ), true ), 'formatted paragraph cannot be edited' );

	// Back button on the last page lives on the submit button.
	$back = $api->plan(
		array(
			'blueprint' => array(
				'title'  => 'Back on submit',
				'fields' => array(
					array( 'type' => 'text', 'name' => 'one' ),
					array( 'type' => 'page_break', 'label' => 'Next' ),
					array( 'type' => 'text', 'name' => 'two' ),
				),
				'submit' => array( 'label' => 'Send', 'add_prev' => true, 'prev_label' => 'Back' ),
			),
		)
	);
	$check( ! is_wp_error( $back ) && $back['appliable'], 'submit with Back plans' );
	$back_id = (int) $api->apply( $back['plan_id'], 'layout-' . wp_generate_password( 12, false ) )['form_id'];
	$posts[] = $back_id;
	$check( false !== strpos( get_post_field( 'post_content', $back_id ), '<!-- wp:jet-forms/submit-field {"label":"Send","add_prev":true,"prev_label":"Back"} /-->' ), 'submit stores add_prev and prev_label' );

	// Render-state rows and whole-field %field% values.
	$catalog = $api->catalog( array( 'conditions' ) );
	$check( isset( $catalog['conditions']['render_states']['DEFAULT.STATE'] ) && ! isset( $catalog['blocks'] ), 'catalog lists render states' );

	$state_rows = array(
		array( 'operator' => 'render_state', 'render_state' => array( 'DEFAULT.STATE' ) ),
		array( 'field' => 'confirm_email', 'operator' => 'not_equal', 'value' => '%email%' ),
		array( 'or_operator' => true ),
		array( 'field' => 'confirm_email', 'operator' => 'empty', 'value' => '' ),
	);
	$plan = $plan_items(
		array(
			array( 'type' => 'email', 'name' => 'email', 'label' => 'Email' ),
			array( 'type' => 'email', 'name' => 'confirm_email', 'label' => 'Confirm email' ),
			array(
				'type'       => 'conditional',
				'function'   => 'show',
				'conditions' => $state_rows,
				'fields'     => array( array( 'type' => 'paragraph', 'text' => 'Emails do not match.' ) ),
			),
		)
	);
	$check( ! is_wp_error( $plan ) && $plan['appliable'], 'render state + field macro plans: ' . wp_json_encode( is_wp_error( $plan ) ? $plan->get_error_messages() : $plan['validation']['errors'] ) );
	$result      = $api->apply( $plan['plan_id'], 'layout-' . wp_generate_password( 12, false ) );
	$posts[]     = (int) $result['form_id'];
	$stored      = parse_blocks( get_post_field( 'post_content', (int) $result['form_id'] ) );
	$conditional = null;
	foreach ( $stored as $block ) {
		if ( 'jet-forms/conditional-block' === $block['blockName'] ) {
			$conditional = $block;
		}
	}
	$check( $state_rows === $conditional['attrs']['conditions'], 'conditions stored exactly as authored' );
	$spec = $api->read( (int) $result['form_id'] );
	$check( $state_rows === $find( $spec['blocks'], 'jet-forms/conditional-block' )['attrs']['conditions'], 'conditions read back' );
	$check( $api->validate( (int) $result['form_id'] )['valid'], 'saved render-state form validates' );

	// Placement and condition errors.
	$bad = $plan_items(
		array(
			array( 'type' => 'text', 'name' => 'a' ),
			array(
				'type'       => 'conditional',
				'conditions' => array(
					array( 'or_operator' => true ),
					array( 'field' => 'missing', 'operator' => 'equal', 'value' => 'x' ),
					array( 'field' => 'a', 'operator' => 'between', 'value' => '5, 1' ),
					array( 'field' => 'a', 'operator' => 'greater', 'value' => '%a%' ),
					array( 'field' => 'a', 'operator' => 'equal', 'value' => '%a%' ),
					array( 'field' => 'a', 'operator' => 'not_equal', 'value' => '%nowhere%' ),
					array( 'operator' => 'render_state', 'render_state' => array( 'NO.SUCH.STATE' ) ),
					array( 'operator' => 'render_state', 'render_state' => array( 'DEFAULT.STATE' ), 'field' => 'a' ),
					array( 'operator' => 'render_state', 'render_state' => array() ),
				),
				'fields'     => array( array( 'type' => 'text', 'name' => 'b' ) ),
			),
		)
	);
	$bad_codes = $codes( $bad );
	foreach ( array( 'invalid_condition_group', 'missing_field_reference', 'invalid_condition_value', 'invalid_value', 'unknown_render_state' ) as $code ) {
		$check( in_array( $code, $bad_codes, true ), "condition error {$code}" );
	}
	$check( 2 === count( array_keys( $bad_codes, 'missing_field_reference', true ) ), 'missing watched field and missing %field% value both reported' );
	$check( 3 === count( array_keys( $bad_codes, 'invalid_value', true ) ), 'macro with greater, extra key and empty list on a render-state row rejected' );

	$options = $plan_items(
		array(
			array( 'type' => 'select', 'name' => 'plan', 'options' => array( array( 'value' => 'basic', 'label' => 'Basic' ), array( 'value' => 'pro', 'label' => 'Pro' ) ) ),
			array(
				'type'       => 'conditional',
				'conditions' => array(
					array( 'field' => 'plan', 'operator' => 'one_of', 'value' => 'pro, enterprise' ),
					array( 'field' => 'plan', 'operator' => 'not_equal', 'value' => 'basic' ),
				),
				'fields'     => array( array( 'type' => 'text', 'name' => 'company' ) ),
			),
		)
	);
	$check( array( 'unknown_option_value' ) === $codes( $options ), 'conditional value outside the options rejected: ' . wp_json_encode( $codes( $options ) ) );

	// Progress labels: label_progress of each break names the page it ends; the last page keeps JetFormBuilder's label.
	$pages = $api->plan(
		array(
			'blueprint' => array(
				'title'  => 'Progress labels',
				'fields' => array(
					array( 'type' => 'progress_bar' ),
					array( 'type' => 'text', 'name' => 'a' ),
					array( 'type' => 'page_break', 'label' => 'Next', 'label_progress' => 'Contact' ),
					array( 'type' => 'text', 'name' => 'b' ),
				),
			),
		)
	);
	$pages_id = (int) $api->apply( $pages['plan_id'], 'layout-' . wp_generate_password( 12, false ) )['form_id'];
	$posts[]  = $pages_id;
	wp_update_post( array( 'ID' => $pages_id, 'post_status' => 'publish' ) ); // The form block renders published forms only.
	preg_match_all( '/item--label">\s*(.*?)\s*</s', do_blocks( '<!-- wp:jet-forms/form-block {"form_id":' . $pages_id . '} /-->' ), $labels );
	$check( array( 'Contact', 'Last Page' ) === array_slice( $labels[1], 0, 2 ), 'progress bar shows the first page label: ' . wp_json_encode( $labels[1] ) );

	// A trailing page break followed by an empty paragraph (an editor leftover) adds an empty page.
	$content = get_post_field( 'post_content', $pages_id ) . "\n\n<!-- wp:jet-forms/form-break-field {\"label_progress\":\"Confirm\"} /-->\n\n<!-- wp:paragraph -->\n<p></p>\n<!-- /wp:paragraph -->";
	wp_update_post( wp_slash( array( 'ID' => $pages_id, 'post_content' => $content ) ) );
	$check( in_array( 'empty_last_page', array_column( $api->validate( $pages_id )['warnings'], 'code' ), true ), 'empty last page reported' );
	$trailing = preg_replace( '#\s*<!-- wp:paragraph -->\s*<p></p>\s*<!-- /wp:paragraph -->\s*$#', '', get_post_field( 'post_content', $pages_id ) );
	wp_update_post( wp_slash( array( 'ID' => $pages_id, 'post_content' => $trailing ) ) );
	$check( array( 'trailing_page_break' ) === array_values( array_intersect( array( 'trailing_page_break', 'empty_last_page' ), array_column( $api->validate( $pages_id )['warnings'], 'code' ) ) ), 'trailing page break after submit reported' );

	$placement = $api->plan(
		array(
			'operations' => array(
				array( 'op' => 'set_title', 'title' => 'Placement' ),
				array( 'op' => 'add_block', 'type' => 'core/column' ),
				array( 'op' => 'add_block', 'type' => 'core/columns', 'children' => array( array( 'type' => 'jet-forms/text-field', 'attrs' => array( 'name' => 'x' ) ) ) ),
				array( 'op' => 'add_block', 'type' => 'jet-forms/repeater-field', 'attrs' => array( 'name' => 'r' ), 'children' => array( array( 'type' => 'jet-forms/form-break-field' ) ) ),
			),
		)
	);
	$check( 3 === count( array_keys( $codes( $placement ), 'invalid_parent', true ) ), 'column at root, field in columns, page break in repeater rejected' );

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
