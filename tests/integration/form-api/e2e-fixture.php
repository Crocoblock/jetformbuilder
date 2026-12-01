<?php
/**
 * Server side of the editor/frontend E2E check (see e2e.mjs).
 *
 * wp eval-file …/e2e-fixture.php seed|verify|cleanup [base64 state]
 *
 * State travels through arguments and output (an "E2E_STATE <base64>" line from seed), so WP-CLI can
 * run in another environment than the browser, for example inside a wp-env container.
 *
 * seed:    creates a draft through the Form API with every profiled block and both actions,
 *          publishes it on a page, writes ids, URLs and a short-lived admin auth cookie.
 *          A second form (preset, time/datetime/color/range/phone, conditional hide, emails with
 *          OR and negated conditions) is published on a second page; a temporary mu-plugin
 *          captures its emails through `pre_wp_mail`.
 * verify:  after the editor saved the form, checks that FormSpec semantics are unchanged and
 *          that the frontend submissions produced the expected records and emails.
 * cleanup: removes the forms, pages, records, revisions and the mail-capture mu-plugin.
 */

use JFB_Modules\Form_Api\Spec\Model;

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$mode       = (string) ( $args[0] ?? '' );
$admins     = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ids' ) );
wp_set_current_user( (int) $admins[0] );
$api = jet_form_builder()->form_api();

$mail_plugin = WPMU_PLUGIN_DIR . '/jfb-form-api-e2e-mail.php';
$mail_option = 'jfb_form_api_e2e_mail';

// Attachment ID behind a stored media value (an ID, a URL or JSON with either).
$e2e_attachment = function ( string $value ) {
	$decoded = json_decode( $value, true );
	$value   = is_array( $decoded ) ? (string) ( $decoded['id'] ?? $decoded[0]['id'] ?? $decoded['url'] ?? $decoded[0]['url'] ?? reset( $decoded ) ) : $value;

	return ctype_digit( $value ) ? (int) $value : attachment_url_to_postid( $value );
};

$semantic = function ( array $spec ) {
	$strip = function ( array $nodes ) use ( &$strip ) {
		return array_map(
			function ( $node ) use ( $strip ) {
				return array(
					'type'     => $node['type'],
					'attrs'    => $node['attrs'] ?? null,
					'children' => isset( $node['children'] ) ? $strip( $node['children'] ) : null,
				);
			},
			$nodes
		);
	};

	return array(
		'title'   => $spec['title'],
		'blocks'  => $strip( $spec['blocks'] ),
		'actions' => $spec['actions'],
	);
};

if ( 'seed' === $mode ) {
	$plan = $api->plan(
		array(
			'blueprint' => array(
				'title'   => 'Form API E2E',
				'fields'  => array(
					array( 'type' => 'form_heading', 'label' => 'E2E form', 'desc' => 'Two pages' ),
					array( 'type' => 'progress_bar' ),
					array( 'type' => 'heading', 'text' => 'About you', 'level' => 3 ),
					array( 'type' => 'paragraph', 'text' => 'Terms & conditions apply.' ),
					array( 'type' => 'separator' ),
					array( 'type' => 'text', 'name' => 'full_name', 'label' => 'Name "quoted" & ü', 'required' => true, 'placeholder' => 'Your name', 'maxlength' => 80, 'styles' => array( 'item_normal_color' => '#2456a8' ) ),
					array( 'type' => 'email', 'name' => 'email', 'label' => 'Email', 'required' => true ),
					array( 'type' => 'email', 'name' => 'email_confirm', 'label' => 'Repeat email' ),
					array(
						'type'       => 'conditional',
						'function'   => 'show',
						'conditions' => array(
							array( 'operator' => 'render_state', 'render_state' => array( 'DEFAULT.STATE' ) ),
							array( 'field' => 'email_confirm', 'operator' => 'not_equal', 'value' => '%email%' ),
						),
						'fields'     => array( array( 'type' => 'paragraph', 'text' => 'E2E emails differ' ) ),
					),
					array( 'type' => 'textarea', 'name' => 'message', 'label' => 'Message', 'default' => "Line 1\nLine 2" ),
					array( 'type' => 'number', 'name' => 'amount', 'label' => 'Amount', 'min' => 1, 'max' => 10, 'step' => 1 ),
					array( 'type' => 'calculated', 'name' => 'doubled', 'label' => 'Doubled', 'calc_formula' => 'Math.round(%amount% * 2.5)', 'precision' => 0 ),
					array( 'type' => 'hidden', 'name' => 'campaign', 'field_value' => 'manual_input', 'hidden_value' => 'autumn' ),
					array( 'type' => 'date', 'name' => 'visit_date', 'label' => 'Visit date' ),
					array( 'type' => 'switcher', 'name' => 'agree', 'label' => 'I agree', 'value_active' => 'yes' ),
					array( 'type' => 'select', 'name' => 'topic', 'label' => 'Topic', 'placeholder' => 'Choose', 'options' => array( array( 'value' => 'sales', 'label' => 'Sales' ), array( 'value' => 'support', 'label' => 'Support' ) ) ),
					array( 'type' => 'radio', 'name' => 'contact', 'label' => 'Contact by', 'options' => array( array( 'value' => 'mail', 'label' => 'Mail' ), array( 'value' => 'phone', 'label' => 'Phone' ) ) ),
					array(
						'type'       => 'conditional',
						'function'   => 'show',
						'conditions' => array( array( 'field' => 'contact', 'operator' => 'equal', 'value' => 'phone' ) ),
						'fields'     => array( array( 'type' => 'text', 'name' => 'call_time', 'label' => 'Best time to call' ) ),
					),
					array( 'type' => 'checkbox', 'name' => 'extras', 'label' => 'Extras', 'options' => array( array( 'value' => 'news', 'label' => 'Newsletter' ), array( 'value' => 'call', 'label' => 'Call me' ) ) ),
					array( 'type' => 'repeater', 'name' => 'items', 'label' => 'Items', 'new_item_label' => 'Add item', 'fields' => array( array( 'type' => 'text', 'name' => 'item_name', 'label' => 'Item' ) ) ),
					array( 'type' => 'page_break', 'label' => 'Next page', 'add_prev' => true, 'prev_label' => 'Back' ),
					array(
						'type'    => 'columns',
						'columns' => array(
							array( array( 'type' => 'text', 'name' => 'comment', 'label' => 'Comment' ) ),
							array( array( 'type' => 'paragraph', 'text' => 'Almost done.' ) ),
						),
					),
				),
				'submit'  => array( 'label' => 'Send it', 'add_prev' => true, 'prev_label' => 'Back' ),
				'actions' => array(
					array( 'type' => 'save_record' ),
					array(
						'type'       => 'insert_post',
						'fields_map' => array( 'full_name' => 'post_title', 'message' => 'post_content' ),
						'conditions' => array( array( 'field' => 'topic', 'operator' => 'one_of', 'value' => 'support, sales' ) ),
					),
					array( 'type' => 'send_email', 'subject' => 'E2E %full_name%', 'content' => 'Topic: %topic%', 'enabled' => false ),
				),
			),
		)
	);
	if ( is_wp_error( $plan ) || empty( $plan['plan_id'] ) ) {
		echo 'seed plan failed: ', wp_json_encode( is_wp_error( $plan ) ? $plan->get_error_messages() : $plan['validation'] ), "\n";
		exit( 1 );
	}
	$applied = $api->apply( $plan['plan_id'], 'e2e-' . wp_generate_password( 12, false ) );
	$form_id = (int) $applied['form_id'];
	$before  = $api->read( $form_id );

	wp_update_post( array( 'ID' => $form_id, 'post_status' => 'publish' ) ); // publishing is a human step in the product.
	$page_id = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Form API E2E page',
			'post_content' => '<!-- wp:jet-forms/form-block {"form_id":' . $form_id . '} /-->',
		)
	);

	// Second form: preset, more field types, conditional hide, action conditions with OR and negate.
	$extended = $api->plan(
		array(
			'blueprint' => array(
				'title'   => 'Form API E2E extended',
				'fields'  => array(
					array( 'type' => 'email', 'name' => 'me', 'label' => 'Me' ),
					array( 'type' => 'time', 'name' => 'at', 'label' => 'At' ),
					array( 'type' => 'datetime', 'name' => 'when', 'label' => 'When' ),
					array( 'type' => 'color', 'name' => 'shade', 'label' => 'Shade' ),
					array( 'type' => 'range', 'name' => 'size', 'label' => 'Size', 'min' => 0, 'max' => 10, 'step' => 1 ),
					array( 'type' => 'phone', 'name' => 'tel_no', 'label' => 'Phone', 'default_country' => 'us' ),
					array( 'type' => 'media', 'name' => 'photo', 'label' => 'Photo', 'allowed_mimes' => array( 'image/png' ), 'insert_attachment' => true ),
					array(
						'type'       => 'conditional',
						'function'   => 'hide',
						'conditions' => array( array( 'field' => 'size', 'operator' => 'greater', 'value' => '5' ) ),
						'fields'     => array( array( 'type' => 'paragraph', 'text' => 'E2E small size' ) ),
					),
				),
				'submit'  => array( 'label' => 'Send extended' ),
				'preset'  => array( 'source' => 'user', 'map' => array( 'me' => 'user_email' ) ),
				'actions' => array(
					array( 'type' => 'save_record' ),
					array(
						'type'               => 'send_email',
						'subject'            => 'E2E-MAIL or',
						'content'            => 'Size %size%',
						'conditions'         => array( array( 'field' => 'size', 'operator' => 'greater', 'value' => '8' ), array( 'field' => 'shade', 'operator' => 'equal', 'value' => '#ff0000' ) ),
						'condition_operator' => 'or',
					),
					array(
						'type'       => 'send_email',
						'subject'    => 'E2E-MAIL negate',
						'content'    => 'Size %size%',
						'conditions' => array( array( 'field' => 'size', 'operator' => 'less', 'value' => '5', 'negate' => true ) ),
					),
					array(
						'type'       => 'send_email',
						'subject'    => 'E2E-MAIL never',
						'content'    => 'Size %size%',
						'conditions' => array( array( 'field' => 'shade', 'operator' => 'equal', 'value' => '#ff0000', 'negate' => true ) ),
					),
				),
			),
		)
	);
	if ( is_wp_error( $extended ) || empty( $extended['plan_id'] ) ) {
		echo 'extended seed plan failed: ', wp_json_encode( is_wp_error( $extended ) ? $extended->get_error_messages() : $extended['validation'] ), "\n";
		exit( 1 );
	}
	$extended_id = (int) $api->apply( $extended['plan_id'], 'e2e-' . wp_generate_password( 12, false ) )['form_id'];
	wp_update_post( array( 'ID' => $extended_id, 'post_status' => 'publish' ) );
	$extended_page = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Form API E2E extended page',
			'post_content' => '<!-- wp:jet-forms/form-block {"form_id":' . $extended_id . '} /-->',
		)
	);

	wp_mkdir_p( WPMU_PLUGIN_DIR );
	file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- temporary test mu-plugin, removed by cleanup.
		$mail_plugin,
		"<?php\n// Temporary: captures E2E-MAIL emails of the Form API E2E (removed by its cleanup).\nadd_filter( 'pre_wp_mail', function ( \$result, \$atts ) {\n\tif ( 0 !== strpos( (string) \$atts['subject'], 'E2E-MAIL' ) ) {\n\t\treturn \$result;\n\t}\n\t\$sent   = (array) get_option( '{$mail_option}', array() );\n\t\$sent[] = \$atts['subject'];\n\tupdate_option( '{$mail_option}', \$sent, false );\n\treturn true;\n}, 10, 2 );\n"
	);
	delete_option( $mail_option );

	$expiration    = time() + HOUR_IN_SECONDS;
	$records_table = (bool) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SHOW TABLES LIKE %s', $GLOBALS['wpdb']->prefix . 'jet_fb_records' ) );
	$user_id    = (int) $admins[0];
	echo 'E2E_STATE ', base64_encode( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- transport encoding for the test harness.
		wp_json_encode(
			array(
				'form_id'   => $form_id,
				'page_id'   => $page_id,
				'extended_id'       => $extended_id,
				'extended_page_id'  => $extended_page,
				'extended_page_url' => get_permalink( $extended_page ),
				'admin_email'       => get_userdata( $user_id )->user_email,
				'before'    => $semantic( $before ),
				'edit_url'  => admin_url( 'post.php?post=' . $form_id . '&action=edit' ),
				'page_url'  => get_permalink( $page_id ),
				'home'      => home_url(),
				'cookies'   => array(
					array( 'name' => AUTH_COOKIE, 'value' => wp_generate_auth_cookie( $user_id, $expiration, 'auth' ), 'path' => '/wp-admin' ),
					array( 'name' => LOGGED_IN_COOKIE, 'value' => wp_generate_auth_cookie( $user_id, $expiration, 'logged_in' ), 'path' => '/' ),
				),
				'record_id' => $records_table ? (int) $GLOBALS['wpdb']->get_var( "SELECT MAX(id) FROM {$GLOBALS['wpdb']->prefix}jet_fb_records" ) : 0, // The table is created on the first submission.
			)
		)
	), "\n";
	echo "seeded forms {$form_id}, {$extended_id}, pages {$page_id}, {$extended_page}\n";
	exit( 0 );
}

$state = json_decode( (string) base64_decode( (string) ( $args[1] ?? '' ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- transport encoding for the test harness.
if ( ! is_array( $state ) || empty( $state['form_id'] ) ) {
	echo "missing E2E state\n";
	exit( 1 );
}

if ( 'verify' === $mode ) {
	global $wpdb;
	$failures = array();
	$after    = $api->read( (int) $state['form_id'] );

	if ( wp_json_encode( $semantic( $after ) ) !== wp_json_encode( $state['before'] ) ) {
		$failures[] = "editor save changed form semantics:\nBEFORE " . wp_json_encode( $state['before'] ) . "\nAFTER  " . wp_json_encode( $semantic( $after ) );
	}
	$validation = $api->validate( (int) $state['form_id'] );
	if ( ! $validation['valid'] || $validation['coverage'] ) {
		$failures[] = 'validation after editor save: ' . wp_json_encode( $validation );
	}

	$records = $wpdb->get_results( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}jet_fb_records WHERE form_id = %d AND id > %d", $state['form_id'], $state['record_id'] ), ARRAY_A );
	if ( 1 !== count( $records ) ) {
		$failures[] = 'expected exactly one form record, got ' . count( $records );
	} else {
		$fields = $wpdb->get_results( $wpdb->prepare( "SELECT field_name, field_value FROM {$wpdb->prefix}jet_fb_records_fields WHERE record_id = %d", $records[0]['id'] ), ARRAY_A );
		$values = array_column( $fields, 'field_value', 'field_name' );
		$expect = array(
			'full_name' => 'E2E Visitor',
			'email'     => 'e2e@example.com',
			'email_confirm' => 'e2e@example.com',
			'amount'    => '3',
			'topic'     => 'support',
			'contact'   => 'phone',
			'doubled'   => '8',
			'campaign'  => 'autumn',
			'visit_date' => '2026-11-05',
			'call_time'  => 'evening',
			'comment'    => 'Page two',
		);
		$items = json_decode( (string) ( $values['items'] ?? '' ), true );
		if ( ! is_array( $items ) || array( 'First item', 'Second item' ) !== array_values( array_column( $items, 'item_name' ) ) ) {
			$failures[] = 'repeater rows: ' . wp_json_encode( $values['items'] ?? null );
		}
		foreach ( $expect as $name => $value ) {
			if ( ( $values[ $name ] ?? null ) !== $value ) {
				$failures[] = "record field {$name}: expected {$value}, got " . wp_json_encode( $values[ $name ] ?? null );
			}
		}
	}

	$inserted = get_posts( array( 'post_type' => 'post', 'post_status' => 'draft', 'title' => 'E2E Visitor', 'fields' => 'ids', 'date_query' => array( array( 'after' => '10 minutes ago' ) ) ) );
	if ( 1 !== count( $inserted ) ) {
		$failures[] = 'expected one draft post created by insert_post, got ' . count( $inserted );
	} elseif ( "Line 1\nLine 2" !== str_replace( "\r\n", "\n", get_post_field( 'post_content', $inserted[0] ) ) ) { // browsers submit textarea lines as CRLF.
		$failures[] = 'inserted post content: ' . wp_json_encode( get_post_field( 'post_content', $inserted[0] ) );
	}

	// Extended form: one record with the typed values; emails by action conditions.
	$extended = $wpdb->get_results( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}jet_fb_records WHERE form_id = %d", $state['extended_id'] ), ARRAY_A );
	if ( 1 !== count( $extended ) ) {
		$failures[] = 'expected one record of the extended form, got ' . count( $extended );
	} else {
		$fields = $wpdb->get_results( $wpdb->prepare( "SELECT field_name, field_value FROM {$wpdb->prefix}jet_fb_records_fields WHERE record_id = %d", $extended[0]['id'] ), ARRAY_A );
		$values = array_column( $fields, 'field_value', 'field_name' );
		$expect = array(
			'me'    => $state['admin_email'],
			'at'    => '10:30',
			'when'  => '2026-11-05T10:30',
			'shade' => '#ff0000',
			'size'  => '7',
		);
		foreach ( $expect as $name => $value ) {
			if ( ( $values[ $name ] ?? null ) !== $value ) {
				$failures[] = "extended record field {$name}: expected {$value}, got " . wp_json_encode( $values[ $name ] ?? null );
			}
		}
		if ( false === strpos( (string) ( $values['tel_no'] ?? '' ), '2025550123' ) ) {
			$failures[] = 'extended record phone: ' . wp_json_encode( $values['tel_no'] ?? null );
		}
		$photo = $e2e_attachment( (string) ( $values['photo'] ?? '' ) );
		if ( ! $photo || 'image/png' !== get_post_mime_type( $photo ) ) {
			$failures[] = 'uploaded media did not become a PNG attachment: ' . wp_json_encode( $values['photo'] ?? null );
		}
	}
	$mails = (array) get_option( $mail_option, array() );
	sort( $mails );
	if ( array( 'E2E-MAIL negate', 'E2E-MAIL or' ) !== $mails ) {
		$failures[] = 'emails sent by action conditions: ' . wp_json_encode( $mails ) . ' (expected the OR and the negated one, not "never")';
	}

	$spec_after = $api->read( (int) $state['form_id'] );
	foreach ( $spec_after['blocks'] as $node ) {
		if ( 'full_name' === ( $node['attrs']['name'] ?? null ) && array( 'item_normal_color' => '#2456a8' ) !== ( $node['styles']['desktop'] ?? null ) ) {
			$failures[] = 'styles after editor save: ' . wp_json_encode( $node['styles'] ?? null );
		}
	}

	$saved = get_post_field( 'post_content', (int) $state['form_id'] );
	echo 'note: editor saved "&" in paragraph text as ', false !== strpos( $saved, 'Terms &amp; conditions' ) ? '&amp;' : '&', "\n";
	echo $failures ? implode( "\n", $failures ) . "\n" : "OK: editor round trip and frontend submission verified\n";
	exit( $failures ? 1 : 0 );
}

if ( 'cleanup' === $mode ) {
	global $wpdb;
	$records = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}jet_fb_records WHERE form_id = %d", $state['form_id'] ) );
	foreach ( $records as $record_id ) {
		foreach ( array( 'jet_fb_records_fields', 'jet_fb_records_actions', 'jet_fb_records_errors' ) as $table ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . $table ) ) ) {
				$wpdb->delete( $wpdb->prefix . $table, array( 'record_id' => $record_id ) );
			}
		}
		$wpdb->delete( $wpdb->prefix . 'jet_fb_records', array( 'id' => $record_id ) );
	}
	foreach ( wp_get_post_revisions( (int) $state['form_id'] ) as $revision ) {
		wp_delete_post_revision( $revision->ID );
	}
	foreach ( get_posts( array( 'post_type' => 'post', 'post_status' => 'draft', 'title' => 'E2E Visitor', 'fields' => 'ids' ) ) as $inserted_id ) {
		wp_delete_post( $inserted_id, true );
	}
	foreach ( array( $state['form_id'], $state['extended_id'] ?? 0 ) as $cleanup_form ) {
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}jet_fb_records WHERE form_id = %d", $cleanup_form ) ) as $record_id ) {
			$photo = $wpdb->get_var( $wpdb->prepare( "SELECT field_value FROM {$wpdb->prefix}jet_fb_records_fields WHERE record_id = %d AND field_name = 'photo'", $record_id ) );
			$uploads = wp_upload_dir();
			// JetFormBuilder keeps its own copy of uploaded files next to the attachment.
			preg_match_all( '#' . preg_quote( $uploads['baseurl'], '#' ) . '/(jet-form-builder/[^"\\s]+)#', str_replace( '\\/', '/', (string) $photo ), $copies );
			foreach ( $copies[1] as $relative ) {
				$file = realpath( $uploads['basedir'] . '/' . $relative );
				if ( $file && 0 === strpos( $file, realpath( $uploads['basedir'] ) . '/jet-form-builder/' ) ) {
					wp_delete_file( $file );
				}
			}
			$photo = $photo ? $e2e_attachment( (string) $photo ) : 0;
			if ( $photo ) {
				// Multilingual plugins duplicate attachments per language and keep the file while any copy refers to it.
				$relative = (string) get_post_meta( $photo, '_wp_attached_file', true );
				$file     = get_attached_file( $photo, true );
				$copies   = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s", $relative ) );
				foreach ( array_unique( array_merge( array( $photo ), array_map( 'intval', $copies ) ) ) as $attachment_id ) {
					wp_delete_attachment( $attachment_id, true );
				}
				$root = realpath( $uploads['basedir'] ) . '/jet-form-builder';
				if ( $file && file_exists( $file ) && 0 === strpos( realpath( $file ), realpath( $uploads['basedir'] ) . '/' ) ) {
					wp_delete_file( $file );
				}
				// Remove the per-upload folders JetFormBuilder created, while they hold only its index.html.
				for ( $dir = dirname( (string) $file ); $file && 0 === strpos( $dir, $root . '/' ) && is_dir( $dir ); $dir = dirname( $dir ) ) {
					if ( array_diff( scandir( $dir ), array( '.', '..', 'index.html' ) ) ) {
						break;
					}
					wp_delete_file( $dir . '/index.html' );
					rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- test cleanup of its own empty folders.
				}
			}
			foreach ( array( 'jet_fb_records_fields', 'jet_fb_records_actions', 'jet_fb_records_errors' ) as $table ) {
				if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . $table ) ) ) {
					$wpdb->delete( $wpdb->prefix . $table, array( 'record_id' => $record_id ) );
				}
			}
			$wpdb->delete( $wpdb->prefix . 'jet_fb_records', array( 'id' => $record_id ) );
		}
		foreach ( wp_get_post_revisions( (int) $cleanup_form ) as $revision ) {
			wp_delete_post_revision( $revision->ID );
		}
		wp_delete_post( (int) $cleanup_form, true );
	}
	wp_delete_post( (int) $state['page_id'], true );
	wp_delete_post( (int) ( $state['extended_page_id'] ?? 0 ), true );
	if ( file_exists( $mail_plugin ) ) {
		wp_delete_file( $mail_plugin );
	}
	delete_option( $mail_option );
	echo "cleaned up\n";
}
