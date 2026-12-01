<?php
/**
 * Form API checks for Crocoblock Styles: catalog, projection, color writes, class uniqueness,
 * value checks and server-side CSS.
 *
 * Run: wp eval-file tests/integration/form-api/styles-integration.php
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

$codes  = function ( $plan ) {
	return is_wp_error( $plan ) ? array( $plan->get_error_code() ) : array_column( $plan['validation']['errors'], 'code' );
};
$styled = function ( int $form_id ) {
	$found = array();
	foreach ( parse_blocks( get_post_field( 'post_content', $form_id ) ) as $block ) {
		if ( isset( $block['attrs']['crocoblock_styles'] ) ) {
			$found[ $block['attrs']['name'] ?? $block['blockName'] ] = $block['attrs']['crocoblock_styles'];
		}
	}
	return $found;
};

try {
	if ( ! class_exists( '\Crocoblock\Blocks_Style\Registry' ) ) {
		throw new RuntimeException( 'SKIPPED: Crocoblock Styles is not loaded' );
	}

	$catalog = $api->catalog( array( 'styles' ) )['styles'];
	$check( in_array( 'item_normal_color', $catalog['blocks']['jet-forms/text-field']['colors'] ?? array(), true ), 'catalog lists text field color controls' );
	$check( 'typography' === ( $catalog['blocks']['jet-forms/text-field']['controls']['item_typography'] ?? null ) && in_array( 'show_checkbox_decorator', $catalog['blocks']['jet-forms/checkbox-field']['read_only'] ?? array(), true ), 'catalog lists writable controls by type and read-only ones' );
	$check( isset( $catalog['values']['border'], $catalog['values']['range'] ), 'catalog describes value grammar per type' );
	$check( ! isset( $catalog['blocks']['core/paragraph'] ), 'blocks without Styles support are not listed' );
	$check( true === $api->capabilities()['features']['styles'], 'styles feature advertised' );

	$plan = $api->plan(
		array(
			'blueprint' => array(
				'title'  => 'Styles test',
				'fields' => array(
					array( 'type' => 'text', 'name' => 'first', 'label' => 'First', 'styles' => array( 'item_normal_color' => '#2456a8' ) ),
					array( 'type' => 'text', 'name' => 'second', 'label' => 'Second' ),
					array( 'type' => 'paragraph', 'text' => 'Plain' ),
					array( 'type' => 'checkbox', 'name' => 'agree', 'label' => 'Agree', 'options' => array( array( 'value' => 'yes', 'label' => 'Yes' ) ) ),
				),
			),
		)
	);
	$check( ! is_wp_error( $plan ) && $plan['appliable'], 'blueprint with styles plans: ' . wp_json_encode( is_wp_error( $plan ) ? $plan->get_error_messages() : $plan['validation']['errors'] ) );
	$form_id = (int) $api->apply( $plan['plan_id'], 'styles-' . wp_generate_password( 12, false ) )['form_id'];
	$posts[] = $form_id;

	$stored = $styled( $form_id );
	$check( '#2456a8' === ( $stored['first']['item_normal_color'] ?? null ) && preg_match( '/^cb-[a-z0-9]{8}$/', $stored['first']['_uniqueClassName'] ?? '' ), 'color and generated class stored' );
	$check( ! isset( $stored['second'] ), 'unstyled field has no styles attribute' );

	$spec  = $api->read( $form_id );
	$first = $spec['blocks'][0];
	$check( array( 'desktop' => array( 'item_normal_color' => '#2456a8' ) ) === ( $first['styles'] ?? null ), 'styles projected without the class name' );
	$check( ! in_array( 'crocoblock_styles', $first['other_attrs'], true ), 'styles attribute not repeated in other_attrs' );

	// Server render compiles the stored values into CSS scoped by the class.
	global $wp_actions;
	$head_done              = $wp_actions['wp_head'] ?? 0;
	$wp_actions['wp_head']  = 1; // Styles are printed inline once wp_head has run.
	$html                   = render_block( parse_blocks( get_post_field( 'post_content', $form_id ) )[0] );
	$wp_actions['wp_head']  = $head_done;
	$class                  = $stored['first']['_uniqueClassName'];
	$check( false !== strpos( $html, $class ) && (bool) preg_match( '/\.' . preg_quote( $class, '/' ) . '[^{]*\{[^}]*color:\s*#2456a8/', $html ), 'rendered block carries the class and its CSS' );

	// Edit: tablet color, remove a value, second block gets its own class.
	$edit = $api->plan(
		array(
			'form_id'      => $form_id,
			'base_version' => $spec['version'],
			'operations'   => array(
				array( 'op' => 'set_styles', 'id' => 'name:first', 'device' => 'tablet', 'styles' => array( 'item_normal_color' => 'rgba(0, 0, 0, 0.5)' ) ),
				array( 'op' => 'set_styles', 'id' => 'name:first', 'styles' => array( 'item_normal_color' => null, 'item_normal_background_color' => '#fff' ) ),
				array( 'op' => 'set_styles', 'id' => 'name:second', 'styles' => array( 'item_normal_color' => '#a82456' ) ),
			),
		)
	);
	$check( ! is_wp_error( $edit ) && $edit['appliable'], 'set_styles plan: ' . wp_json_encode( is_wp_error( $edit ) ? $edit->get_error_messages() : $edit['validation']['errors'] ) );
	$api->apply( $edit['plan_id'], 'styles-' . wp_generate_password( 12, false ) );
	$stored = $styled( $form_id );
	$check(
		array(
			'_uniqueClassName'             => $class,
			'__tablet'                     => array( 'item_normal_color' => 'rgba(0, 0, 0, 0.5)' ),
			'item_normal_background_color' => '#fff',
		) === $stored['first'],
		'tablet value added, desktop value removed, class kept: ' . wp_json_encode( $stored['first'] )
	);
	$check( $stored['second']['_uniqueClassName'] !== $class, 'second block gets its own class' );

	// A copied block sharing the class gets a new one when styled.
	$content = get_post_field( 'post_content', $form_id );
	$copy    = '<!-- wp:jet-forms/text-field {"name":"third","crocoblock_styles":{"_uniqueClassName":"' . $class . '","item_normal_color":"#111111"}} /-->';
	wp_update_post( wp_slash( array( 'ID' => $form_id, 'post_content' => $content . "\n\n" . $copy ) ) );
	$spec = $api->read( $form_id );
	$dup  = $api->plan( array( 'form_id' => $form_id, 'base_version' => $spec['version'], 'operations' => array( array( 'op' => 'set_styles', 'id' => 'name:third', 'styles' => array( 'item_normal_color' => '#222222' ) ) ) ) );
	$api->apply( $dup['plan_id'], 'styles-' . wp_generate_password( 12, false ) );
	$stored = $styled( $form_id );
	$check( $stored['third']['_uniqueClassName'] !== $class && $stored['first']['_uniqueClassName'] === $class, 'duplicated class replaced on the styled copy only' );

	// Typed controls: typography, dimensions, border, choose and range end up in the rendered CSS.
	$spec      = $api->read( $form_id );
	$submit_id = array_column( $spec['blocks'], 'id', 'type' )['jet-forms/submit-field'];
	$typed     = $api->plan(
		array(
			'form_id'      => $form_id,
			'base_version' => $spec['version'],
			'operations'   => array(
				array(
					'op'     => 'set_styles',
					'id'     => 'name:second',
					'styles' => array(
						'item_typography'    => array( 'size' => '18px', 'weight' => 600, 'transform' => 'uppercase', 'family' => 'Open Sans' ),
						'item_field_padding' => array( 'top' => '10px', 'right' => '12px', 'bottom' => '10px', 'left' => 12 ),
						'item_border'        => array( 'border' => array( 'width' => '2px', 'style' => 'solid', 'color' => '#123456' ), 'radius' => '6px' ),
						'field_alignment'    => 'center',
					),
				),
				array( 'op' => 'set_styles', 'id' => $submit_id, 'device' => 'mobile', 'styles' => array( 'button_width' => '50%' ) ),
			),
		)
	);
	$check( ! is_wp_error( $typed ) && $typed['appliable'], 'typed styles plan: ' . wp_json_encode( is_wp_error( $typed ) ? $typed->get_error_messages() : $typed['validation']['errors'] ) );
	$api->apply( $typed['plan_id'], 'styles-' . wp_generate_password( 12, false ) );
	$stored = $styled( $form_id );
	$check( '600' === $stored['second']['item_typography']['weight'] && '12' === $stored['second']['item_field_padding']['left'], 'numbers stored as strings like the editor does' );
	$blocks = parse_blocks( get_post_field( 'post_content', $form_id ) );
	$submit = array_values( wp_list_filter( $blocks, array( 'blockName' => 'jet-forms/submit-field' ) ) )[0];
	$check( array( 'value' => 50, 'unit' => '%' ) === ( $submit['attrs']['crocoblock_styles']['__mobile']['button_width'] ?? null ), 'range string "50%" stored as { value, unit } on mobile' );

	$wp_actions['wp_head'] = 1;
	$second                = array_values( wp_list_filter( $blocks, array( 'blockName' => 'jet-forms/text-field' ) ) )[1];
	$css                   = render_block( $second ) . render_block( $submit );
	$wp_actions['wp_head'] = $head_done;
	foreach ( array( 'font-size: 18px', 'font-weight: 600', 'text-transform: uppercase', 'font-family: Open Sans', 'padding: 10px 12px 10px 12px', 'border-width: 2px', 'border-style: solid', 'border-color: #123456', 'border-radius: 6px', 'text-align: center', 'width: 50%' ) as $rule ) {
		$check( false !== strpos( $css, $rule ), "rendered CSS has \"{$rule}\"" );
	}

	// Rejections: every type refuses values that could break out of the CSS rule.
	$spec = $api->read( $form_id );
	$bad  = $api->plan(
		array(
			'form_id'      => $form_id,
			'base_version' => $spec['version'],
			'operations'   => array(
				array( 'op' => 'set_styles', 'id' => 'name:first', 'styles' => array( 'item_normal_color' => 'red;}</style><script>' ) ),
				array( 'op' => 'set_styles', 'id' => 'name:first', 'styles' => array( 'item_typography' => array( 'family' => 'Arial;} body{display:none' ) ) ),
				array( 'op' => 'set_styles', 'id' => 'name:first', 'styles' => array( 'item_typography' => array( 'size' => 20 ) ) ),
				array( 'op' => 'set_styles', 'id' => 'name:first', 'styles' => array( 'item_typography' => array( 'colour' => 'red' ) ) ),
				array( 'op' => 'set_styles', 'id' => 'name:first', 'styles' => array( 'item_field_padding' => array( 'top' => 'calc(1px)' ) ) ),
				array( 'op' => 'set_styles', 'id' => 'name:first', 'styles' => array( 'item_border' => array( 'border' => array( 'style' => 'solid;x:y' ) ) ) ),
				array( 'op' => 'set_styles', 'id' => 'name:first', 'styles' => array( 'item_border' => array( 'radius' => array( 'topLeft' => '4px', 'center' => '1px' ) ) ) ),
				array( 'op' => 'set_styles', 'id' => 'name:first', 'styles' => array( 'field_alignment' => 'Center;' ) ),
				array( 'op' => 'set_styles', 'id' => $submit_id, 'styles' => array( 'button_width' => array( 'value' => '1;', 'unit' => 'px' ) ) ),
				array( 'op' => 'set_styles', 'id' => $submit_id, 'styles' => array( 'button_width' => array( 'value' => 10, 'unit' => 'parsec' ) ) ),
				array( 'op' => 'set_styles', 'id' => 'name:agree', 'styles' => array( 'show_checkbox_decorator' => 'none' ) ),
				array( 'op' => 'set_styles', 'id' => 'name:first', 'styles' => array( 'no_such_control' => '#000' ) ),
				array( 'op' => 'set_styles', 'id' => 'name:first', 'device' => 'watch', 'styles' => array( 'item_normal_color' => '#000' ) ),
				array( 'op' => 'set_styles', 'id' => 'b2', 'styles' => array( 'item_normal_color' => '#000' ) ),
			),
		)
	);
	$bad_codes = $codes( $bad );
	foreach ( array( 'invalid_value', 'unsupported_style_control', 'unknown_style_control', 'styles_not_supported' ) as $code ) {
		$check( in_array( $code, $bad_codes, true ), "rejected: {$code}" );
	}
	$check( 11 === count( array_keys( $bad_codes, 'invalid_value', true ) ), 'unsafe values of every type and an unknown device rejected: ' . wp_json_encode( $bad_codes ) );
	$check( 'core/paragraph' === ( $spec['blocks'][2]['type'] ?? null ), 'b2 is the paragraph' );

	$check( $api->validate( $form_id )['valid'], 'styled form validates' );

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
