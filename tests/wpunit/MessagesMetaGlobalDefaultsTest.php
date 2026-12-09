<?php

namespace JFB_Tests\Wpunit;

use Jet_Form_Builder\Admin\Tabs_Handlers\Tab_Handler_Manager;
use Jet_Form_Builder\Form_Messages\Manager;
use Jet_Form_Builder\Form_Messages\Msg_Router;
use Jet_Form_Builder\Request\Parser_Context;
use JFB_Modules\Post_Type\Actions\Import_Action;
use JFB_Modules\Post_Type\Meta\Messages_Meta;
use JFB_Modules\Post_Type\Module;

require_once __DIR__ . '/../_support/Ajax_Die_Signal.php';

/**
 * Resolution order of form messages:
 * per-form override -> global default (Message Manager) -> built-in default.
 *
 * Covers the upgrade scenarios: forms created before the Message Manager
 * existed either have no `_jf_messages` row at all, or a row that is a full
 * copy of the built-in defaults (the old editor saved the whole set on the
 * first edit), possibly with a few real overrides mixed in. Between 2022 and
 * 3.5.x the copy held the short labels ("Submit failed.") instead of the
 * texts. Such copies follow the global default; any other stored text is an
 * override and always wins.
 */
class MessagesMetaGlobalDefaultsTest extends \Codeception\TestCase\WPTestCase {

	private const GLOBAL_OPTION = 'jet_form_builder_settings__message-manager-tab';

	private const OPT_OUT_FILTER = 'jet-form-builder/messages/legacy-copy-yields-to-global';

	/**
	 * `_jf_messages` as saved by plugin versions 2022-07 .. 3.5.x: the label of
	 * every type instead of its text.
	 */
	private const LABEL_COPY = array(
		'success'           => 'Form successfully submitted.',
		'failed'            => 'Submit failed.',
		'validation_failed' => 'Validation error',
		'captcha_failed'    => 'Captcha validation failed',
		'invalid_email'     => 'Entered an invalid email',
		'empty_field'       => 'Required field is empty',
		'internal_error'    => 'Internal server error',
		'upload_max_files'  => 'Media Specific: Max files limit',
		'upload_max_size'   => 'Media Specific: Max size reached',
		'upload_mime_types' => 'Media Specific: File type error',
	);

	/** @var Messages_Meta */
	private $meta;

	/** @var int */
	private $original_user_id = 0;

	/** @var array */
	private $original_post = array();

	/** @var array */
	private $original_get = array();

	/** @var mixed */
	private $original_live_form_id;

	/** @var mixed */
	private $original_router_form_id;

	/** @var array */
	private $original_router_types = array();

	/** @var array[] tag, callback, priority */
	private $added_filters = array();

	/** @var Import_Action|null */
	private $import_action;

	/** @var \Jet_Form_Builder\Admin\Tabs_Handlers\Base_Handler|null */
	private $removed_tab;

	/** @var array */
	private $original_request = array();

	/** @var string[]|null Locales the locale switcher accepted before the test. */
	private $original_switcher_languages;

	/** @var string[] */
	private $added_shortcodes = array();

	/** @var int */
	private $probe_calls = 0;

	public function setUp(): void {
		parent::setUp();

		delete_option( self::GLOBAL_OPTION );

		$this->original_user_id = get_current_user_id();
		$this->original_post    = $_POST;
		$this->original_get     = $_GET;

		$this->original_live_form_id = jet_fb_live()->form_id;
		$this->original_request      = $this->context_request_property()->getValue( jet_fb_context() );
		$this->probe_calls           = 0;

		$router                        = jet_form_builder()->msg_router;
		$this->original_router_form_id = $this->router_form_id_property()->getValue( $router );
		$this->original_router_types   = $this->router_manager()->_types;

		$this->meta = new Messages_Meta();
	}

	public function tearDown(): void {
		foreach ( $this->added_filters as $filter ) {
			remove_filter( $filter[0], $filter[1], $filter[2] );
		}

		$this->added_filters = array();

		if ( $this->removed_tab ) {
			Tab_Handler_Manager::instance()->install( $this->removed_tab );
			$this->removed_tab = null;
		}

		if ( $this->import_action ) {
			remove_action( 'admin_action_jet_fb_import', array( $this->import_action, 'do_action' ) );
			$this->import_action = null;
		}

		while ( function_exists( 'is_locale_switched' ) && is_locale_switched() ) {
			restore_previous_locale();
		}

		if ( null !== $this->original_switcher_languages ) {
			$this->switcher_languages_property()->setValue(
				$GLOBALS['wp_locale_switcher'],
				$this->original_switcher_languages
			);
			$this->original_switcher_languages = null;
		}

		foreach ( $this->added_shortcodes as $tag ) {
			remove_shortcode( $tag );
		}

		$this->added_shortcodes = array();

		jet_fb_context()->set_request( $this->original_request );

		delete_option( self::GLOBAL_OPTION );

		$_POST = $this->original_post;
		$_GET  = $this->original_get;

		jet_fb_live()->form_id = $this->original_live_form_id;

		$router = jet_form_builder()->msg_router;
		$router->get_builder()->set_form_status( null );
		$this->router_form_id_property()->setValue( $router, $this->original_router_form_id );
		$this->router_manager()->_types = $this->original_router_types;

		wp_set_current_user( $this->original_user_id );

		parent::tearDown();
	}

	private function router_form_id_property(): \ReflectionProperty {
		$property = new \ReflectionProperty( Msg_Router::class, 'form_id' );
		$property->setAccessible( true );

		return $property;
	}

	private function router_manager(): Manager {
		$property = new \ReflectionProperty( Msg_Router::class, 'manager' );
		$property->setAccessible( true );

		return $property->getValue( jet_form_builder()->msg_router );
	}

	private function add_test_filter( string $tag, callable $callback, int $priority = 10, int $args = 1 ): void {
		add_filter( $tag, $callback, $priority, $args );

		$this->added_filters[] = array( $tag, $callback, $priority );
	}

	private function create_form(): int {
		return (int) self::factory()->post->create( array( 'post_type' => Module::SLUG ) );
	}

	private function set_global( array $messages ): void {
		update_option( self::GLOBAL_OPTION, wp_json_encode( $messages ), false );
	}

	/**
	 * What the old plugin version stored after the first edit in the editor.
	 */
	private function store_legacy_full_copy( int $form_id, array $overrides = array() ): void {
		$stored = array_merge( $this->meta->get_values(), $overrides );

		update_post_meta( $form_id, '_jf_messages', wp_json_encode( $stored ) );
	}

	private function value_of( array $messages, string $type ): string {
		$message = $messages[ $type ];

		return is_array( $message ) ? $message['value'] : $message;
	}

	/**
	 * Stores `_jf_messages` exactly as given, the way older versions wrote it.
	 */
	private function store_raw( int $form_id, array $stored ): void {
		update_post_meta( $form_id, '_jf_messages', wp_slash( wp_json_encode( $stored ) ) );
	}

	/**
	 * Adds the message types that the security modules register.
	 */
	private function register_security_types(): void {
		$this->add_test_filter(
			'jet-form-builder/message-types',
			static function ( $types ) {
				$types['csrf_failed']  = array(
					'label' => 'CSRF token validation failed',
					'value' => 'Invalid token',
				);
				$types['nonce_failed'] = array(
					'label' => 'WP nonce validation failed',
					'value' => 'Invalid nonce',
				);
				$types['honeypot']     = array(
					'label' => 'Honeypot validation failed',
					'value' => 'You are not allowed to fill in the honeypot field',
				);

				return $types;
			}
		);
	}

	/**
	 * Simulates a translated site: the given English source strings of the
	 * plugin text domain come back translated.
	 *
	 * @param array $map english => translated
	 */
	private function translate_plugin_strings( array $map ): void {
		$this->add_test_filter(
			'gettext',
			static function ( $translation, $text, $domain ) use ( $map ) {
				if ( 'jet-form-builder' === $domain && isset( $map[ $text ] ) ) {
					return $map[ $text ];
				}

				return $translation;
			},
			10,
			3
		);
	}

	private function force_capability( string $cap, bool $grant ): void {
		$this->add_test_filter(
			'user_has_cap',
			static function ( $allcaps ) use ( $cap, $grant ) {
				$allcaps[ $cap ] = $grant;

				return $allcaps;
			},
			99
		);
	}

	private function stored_global(): array {
		$raw = get_option( self::GLOBAL_OPTION, '' );

		return is_string( $raw ) && '' !== $raw ? (array) json_decode( $raw, true ) : array();
	}

	private function create_admin(): int {
		return (int) self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Renders the message of a status through the same objects the form
	 * uses on the page, and returns the text the visitor reads.
	 */
	private function rendered_message_text( int $form_id, string $status ): string {
		$router = jet_form_builder()->msg_router;

		// Drop the per-request cache of the router, a real request starts clean.
		$this->router_form_id_property()->setValue( $router, null );
		$this->router_manager()->_types = array();

		$builder = $router->get_builder( array( 'form_id' => $form_id ) );

		try {
			$html = $builder->set_form_status( $status )->get_rendered_messages();
		} finally {
			$builder->set_form_status( null );
		}

		$dom = new \DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8" ?><body>' . $html . '</body>' );
		libxml_clear_errors();

		$div = $dom->getElementsByTagName( 'div' )->item( 0 );

		$this->assertNotNull( $div, 'The message block must be rendered: ' . $html );
		$this->assertStringContainsString( 'jet-form-builder-message', $div->getAttribute( 'class' ) );

		return $div->textContent;
	}

	/**
	 * Calls the Message Manager tab handler the way the settings page does
	 * and returns the decoded JSON response.
	 *
	 * @param array       $post    Unslashed values as typed by the user.
	 * @param int         $user_id
	 * @param string|null $nonce   `valid`, `invalid` or null for no nonce.
	 */
	private function save_via_handler( array $post, int $user_id, ?string $nonce = 'valid' ): array {
		wp_set_current_user( $user_id );

		$_POST = wp_slash( $post );

		if ( 'valid' === $nonce ) {
			$_POST['_nonce'] = wp_create_nonce( 'jfb-settings' );
		} elseif ( 'invalid' === $nonce ) {
			$_POST['_nonce'] = 'deadbeef00';
		}

		$handler = Tab_Handler_Manager::instance()->tab( 'message-manager-tab' );

		return $this->capture_ajax_response(
			static function () use ( $handler ) {
				$handler->on_raw_request();
			}
		);
	}

	private function capture_ajax_response( callable $callback ): array {
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'ajax_die_handler' ) );

		ob_start();

		try {
			$callback();
		} catch ( Ajax_Die_Signal $signal ) {
			// Expected: wp_send_json_*() always ends the request.
		} finally {
			$captured = ob_get_clean();
			remove_filter( 'wp_die_ajax_handler', array( $this, 'ajax_die_handler' ) );
			remove_filter( 'wp_doing_ajax', '__return_true' );
		}

		$decoded = json_decode( (string) $captured, true );

		$this->assertIsArray( $decoded, 'The handler must answer with JSON.' );
		$this->assertArrayHasKey( 'success', $decoded );

		return $decoded;
	}

	public function ajax_die_handler() {
		return static function () {
			throw new Ajax_Die_Signal();
		};
	}

	public function test_untouched_form_without_row_uses_builtin_defaults(): void {
		$form_id  = $this->create_form();
		$messages = $this->meta->query( $form_id );

		foreach ( $this->meta->get_values() as $type => $default ) {
			$this->assertSame( $default, $this->value_of( $messages, $type ), $type );
		}
	}

	public function test_untouched_form_without_row_uses_global_default(): void {
		$form_id = $this->create_form();
		$this->set_global( array( 'success' => 'Global success' ) );

		$messages = $this->meta->query( $form_id );

		$this->assertSame( 'Global success', $this->value_of( $messages, 'success' ) );
		$this->assertSame(
			$this->meta->get_values()['failed'],
			$this->value_of( $messages, 'failed' )
		);
	}

	public function test_legacy_full_copy_without_global_keeps_builtin_defaults(): void {
		$form_id = $this->create_form();
		$this->store_legacy_full_copy( $form_id );

		$messages = $this->meta->query( $form_id );

		foreach ( $this->meta->get_values() as $type => $default ) {
			$this->assertSame( $default, $this->value_of( $messages, $type ), $type );
		}
	}

	public function test_legacy_full_copy_does_not_shadow_global_default(): void {
		$form_id = $this->create_form();
		$this->store_legacy_full_copy( $form_id );
		$this->set_global( array( 'success' => 'Global success' ) );

		$this->assertSame(
			'Global success',
			$this->value_of( $this->meta->query( $form_id ), 'success' )
		);
	}

	public function test_legacy_real_override_survives_update_without_global(): void {
		$form_id = $this->create_form();
		$this->store_legacy_full_copy( $form_id, array( 'success' => 'My custom success' ) );

		$messages = $this->meta->query( $form_id );

		$this->assertSame( 'My custom success', $this->value_of( $messages, 'success' ) );
		$this->assertSame(
			$this->meta->get_values()['failed'],
			$this->value_of( $messages, 'failed' )
		);
	}

	public function test_legacy_real_override_beats_global_while_copies_follow_global(): void {
		$form_id = $this->create_form();
		$this->store_legacy_full_copy( $form_id, array( 'success' => 'My custom success' ) );
		$this->set_global(
			array(
				'success' => 'Global success',
				'failed'  => 'Global failed',
			)
		);

		$messages = $this->meta->query( $form_id );

		$this->assertSame( 'My custom success', $this->value_of( $messages, 'success' ) );
		$this->assertSame( 'Global failed', $this->value_of( $messages, 'failed' ) );
	}

	public function test_new_style_partial_override_beats_global(): void {
		$form_id = $this->create_form();
		update_post_meta( $form_id, '_jf_messages', wp_json_encode( array( 'empty_field' => 'Fill me' ) ) );
		$this->set_global( array( 'empty_field' => 'Global empty' ) );

		$this->assertSame(
			'Fill me',
			$this->value_of( $this->meta->query( $form_id ), 'empty_field' )
		);
	}

	public function test_global_default_is_applied_to_all_forms(): void {
		$first  = $this->create_form();
		$second = $this->create_form();
		$this->set_global( array( 'validation_failed' => 'Global validation' ) );

		$this->assertSame( 'Global validation', $this->value_of( $this->meta->query( $first ), 'validation_failed' ) );
		$this->assertSame( 'Global validation', $this->value_of( $this->meta->query( $second ), 'validation_failed' ) );
	}

	public function test_blank_and_unknown_global_entries_are_ignored(): void {
		$form_id = $this->create_form();
		$this->set_global(
			array(
				'success'      => '',
				'not_existing' => 'Ghost',
			)
		);

		$messages = $this->meta->query( $form_id );

		$this->assertSame( $this->meta->get_values()['success'], $this->value_of( $messages, 'success' ) );
		$this->assertArrayNotHasKey( 'not_existing', $messages );
	}

	public function test_filter_added_type_follows_same_resolution(): void {
		$filter = static function ( $types ) {
			$types['my_custom'] = array(
				'label' => 'My custom',
				'value' => 'Custom default',
			);

			return $types;
		};
		add_filter( 'jet-form-builder/message-types', $filter );

		try {
			$form_id = $this->create_form();
			$this->store_legacy_full_copy( $form_id );

			$this->assertSame( 'Custom default', $this->value_of( $this->meta->query( $form_id ), 'my_custom' ) );

			$this->set_global( array( 'my_custom' => 'Global custom' ) );

			$this->assertSame( 'Global custom', $this->value_of( $this->meta->query( $form_id ), 'my_custom' ) );
		} finally {
			remove_filter( 'jet-form-builder/message-types', $filter );
		}
	}

	public function test_editor_config_keeps_label_and_value_for_every_type(): void {
		$this->set_global( array( 'success' => 'Global success' ) );

		$inherited = $this->meta->get_inherited_defaults();

		$this->assertEqualsCanonicalizing(
			array_keys( $this->meta->messages() ),
			array_keys( $inherited ),
			'Every registered type must be present.'
		);

		foreach ( $inherited as $type => $message ) {
			$this->assertIsArray( $message, $type );
			$this->assertArrayHasKey( 'label', $message, $type );
			$this->assertArrayHasKey( 'value', $message, $type );
			$this->assertIsString( $message['label'], $type );
			$this->assertIsString( $message['value'], $type );
		}

		$this->assertSame( 'Global success', $inherited['success']['value'] );
	}

	public function test_meta_registered_default_stores_no_copies(): void {
		$this->assertSame( '{}', $this->meta->get_default() );
	}

	public function test_global_tab_is_registered_on_every_request(): void {
		$this->assertNotNull( Tab_Handler_Manager::instance()->tab( 'message-manager-tab' ) );
	}

	/* ---------------------------------------------------------------------
	 * Copies of the labels (saved by versions 2022-07 .. 3.5.x)
	 * ------------------------------------------------------------------ */

	public function label_copy_types_provider(): array {
		$cases = array();

		foreach ( self::LABEL_COPY as $type => $label ) {
			$cases[ $type ] = array( $type, $label );
		}

		return $cases;
	}

	/**
	 * Without a global default nothing changes: a form that stores the
	 * labels keeps showing exactly those labels.
	 */
	public function test_label_copy_without_global_is_returned_byte_for_byte(): void {
		$form_id = $this->create_form();
		$this->store_raw( $form_id, self::LABEL_COPY );

		$messages = $this->meta->query( $form_id );

		foreach ( self::LABEL_COPY as $type => $label ) {
			$this->assertSame( $label, $this->value_of( $messages, $type ), $type );
		}
	}

	/**
	 * The same through the object the form uses when it prints a message.
	 */
	public function test_label_copy_without_global_is_returned_by_form_message_manager(): void {
		$form_id = $this->create_form();
		$this->store_raw( $form_id, self::LABEL_COPY );

		$this->router_form_id_property()->setValue( jet_form_builder()->msg_router, null );
		$this->router_manager()->_types = array();

		$manager = jet_form_builder()->msg_router->get_manager( array( 'form_id' => $form_id ) );

		foreach ( self::LABEL_COPY as $type => $label ) {
			$this->assertSame( $label, $manager->get_message( $type ), $type );
		}
	}

	/**
	 * @dataProvider label_copy_types_provider
	 */
	public function test_label_copy_yields_to_global_default( string $type, string $label ): void {
		$form_id = $this->create_form();
		$this->store_raw( $form_id, self::LABEL_COPY );
		$this->set_global( array( $type => 'Global ' . $type ) );

		$messages = $this->meta->query( $form_id );

		$this->assertSame( 'Global ' . $type, $this->value_of( $messages, $type ) );

		foreach ( self::LABEL_COPY as $other => $other_label ) {
			if ( $other === $type ) {
				continue;
			}

			$this->assertSame(
				$other_label,
				$this->value_of( $messages, $other ),
				'Types without a global default keep the stored text: ' . $other
			);
		}
	}

	/**
	 * A mixed form: labels, a real override, and a global default for only some types.
	 */
	public function test_label_copy_form_with_real_override_and_partial_global(): void {
		$form_id = $this->create_form();
		$this->store_raw(
			$form_id,
			array_merge( self::LABEL_COPY, array( 'empty_field' => 'Fill me, please' ) )
		);
		$this->set_global(
			array(
				'success'     => 'Global success',
				'failed'      => 'Global failed',
				'empty_field' => 'Global empty',
			)
		);

		$messages = $this->meta->query( $form_id );

		$this->assertSame( 'Global success', $this->value_of( $messages, 'success' ) );
		$this->assertSame( 'Global failed', $this->value_of( $messages, 'failed' ) );
		$this->assertSame( 'Fill me, please', $this->value_of( $messages, 'empty_field' ) );
		$this->assertSame( 'Validation error', $this->value_of( $messages, 'validation_failed' ) );
		$this->assertSame( 'Entered an invalid email', $this->value_of( $messages, 'invalid_email' ) );
	}

	public function security_copies_provider(): array {
		return array(
			'csrf text'      => array( 'csrf_failed', 'Invalid token' ),
			'csrf label'     => array( 'csrf_failed', 'CSRF token validation failed' ),
			'nonce text'     => array( 'nonce_failed', 'Invalid nonce' ),
			'nonce label'    => array( 'nonce_failed', 'WP nonce validation failed' ),
			'honeypot text'  => array( 'honeypot', 'You are not allowed to fill in the honeypot field' ),
			'honeypot label' => array( 'honeypot', 'Honeypot validation failed' ),
		);
	}

	/**
	 * Types that are added through the `jet-form-builder/message-types`
	 * filter (security checks) follow the same rule.
	 *
	 * @dataProvider security_copies_provider
	 */
	public function test_copy_of_filter_added_security_type_yields_to_global( string $type, string $copy ): void {
		$this->register_security_types();

		$form_id = $this->create_form();
		$this->store_raw( $form_id, array( $type => $copy ) );

		$this->assertSame( $copy, $this->value_of( $this->meta->query( $form_id ), $type ), 'No global: unchanged' );

		$this->set_global( array( $type => 'Global ' . $type ) );

		$this->assertSame( 'Global ' . $type, $this->value_of( $this->meta->query( $form_id ), $type ) );
	}

	public function translated_label_provider(): array {
		return array(
			'translated failed'     => array( 'failed', 'Submit failed.', 'Помилка відправки.', 'Помилка відправки.' ),
			'english failed'        => array( 'failed', 'Submit failed.', 'Помилка відправки.', 'Submit failed.' ),
			'translated validation' => array( 'validation_failed', 'Validation error', 'Помилка валідації', 'Помилка валідації' ),
			'english validation'    => array( 'validation_failed', 'Validation error', 'Помилка валідації', 'Validation error' ),
		);
	}

	/**
	 * On a translated site the label copy was saved in the language of the
	 * author, which may be the current one or English.
	 *
	 * @dataProvider translated_label_provider
	 */
	public function test_translated_label_copy_yields_to_global( string $type, string $english, string $translated, string $stored ): void {
		$this->translate_plugin_strings( array( $english => $translated ) );

		$form_id = $this->create_form();
		$this->store_raw( $form_id, array( $type => $stored ) );

		$this->assertSame(
			$stored,
			$this->value_of( $this->meta->query( $form_id ), $type ),
			'No global: unchanged'
		);

		$this->set_global( array( $type => 'Global ' . $type ) );

		$this->assertSame( 'Global ' . $type, $this->value_of( $this->meta->query( $form_id ), $type ) );
	}

	/**
	 * A copy that is neither a current built-in text nor an English source
	 * string cannot be told from a text typed by the author, so it stays.
	 */
	public function test_copy_in_other_locale_is_kept_as_override(): void {
		$form_id = $this->create_form();
		$this->store_raw( $form_id, array( 'failed' => 'Помилка відправки.' ) );
		$this->set_global( array( 'failed' => 'Global failed' ) );

		$this->assertSame( 'Помилка відправки.', $this->value_of( $this->meta->query( $form_id ), 'failed' ) );
	}

	public function near_copy_provider(): array {
		return array(
			'lowercase'      => array( 'submit failed.' ),
			'trailing space' => array( 'Submit failed. ' ),
			'no full stop'   => array( 'Submit failed' ),
			'with markup'    => array( '<b>Submit failed.</b>' ),
			'with macro'     => array( 'Submit failed. %address%' ),
			'with shortcode' => array( 'Submit failed. [A-12]' ),
		);
	}

	/**
	 * Only a strict copy yields; anything the author edited is an override.
	 *
	 * @dataProvider near_copy_provider
	 */
	public function test_text_that_only_resembles_a_copy_beats_global( string $text ): void {
		$form_id = $this->create_form();
		$this->store_raw( $form_id, array( 'failed' => $text ) );
		$this->set_global( array( 'failed' => 'Global failed' ) );

		$this->assertSame( $text, $this->value_of( $this->meta->query( $form_id ), 'failed' ) );
	}

	/* ---------------------------------------------------------------------
	 * What the visitor sees
	 * ------------------------------------------------------------------ */

	public function rendered_status_provider(): array {
		return array(
			'success' => array( 'success', 'Form successfully submitted.' ),
			'failed'  => array( 'failed', 'Submit failed.' ),
		);
	}

	/**
	 * @dataProvider rendered_status_provider
	 */
	public function test_rendered_status_shows_global_instead_of_label_copy( string $status, string $label ): void {
		$form_id = $this->create_form();
		$this->store_raw( $form_id, self::LABEL_COPY );

		$this->assertSame(
			$label,
			$this->rendered_message_text( $form_id, $status ),
			'No global: the stored text is rendered unchanged'
		);

		$this->set_global( array( $status => 'Global ' . $status ) );

		$this->assertSame( 'Global ' . $status, $this->rendered_message_text( $form_id, $status ) );
	}

	/**
	 * A deliberate text stays in front of the global default and keeps its markup.
	 */
	public function test_rendered_override_beats_global_and_keeps_markup(): void {
		$form_id = $this->create_form();
		$this->store_raw( $form_id, array( 'failed' => 'Order [A-12] <b>MARK</b> failed' ) );
		$this->set_global( array( 'failed' => 'Global failed' ) );

		$messages = $this->meta->query( $form_id );

		$this->assertSame( 'Order [A-12] <b>MARK</b> failed', $this->value_of( $messages, 'failed' ) );
		$this->assertSame( 'Order [A-12] MARK failed', $this->rendered_message_text( $form_id, 'failed' ) );
	}

	/* ---------------------------------------------------------------------
	 * Explicit overrides
	 * ------------------------------------------------------------------ */

	public function override_provider(): array {
		return array(
			'plain'               => array( 'Thanks, we got it' ),
			'html'                => array( 'Done <b>MARK</b> <a href="https://example.com/?a=1&b=2">more</a>' ),
			'macro'               => array( 'Hi %name%, your %address% was saved' ),
			'brackets and number' => array( 'Order [A-12] total 100% done' ),
			'quotes'              => array( 'It\'s "fine" & dandy' ),
		);
	}

	/**
	 * @dataProvider override_provider
	 */
	public function test_explicit_override_beats_global_and_is_not_altered( string $text ): void {
		$form_id = $this->create_form();
		$this->store_raw( $form_id, array_merge( self::LABEL_COPY, array( 'success' => $text ) ) );
		$this->set_global(
			array(
				'success' => 'Global success',
				'failed'  => 'Global failed',
			)
		);

		$messages = $this->meta->query( $form_id );

		$this->assertSame( $text, $this->value_of( $messages, 'success' ) );
		$this->assertSame( 'Global failed', $this->value_of( $messages, 'failed' ) );
	}

	/* ---------------------------------------------------------------------
	 * Opt-out filter
	 * ------------------------------------------------------------------ */

	public function test_opt_out_filter_keeps_every_stored_copy(): void {
		$form_id = $this->create_form();
		$this->store_raw(
			$form_id,
			array(
				'success'           => 'Form successfully submitted.',
				'failed'            => 'Submit failed.',
				'validation_failed' => 'One or more fields have an error. Please check and try again.',
			)
		);
		$this->set_global(
			array(
				'success'           => 'Global success',
				'failed'            => 'Global failed',
				'validation_failed' => 'Global validation',
			)
		);

		$this->assertSame( 'Global failed', $this->value_of( $this->meta->query( $form_id ), 'failed' ), 'Default: yields' );

		$this->add_test_filter( self::OPT_OUT_FILTER, '__return_false' );

		$messages = $this->meta->query( $form_id );

		$this->assertSame( 'Form successfully submitted.', $this->value_of( $messages, 'success' ) );
		$this->assertSame( 'Submit failed.', $this->value_of( $messages, 'failed' ) );
		$this->assertSame(
			'One or more fields have an error. Please check and try again.',
			$this->value_of( $messages, 'validation_failed' )
		);
	}

	public function test_opt_out_filter_does_not_affect_types_without_global(): void {
		$this->add_test_filter( self::OPT_OUT_FILTER, '__return_false' );

		$form_id = $this->create_form();
		$this->store_raw( $form_id, array( 'success' => 'Mine' ) );
		$this->set_global( array( 'failed' => 'Global failed' ) );

		$messages = $this->meta->query( $form_id );

		$this->assertSame( 'Mine', $this->value_of( $messages, 'success' ) );
		$this->assertSame( 'Global failed', $this->value_of( $messages, 'failed' ) );
	}

	public function test_opt_out_filter_is_asked_with_default_true_for_a_copy(): void {
		$calls = array();

		$this->add_test_filter(
			self::OPT_OUT_FILTER,
			static function ( $yields ) use ( &$calls ) {
				$calls[] = func_get_args();

				return $yields;
			},
			10,
			4
		);

		$form_id = $this->create_form();
		$this->store_raw( $form_id, array( 'failed' => 'Submit failed.' ) );
		$this->set_global( array( 'failed' => 'Global failed' ) );

		$this->assertSame( 'Global failed', $this->value_of( $this->meta->query( $form_id ), 'failed' ) );
		$this->assertNotEmpty( $calls, 'The filter must be applied for a stored copy.' );
		$this->assertTrue( $calls[0][0] );
	}

	/* ---------------------------------------------------------------------
	 * Broken or missing global settings
	 * ------------------------------------------------------------------ */

	public function test_missing_tab_does_not_stop_message_resolution(): void {
		$manager = Tab_Handler_Manager::instance();

		$this->removed_tab = $manager->tab( 'message-manager-tab' );
		$manager->uninstall( 'message-manager-tab' );

		$form_id = $this->create_form();
		$this->store_raw( $form_id, self::LABEL_COPY );

		$this->assertSame( 'Submit failed.', $this->value_of( $this->meta->query( $form_id ), 'failed' ) );

		$this->set_global( array( 'failed' => 'Global failed' ) );

		$this->assertSame( 'Global failed', $this->value_of( $this->meta->query( $form_id ), 'failed' ) );
		$this->assertSame( 'Global failed', $this->meta->get_inherited_defaults()['failed']['value'] );
		$this->assertTrue( $this->meta->get_inheritance_config()['failed']['has_global'] );
	}

	public function broken_option_provider(): array {
		return array(
			'invalid json'    => array( '{"success": "Unclosed' ),
			'json string'     => array( '"just a string"' ),
			'json number'     => array( '123' ),
			'json null'       => array( 'null' ),
			'json true'       => array( 'true' ),
			'not json at all' => array( 'garbage' ),
		);
	}

	/**
	 * @dataProvider broken_option_provider
	 */
	public function test_broken_global_option_is_ignored( string $raw ): void {
		update_option( self::GLOBAL_OPTION, $raw, false );

		$form_id = $this->create_form();
		$this->store_raw( $form_id, array( 'failed' => 'Mine' ) );

		$messages = $this->meta->query( $form_id );

		$this->assertSame( 'Mine', $this->value_of( $messages, 'failed' ) );
		$this->assertSame( $this->meta->get_values()['success'], $this->value_of( $messages, 'success' ) );

		$inherited = $this->meta->get_inherited_defaults();

		$this->assertSame( $this->meta->get_values()['success'], $inherited['success']['value'] );

		foreach ( $this->meta->get_inheritance_config() as $type => $config ) {
			$this->assertFalse( $config['has_global'], $type );
		}
	}

	public function test_global_entries_of_wrong_shape_are_ignored(): void {
		update_option(
			self::GLOBAL_OPTION,
			wp_json_encode(
				array(
					'success'           => array( 'Global' ),
					'failed'            => 5,
					'validation_failed' => null,
					'empty_field'       => true,
					'invalid_email'     => '',
					'internal_error'    => 'Global internal',
				)
			),
			false
		);

		$messages = $this->meta->query( $this->create_form() );

		foreach ( array( 'success', 'failed', 'validation_failed', 'empty_field', 'invalid_email' ) as $type ) {
			$this->assertSame( $this->meta->get_values()[ $type ], $this->value_of( $messages, $type ), $type );
		}

		$this->assertSame( 'Global internal', $this->value_of( $messages, 'internal_error' ) );
	}

	/* ---------------------------------------------------------------------
	 * Preview and import
	 * ------------------------------------------------------------------ */

	/**
	 * A preview of a form is a child post, messages come from the parent.
	 */
	public function test_preview_resolves_messages_of_the_parent_form(): void {
		$parent  = $this->create_form();
		$preview = (int) self::factory()->post->create(
			array(
				'post_type'   => Module::SLUG,
				'post_parent' => $parent,
			)
		);
		$this->store_raw( $parent, array_merge( self::LABEL_COPY, array( 'empty_field' => 'Fill me' ) ) );

		$messages = $this->meta->query( $preview );

		$this->assertSame( 'Submit failed.', $this->value_of( $messages, 'failed' ), 'No global' );
		$this->assertSame( 'Fill me', $this->value_of( $messages, 'empty_field' ) );

		$this->set_global(
			array(
				'failed'      => 'Global failed',
				'empty_field' => 'Global empty',
			)
		);

		$messages = $this->meta->query( $preview );

		$this->assertSame( 'Global failed', $this->value_of( $messages, 'failed' ) );
		$this->assertSame( 'Fill me', $this->value_of( $messages, 'empty_field' ) );
	}

	/**
	 * @return int Imported form ID.
	 */
	private function import_form_with_messages( array $stored ): int {
		wp_set_current_user( $this->create_admin() );

		$this->import_action = new Import_Action();

		$form_id = $this->import_action->import_form(
			array(
				'post_title' => 'Imported form',
				'meta_input' => array(
					'_jf_messages' => wp_json_encode( $stored ),
				),
			)
		);

		$this->assertIsInt( $form_id );
		$this->assertGreaterThan( 0, $form_id );

		wp_set_current_user( 0 );

		return $form_id;
	}

	/**
	 * A form exported from an old site arrives with label copies and takes
	 * the global default of the new site.
	 */
	public function test_imported_form_with_label_copy_follows_global_default(): void {
		$form_id = $this->import_form_with_messages(
			array_merge( self::LABEL_COPY, array( 'empty_field' => 'Fill me' ) )
		);

		$this->assertSame(
			wp_json_encode( array_merge( self::LABEL_COPY, array( 'empty_field' => 'Fill me' ) ) ),
			get_post_meta( $form_id, '_jf_messages', true ),
			'Import stores the messages as they are'
		);

		$messages = $this->meta->query( $form_id );

		$this->assertSame( 'Submit failed.', $this->value_of( $messages, 'failed' ), 'No global' );

		$this->set_global(
			array(
				'failed'      => 'Global failed',
				'empty_field' => 'Global empty',
			)
		);

		$messages = $this->meta->query( $form_id );

		$this->assertSame( 'Global failed', $this->value_of( $messages, 'failed' ) );
		$this->assertSame( 'Fill me', $this->value_of( $messages, 'empty_field' ) );
	}

	/* ---------------------------------------------------------------------
	 * Inherited defaults and the editor contract
	 * ------------------------------------------------------------------ */

	/**
	 * The editor must predict what a visitor sees when the form has no text
	 * of its own, so the defaults never contain what is stored in a form.
	 */
	public function test_inherited_defaults_never_contain_stored_form_values(): void {
		$form_id = $this->create_form();
		$this->store_raw( $form_id, array( 'success' => 'Only in this form' ) );
		jet_fb_live()->form_id = $form_id;

		$this->assertSame(
			'Only in this form',
			$this->value_of( $this->meta->query( false ), 'success' ),
			'Control: the form value is visible through query()'
		);

		$inherited = $this->meta->get_inherited_defaults();

		$this->assertSame( $this->meta->get_values()['success'], $inherited['success']['value'] );

		$this->set_global( array( 'success' => 'Global success' ) );

		$inherited = $this->meta->get_inherited_defaults();

		$this->assertSame( 'Global success', $inherited['success']['value'] );
		$this->assertSame( $this->meta->get_labels()['success'], $inherited['success']['label'] );
	}

	public function test_inherited_defaults_cover_filter_added_types(): void {
		$this->register_security_types();
		$this->set_global( array( 'honeypot' => 'Global honeypot' ) );

		$inherited = $this->meta->get_inherited_defaults();

		foreach ( array( 'csrf_failed', 'nonce_failed', 'honeypot' ) as $type ) {
			$this->assertArrayHasKey( $type, $inherited );
		}

		$this->assertSame( 'Invalid token', $inherited['csrf_failed']['value'] );
		$this->assertSame( 'Global honeypot', $inherited['honeypot']['value'] );
		$this->assertSame( 'Honeypot validation failed', $inherited['honeypot']['label'] );
	}

	public function test_inheritance_config_without_global_default(): void {
		$config = $this->meta->get_inheritance_config();

		$this->assertEqualsCanonicalizing( array_keys( $this->meta->messages() ), array_keys( $config ) );

		foreach ( $this->meta->get_values() as $type => $builtin ) {
			$this->assertSame( $builtin, $config[ $type ]['builtin'], $type );
			$this->assertFalse( $config[ $type ]['has_global'], $type );
			$this->assertIsArray( $config[ $type ]['legacy_copies'], $type );
		}
	}

	public function test_inheritance_config_marks_only_types_with_global_default(): void {
		$this->set_global(
			array(
				'failed'       => 'Global failed',
				'success'      => '',
				'not_existing' => 'Ghost',
			)
		);

		$config = $this->meta->get_inheritance_config();

		$this->assertTrue( $config['failed']['has_global'] );
		$this->assertFalse( $config['success']['has_global'], 'Blank global is not a global' );
		$this->assertFalse( $config['empty_field']['has_global'] );
		$this->assertArrayNotHasKey( 'not_existing', $config );
		$this->assertSame( $this->meta->get_values()['failed'], $config['failed']['builtin'], 'builtin is not replaced by global' );
	}

	/**
	 * The tab stores a text equal to the built-in one as blank, so a stored
	 * value is always a deliberate override and is honoured as it is.
	 */
	public function test_stored_global_equal_to_builtin_text_is_honoured(): void {
		$builtin = $this->meta->get_values()['failed'];
		$this->set_global( array( 'failed' => $builtin ) );

		$this->assertTrue( $this->meta->get_inheritance_config()['failed']['has_global'] );

		$form_id = $this->create_form();
		$this->store_raw( $form_id, array( 'failed' => 'Submit failed.' ) );

		$this->assertSame( $builtin, $this->value_of( $this->meta->query( $form_id ), 'failed' ) );
	}

	/**
	 * An administrator who reads the plugin in English can save the built-in
	 * text of the site language as the global message. Visitors get it too,
	 * and an old English copy stored in a form yields to it.
	 */
	public function test_global_saved_in_the_site_language_is_not_discarded_by_the_reader(): void {
		$this->use_locales( 'uk', 'en_US' );

		$uk_text = $this->locale_strings()['uk']['Captcha validation failed'];

		$this->set_global( array( 'captcha_failed' => $uk_text ) );

		$form_id = $this->create_form();
		$this->store_raw( $form_id, array( 'captcha_failed' => 'Captcha validation failed' ) );

		$this->assertTrue( $this->meta->get_inheritance_config()['captcha_failed']['has_global'] );
		$this->assertSame( $uk_text, $this->value_of( $this->meta->query( $form_id ), 'captcha_failed' ) );
	}

	/**
	 * The editor learns from this list which stored texts will be replaced.
	 */
	public function test_inheritance_config_lists_stored_texts_that_yield(): void {
		$this->register_security_types();
		$this->set_global( array_fill_keys( array_merge( array_keys( self::LABEL_COPY ), array( 'csrf_failed', 'nonce_failed', 'honeypot' ) ), 'Global' ) );

		$config = $this->meta->get_inheritance_config();

		foreach ( self::LABEL_COPY as $type => $label ) {
			$copies = $config[ $type ]['legacy_copies'];

			$this->assertContains( $label, $copies, $type . ' label' );
			$this->assertContains( $this->meta->get_values()[ $type ], $copies, $type . ' text' );
			$this->assertSame( array_values( $copies ), $copies, $type . ' must be a list for JSON' );

			foreach ( $copies as $copy ) {
				$this->assertIsString( $copy );
			}
		}

		$this->assertContains( 'Honeypot validation failed', $config['honeypot']['legacy_copies'] );
		$this->assertContains( 'Invalid token', $config['csrf_failed']['legacy_copies'] );
		$this->assertContains( 'Invalid nonce', $config['nonce_failed']['legacy_copies'] );
		$this->assertNotContains( 'Global', $config['failed']['legacy_copies'] );
	}

	/**
	 * What the editor is told as "yields" must match what query() does.
	 */
	public function test_inheritance_config_agrees_with_query(): void {
		$this->set_global( array_fill_keys( array_keys( self::LABEL_COPY ), 'Global' ) );

		$config = $this->meta->get_inheritance_config();

		foreach ( $config as $type => $item ) {
			if ( ! $item['has_global'] ) {
				continue;
			}

			$this->assertNotEmpty( $item['legacy_copies'], $type );

			foreach ( $item['legacy_copies'] as $copy ) {
				$form_id = $this->create_form();
				$this->store_raw( $form_id, array( $type => $copy ) );

				$this->assertSame(
					'Global',
					$this->value_of( $this->meta->query( $form_id ), $type ),
					$type . ' / ' . $copy
				);
			}
		}
	}

	public function test_filter_added_type_without_known_labels_still_has_config(): void {
		$this->add_test_filter(
			'jet-form-builder/message-types',
			static function ( $types ) {
				$types['my_custom'] = array(
					'label' => 'My custom label',
					'value' => 'Custom default',
				);

				return $types;
			}
		);
		$this->set_global( array( 'my_custom' => 'Global custom' ) );

		$config = $this->meta->get_inheritance_config();

		$this->assertSame( 'Custom default', $config['my_custom']['builtin'] );
		$this->assertTrue( $config['my_custom']['has_global'] );
		$this->assertContains( 'Custom default', $config['my_custom']['legacy_copies'] );
		$this->assertContains( 'My custom label', $config['my_custom']['legacy_copies'] );
	}

	/* ---------------------------------------------------------------------
	 * Message Manager tab: saving
	 * ------------------------------------------------------------------ */

	/**
	 * The tab sends every field. Fields that still hold the built-in text
	 * must not be saved as a copy of it.
	 */
	public function test_tab_does_not_freeze_builtin_texts(): void {
		$this->register_security_types();

		$post            = $this->meta->get_values();
		$post['success'] = 'New global success';

		$response = $this->save_via_handler( $post, $this->create_admin() );

		$this->assertTrue( $response['success'] );

		$stored = $this->stored_global();

		$this->assertSame( 'New global success', $stored['success'] );

		foreach ( $post as $type => $text ) {
			if ( 'success' === $type ) {
				continue;
			}

			$this->assertSame( '', $stored[ $type ] ?? '', $type . ' must not be saved as a copy' );
		}

		$form_id = $this->create_form();
		$this->store_raw( $form_id, self::LABEL_COPY );
		$messages = $this->meta->query( $form_id );

		$this->assertSame( 'New global success', $this->value_of( $messages, 'success' ) );
		$this->assertSame( 'Submit failed.', $this->value_of( $messages, 'failed' ) );
	}

	/**
	 * An admin who works in another language sees translated built-in texts
	 * in the tab. Saving them must not pin that language for visitors.
	 */
	public function test_tab_does_not_freeze_texts_translated_for_the_admin(): void {
		$this->translate_plugin_strings( array( 'Captcha validation failed' => 'Перевірка капчі не пройдена' ) );

		$response = $this->save_via_handler(
			array(
				'captcha_failed' => 'Перевірка капчі не пройдена',
				'success'        => 'New global success',
			),
			$this->create_admin()
		);

		$this->assertTrue( $response['success'] );

		$stored = $this->stored_global();

		$this->assertSame( '', $stored['captcha_failed'] ?? '' );
		$this->assertSame( 'New global success', $stored['success'] );
	}

	public function tab_text_provider(): array {
		return array(
			'macros'              => array( 'Thanks %name%, we will write to %address% on %date%' ),
			'link with ampersand' => array( 'See <a href="https://example.com/terms?a=1&b=2">terms</a> & conditions' ),
			'quotes'              => array( 'It\'s "fine"' ),
			'markup'              => array( '<b>MARK</b> done' ),
			'brackets'            => array( 'Order [A-12] received' ),
			'percent'             => array( '100% sure, 50%25' ),
			'multiline'           => array( "Line one\nLine two" ),
			'unicode'             => array( 'Дякуємо, форму надіслано' ),
		);
	}

	/**
	 * Texts of trusted editors are kept as typed: markup, macros, links.
	 *
	 * @dataProvider tab_text_provider
	 */
	public function test_tab_keeps_text_as_typed_for_users_with_unfiltered_html( string $text ): void {
		$this->force_capability( 'unfiltered_html', true );

		$response = $this->save_via_handler( array( 'failed' => $text ), $this->create_admin() );

		$this->assertTrue( $response['success'] );
		$this->assertSame( $text, $this->stored_global()['failed'] );
		$this->assertSame( $text, $this->value_of( $this->meta->query( $this->create_form() ), 'failed' ) );
	}

	public function unsafe_markup_provider(): array {
		return array(
			'script element' => array( '<script>window.__JFB_XSS=1</script><b>MARK</b>', 'script' ),
			'event handler'  => array( '<a href="https://example.com/" onclick="window.__JFB_XSS=1"><b>MARK</b></a>', 'onclick' ),
			'javascript url' => array( '<a href="javascript:window.__JFB_XSS=1"><b>MARK</b></a>', 'javascript:' ),
		);
	}

	/**
	 * Without the right to post unfiltered HTML, dangerous markup is removed
	 * and the harmless part stays.
	 *
	 * @dataProvider unsafe_markup_provider
	 */
	public function test_tab_removes_dangerous_markup_without_unfiltered_html( string $text, string $forbidden ): void {
		$this->force_capability( 'unfiltered_html', false );

		$this->save_via_handler( array( 'failed' => $text ), $this->create_admin() );

		$stored = $this->stored_global()['failed'] ?? '';

		$this->assertStringNotContainsString( $forbidden, $stored );
		$this->assertStringContainsString( 'MARK', $stored );
		$this->assertStringContainsString( '<b>MARK</b>', $stored, 'Allowed markup is preserved' );
	}

	public function test_tab_keeps_ordinary_text_without_unfiltered_html(): void {
		$this->force_capability( 'unfiltered_html', false );

		$text = 'Hello <b>MARK</b> %address% [A-12]';

		$this->save_via_handler( array( 'failed' => $text ), $this->create_admin() );

		$this->assertSame( $text, $this->stored_global()['failed'] );
	}

	/**
	 * An empty field removes the earlier global text, so the type goes back
	 * to the built-in one, and the other types are untouched.
	 */
	public function test_tab_empty_field_clears_previous_global_default(): void {
		$this->set_global(
			array(
				'success' => 'Old global success',
				'failed'  => 'Global failed',
			)
		);

		$form_id = $this->create_form();

		$this->assertSame( 'Old global success', $this->value_of( $this->meta->query( $form_id ), 'success' ), 'Control' );

		$response = $this->save_via_handler( array( 'success' => '' ), $this->create_admin() );

		$this->assertTrue( $response['success'] );

		$messages = $this->meta->query( $form_id );

		$this->assertSame( $this->meta->get_values()['success'], $this->value_of( $messages, 'success' ) );
		$this->assertSame( 'Global failed', $this->value_of( $messages, 'failed' ) );
		$this->assertFalse( $this->meta->get_inheritance_config()['success']['has_global'] );
	}

	public function broken_stored_option_provider(): array {
		return array(
			'json true'        => array( 'true' ),
			'json number'      => array( '7' ),
			'json string'      => array( '"text"' ),
			'not json'         => array( '{broken' ),
			'json array of 1'  => array( '[1]' ),
		);
	}

	/**
	 * The tab can repair an option that does not hold a list of messages:
	 * the old value is replaced, saving does not fail.
	 *
	 * @dataProvider broken_stored_option_provider
	 */
	public function test_tab_save_repairs_a_malformed_stored_option( string $stored ): void {
		update_option( self::GLOBAL_OPTION, $stored, false );

		$response = $this->save_via_handler( array( 'success' => 'Saved over broken option' ), $this->create_admin() );

		$this->assertTrue( $response['success'] );

		$form_id = $this->create_form();

		$this->assertSame( 'Saved over broken option', $this->value_of( $this->meta->query( $form_id ), 'success' ) );
	}

	public function test_tab_whitespace_only_field_counts_as_empty(): void {
		$this->set_global( array( 'success' => 'Old global success' ) );

		$this->save_via_handler( array( 'success' => "  \n " ), $this->create_admin() );

		$this->assertSame(
			$this->meta->get_values()['success'],
			$this->value_of( $this->meta->query( $this->create_form() ), 'success' )
		);
	}

	public function rejected_request_provider(): array {
		return array(
			'subscriber with valid nonce' => array( 'subscriber', 'valid' ),
			'admin with wrong nonce'      => array( 'administrator', 'invalid' ),
			'admin without nonce'         => array( 'administrator', null ),
			'visitor with valid nonce'    => array( '', 'valid' ),
		);
	}

	/**
	 * @dataProvider rejected_request_provider
	 */
	public function test_tab_save_is_rejected_for_unauthorized_requests( string $role, ?string $nonce ): void {
		$this->set_global( array( 'success' => 'Prior' ) );
		$before = get_option( self::GLOBAL_OPTION );

		$user_id = '' === $role ? 0 : (int) self::factory()->user->create( array( 'role' => $role ) );

		$response = $this->save_via_handler(
			array(
				'success' => 'Hacked',
				'failed'  => 'Hacked',
			),
			$user_id,
			$nonce
		);

		$this->assertFalse( $response['success'] );
		$this->assertSame( $before, get_option( self::GLOBAL_OPTION ) );
	}

	public function test_tab_save_is_accepted_for_administrator_with_nonce(): void {
		$response = $this->save_via_handler( array( 'success' => 'Saved by admin' ), $this->create_admin() );

		$this->assertTrue( $response['success'] );
		$this->assertSame( 'Saved by admin', $this->stored_global()['success'] );
	}

	/**
	 * Values of the wrong shape and unknown types are skipped; what was
	 * saved before stays.
	 */
	public function test_tab_ignores_arrays_and_unknown_types(): void {
		$this->set_global( array( 'success' => 'Prior success' ) );

		$response = $this->save_via_handler(
			array(
				'success'       => array( 'nested' => 'x' ),
				'failed'        => 'Valid failed',
				'not_existing'  => 'Ghost',
				'_jf_messages'  => 'Ghost',
				'invalid_email' => array( 'a', 'b' ),
			),
			$this->create_admin()
		);

		$this->assertTrue( $response['success'] );

		$stored = $this->stored_global();

		$this->assertSame( 'Prior success', $stored['success'] );
		$this->assertSame( 'Valid failed', $stored['failed'] );
		$this->assertArrayNotHasKey( 'not_existing', $stored );
		$this->assertArrayNotHasKey( '_jf_messages', $stored );
		$this->assertArrayNotHasKey( 'invalid_email', $stored );
	}

	/* ---------------------------------------------------------------------
	 * Message Manager tab: what the page and the editor receive
	 * ------------------------------------------------------------------ */

	private function tab_config(): array {
		return Tab_Handler_Manager::instance()->tab( 'message-manager-tab' )->on_load();
	}

	public function test_tab_config_shows_empty_value_and_builtin_default_when_nothing_is_set(): void {
		$config = $this->tab_config();

		$this->assertEqualsCanonicalizing( array_keys( $this->meta->messages() ), array_keys( $config ) );

		foreach ( $this->meta->messages() as $type => $message ) {
			$this->assertSame( $message['label'], $config[ $type ]['label'], $type );
			$this->assertSame( '', $config[ $type ]['value'], $type );
			$this->assertSame( $message['value'], $config[ $type ]['default'], $type );
		}
	}

	public function test_tab_config_reports_only_real_global_values(): void {
		$builtin_failed = $this->meta->get_values()['failed'];

		// An earlier version of the tab saved the built-in text of every type.
		$this->set_global(
			array_merge(
				$this->meta->get_values(),
				array( 'success' => 'Global success' )
			)
		);

		$config = $this->tab_config();

		$this->assertSame( 'Global success', $config['success']['value'] );
		$this->assertSame( $this->meta->get_values()['success'], $config['success']['default'] );
		$this->assertSame( '', $config['failed']['value'], 'A saved copy of the built-in text is not a value' );
		$this->assertSame( $builtin_failed, $config['failed']['default'] );
	}

	public function test_tab_config_for_editor_matches_settings_page(): void {
		$this->set_global( array( 'success' => 'Global success' ) );

		$handler = Tab_Handler_Manager::instance()->tab( 'message-manager-tab' );

		$this->assertSame( $handler->on_load(), $handler->on_editor_load() );
	}

	/* ---------------------------------------------------------------------
	 * Helpers for the cases below
	 * ------------------------------------------------------------------ */

	private function context_request_property(): \ReflectionProperty {
		$property = new \ReflectionProperty( Parser_Context::class, 'raw_request' );
		$property->setAccessible( true );

		return $property;
	}

	private function switcher_languages_property(): \ReflectionProperty {
		$property = new \ReflectionProperty( \WP_Locale_Switcher::class, 'available_languages' );
		$property->setAccessible( true );

		return $property;
	}

	/**
	 * Records every question the opt-out filter is asked, without changing
	 * the answer.
	 *
	 * @param array $calls Receives arrays: yields, type, value, form_id.
	 */
	private function record_opt_out_calls( array &$calls ): void {
		$this->add_test_filter(
			self::OPT_OUT_FILTER,
			static function ( $yields, $type = '', $value = '', $form_id = null ) use ( &$calls ) {
				$calls[] = array(
					'yields'  => $yields,
					'type'    => $type,
					'value'   => $value,
					'form_id' => $form_id,
				);

				return $yields;
			},
			10,
			4
		);
	}

	private function create_preview_of( int $parent ): int {
		return (int) self::factory()->post->create(
			array(
				'post_type'   => Module::SLUG,
				'post_parent' => $parent,
			)
		);
	}

	/**
	 * Texts of the translated plugin strings per locale.
	 *
	 * @return array locale => english => translated
	 */
	private function locale_strings(): array {
		return array(
			'uk'    => array(
				'Submit failed.'            => 'Помилка відправки.',
				'Captcha validation failed' => 'Перевірку captcha не пройдено.',
			),
			'de_DE' => array(
				'Submit failed.'            => 'Senden fehlgeschlagen.',
				'Captcha validation failed' => 'Captcha-Prüfung fehlgeschlagen.',
			),
		);
	}

	/**
	 * Makes the site language and the language of the current user differ:
	 * `get_locale()` answers with the site language, `determine_locale()`
	 * (what the admin screens translate with) with the language of the user,
	 * and the plugin strings come back translated for the language that is
	 * active at the moment of the call. The locale switcher accepts both.
	 */
	private function use_locales( string $site, string $user ): void {
		$switcher = $GLOBALS['wp_locale_switcher'];
		$property = $this->switcher_languages_property();

		if ( null === $this->original_switcher_languages ) {
			$this->original_switcher_languages = $property->getValue( $switcher );
		}

		$property->setValue(
			$switcher,
			array_values(
				array_unique(
					array_merge( $this->original_switcher_languages, array( $site, $user, 'en_US' ) )
				)
			)
		);

		$strings = $this->locale_strings();

		$this->add_test_filter(
			'locale',
			static function () use ( $site ) {
				return $site;
			},
			5
		);
		$this->add_test_filter(
			'determine_locale',
			static function () use ( $user ) {
				return $user;
			},
			5
		);
		$this->add_test_filter(
			'gettext',
			static function ( $translation, $text, $domain ) use ( $strings ) {
				if ( 'jet-form-builder' !== $domain ) {
					return $translation;
				}

				$current = determine_locale();

				return $strings[ $current ][ $text ] ?? $translation;
			},
			10,
			3
		);

		$this->assertSame( $site, get_locale(), 'The site language is set.' );
		$this->assertSame( $user, determine_locale(), 'The language of the user is set.' );

		if ( $site !== $user ) {
			$this->assertTrue( switch_to_locale( $site ), 'The locale switcher can reach the site language.' );
			$this->assertSame( $site, determine_locale() );
			restore_previous_locale();
		}

		$this->assertFalse( is_locale_switched() );
		$this->assertSame( $user, determine_locale() );
	}

	private function rendered_message_html( int $form_id, string $status ): string {
		$router = jet_form_builder()->msg_router;

		$this->router_form_id_property()->setValue( $router, null );
		$this->router_manager()->_types = array();

		$builder = $router->get_builder( array( 'form_id' => $form_id ) );

		try {
			return $builder->set_form_status( $status )->get_rendered_messages();
		} finally {
			$builder->set_form_status( null );
		}
	}

	private function parse_message_html( string $html ): \DOMDocument {
		$previous = libxml_use_internal_errors( true );
		$dom      = new \DOMDocument();
		$dom->loadHTML( '<?xml encoding="utf-8" ?><body>' . $html . '</body>' );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return $dom;
	}

	/**
	 * Registers a shortcode that counts how many times it is executed.
	 */
	private function add_probe_shortcode( string $tag ): void {
		add_shortcode(
			$tag,
			function () {
				++$this->probe_calls;

				return '<strong>probe-result</strong>';
			}
		);

		$this->added_shortcodes[] = $tag;
	}

	/**
	 * Counts every shortcode tag WordPress is about to run, including the
	 * ones that belong to core, without changing the output.
	 *
	 * @param array $seen Receives the tags.
	 */
	private function watch_shortcode_tags( array &$seen ): void {
		$this->add_test_filter(
			'pre_do_shortcode_tag',
			static function ( $return, $tag ) use ( &$seen ) {
				$seen[] = $tag;

				return $return;
			},
			1,
			2
		);
	}

	/* ---------------------------------------------------------------------
	 * Which form the opt-out filter is told about
	 * ------------------------------------------------------------------ */

	private function assert_every_call_is_about_form( array $calls, int $expected, string $message = '' ): void {
		$this->assertNotEmpty( $calls, 'The filter must be applied. ' . $message );

		foreach ( $calls as $index => $call ) {
			$this->assertNotFalse( $call['form_id'], 'Call #' . $index . ' must know the form. ' . $message );
			$this->assertSame( $expected, (int) $call['form_id'], 'Call #' . $index . ' / ' . $call['type'] . ' ' . $message );
		}
	}

	public function test_opt_out_filter_gets_the_id_of_the_queried_form(): void {
		$calls = array();
		$this->record_opt_out_calls( $calls );

		$first  = $this->create_form();
		$second = $this->create_form();
		$this->store_raw( $first, self::LABEL_COPY );
		$this->store_raw( $second, self::LABEL_COPY );
		$this->set_global( array_fill_keys( array_keys( self::LABEL_COPY ), 'Global' ) );

		$this->meta->query( $first );

		$this->assert_every_call_is_about_form( $calls, $first, 'first form' );
		$this->assertEqualsCanonicalizing(
			array_keys( self::LABEL_COPY ),
			array_values( array_unique( array_column( $calls, 'type' ) ) ),
			'Every stored copy is asked about.'
		);

		// A second form in the same process must not inherit the first ID.
		$calls = array();

		$this->meta->query( $second );

		$this->assert_every_call_is_about_form( $calls, $second, 'second form' );
	}

	public function test_opt_out_filter_gets_the_parent_id_for_a_preview(): void {
		$calls = array();
		$this->record_opt_out_calls( $calls );

		$parent  = $this->create_form();
		$preview = $this->create_preview_of( $parent );
		$this->store_raw( $parent, self::LABEL_COPY );
		$this->set_global( array_fill_keys( array_keys( self::LABEL_COPY ), 'Global' ) );

		$messages = $this->meta->query( $preview );

		$this->assertSame( 'Global', $this->value_of( $messages, 'failed' ), 'The preview shows what the form shows.' );
		$this->assert_every_call_is_about_form( $calls, $parent, 'preview' );
	}

	public function test_opt_out_filter_gets_the_parent_id_when_the_form_is_taken_from_the_page(): void {
		$calls = array();
		$this->record_opt_out_calls( $calls );

		$parent  = $this->create_form();
		$preview = $this->create_preview_of( $parent );
		$this->store_raw( $parent, self::LABEL_COPY );
		$this->set_global( array_fill_keys( array_keys( self::LABEL_COPY ), 'Global' ) );

		jet_fb_live()->form_id = $preview;

		$messages = $this->meta->query( false );

		$this->assertSame( 'Global', $this->value_of( $messages, 'failed' ) );
		$this->assert_every_call_is_about_form( $calls, $parent, 'preview from the page' );

		$calls                 = array();
		jet_fb_live()->form_id = $parent;

		$this->meta->query( false );

		$this->assert_every_call_is_about_form( $calls, $parent, 'form from the page' );
	}

	public function test_inheritance_config_asks_the_filter_about_the_given_form(): void {
		$calls = array();
		$this->record_opt_out_calls( $calls );

		$form_id = $this->create_form();
		$this->set_global( array_fill_keys( array_keys( self::LABEL_COPY ), 'Global' ) );

		$config = $this->meta->get_inheritance_config( $form_id );

		$this->assert_every_call_is_about_form( $calls, $form_id );
		$this->assertContains( 'Submit failed.', $config['failed']['legacy_copies'] );
		$this->assertContains( 'failed', array_column( $calls, 'type' ) );
	}

	public function test_inheritance_config_without_a_form_tells_the_filter_it_is_unknown(): void {
		$calls = array();
		$this->record_opt_out_calls( $calls );

		jet_fb_live()->form_id = 0;
		$this->set_global( array( 'failed' => 'Global' ) );

		$config = $this->meta->get_inheritance_config();

		$this->assertContains( 'Submit failed.', $config['failed']['legacy_copies'] );
		$this->assertNotEmpty( $calls );

		foreach ( $calls as $call ) {
			$this->assertEmpty( $call['form_id'], 'No form is known, the filter must not get an ID.' );
		}
	}

	/**
	 * A site can keep the text of one particular form: the answer of the
	 * filter depends on the form ID it receives, in `query()`, for a preview
	 * of that form and in the prediction for the editor.
	 */
	public function test_opt_out_by_form_id_keeps_the_copy_of_that_form_only(): void {
		$kept  = $this->create_form();
		$other = $this->create_form();
		$this->store_raw( $kept, array( 'failed' => 'Submit failed.' ) );
		$this->store_raw( $other, array( 'failed' => 'Submit failed.' ) );
		$this->set_global( array( 'failed' => 'Global failed' ) );

		$this->add_test_filter(
			self::OPT_OUT_FILTER,
			static function ( $yields, $type, $value, $form_id ) use ( $kept ) {
				return (int) $form_id === $kept ? false : $yields;
			},
			10,
			4
		);

		$this->assertSame( 'Submit failed.', $this->value_of( $this->meta->query( $kept ), 'failed' ) );
		$this->assertSame( 'Global failed', $this->value_of( $this->meta->query( $other ), 'failed' ) );
		$this->assertSame(
			'Submit failed.',
			$this->value_of( $this->meta->query( $this->create_preview_of( $kept ) ), 'failed' ),
			'The preview follows its parent.'
		);

		$this->assertNotContains( 'Submit failed.', $this->meta->get_inheritance_config( $kept )['failed']['legacy_copies'] );
		$this->assertContains( 'Submit failed.', $this->meta->get_inheritance_config( $other )['failed']['legacy_copies'] );
	}

	/* ---------------------------------------------------------------------
	 * Site language differs from the language of the user
	 * ------------------------------------------------------------------ */

	public function mixed_locale_copy_provider(): array {
		$uk = $this->locale_strings()['uk'];

		return array(
			'site language label, user in german'      => array( 'failed', $uk['Submit failed.'], 'de_DE' ),
			'english label, user in german'            => array( 'failed', 'Submit failed.', 'de_DE' ),
			'site language text, user in german'       => array( 'captcha_failed', $uk['Captcha validation failed'], 'de_DE' ),
			'english text, user in german'             => array( 'captcha_failed', 'Captcha validation failed', 'de_DE' ),
			'site language label, user in english'     => array( 'failed', $uk['Submit failed.'], 'en_US' ),
			'site language text, user in english'      => array( 'captcha_failed', $uk['Captcha validation failed'], 'en_US' ),
			'site language label, user without files'  => array( 'failed', $uk['Submit failed.'], 'fr_FR' ),
			'site language label, user in site locale' => array( 'failed', $uk['Submit failed.'], 'uk' ),
		);
	}

	/**
	 * A copy saved in the language of the site or in English is a copy,
	 * whatever the language of the user who asks is.
	 *
	 * @dataProvider mixed_locale_copy_provider
	 */
	public function test_copy_yields_to_global_whatever_the_language_of_the_user( string $type, string $stored, string $user ): void {
		$this->use_locales( 'uk', $user );

		$form_id = $this->create_form();
		$this->store_raw( $form_id, array( $type => $stored ) );

		$this->assertSame(
			$stored,
			$this->value_of( $this->meta->query( $form_id ), $type ),
			'No global: the stored text is returned unchanged'
		);

		$this->set_global( array( $type => 'Global ' . $type ) );

		$this->assertSame( 'Global ' . $type, $this->value_of( $this->meta->query( $form_id ), $type ) );
		$this->assertSame( $user, determine_locale(), 'The language of the user is left as it was.' );
		$this->assertFalse( is_locale_switched() );
	}

	/**
	 * Control: a text in a language that is neither the site's, nor the
	 * user's, nor English cannot be told from a text typed by the author.
	 */
	public function test_text_in_a_third_language_stays_an_override_in_mixed_locales(): void {
		$this->use_locales( 'uk', 'de_DE' );

		$form_id = $this->create_form();
		$this->store_raw(
			$form_id,
			array(
				'failed'         => 'Échec de l’envoi.',
				'captcha_failed' => 'Échec du captcha',
			)
		);
		$this->set_global(
			array(
				'failed'         => 'Global failed',
				'captcha_failed' => 'Global captcha',
			)
		);

		$messages = $this->meta->query( $form_id );

		$this->assertSame( 'Échec de l’envoi.', $this->value_of( $messages, 'failed' ) );
		$this->assertSame( 'Échec du captcha', $this->value_of( $messages, 'captcha_failed' ) );
	}

	/**
	 * The same stored form gets the same answer for a visitor and for users
	 * who read the site in other languages, and the editor predicts exactly
	 * that answer.
	 */
	public function test_verdict_does_not_depend_on_the_language_of_the_user(): void {
		$de   = $this->locale_strings()['de_DE'];
		$uk   = $this->locale_strings()['uk'];
		$form = $this->create_form();

		$this->store_raw(
			$form,
			array(
				'failed'         => $de['Submit failed.'],
				'captcha_failed' => $uk['Captcha validation failed'],
				'success'        => 'Form successfully submitted.',
			)
		);

		$answers = array();
		$configs = array();

		foreach ( array( 'uk', 'de_DE', 'en_US', 'fr_FR' ) as $user ) {
			$this->use_locales( 'uk', $user );
			$this->set_global(
				array(
					'failed'         => 'Global failed',
					'captcha_failed' => 'Global captcha',
					'success'        => 'Global success',
				)
			);

			$messages = $this->meta->query( $form );

			$answers[ $user ] = array(
				$this->value_of( $messages, 'failed' ),
				$this->value_of( $messages, 'captcha_failed' ),
				$this->value_of( $messages, 'success' ),
			);

			$config          = $this->meta->get_inheritance_config( $form );
			$configs[ $user ] = array(
				$config['failed']['legacy_copies'],
				$config['captcha_failed']['legacy_copies'],
				$config['success']['legacy_copies'],
			);
		}

		$expected = array( $de['Submit failed.'], 'Global captcha', 'Global success' );

		foreach ( $answers as $user => $answer ) {
			$this->assertSame( $expected, $answer, 'visitor view for a user in ' . $user );
		}

		$this->assertCount( 1, array_unique( array_map( 'serialize', $configs ) ), 'the editor prediction is the same for every user' );

		$config = reset( $configs );

		$this->assertNotContains( $de['Submit failed.'], $config[0], 'a text in the language of a user is not a copy' );
		$this->assertContains( $uk['Captcha validation failed'], $config[1] );
		$this->assertContains( 'Form successfully submitted.', $config[2] );
	}

	/**
	 * Control: an explicit override stays in front of the global default in
	 * mixed locales, with its markup.
	 */
	public function test_override_beats_global_in_mixed_locales(): void {
		$this->use_locales( 'uk', 'de_DE' );

		$form_id = $this->create_form();
		$this->store_raw(
			$form_id,
			array(
				'failed'  => 'Order [A-12] <b>MARK</b> failed',
				'success' => $this->locale_strings()['uk']['Submit failed.'],
			)
		);
		$this->set_global(
			array(
				'failed'  => 'Global failed',
				'success' => 'Global success',
			)
		);

		$messages = $this->meta->query( $form_id );

		$this->assertSame( 'Order [A-12] <b>MARK</b> failed', $this->value_of( $messages, 'failed' ) );
		$this->assertSame( $this->locale_strings()['uk']['Submit failed.'], $this->value_of( $messages, 'success' ), 'Text of another type is not a copy' );
	}

	/**
	 * The editor is told which stored texts will yield. Whatever is listed
	 * there must yield in `query()`, and the built-in text is the one of the
	 * site language.
	 */
	public function test_inheritance_config_and_query_agree_when_languages_differ(): void {
		$this->use_locales( 'uk', 'de_DE' );
		$strings = $this->locale_strings();

		$this->set_global(
			array(
				'failed'         => 'Global failed',
				'captcha_failed' => 'Global captcha',
			)
		);

		$config = $this->meta->get_inheritance_config();

		$this->assertSame( $strings['uk']['Captcha validation failed'], $config['captcha_failed']['builtin'], 'Built-in text in the site language' );
		$this->assertContains( $strings['uk']['Submit failed.'], $config['failed']['legacy_copies'] );
		$this->assertContains( 'Submit failed.', $config['failed']['legacy_copies'] );
		$this->assertContains( $strings['uk']['Captcha validation failed'], $config['captcha_failed']['legacy_copies'] );
		$this->assertSame( 'de_DE', determine_locale(), 'The language of the user is left as it was.' );
		$this->assertFalse( is_locale_switched() );

		foreach ( array( 'failed', 'captcha_failed' ) as $type ) {
			$this->assertTrue( $config[ $type ]['has_global'], $type );

			foreach ( $config[ $type ]['legacy_copies'] as $copy ) {
				$form_id = $this->create_form();
				$this->store_raw( $form_id, array( $type => $copy ) );

				$this->assertSame(
					'Global ' . ( 'failed' === $type ? 'failed' : 'captcha' ),
					$this->value_of( $this->meta->query( $form_id ), $type ),
					$type . ' / ' . $copy
				);
			}
		}
	}

	/**
	 * The editor prefills labels for the user who edits (their language) and
	 * the texts the visitors read (the site language).
	 */
	public function test_inherited_defaults_use_user_language_for_labels_and_site_language_for_texts(): void {
		$this->use_locales( 'uk', 'de_DE' );
		$strings = $this->locale_strings();

		$inherited = $this->meta->get_inherited_defaults();

		$this->assertSame( $strings['de_DE']['Captcha validation failed'], $inherited['captcha_failed']['label'] );
		$this->assertSame( $strings['uk']['Captcha validation failed'], $inherited['captcha_failed']['value'] );
		$this->assertSame( $strings['de_DE']['Submit failed.'], $inherited['failed']['label'] );
		$this->assertSame(
			'There was an error trying to submit form. Please try again later.',
			$inherited['failed']['value']
		);

		$this->set_global(
			array(
				'failed'         => 'Global failed',
				'captcha_failed' => 'Global captcha',
			)
		);

		$inherited = $this->meta->get_inherited_defaults();

		$this->assertSame( $strings['de_DE']['Submit failed.'], $inherited['failed']['label'], 'Label of a type with a global default' );
		$this->assertSame( 'Global failed', $inherited['failed']['value'] );
		$this->assertSame( $strings['de_DE']['Captcha validation failed'], $inherited['captcha_failed']['label'] );
		$this->assertSame( 'Global captcha', $inherited['captcha_failed']['value'] );
		$this->assertSame( 'de_DE', determine_locale(), 'The language of the user is left as it was.' );
		$this->assertFalse( is_locale_switched() );
	}

	/**
	 * With one language everywhere nothing changes: label and text of the
	 * language the site speaks.
	 */
	public function test_inherited_defaults_with_single_language_are_unchanged(): void {
		$this->use_locales( 'uk', 'uk' );
		$strings = $this->locale_strings();

		$inherited = $this->meta->get_inherited_defaults();

		$this->assertSame( $strings['uk']['Submit failed.'], $inherited['failed']['label'] );
		$this->assertSame( $strings['uk']['Captcha validation failed'], $inherited['captcha_failed']['value'] );
		$this->assertSame( $strings['uk']['Captcha validation failed'], $inherited['captcha_failed']['label'] );
	}

	/* ---------------------------------------------------------------------
	 * Form without a stored row
	 * ------------------------------------------------------------------ */

	/**
	 * The format of the result is part of what the form renderers and the
	 * add-ons read: a type that nobody stored is an array label/value, only
	 * stored types are plain strings.
	 */
	public function test_form_without_row_gets_label_value_pairs_for_every_type(): void {
		$form_id = $this->create_form();

		$this->assertFalse( metadata_exists( 'post', $form_id, '_jf_messages' ), 'The form has no stored row.' );

		$messages = $this->meta->query( $form_id );

		$this->assertSame( $this->meta->messages(), $messages );

		foreach ( $messages as $type => $message ) {
			$this->assertIsArray( $message, $type );
			$this->assertSame( array( 'label', 'value' ), array_keys( $message ), $type );
		}

		$this->assertSame( 'Form successfully submitted.', $messages['success']['value'] );
		$this->assertSame(
			'There was an error trying to submit form. Please try again later.',
			$messages['failed']['value']
		);
	}

	public function test_form_without_row_with_global_gets_label_value_pairs(): void {
		$form_id = $this->create_form();
		$this->set_global( array( 'failed' => 'Global failed [A-12]' ) );

		$defaults = $this->meta->messages();
		$expected = array_merge(
			$defaults,
			array(
				'failed' => array(
					'label' => $defaults['failed']['label'],
					'value' => 'Global failed [A-12]',
				),
			)
		);

		$this->assertSame( $expected, $this->meta->query( $form_id ) );
	}

	public function test_stored_override_is_a_plain_string_next_to_label_value_pairs(): void {
		$form_id = $this->create_form();
		$this->store_raw( $form_id, array( 'success' => 'Mine' ) );

		$messages = $this->meta->query( $form_id );

		$this->assertSame( 'Mine', $messages['success'] );
		$this->assertSame( $this->meta->messages()['failed'], $messages['failed'] );
	}

	/**
	 * A type that an add-on registers after the meta object was created
	 * (the module creates it on `init`) is resolved for forms without a row.
	 */
	public function test_type_added_after_init_applies_to_a_form_without_row(): void {
		/** @var Module $post_type */
		$post_type = jet_form_builder()->module( 'post-type' );
		$real_meta = $post_type->get_meta()->get_meta( Messages_Meta::class );

		$this->assertInstanceOf( Messages_Meta::class, $real_meta );

		$this->add_test_filter(
			'jet-form-builder/message-types',
			static function ( $types ) {
				$types['late_type'] = array(
					'label' => 'Late label',
					'value' => 'Late default',
				);

				return $types;
			}
		);

		$form_id = $this->create_form();

		$messages = $real_meta->query( $form_id );

		$this->assertSame(
			array(
				'label' => 'Late label',
				'value' => 'Late default',
			),
			$messages['late_type']
		);

		$this->set_global( array( 'late_type' => 'Late global' ) );

		$this->assertSame( 'Late global', $this->value_of( $real_meta->query( $form_id ), 'late_type' ) );
		$this->assertSame( 'Late global', $this->value_of( $post_type->get_messages( $form_id ), 'late_type' ) );
		$this->assertSame( 'Late global', $this->rendered_message_text( $form_id, 'late_type' ) );
	}

	public function test_type_added_after_init_renders_default_for_a_form_without_row(): void {
		$this->add_test_filter(
			'jet-form-builder/message-types',
			static function ( $types ) {
				$types['late_type'] = array(
					'label' => 'Late label',
					'value' => 'Late default',
				);

				return $types;
			}
		);

		$this->assertSame( 'Late default', $this->rendered_message_text( $this->create_form(), 'late_type' ) );
	}

	/* ---------------------------------------------------------------------
	 * Site-wide texts are written by an administrator, field values by visitors
	 * ------------------------------------------------------------------ */

	public function visitor_value_provider(): array {
		return array(
			'registered shortcode'   => array( 'Result: %field%', '[jfb_global_probe]', 'Result: [jfb_global_probe]' ),
			'enclosing shortcode'    => array( 'Result: %field%', '[jfb_global_probe]MARK[/jfb_global_probe]', 'Result: [jfb_global_probe]MARK[/jfb_global_probe]' ),
			'core caption shortcode' => array( 'Result: %field%', '[caption]MARK[/caption]', 'Result: [caption]MARK[/caption]' ),
			'escaped brackets'       => array( 'Result: %field%', '[[jfb_global_probe]]', 'Result: [[jfb_global_probe]]' ),
			'completes the name'     => array( '[jfb_global_%field%]', 'probe', '[jfb_global_probe]' ),
			'markup of the visitor'  => array( 'Result: %field%', '<b>MARK</b>', 'Result: MARK' ),
			'ordinary brackets'      => array( 'Result: %field%', 'Order [A-12]', 'Result: Order [A-12]' ),
		);
	}

	/**
	 * The text of the Message Manager is a template of the site owner; what
	 * a visitor typed into a field is data. It is shown as text and never
	 * runs a shortcode, in the first or in any later pass.
	 *
	 * @dataProvider visitor_value_provider
	 */
	public function test_visitor_value_in_global_template_never_runs_a_shortcode( string $template, string $value, string $expected_text ): void {
		$this->add_probe_shortcode( 'jfb_global_probe' );

		$seen = array();
		$this->watch_shortcode_tags( $seen );

		$form_id = $this->create_form();
		$this->set_global( array( 'success' => $template ) );
		jet_fb_context()->set_request( array( 'field' => $value ) );
		wp_set_current_user( 0 );

		$html = $this->rendered_message_html( $form_id, 'success' );
		$dom  = $this->parse_message_html( $html );
		$div  = $dom->getElementsByTagName( 'div' )->item( 0 );

		$this->assertNotNull( $div, $html );
		$this->assertStringContainsString( 'jet-form-builder-message', $div->getAttribute( 'class' ) );
		$this->assertSame( $expected_text, $div->textContent );
		$this->assertSame( 0, $this->probe_calls, 'The shortcode must not run' );
		$this->assertNotContains( 'caption', $seen );
		$this->assertNotContains( 'jfb_global_probe', $seen );

		// The page is passed through the shortcode parser once more by themes and builders.
		do_shortcode( do_shortcode( $html ) );

		$this->assertSame( 0, $this->probe_calls, 'No later pass runs it either' );
		$this->assertNotContains( 'caption', $seen );
		$this->assertNotContains( 'jfb_global_probe', $seen );
	}

	/**
	 * Control: a shortcode that the site owner wrote into the site-wide
	 * text runs exactly once and its field value is still substituted.
	 */
	public function test_shortcode_written_in_global_template_still_runs_once(): void {
		$this->add_probe_shortcode( 'jfb_global_probe' );

		$form_id = $this->create_form();
		$this->set_global( array( 'success' => 'Hi %field% [jfb_global_probe]' ) );
		jet_fb_context()->set_request( array( 'field' => 'Order [A-12]' ) );
		wp_set_current_user( 0 );

		$html = $this->rendered_message_html( $form_id, 'success' );
		$div  = $this->parse_message_html( $html )->getElementsByTagName( 'div' )->item( 0 );

		$this->assertSame( 'Hi Order [A-12] probe-result', $div->textContent );
		$this->assertSame( 1, $this->probe_calls );

		do_shortcode( do_shortcode( $html ) );

		$this->assertSame( 1, $this->probe_calls );
	}

	public function dangerous_markup_provider(): array {
		return array(
			'event handler on a link' => array( '<a href="https://example.com/" onclick="window.__JFB_XSS=1">MARK</a>' ),
			'script element'          => array( 'Done <script>window.__JFB_XSS=1</script> MARK' ),
			'javascript scheme'       => array( '<a href="javascript:window.__JFB_XSS=1">MARK</a>' ),
			'scheme with whitespace'  => array( '<a href=" JaVa&#x09;Script:window.__JFB_XSS=1">MARK</a>' ),
			'event handler on image'  => array( '<img src="https://example.com/a.png" onerror="window.__JFB_XSS=1"> MARK' ),
			'frame'                   => array( '<iframe src="https://example.com/"></iframe> MARK' ),
			'svg handler'             => array( '<svg onload="window.__JFB_XSS=1"></svg> MARK' ),
		);
	}

	private function assert_no_active_markup( \DOMDocument $dom, string $context ): void {
		foreach ( $dom->getElementsByTagName( '*' ) as $element ) {
			$this->assertNotContains(
				strtolower( $element->tagName ),
				array( 'script', 'iframe', 'object', 'embed', 'svg', 'style' ),
				$context . ': element ' . $element->tagName
			);

			foreach ( $element->attributes as $attribute ) {
				$this->assertStringStartsNotWith( 'on', strtolower( $attribute->name ), $context . ': attribute ' . $attribute->name );

				if ( in_array( strtolower( $attribute->name ), array( 'href', 'src', 'action', 'formaction' ), true ) ) {
					$scheme = strtolower( preg_replace( '/[\s\x00-\x1f]+/', '', $attribute->value ) );

					$this->assertStringStartsNotWith( 'javascript:', $scheme, $context . ': ' . $attribute->name );
				}
			}
		}
	}

	/**
	 * An administrator may keep any markup in the site-wide text
	 * (`unfiltered_html`), yet the message is cleaned again when it is
	 * printed, so a page never gets handlers, scripts or script links.
	 *
	 * @dataProvider dangerous_markup_provider
	 */
	public function test_global_text_saved_with_unfiltered_html_prints_no_active_markup( string $payload ): void {
		$this->force_capability( 'unfiltered_html', true );

		$response = $this->save_via_handler( array( 'failed' => $payload ), $this->create_admin() );

		$this->assertTrue( $response['success'] );
		$this->assertSame( $payload, $this->stored_global()['failed'], 'The administrator text is stored as typed.' );

		wp_set_current_user( 0 );

		$form_id = $this->create_form();
		$html    = $this->rendered_message_html( $form_id, 'failed' );
		$dom     = $this->parse_message_html( $html );

		$this->assertStringContainsString( 'MARK', $dom->textContent, 'The harmless part of the text is printed.' );
		$this->assert_no_active_markup( $dom, 'form without row' );

		$other = $this->create_form();
		$this->store_raw( $other, self::LABEL_COPY );

		$dom = $this->parse_message_html( $this->rendered_message_html( $other, 'failed' ) );

		$this->assertStringContainsString( 'MARK', $dom->textContent );
		$this->assert_no_active_markup( $dom, 'form with a label copy' );
	}

	/**
	 * Control: the harmless markup of the site owner is kept.
	 */
	public function test_global_text_keeps_links_and_basic_markup(): void {
		$this->force_capability( 'unfiltered_html', true );

		$text = 'Done <b>MARK</b> <a href="https://example.com/?a=1&amp;b=2">more</a>';

		$this->assertTrue( $this->save_via_handler( array( 'success' => $text ), $this->create_admin() )['success'] );

		wp_set_current_user( 0 );

		$dom = $this->parse_message_html( $this->rendered_message_html( $this->create_form(), 'success' ) );

		$this->assertSame( 'MARK', $dom->getElementsByTagName( 'b' )->item( 0 )->textContent );

		$link = $dom->getElementsByTagName( 'a' )->item( 0 );

		$this->assertNotNull( $link );
		$this->assertSame( 'https://example.com/?a=1&b=2', $link->getAttribute( 'href' ) );
		$this->assertSame( 'more', $link->textContent );
	}

	/**
	 * `unfiltered_html` alone is not a permission to change site-wide
	 * texts: an editor holds it on a single site, but not `manage_options`.
	 * The tab is registered for signed-in users only.
	 */
	public function test_editor_with_unfiltered_html_cannot_save_global_texts(): void {
		$this->force_capability( 'unfiltered_html', true );

		$this->set_global( array( 'success' => 'Prior' ) );
		$before = get_option( self::GLOBAL_OPTION );

		$editor_id = (int) self::factory()->user->create( array( 'role' => 'editor' ) );

		$this->assertTrue( user_can( $editor_id, 'unfiltered_html' ), 'The editor may post unfiltered HTML.' );
		$this->assertFalse( user_can( $editor_id, 'manage_options' ), 'The editor may not manage options.' );

		$response = $this->save_via_handler(
			array(
				'success' => '<script>window.__JFB_XSS=1</script>',
				'failed'  => 'Hacked',
			),
			$editor_id,
			'valid'
		);

		$this->assertFalse( $response['success'] );
		$this->assertSame( $before, get_option( self::GLOBAL_OPTION ) );

		$this->assertNotFalse( has_action( 'wp_ajax_jet_fb_save_tab__message-manager-tab' ), 'Signed-in route exists' );
		$this->assertFalse( has_action( 'wp_ajax_nopriv_jet_fb_save_tab__message-manager-tab' ), 'No route for visitors' );
	}
	public function multiple_forms_order_provider(): array {
		return array(
			'edited form first'   => array( true ),
			'unedited form first' => array( false ),
		);
	}

	/**
	 * Forms rendered one after another in a single request must each read
	 * their own messages: the router and its manager live for the whole
	 * request, so nothing may be carried over from the previous form.
	 *
	 * @dataProvider multiple_forms_order_provider
	 */
	public function test_forms_on_one_page_do_not_share_messages( bool $edited_first ): void {
		$this->set_global( array( 'success' => 'Global success' ) );

		$edited   = $this->create_form();
		$unedited = $this->create_form();

		$this->store_raw( $edited, array( 'success' => 'Own success of the first form' ) );

		$router = jet_form_builder()->msg_router;

		// a real request starts clean
		$this->router_form_id_property()->setValue( $router, null );
		$this->router_manager()->_types = array();

		$order = $edited_first ? array( $edited, $unedited ) : array( $unedited, $edited );
		$seen  = array();

		foreach ( $order as $form_id ) {
			$router->set_up( array( 'form_id' => $form_id ) );

			$seen[ $form_id ] = $router->get_manager()->get_message( 'success' );
		}

		$this->assertSame( 'Own success of the first form', $seen[ $edited ], 'edited form keeps its own text' );
		$this->assertSame( 'Global success', $seen[ $unedited ], 'unedited form follows the global text' );
	}

	public function test_forms_on_one_page_do_not_share_messages_without_global(): void {
		$edited   = $this->create_form();
		$unedited = $this->create_form();

		$this->store_raw( $edited, array( 'empty_field' => 'Fill this in' ) );

		$router = jet_form_builder()->msg_router;

		$this->router_form_id_property()->setValue( $router, null );
		$this->router_manager()->_types = array();

		$router->set_up( array( 'form_id' => $edited ) );
		$first = $router->get_manager()->get_message( 'empty_field' );

		$router->set_up( array( 'form_id' => $unedited ) );
		$second = $router->get_manager()->get_message( 'empty_field' );

		$this->assertSame( 'Fill this in', $first );
		$this->assertSame( 'The field is required.', $second );
	}
}
