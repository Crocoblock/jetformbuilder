<?php

namespace JFB_Modules\Form_Api\Profiles;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Strict profiles of JetFormBuilder actions and the official integrations, in the shape the form
 * editor stores. Each profile lists the settings, the risks reported when a plan adds or changes
 * the action, and the lines the person checks before publishing (Review).
 *
 * Shapes and runtime behaviour follow the action classes in jetformbuilder/modules/actions-v2,
 * jetformbuilder/compatibility/jet-engine, jet-form-builder-pdf, jet-booking and jet-engine.
 */
final class Action_Profiles {

	const USER_MESSAGES = array( 'password_mismatch', 'email_exists', 'sanitize_user', 'empty_username', 'empty_email', 'incorrect_old_password' );

	const REGISTER_MESSAGES = array( 'username_exists', 'empty_password', 'already_logged_in', 'not_logged_in', 'not_enough_cap' );

	const POST_PROPS = array( 'ID', 'post_status', 'post_title', 'post_content', 'post_excerpt', 'post_date', 'post_date_gmt', 'post_author', '_thumbnail_id', 'comment_status', 'post_parent' );

	const USER_PROPS = array( 'ID', 'email', 'password', 'confirm_password', 'compare_password', 'first_name', 'last_name', 'user_url', 'display_name', 'description', 'nickname', 'user_nicename' );

	public static function register( Registry $registry ) {
		self::users( $registry );
		self::content( $registry );
		self::messaging( $registry );
		self::services( $registry );
		self::integrations( $registry );
	}

	/**
	 * Roles with more than reading rights.
	 *
	 * @param mixed $roles Role slugs.
	 */
	public static function privileged_roles( $roles ): array {
		$found = array();
		foreach ( (array) $roles as $role ) {
			$object = is_string( $role ) ? get_role( $role ) : null;
			if ( ! $object ) {
				continue;
			}
			$caps = array_keys( array_filter( (array) $object->capabilities ) );
			if ( array_diff( $caps, array( 'read', 'level_0' ) ) ) {
				$found[] = $role;
			}
		}

		return $found;
	}

	private static function users( Registry $registry ) {
		$registry->register_action(
			'register_user',
			array(
				'description'     => 'Create a WordPress user. fields_map is { target: form_field } with targets login, email, password (required), confirm_password, first_name, last_name, user_url. meta_fields_map { form_field: user_meta_key }. user_role: role slugs (never administrator). log_in signs the new user in. allow_register + role_can_register: logged-in users with that role register other people. add_user_id: an already logged-in visitor passes their own ID on instead of registering.',
				'external_effect' => true,
				'settings'        => array(
					'fields_map'            => array(
						'type'          => 'target_map',
						'targets'       => array( 'login', 'email', 'password', 'confirm_password', 'first_name', 'last_name', 'user_url' ),
						'required_keys' => array( 'login', 'email', 'password' ),
						'required'      => true,
					),
					'user_role'             => array( 'type' => 'roles' ),
					'log_in'                => array( 'type' => 'boolean' ),
					'remember_me_field'     => array( 'type' => 'field_ref' ),
					'add_user_id'           => array( 'type' => 'boolean' ),
					'allow_register'        => array( 'type' => 'boolean' ),
					'role_can_register'     => array( 'type' => 'role' ),
					'meta_fields_map'       => array(
						'type'   => 'meta_map',
						'object' => 'user',
					),
					'single_value_as_array' => array( 'type' => 'bool_map' ),
					'messages'              => array(
						'type' => 'messages',
						'keys' => array_merge( self::USER_MESSAGES, self::REGISTER_MESSAGES ),
					),
				),
				'defaults'        => array(
					'user_role' => array( 'subscriber' ),
					'log_in'    => false,
				),
				'required_when'   => array(
					'role_can_register' => array( 'allow_register', true ),
				),
				'risks'           => array(
					array( '*', '__return_true', 'creates_users' ),
					array(
						'user_role',
						function ( $roles ) {
							return (bool) self::privileged_roles( $roles );
						},
						'privileged_role',
					),
					array( 'log_in', true, 'logs_users_in' ),
				),
				'review'          => function ( array $settings ) {
					$lines = array();
					if ( ! empty( $settings['allow_register'] ) ) {
						/* translators: %s: role. */
						$lines[] = sprintf( __( 'Logged-in users with the role "%s" create accounts for other people.', 'jet-form-builder' ), $settings['role_can_register'] ?? '' );
					} else {
						$lines[] = __( 'Anyone who submits the form, including guests, gets a WordPress account. The "Anyone can register" setting of WordPress is not checked.', 'jet-form-builder' );
					}
					$roles = (array) ( $settings['user_role'] ?? array() );
					/* translators: %s: roles. */
					$lines[] = sprintf( __( 'New accounts get the role: %s.', 'jet-form-builder' ), $roles ? implode( ', ', $roles ) : __( 'the WordPress default role', 'jet-form-builder' ) );
					$privileged = self::privileged_roles( $roles );
					if ( $privileged ) {
						/* translators: %s: roles. */
						$lines[] = sprintf( __( 'Careful: %s can do more than read (write, upload or manage). Make sure strangers should get it.', 'jet-form-builder' ), implode( ', ', $privileged ) );
					}
					if ( ! empty( $settings['log_in'] ) ) {
						$lines[] = __( 'The new user is signed in right after registering.', 'jet-form-builder' );
					}
					if ( ! empty( $settings['meta_fields_map'] ) ) {
						$lines[] = __( 'Form values are saved into user meta: check that no field writes something the user should not control.', 'jet-form-builder' );
					}
					return $lines;
				},
			)
		);

		$registry->register_action(
			'update_user',
			array(
				'description'     => 'Update a WordPress user. fields_map is { form_field: target }: the field mapped to ID selects the user (use a hidden field with field_value user_id for "the current user"); targets email, password, confirm_password, compare_password (old password check), first_name, last_name, user_url, display_name, description, nickname, user_nicename, or a user meta key. Roles cannot be set from a field; user_role sets fixed roles (never administrator).',
				'external_effect' => true,
				'settings'        => array(
					'fields_map' => array(
						'type'             => 'prop_map',
						'props'            => self::USER_PROPS,
						'meta'             => true,
						'object'           => 'user',
						'forbidden'        => array( 'role' ),
						'required_targets' => array( 'ID' ),
						'required'         => true,
					),
					'user_role'  => array( 'type' => 'roles' ),
					'messages'   => array(
						'type' => 'messages',
						'keys' => self::USER_MESSAGES,
					),
				),
				'risks'           => array(
					array( '*', '__return_true', 'changes_users' ),
					array(
						'user_role',
						function ( $roles ) {
							return ! empty( $roles );
						},
						'changes_role',
					),
					array(
						'fields_map',
						function ( $map ) {
							return is_array( $map ) && in_array( 'password', $map, true ) && ! in_array( 'compare_password', $map, true );
						},
						'password_without_old_password',
					),
				),
				'review'          => function ( array $settings ) {
					$map   = (array) ( $settings['fields_map'] ?? array() );
					$id    = array_search( 'ID', $map, true );
					/* translators: %s: field name. */
					$lines = array( sprintf( __( 'The user to update is taken from the field "%s". It must be a hidden field with the current user ID; a field visitors can change lets staff with "edit users" rights edit other accounts.', 'jet-form-builder' ), (string) $id ) );
					if ( in_array( 'email', $map, true ) ) {
						$lines[] = __( 'The email address can be changed. There is no confirmation step.', 'jet-form-builder' );
					}
					if ( in_array( 'password', $map, true ) ) {
						$lines[] = in_array( 'compare_password', $map, true )
							? __( 'The password can be changed after checking the old password.', 'jet-form-builder' )
							: __( 'The password can be changed WITHOUT the old password.', 'jet-form-builder' );
					}
					if ( ! empty( $settings['user_role'] ) ) {
						/* translators: %s: roles. */
						$lines[] = sprintf( __( 'The user gets the role(s): %s (only if WordPress allows the change).', 'jet-form-builder' ), implode( ', ', (array) $settings['user_role'] ) );
					}
					$meta = array_diff( $map, self::USER_PROPS );
					if ( $meta ) {
						/* translators: %s: meta keys. */
						$lines[] = sprintf( __( 'User meta written: %s.', 'jet-form-builder' ), implode( ', ', $meta ) );
					}
					return $lines;
				},
			)
		);
	}

	private static function content( Registry $registry ) {
		$registry->register_action(
			'insert_post',
			array(
				'description'     => 'Create or update a post. fields_map is { form_field: target }: ID (updates that post), post_status, post_title, post_content, post_excerpt, post_date, post_date_gmt, post_author, _thumbnail_id, comment_status, post_parent, "jet_tax__<taxonomy>" (terms; missing terms are created) or a post meta key (JetEngine fields included, see get-site-schema). post_status: draft, pending, private, publish, keep-current or from-field (the field mapped to post_status decides). default_meta: fixed [{ key, value }]. single_value_as_array: { form_field: true } stores a single meta value as an array.',
				'external_effect' => true,
				'settings'        => array(
					'post_type'             => array(
						'type'     => 'post_type',
						'required' => true,
					),
					'post_status'           => array(
						'type' => 'enum',
						'enum' => array( 'draft', 'pending', 'private', 'publish', 'keep-current', 'from-field', 'trash' ),
					),
					'fields_map'            => array(
						'type'     => 'prop_map',
						'props'    => self::POST_PROPS,
						'meta'     => true,
						'terms'    => true,
						'object'   => 'post',
						'required' => true,
					),
					'default_meta'          => array(
						'type'   => 'meta_rows',
						'object' => 'post',
					),
					'single_value_as_array' => array( 'type' => 'bool_map' ),
				),
				'defaults'        => array(
					'post_type'   => 'post',
					'post_status' => 'draft',
				),
				'risks'           => array(
					array( 'post_status', 'publish', 'publishes_content' ),
					array( 'post_status', 'from-field', 'status_from_visitor' ),
					array( 'post_status', 'trash', 'trashes_posts' ),
					array(
						'fields_map',
						function ( $map ) {
							return is_array( $map ) && in_array( 'ID', $map, true );
						},
						'updates_posts',
					),
					array(
						'fields_map',
						function ( $map ) {
							return is_array( $map ) && in_array( 'post_author', $map, true );
						},
						'author_from_visitor',
					),
					array(
						'fields_map',
						function ( $map ) {
							return is_array( $map ) && (bool) preg_grep( '/^jet_tax__/', $map );
						},
						'creates_terms',
					),
				),
				'review'          => function ( array $settings ) {
					$map    = (array) ( $settings['fields_map'] ?? array() );
					$status = (string) ( $settings['post_status'] ?? '' );
					$lines  = array();
					/* translators: 1: post type, 2: status. */
					$lines[] = sprintf( __( 'Creates "%1$s" posts with the status "%2$s" for every submission (guests too: the action does not check rights for new posts).', 'jet-form-builder' ), $settings['post_type'] ?? 'post', '' === $status ? 'draft' : $status );
					if ( 'publish' === $status ) {
						$lines[] = __( 'Submissions appear on the site at once, without moderation.', 'jet-form-builder' );
					}
					if ( 'from-field' === $status ) {
						$lines[] = __( 'The visitor chooses the status, including "publish".', 'jet-form-builder' );
					}
					if ( in_array( 'ID', $map, true ) ) {
						$lines[] = __( 'A field with a post ID updates that post: the author of a post (any role) or an editor can change it through this form.', 'jet-form-builder' );
					}
					if ( in_array( 'post_author', $map, true ) ) {
						$lines[] = __( 'The visitor chooses the post author.', 'jet-form-builder' );
					}
					$terms = preg_grep( '/^jet_tax__/', $map );
					if ( $terms ) {
						/* translators: %s: taxonomies. */
						$lines[] = sprintf( __( 'Terms are set in %s; terms that do not exist are created.', 'jet-form-builder' ), implode( ', ', str_replace( 'jet_tax__', '', $terms ) ) );
					}
					return $lines;
				},
			)
		);

		$registry->register_action(
			'insert_term',
			array(
				'description'     => 'Create or update a term. taxonomy: "jet_tax__<taxonomy>". fields_map { form_field: target }: name (required), slug, parent, term_id (updates that term; an empty parent then resets it), or a term meta key. The submitting user needs the right to edit terms of that taxonomy.',
				'external_effect' => true,
				'settings'        => array(
					'taxonomy'   => array(
						'type'     => 'tax_ref',
						'required' => true,
					),
					'fields_map' => array(
						'type'             => 'prop_map',
						'props'            => array( 'term_id', 'name', 'slug', 'parent' ),
						'meta'             => true,
						'object'           => 'term',
						'required_targets' => array( 'name' ),
						'required'         => true,
					),
				),
				'risks'           => array(
					array( '*', '__return_true', 'creates_terms' ),
					array(
						'fields_map',
						function ( $map ) {
							return is_array( $map ) && in_array( 'term_id', $map, true );
						},
						'updates_terms',
					),
				),
				'review'          => function ( array $settings ) {
					$lines = array(
						/* translators: %s: taxonomy. */
						sprintf( __( 'Creates terms in "%s". Only users who can edit terms of this taxonomy succeed; for others the submission fails.', 'jet-form-builder' ), str_replace( 'jet_tax__', '', (string) ( $settings['taxonomy'] ?? '' ) ) ),
					);
					if ( in_array( 'term_id', (array) ( $settings['fields_map'] ?? array() ), true ) ) {
						$lines[] = __( 'A field with a term ID updates any term of this taxonomy.', 'jet-form-builder' );
					}
					return $lines;
				},
			)
		);
	}

	private static function messaging( Registry $registry ) {
		$recipient = array( '', 'admin', 'form', 'custom' );

		$registry->register_action(
			'send_email',
			array(
				'description'     => 'Send an email. mail_to: admin, form (address from the field from_field) or custom (custom_email, comma-separated, no macros). Optional CC/BCC (use_cc_bcc, cc_from/bcc_from with cc_email/bcc_email or cc_field/bcc_field), reply_to form|custom with reply_from_field/reply_to_email, from_name, from_address, content_type text/plain or text/html, attachments (file upload fields or a PDF file field). subject and content may use %field_name% macros.',
				'external_effect' => true,
				'settings'        => array(
					'mail_to'          => array(
						'type'     => 'enum',
						'enum'     => array( 'admin', 'form', 'custom' ),
						'required' => true,
					),
					'from_field'       => array(
						'type'       => 'field_ref',
						'field_type' => 'email',
					),
					'custom_email'     => array( 'type' => 'email_list' ),
					'use_cc_bcc'       => array( 'type' => 'boolean' ),
					'cc_from'          => array(
						'type' => 'enum',
						'enum' => $recipient,
					),
					'cc_email'         => array( 'type' => 'email_list' ),
					'cc_field'         => array( 'type' => 'field_ref' ),
					'bcc_from'         => array(
						'type' => 'enum',
						'enum' => $recipient,
					),
					'bcc_email'        => array( 'type' => 'email_list' ),
					'bcc_field'        => array( 'type' => 'field_ref' ),
					'reply_to'         => array(
						'type' => 'enum',
						'enum' => array( '', 'form', 'custom' ),
					),
					'reply_to_email'   => array(
						'type' => 'plain_text',
						'max'  => 200,
					),
					'reply_from_field' => array( 'type' => 'field_ref' ),
					'from_name'        => array(
						'type' => 'plain_text',
						'max'  => 200,
					),
					'from_address'     => array(
						'type' => 'plain_text',
						'max'  => 200,
					),
					'subject'          => array(
						'type'     => 'plain_text',
						'max'      => 255,
						'required' => true,
					),
					'content_type'     => array(
						'type' => 'enum',
						'enum' => array( 'text/plain', 'text/html' ),
					),
					'disable_format'   => array( 'type' => 'boolean' ),
					'content'          => array(
						'type'     => 'html_text',
						'max'      => 20000,
						'required' => true,
					),
					'attachments'      => array( 'type' => 'field_list' ),
				),
				'defaults'        => array(
					'mail_to'        => 'admin',
					'content_type'   => 'text/plain',
					'reply_to'       => '',
					'disable_format' => true,
				),
				'required_when'   => array(
					'from_field'   => array( 'mail_to', 'form' ),
					'custom_email' => array( 'mail_to', 'custom' ),
				),
				'macro_settings'  => array( 'subject', 'content', 'from_name', 'reply_to_email' ),
				'risks'           => array(
					array( 'mail_to', 'form', 'emails_visitor_address' ),
					array( 'cc_from', 'form', 'emails_visitor_address' ),
					array( 'bcc_from', 'form', 'emails_visitor_address' ),
					array(
						'content',
						function ( $content ) {
							return is_string( $content ) && false !== strpos( $content, '[' );
						},
						'shortcodes_in_email',
					),
				),
				'review'          => function ( array $settings ) {
					$to = array(
						'admin'  => __( 'the site administrator', 'jet-form-builder' ),
						/* translators: %s: field name. */
						'form'   => sprintf( __( 'the address typed into "%s"', 'jet-form-builder' ), $settings['from_field'] ?? '' ),
						'custom' => (string) ( $settings['custom_email'] ?? '' ),
					)[ $settings['mail_to'] ?? 'admin' ] ?? '';
					/* translators: %s: recipient. */
					$lines = array( sprintf( __( 'Sends an email to %s.', 'jet-form-builder' ), $to ) );
					if ( 'form' === ( $settings['mail_to'] ?? '' ) || 'form' === ( $settings['cc_from'] ?? '' ) || 'form' === ( $settings['bcc_from'] ?? '' ) ) {
						$lines[] = __( 'Visitors choose the recipient: anyone can make the site email any address with this text.', 'jet-form-builder' );
					}
					if ( ! empty( $settings['attachments'] ) ) {
						/* translators: %s: field names. */
						$lines[] = sprintf( __( 'Attaches files from: %s.', 'jet-form-builder' ), implode( ', ', (array) $settings['attachments'] ) );
					}
					return $lines;
				},
			)
		);

		$registry->register_action(
			'redirect_to_page',
			array(
				'description'   => 'Redirect after submission: static_page (redirect_page), current_page, inserted_post or custom_url (redirect_url, fixed). redirect_args: form fields added to the URL as query arguments.',
				'settings'      => array(
					'redirect_type'   => array(
						'type'     => 'enum',
						'enum'     => array( 'static_page', 'current_page', 'inserted_post', 'custom_url' ),
						'required' => true,
					),
					'redirect_page'   => array( 'type' => 'page_id' ),
					'redirect_url'    => array( 'type' => 'url' ),
					'redirect_args'   => array( 'type' => 'field_list' ),
					'redirect_hash'   => array(
						'type' => 'plain_text',
						'max'  => 100,
					),
					'open_in_new_tab' => array( 'type' => 'boolean' ),
				),
				'required_when' => array(
					'redirect_page' => array( 'redirect_type', 'static_page' ),
					'redirect_url'  => array( 'redirect_type', 'custom_url' ),
				),
				'risks'         => array(
					array(
						'redirect_url',
						function ( $url ) {
							return is_string( $url ) && wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST );
						},
						'external_redirect',
					),
					array(
						'redirect_args',
						function ( $args ) {
							return ! empty( $args );
						},
						'values_in_url',
					),
				),
				'review'        => function ( array $settings ) {
					$lines = array();
					if ( ! empty( $settings['redirect_args'] ) ) {
						/* translators: %s: field names. */
						$lines[] = sprintf( __( 'Values of %s are added to the address and end up in browser history and server logs.', 'jet-form-builder' ), implode( ', ', (array) $settings['redirect_args'] ) );
					}
					return $lines;
				},
			)
		);

		$registry->register_action(
			'verification',
			array(
				'description'   => 'Email verification: saves the submission and sends a confirmation link to the address in the field mail_to (a form field name); later actions can run on VERIFICATION.SUCCESS. who_can: "" (user and administrator) or admin. lifespan: hours the link is valid ("0" = never expires). custom_email true = no built-in email (add your own Send Email). success_page/failed_page: page IDs. One per form, always first, no conditions.',
				'single'        => true,
				'no_conditions' => true,
				'settings'      => array(
					'who_can'      => array(
						'type' => 'enum',
						'enum' => array( '', 'admin' ),
					),
					'lifespan'     => array( 'type' => 'numeric_string' ),
					'mail_to'      => array( 'type' => 'field_ref' ),
					'custom_email' => array( 'type' => 'boolean' ),
					'success_page' => array( 'type' => 'page_id' ),
					'failed_page'  => array( 'type' => 'page_id' ),
				),
				'defaults'      => array( 'lifespan' => '4' ),
				'risks'         => array( array( 'lifespan', '0', 'link_never_expires' ) ),
			)
		);
	}

	private static function services( Registry $registry ) {
		$registry->register_action(
			'call_webhook',
			array(
				'description'     => 'POST every form value to a fixed URL (webhook_url, no macros; hidden when read). webhook_timeout: seconds as a string.',
				'external_effect' => true,
				'secrets'         => array( 'webhook_url' ),
				'settings'        => array(
					'webhook_url'     => array(
						'type'     => 'static_url',
						'required' => true,
					),
					'webhook_timeout' => array( 'type' => 'numeric_string' ),
				),
				'risks'           => array( array( '*', '__return_true', 'sends_all_data_external' ) ),
				'review'          => function ( array $settings ) {
					/* translators: %s: host. */
					return array( sprintf( __( 'Sends EVERY form value, including hidden fields, to %s. Make sure you trust this address.', 'jet-form-builder' ), (string) wp_parse_url( (string) ( $settings['webhook_url'] ?? '' ), PHP_URL_HOST ) ) );
				},
			)
		);

		$registry->register_action(
			'call_hook',
			array(
				'description'     => 'Run custom code: fires jet-form-builder/custom-action/<hook_name> and the filter jet-form-builder/custom-filter/<hook_name> with all form values.',
				'external_effect' => true,
				'settings'        => array(
					'hook_name' => array(
						'type'     => 'hook_name',
						'required' => true,
					),
				),
				'risks'           => array( array( '*', '__return_true', 'runs_custom_code' ) ),
				'review'          => function ( array $settings ) {
					$name  = (string) ( $settings['hook_name'] ?? '' );
					$lines = array();
					if ( ! has_action( 'jet-form-builder/custom-action/' . $name ) && ! has_filter( 'jet-form-builder/custom-filter/' . $name ) ) {
						/* translators: %s: hook name. */
						$lines[] = sprintf( __( 'No code on this site listens to "%s" yet: the action does nothing until a developer adds it.', 'jet-form-builder' ), $name );
					} else {
						/* translators: %s: hook name. */
						$lines[] = sprintf( __( 'Runs the site code listening to "%s" with all form values. Ask the developer what it does.', 'jet-form-builder' ), $name );
					}
					return $lines;
				},
			)
		);

		$remote        = function ( array $extra ) {
			return array_merge(
				array(
					'use_global' => array( 'type' => 'boolean' ),
					'api_key'    => array( 'type' => 'secret' ),
					'list_id'    => array(
						'type' => 'plain_text',
						'max'  => 100,
					),
					'fields_map' => array( 'type' => 'open_map' ),
				),
				$extra
			);
		};
		$remote_review = function ( string $service ) {
			return function ( array $settings ) use ( $service ) {
				return array(
					/* translators: 1: service, 2: fields. */
					sprintf( __( 'Sends %2$s to %1$s.', 'jet-form-builder' ), $service, implode( ', ', array_filter( (array) ( $settings['fields_map'] ?? array() ) ) ) ),
					! empty( $settings['use_global'] ) ? __( 'Uses the API key from the JetFormBuilder settings.', 'jet-form-builder' ) : __( 'Uses an API key stored in this form.', 'jet-form-builder' ),
				);
			};
		};

		$registry->register_action(
			'mailchimp',
			array(
				'description'     => 'Subscribe to a Mailchimp audience. use_global or api_key (hidden when read), list_id, groups_ids, tags, double_opt_in, fields_map { MERGE_TAG: form_field } with "email" required. List IDs and merge tags come from Mailchimp; ask the user for them.',
				'external_effect' => true,
				'secrets'         => array( 'api_key' ),
				'settings'        => $remote(
					array(
						'groups_ids'    => array( 'type' => 'string_list' ),
						'tags'          => array( 'type' => 'string_list' ),
						'double_opt_in' => array( 'type' => 'boolean' ),
					)
				),
				'risks'           => array( array( '*', '__return_true', 'sends_data_external' ) ),
				'review'          => $remote_review( 'Mailchimp' ),
			)
		);
		$registry->register_action(
			'getresponse',
			array(
				'description'     => 'Add a GetResponse contact. use_global or api_key (hidden when read), list_id (campaign), day_of_cycle, fields_map { email|name|<custom field id>: form_field }.',
				'external_effect' => true,
				'secrets'         => array( 'api_key' ),
				'settings'        => $remote( array( 'day_of_cycle' => array( 'type' => 'numeric_string' ) ) ),
				'risks'           => array( array( '*', '__return_true', 'sends_data_external' ) ),
				'review'          => $remote_review( 'GetResponse' ),
			)
		);
		$registry->register_action(
			'active_campaign',
			array(
				'description'     => 'Sync an ActiveCampaign contact. use_global or api_url + api_key (both hidden when read), list_id, tags, fields_map { email|firstName|lastName|phone|<field id>: form_field }.',
				'external_effect' => true,
				'secrets'         => array( 'api_key', 'api_url' ),
				'settings'        => $remote(
					array(
						'api_url' => array( 'type' => 'url' ),
						'tags'    => array( 'type' => 'string_list' ),
					)
				),
				'risks'           => array( array( '*', '__return_true', 'sends_data_external' ) ),
				'review'          => function ( array $settings ) use ( $remote_review ) {
					$lines = $remote_review( 'ActiveCampaign' )( $settings );
					if ( empty( $settings['use_global'] ) && ! empty( $settings['api_url'] ) ) {
						/* translators: %s: host. */
						$lines[] = sprintf( __( 'API address: %s. The API key and the data go there; it must be your ActiveCampaign account.', 'jet-form-builder' ), (string) wp_parse_url( (string) $settings['api_url'], PHP_URL_HOST ) );
					}
					return $lines;
				},
			)
		);
	}

	private static function integrations( Registry $registry ) {
		$registry->register_action(
			'update_options',
			array(
				'description'     => 'Save form values into a JetEngine options page (only when the submitter can manage options). options_page: a registered options page slug; meta_fields_map { form_field: option key }.',
				'external_effect' => true,
				'settings'        => array(
					'options_page'    => array(
						'type'     => 'options_page',
						'required' => true,
					),
					'meta_fields_map' => array(
						'type'     => 'meta_map',
						'object'   => 'option',
						'required' => true,
					),
				),
				'risks'           => array( array( '*', '__return_true', 'updates_site_options' ) ),
				'review'          => function ( array $settings ) {
					/* translators: %s: options page. */
					return array( sprintf( __( 'Overwrites site options on the JetEngine page "%s" with submitted values (administrators only).', 'jet-form-builder' ), (string) ( $settings['options_page'] ?? '' ) ) );
				},
			)
		);

		$registry->register_action(
			'generate_pdf',
			array(
				'description' => 'Generate a PDF from a JetFormBuilder PDF template (template: ID of a jet-block-template post). fileName may use %field% macros and %_template_name%. save: keep the file as a private attachment. Attach it with Send Email attachments ["generate_pdf_<action id>_filepath"].',
				'settings'    => array(
					'template' => array(
						'type'      => 'post_of_type',
						'post_type' => 'jet-block-template',
						'required'  => true,
					),
					'fileName' => array(
						'type' => 'plain_text',
						'max'  => 200,
					),
					'save'     => array( 'type' => 'boolean' ),
				),
				'review'      => function ( array $settings ) {
					/* translators: %s: template title. */
					return array( sprintf( __( 'PDF template: "%s". Open it and check what personal data it prints.', 'jet-form-builder' ), get_the_title( (int) ( $settings['template'] ?? 0 ) ) ) );
				},
			)
		);

		$booking_field = array( 'type' => 'field_ref' );
		$registry->register_action(
			'apartment_booking',
			array(
				'description'     => 'JetBooking: create a booking. booking_apartment_field and booking_dates_field (required), booking_email_field, booking_multiple_units + booking_capacity_field, disable_wc_integration, booking_wc_price, plus db_columns_map_<column> and wc_fields_map__<checkout field> keys with form field names.',
				'external_effect' => true,
				'settings'        => array(
					'booking_apartment_field' => array_merge( $booking_field, array( 'required' => true ) ),
					'booking_dates_field'     => array_merge( $booking_field, array( 'required' => true ) ),
					'booking_email_field'     => $booking_field,
					'booking_multiple_units'  => array( 'type' => 'boolean' ),
					'booking_capacity_field'  => $booking_field,
					'disable_wc_integration'  => array( 'type' => 'boolean' ),
					'booking_wc_price'        => $booking_field,
				),
				'patterns'        => array(
					'/^db_columns_map_[a-z0-9_]{1,64}$/' => $booking_field,
					'/^wc_fields_map__[a-z0-9_]{1,64}$/' => $booking_field,
				),
				'risks'           => array( array( '*', '__return_true', 'creates_bookings' ) ),
				'review'          => function () {
					return array( __( 'Creates bookings for every submission (guests included). With WooCommerce it fills the cart and sends the visitor to checkout.', 'jet-form-builder' ) );
				},
			)
		);
		$registry->register_action(
			'update_booking',
			array(
				'description'     => 'JetBooking: update a booking. booking_field_id (field with the booking ID, required), booking_field_dates, and booking_field_<column> keys (status, apartment_id, user_email or an additional column) with form field names. Columns user_id, order_id, booking_vendor, import_id and apartment_unit cannot be set.',
				'external_effect' => true,
				'settings'        => array(
					'booking_field_id'    => array_merge( $booking_field, array( 'required' => true ) ),
					'booking_field_dates' => $booking_field,
				),
				'patterns'        => array(
					'/^booking_field_(?!user_id$|order_id$|booking_vendor$|import_id$|booking_id$|apartment_unit$|check_in_date$|check_out_date$)[a-z0-9_]{1,64}$/' => $booking_field,
				),
				'risks'           => array( array( '*', '__return_true', 'changes_bookings' ) ),
				'review'          => function ( array $settings ) {
					$lines = array( __( 'Changes the booking whose ID is submitted, if the visitor may edit it.', 'jet-form-builder' ) );
					if ( isset( $settings['booking_field_status'] ) ) {
						$lines[] = __( 'The visitor sets the booking status.', 'jet-form-builder' );
					}
					return $lines;
				},
			)
		);

		$registry->register_action(
			'insert_custom_content_type',
			array(
				'description'     => 'JetEngine CCT: create or update an item. type: CCT slug; status: a CCT status or from_form_field; fields_map { form_field: cct_field } (cct field _ID updates that item); default_fields { cct_field: fixed value }.',
				'external_effect' => true,
				'settings'        => array(
					'type'           => array(
						'type'     => 'cct',
						'required' => true,
					),
					'status'         => array(
						'type' => 'plain_text',
						'max'  => 50,
					),
					'fields_map'     => array(
						'type'     => 'field_key_map',
						'required' => true,
					),
					'default_fields' => array( 'type' => 'literal_map' ),
				),
				'risks'           => array(
					array( '*', '__return_true', 'creates_items' ),
					array(
						'default_fields',
						function ( $fields ) {
							return is_array( $fields ) && array_intersect( array_keys( $fields ), array( 'cct_author_id', 'cct_status' ) );
						},
						'sets_service_fields',
					),
				),
				'review'          => function ( array $settings ) {
					$lines = array(
						/* translators: %s: CCT slug. */
						sprintf( __( 'Creates items in the Custom Content Type "%s" for every submission.', 'jet-form-builder' ), (string) ( $settings['type'] ?? '' ) ),
					);
					if ( in_array( '_ID', (array) ( $settings['fields_map'] ?? array() ), true ) ) {
						$lines[] = __( 'A field with an item ID updates that item (its author or users with access).', 'jet-form-builder' );
					}
					return $lines;
				},
			)
		);
		$registry->register_action(
			'delete_custom_content_type',
			array(
				'description'     => 'JetEngine CCT: delete the item whose ID is in the field item_id. permission: permitted_users (default), logged_in or anybody.',
				'external_effect' => true,
				'settings'        => array(
					'type'       => array(
						'type'     => 'cct',
						'required' => true,
					),
					'permission' => array(
						'type' => 'enum',
						'enum' => array( 'permitted_users', 'logged_in', 'anybody' ),
					),
					'item_id'    => array(
						'type'     => 'field_ref',
						'required' => true,
					),
				),
				'defaults'        => array( 'permission' => 'permitted_users' ),
				'risks'           => array(
					array( '*', '__return_true', 'deletes_items' ),
					array( 'permission', 'anybody', 'anyone_deletes' ),
					array( 'permission', 'logged_in', 'anyone_deletes' ),
				),
				'review'          => function ( array $settings ) {
					$who = (string) ( $settings['permission'] ?? 'permitted_users' );
					return array(
						'anybody' === $who
							? __( 'ANY visitor, even a guest, can delete ANY item of this type by sending its ID.', 'jet-form-builder' )
							: ( 'logged_in' === $who
								? __( 'Any logged-in user can delete ANY item of this type by sending its ID (no ownership check).', 'jet-form-builder' )
								: __( 'Users with access to the item can delete it.', 'jet-form-builder' ) ),
					);
				},
			)
		);
		$registry->register_action(
			'add_to_data_store',
			array(
				'description' => 'JetEngine Data Stores: add the post IDs from the field "field" to the data store "slug" of the current visitor.',
				'settings'    => array(
					'slug'  => array(
						'type'     => 'key',
						'required' => true,
					),
					'field' => array(
						'type'     => 'field_ref',
						'required' => true,
					),
				),
			)
		);
		$registry->register_action(
			'connect_relation_items',
			array(
				'description'     => 'JetEngine Relations: connect items. relation: relation ID; parent_id and child_id: form fields with IDs; context child|parent; store_items_type replace|append|disconnect.',
				'external_effect' => true,
				'settings'        => array(
					'relation'         => array(
						'type'     => 'numeric_string',
						'required' => true,
					),
					'parent_id'        => array(
						'type'     => 'field_ref',
						'required' => true,
					),
					'child_id'         => array(
						'type'     => 'field_ref',
						'required' => true,
					),
					'context'          => array(
						'type' => 'enum',
						'enum' => array( 'child', 'parent' ),
					),
					'store_items_type' => array(
						'type' => 'enum',
						'enum' => array( 'replace', 'append', 'disconnect' ),
					),
				),
				'risks'           => array(
					array( '*', '__return_true', 'changes_relations' ),
					array( 'store_items_type', 'replace', 'replaces_relations' ),
					array( 'store_items_type', 'disconnect', 'replaces_relations' ),
				),
				'review'          => function ( array $settings ) {
					return array( __( 'Visitors send the IDs to connect; there is no ownership check, so anyone can change relations of any item.', 'jet-form-builder' ) . ( in_array( $settings['store_items_type'] ?? 'replace', array( 'replace', 'disconnect' ), true ) ? ' ' . __( 'Existing connections are removed.', 'jet-form-builder' ) : '' ) );
				},
			)
		);
	}
}
