<?php

namespace JFB_Tests\Wpunit;

use Jet_Form_Builder\Form_Handler;
use Jet_Form_Builder\Live_Form;
use Jet_Form_Builder\Request\Parser_Context;
use JFB_Modules\Actions_V2\Send_Email\Send_Email_Action;
use JFB_Modules\Actions_V2\Send_Email\Send_Email_Hooks;

/**
 * Send Email, "Reply To" taken from a form field: the value a visitor sent is
 * an address, never a template. Macros, shortcodes and dynamic presets in it
 * must stay text, while templates written by the form author keep working.
 *
 * Every case is a real guest submission; the mail is caught before sending.
 */
class SendEmailReplyToTest extends \Codeception\TestCase\WPTestCase {

	const FROM_FIELD = array(
		'reply_to'         => 'form',
		'reply_from_field' => 'contact',
	);

	private $admin;
	private $customer;
	private $shortcode_calls = 0;
	private $mail;

	protected function setUp(): void {
		parent::setUp();

		$this->mail     = null;
		$this->admin    = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_login' => 'reply_admin',
			)
		);
		$this->customer = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'user_login' => 'reply_customer',
				'user_email' => 'customer@lab.example',
			)
		);
		update_user_meta( $this->customer, 'billing_phone', '0600000123' );

		$this->shortcode_calls = 0;
		add_shortcode(
			'jfb_reply_probe',
			function () {
				++$this->shortcode_calls;

				return 'shortcode@lab.example';
			}
		);
		add_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), 10, 2 );
	}

	protected function tearDown(): void {
		remove_shortcode( 'jfb_reply_probe' );
		remove_filter( 'pre_wp_mail', array( $this, 'catch_mail' ) );
		remove_all_filters( 'jet-form-builder/send-email/reply-to' );
		remove_all_filters( 'jet-form-builder/send-email/parse-reply-to' );
		$this->reset_context();
		$_POST    = array();
		$_REQUEST = array();
		wp_set_current_user( 0 );

		parent::tearDown();
	}

	public function catch_mail( $result, $mail ) {
		$this->mail = $mail;

		return true;
	}

	private function reset_context(): void {
		$property = new \ReflectionProperty( Parser_Context::class, 'parsers' );
		$property->setAccessible( true );
		$property->setValue( jet_fb_context(), array() );
	}

	private function block( string $name, array $attrs ): string {
		return '<!-- wp:jet-forms/' . $name . ' ' . wp_json_encode( (object) $attrs ) . ' /-->';
	}

	/**
	 * @return string Reply-To header of the mail.
	 */
	private function submit( array $settings, array $values, string $blocks = '', string $contact_type = 'text' ): string {
		wp_set_current_user( $this->admin );
		$form_id = (int) wp_insert_post(
			array(
				'post_type'    => 'jet-form-builder',
				'post_status'  => 'publish',
				'post_title'   => 'Reply form',
				'post_content' => wp_slash(
					$this->block( 'text-field', array( 'name' => 'name' ) )
					. $this->block(
						'text-field',
						array(
							'name'       => 'contact',
							'field_type' => $contact_type,
						)
					)
					. $blocks
					. $this->block( 'submit-field', array( 'label' => 'Submit' ) )
				),
			)
		);
		$settings += array(
			'mail_to'      => 'custom',
			'custom_email' => 'visitor@visitor.example',
			'subject'      => 'Subject',
			'content'      => 'Body',
			'content_type' => 'text/plain',
			'from_address' => 'owner@lab.example',
		);
		update_post_meta( $form_id, '_jf_args', wp_slash( wp_json_encode( array( 'load_nonce' => 'hide' ) ) ) );
		update_post_meta(
			$form_id,
			'_jf_actions',
			wp_slash(
				wp_json_encode(
					array(
						array(
							'id'         => 101,
							'type'       => 'send_email',
							'is_execute' => true,
							'settings'   => array( 'send_email' => $settings ),
							'conditions' => array(),
							'events'     => array(),
						),
					)
				)
			)
		);
		wp_set_current_user( 0 );

		$this->mail                       = null;
		jet_form_builder()->form_handler = new Form_Handler();
		Live_Form::clear();
		$this->reset_context();

		$request  = $values + array(
			'_jet_engine_booking_form_id' => $form_id,
			'_jet_engine_refer'           => home_url( '/' ),
		);
		$_POST    = wp_slash( $request );
		$_REQUEST = $_POST;

		jet_fb_handler()->setup_form();
		jet_fb_handler()->send_form();

		$this->assertNotNull( $this->mail, 'The mail must be sent.' );
		$this->assertSame( 1, preg_match( '/^Reply-To:(.*)$/m', $this->mail['headers'], $match ) );

		return trim( $match[1] );
	}

	private function guest_post_preset(): string {
		$post_id = self::factory()->post->create(
			array(
				'post_author' => 0,
				'post_status' => 'private',
			)
		);
		update_post_meta( $post_id, 'secret', 'secret@lab.example' );

		return wp_json_encode(
			array(
				'jet_preset'         => true,
				'from'               => 'post',
				'post_from'          => 'query_var',
				'query_var'          => 'name',
				'current_field_prop' => 'post_meta',
				'current_field_key'  => 'secret',
				'_post'              => $post_id,
			)
		);
	}

	/* ---------------------- the visitor's value is data --------------------- */

	public function submittedMacroProvider(): array {
		return array(
			'email'             => array( '%name|user(user_email)%' ),
			'meta'              => array( '%name|user(billing_phone)%@visitor.example' ),
			'password hash'     => array( '%name|user(user_pass)%@visitor.example' ),
			'default property'  => array( '%name|user%@visitor.example' ),
			'another field'     => array( '%name%@visitor.example' ),
			'after an address'  => array( 'a@visitor.example,%name|user(user_email)%' ),
		);
	}

	/**
	 * @dataProvider submittedMacroProvider
	 */
	public function testSubmittedMacroStaysText( string $value ): void {
		$this->assertSame(
			$value,
			$this->submit(
				self::FROM_FIELD,
				array(
					'name'    => (string) $this->customer,
					'contact' => $value,
				)
			)
		);
	}

	/**
	 * The text is a valid address, so the e-mail type of the field accepts it.
	 */
	public function testMacroThatLooksLikeAnAddressStaysTextInEmailField(): void {
		$value = '%name|user%@visitor.example';

		$this->assertSame(
			$value,
			$this->submit(
				self::FROM_FIELD,
				array(
					'name'    => (string) $this->customer,
					'contact' => $value,
				),
				'',
				'email'
			)
		);
	}

	public function testSubmittedShortcodeDoesNotRun(): void {
		foreach ( array( array(), array( 'mail_to' => 'admin' ) ) as $settings ) {
			$this->assertSame(
				'[jfb_reply_probe]',
				$this->submit( self::FROM_FIELD + $settings, array( 'contact' => '[jfb_reply_probe]' ) )
			);
		}

		$this->assertSame( 0, $this->shortcode_calls );
	}

	public function testSubmittedPresetIsNotResolved(): void {
		$preset = $this->guest_post_preset();

		$this->assertSame(
			$preset,
			$this->submit(
				self::FROM_FIELD,
				array(
					'name'    => (string) json_decode( $preset, true )['_post'],
					'contact' => $preset,
				)
			)
		);
	}

	/**
	 * Reply To is not chosen, but the field from an earlier choice is stored:
	 * the field is used, and its value is data as well.
	 */
	public function testNotChosenReplyToWithStoredFieldTreatsValueAsData(): void {
		foreach ( array( array(), array( 'reply_to' => '' ) ) as $settings ) {
			$this->assertSame(
				'%name|user(user_email)%',
				$this->submit(
					$settings + array( 'reply_from_field' => 'contact' ),
					array(
						'name'    => (string) $this->customer,
						'contact' => '%name|user(user_email)%',
					)
				)
			);
		}
	}

	/**
	 * Code of the site often appends an address to the current value.
	 */
	public function testAddressAppendedByCodeDoesNotTurnParsingOn(): void {
		$append = function ( Send_Email_Action $email ) {
			$email->set_reply_to( $email->get_reply_to() . ',team@lab.example' );
		};
		add_action( 'jet-form-builder/send-email/send-before', $append, 5 );

		try {
			$this->assertSame(
				'%name|user(user_email)%,team@lab.example',
				$this->submit(
					self::FROM_FIELD,
					array(
						'name'    => (string) $this->customer,
						'contact' => '%name|user(user_email)%',
					)
				)
			);
		} finally {
			remove_action( 'jet-form-builder/send-email/send-before', $append, 5 );
		}
	}

	public function testChangedHiddenValueIsData(): void {
		$this->assertSame(
			'%name|user(user_email)%',
			$this->submit(
				array(
					'reply_to'         => 'form',
					'reply_from_field' => 'dept',
				),
				array(
					'name' => (string) $this->customer,
					'dept' => '%name|user(user_email)%',
				),
				$this->hidden( 'sales@lab.example', true )
			)
		);
	}

	/**
	 * The server computed the hidden value, but its source (a query var here,
	 * the same goes for meta) is written by visitors.
	 */
	public function testServerHiddenValueFromVisitorSourceIsData(): void {
		$_GET['reply'] = '%name|user(user_email)%';

		try {
			$this->assertSame(
				'%name|user(user_email)%',
				$this->submit(
					array(
						'reply_to'         => 'form',
						'reply_from_field' => 'dept',
					),
					array( 'name' => (string) $this->customer ),
					$this->block(
						'hidden-field',
						array(
							'name'          => 'dept',
							'render'        => false,
							'field_value'   => 'query_var',
							'query_var_key' => 'reply',
							'hidden_value'  => 'sales@lab.example',
						)
					)
				)
			);
		} finally {
			$_GET = array();
		}
	}

	public function testOptionThatWasNotOfferedIsData(): void {
		$options = array( array( 'label' => 'A', 'value' => 'a@lab.example' ) );

		foreach ( array( array(), array( 'custom_option' => array( 'allow' => true ) ) ) as $attrs ) {
			$this->assertSame(
				'%name|user(user_email)%',
				$this->submit(
					array(
						'reply_to'         => 'form',
						'reply_from_field' => 'dept',
					),
					array(
						'name' => (string) $this->customer,
						'dept' => '%name|user(user_email)%',
					),
					$this->block(
						'radio-field',
						$attrs + array(
							'name'          => 'dept',
							'field_options' => $options,
						)
					)
				)
			);
		}
	}

	/* ----------------------- ordinary values are kept ----------------------- */

	public function ordinaryValueProvider(): array {
		return array(
			'one address'       => array( 'a@visitor.example' ),
			'several addresses' => array( 'a@visitor.example, b@visitor.example' ),
			'percent and plus'  => array( 'a%b+c@visitor.example' ),
			'two percents'      => array( 'a%b%c@visitor.example' ),
			'not an address'    => array( 'call me' ),
			'empty'             => array( '' ),
		);
	}

	/**
	 * @dataProvider ordinaryValueProvider
	 */
	public function testOrdinaryValueIsUnchanged( string $value ): void {
		$this->assertSame( $value, $this->submit( self::FROM_FIELD, array( 'contact' => $value ) ) );
	}

	public function testNoFieldGivesEmptyReplyTo(): void {
		$this->assertSame( '', $this->submit( array(), array( 'contact' => 'a@visitor.example' ) ) );
		$this->assertSame( '', $this->submit( array( 'reply_to' => 'form' ), array( 'contact' => 'a@visitor.example' ) ) );
	}

	/* ------------------- templates of the form author work ------------------ */

	public function authorTemplateProvider(): array {
		return array(
			'field'            => array( '%contact%', 'a@visitor.example' ),
			'name and address' => array( 'Shop <%contact%>', 'Shop <a@visitor.example>' ),
			'user e-mail'      => array( '%name|user(user_email)%', 'customer@lab.example' ),
			'user meta'        => array( '%name|user(billing_phone)%@lab.example', '0600000123@lab.example' ),
			'shortcode'        => array( '[jfb_reply_probe]', 'shortcode@lab.example' ),
		);
	}

	private function author_values(): array {
		return array(
			'name'    => (string) $this->customer,
			'contact' => 'a@visitor.example',
		);
	}

	/**
	 * @dataProvider authorTemplateProvider
	 */
	public function testCustomEmailTemplateIsResolved( string $template, string $expected ): void {
		$this->assertSame(
			$expected,
			$this->submit(
				array(
					'reply_to'       => 'custom',
					'reply_to_email' => $template,
				),
				$this->author_values()
			)
		);
	}

	private function hidden( string $value, bool $render ): string {
		return $this->block(
			'hidden-field',
			array(
				'name'         => 'dept',
				'render'       => $render,
				'field_value'  => 'manual_input',
				'hidden_value' => $value,
			)
		);
	}

	/**
	 * @dataProvider authorTemplateProvider
	 */
	public function testAuthorTextInServerHiddenFieldIsResolved( string $template, string $expected ): void {
		$this->assertSame(
			$expected,
			$this->submit(
				array(
					'reply_to'         => 'form',
					'reply_from_field' => 'dept',
				),
				// The value sent by the browser is ignored for such a field.
				$this->author_values() + array( 'dept' => '%name|user(user_pass)%' ),
				$this->hidden( $template, false )
			)
		);
	}

	public function testUnchangedAuthorTextInRenderedHiddenFieldIsResolved(): void {
		$template = '%name|user(user_email)%';

		$this->assertSame(
			'customer@lab.example',
			$this->submit(
				array(
					'reply_to'         => 'form',
					'reply_from_field' => 'dept',
				),
				$this->author_values() + array( 'dept' => $template ),
				$this->hidden( $template, true )
			)
		);
	}

	public function testOfferedOptionWithMacroIsResolved(): void {
		$template = '%name|user(user_email)%';
		$options  = array(
			array( 'label' => 'A', 'value' => $template ),
			array( 'label' => 'B', 'value' => 'b@lab.example' ),
		);
		$settings = array(
			'reply_to'         => 'form',
			'reply_from_field' => 'dept',
		);

		foreach ( array( 'select-field', 'radio-field' ) as $type ) {
			$block = $this->block( $type, array( 'name' => 'dept', 'field_options' => $options ) );

			$this->assertSame(
				'customer@lab.example',
				$this->submit( $settings, $this->author_values() + array( 'dept' => $template ), $block )
			);
		}

		$block = $this->block( 'checkbox-field', array( 'name' => 'dept', 'field_options' => $options ) );

		$this->assertSame(
			'customer@lab.example,b@lab.example',
			$this->submit( $settings, $this->author_values() + array( 'dept' => array( $template, 'b@lab.example' ) ), $block )
		);
	}

	/**
	 * A field that also accepts the visitor's own answer: the offered options
	 * are still the author's text, the visitor's answer is data.
	 */
	public function testOfferedOptionIsResolvedWhenCustomOptionIsAllowed(): void {
		$template = '%name|user(user_email)%';
		$custom   = '%name|user(billing_phone)%';
		$settings = array(
			'reply_to'         => 'form',
			'reply_from_field' => 'dept',
		);
		$attrs    = array(
			'name'          => 'dept',
			'field_options' => array(
				array( 'label' => 'A', 'value' => $template ),
				array( 'label' => 'B', 'value' => 'b@lab.example' ),
			),
		);
		$radio    = $this->block( 'radio-field', $attrs + array( 'custom_option' => true ) );
		$checkbox = $this->block( 'checkbox-field', $attrs + array( 'custom_option' => array( 'allow' => true ) ) );
		$cases    = array(
			array( $radio, $template, 'customer@lab.example' ),
			array( $radio, $custom, $custom ),
			array( $radio, 'c@visitor.example', 'c@visitor.example' ),
			array( $checkbox, array( $template, 'b@lab.example' ), 'customer@lab.example,b@lab.example' ),
			array( $checkbox, array( $custom ), $custom ),
			array( $checkbox, array( $template, $custom ), $template . ',' . $custom ),
		);

		foreach ( $cases as $case ) {
			$this->assertSame(
				$case[2],
				$this->submit( $settings, $this->author_values() + array( 'dept' => $case[1] ), $case[0] ),
				wp_json_encode( $case[1] )
			);
		}
	}

	private function choices( array $attrs, array $values ): string {
		$choices = '';

		foreach ( $values as $value ) {
			$choices .= '<!-- wp:jet-forms/choice ' . wp_json_encode( array( 'value' => $value ) ) . ' -->'
				. '<!-- wp:jet-forms/choice-control /--><!-- /wp:jet-forms/choice -->';
		}

		// The author may put the choices in a layout block.
		return '<!-- wp:jet-forms/choices-field ' . wp_json_encode( $attrs + array( 'name' => 'dept' ) ) . ' -->'
			. '<!-- wp:group --><div class="wp-block-group">' . $choices . '</div><!-- /wp:group -->'
			. '<!-- /wp:jet-forms/choices-field -->';
	}

	/**
	 * The value of a Switcher and of the items of Advanced Choices is typed by
	 * the author as well. A changed value, or the result of a preset, is data.
	 */
	public function testAuthorValueOfSwitcherAndChoicesIsResolved(): void {
		$template = '%name|user(user_email)%';
		$other    = '%name|user(billing_phone)%';
		$preset   = '{"jet_preset":true,"from":"query_var","query_var":"dept"}';
		$switcher = function ( $value ): string {
			return $this->block(
				'switcher',
				array(
					'name'         => 'dept',
					'value_active' => $value,
				)
			);
		};
		$choices  = $this->choices( array(), array( $template, 'b@lab.example' ) );
		$multiple = $this->choices( array( 'allow_multiple' => true ), array( $template, 'b@lab.example' ) );
		$cases    = array(
			'switcher'                   => array( $switcher( $template ), $template, 'customer@lab.example' ),
			'switcher, address'          => array( $switcher( 'b@lab.example' ), 'b@lab.example', 'b@lab.example' ),
			'switcher, changed'          => array( $switcher( $template ), $other, $other ),
			'switcher, preset'           => array( $switcher( $preset ), $other, $other ),
			'switcher, preset as a text' => array( $switcher( $preset ), $preset, $preset ),
			'choices'                    => array( $choices, $template, 'customer@lab.example' ),
			'choices, address'           => array( $choices, 'b@lab.example', 'b@lab.example' ),
			'choices, changed'           => array( $choices, $other, $other ),
			'choices, two'               => array( $multiple, array( $template, 'b@lab.example' ), 'customer@lab.example,b@lab.example' ),
			'choices, one is changed'    => array( $multiple, array( $template, $other ), $template . ',' . $other ),
		);

		foreach ( $cases as $name => $case ) {
			$this->assertSame(
				$case[2],
				$this->submit(
					array(
						'reply_to'         => 'form',
						'reply_from_field' => 'dept',
					),
					$this->author_values() + array( 'dept' => $case[1] ),
					$case[0]
				),
				$name
			);
		}
	}

	public function optionSourceProvider(): array {
		return array(
			'empty'   => array( '', true ),
			'null'    => array( null, true ),
			// For example, a source of a plugin that is not active.
			'unknown' => array( 'not-registered', true ),
			'manual'  => array( 'manual_input', true ),
			'posts'   => array( 'posts', false ),
			'meta'    => array( 'meta_field', false ),
		);
	}

	/**
	 * The form shows the options typed by the author also when the stored
	 * source is empty or unknown. With another source they are not shown.
	 *
	 * @dataProvider optionSourceProvider
	 */
	public function testAuthorOptionsAreRecognizedAsTheFormShowsThem( $source, bool $is_manual ): void {
		$template = '%name|user(user_email)%';
		$other    = '%name|user(billing_phone)%';

		foreach ( array( 'select-field', 'radio-field', 'checkbox-field' ) as $type ) {
			$block = $this->block(
				$type,
				array(
					'name'               => 'dept',
					'field_options_from' => $source,
					'field_options'      => array( array( 'label' => 'A', 'value' => $template ) ),
				)
			);

			foreach ( array( $template => $is_manual ? 'customer@lab.example' : $template, $other => $other ) as $value => $expected ) {
				$this->assertSame(
					$expected,
					$this->submit(
						array(
							'reply_to'         => 'form',
							'reply_from_field' => 'dept',
						),
						$this->author_values() + array( 'dept' => 'checkbox-field' === $type ? array( $value ) : $value ),
						$block
					),
					$type
				);
			}
		}
	}

	/**
	 * Add-ons extend these classes. A changed signature of a protected method,
	 * or a new protected method in the action, is a fatal error for them.
	 */
	public function testProtectedMethodsStayCompatibleWithSubclasses(): void {
		foreach ( array( 'Post_Author_Property', 'Post_Status_Property' ) as $class ) {
			$method = new \ReflectionMethod( 'JFB_Modules\\Actions_V2\\Insert_Post\\Properties\\' . $class, 'get_manual_options' );

			$this->assertSame( 1, $method->getNumberOfParameters() );
		}

		foreach ( ( new \ReflectionClass( Send_Email_Action::class ) )->getMethods( \ReflectionMethod::IS_PROTECTED ) as $method ) {
			$this->assertNotContains(
				$method->getName(),
				array( 'get_manual_options', 'is_server_hidden_value', 'get_hidden_server_value', 'can_for_post_type' )
			);
		}
	}

	/* ---------------- the label macro returns a submitted value -------------- */

	public function optionFieldProvider(): array {
		return array(
			'select'                 => array( 'select-field', array() ),
			'radio'                  => array( 'radio-field', array() ),
			'radio, custom option'   => array( 'radio-field', array( 'custom_option' => true ) ),
			'checkbox, custom option' => array( 'checkbox-field', array( 'custom_option' => array( 'allow' => true ) ) ),
		);
	}

	/**
	 * `%field::label%` returns the submitted text when no option matches it, so
	 * its result is data in the same way as `%field%`.
	 *
	 * @dataProvider optionFieldProvider
	 */
	public function testPresetSubmittedThroughLabelMacroIsNotResolved( string $type, array $attrs ): void {
		$label_macro = \JFB_Modules\Rich_Content\Field_Label_Macro::instance();
		add_filter( 'jet-form-builder/custom-macro', array( $label_macro, 'resolve' ), 10, 3 );

		$post_id = self::factory()->post->create(
			array(
				'post_author' => 0,
				'post_title'  => 'Hidden title',
				'post_name'   => 'open-slug',
			)
		);
		$preset  = array(
			'jet_preset'         => true,
			'from'               => 'post',
			'post_from'          => 'query_var',
			'query_var'          => 'name',
			'current_field_prop' => 'post_title',
		);
		$block   = $this->block(
			$type,
			$attrs + array(
				'name'          => 'dept',
				'field_options' => array( array( 'label' => 'Sales team', 'value' => 'name' ) ),
			)
		);
		$subject = function ( string $template, string $value ) use ( $type, $block, $post_id ) {
			$this->submit(
				array( 'subject' => $template ),
				array(
					'name' => (string) $post_id,
					'dept' => 'checkbox-field' === $type ? array( $value ) : $value,
				),
				$block
			);

			return $this->mail['subject'];
		};

		// The preset itself works: the author may use it.
		$this->assertSame( 'Hidden title', $subject( wp_json_encode( $preset ), 'name' ) );

		$submitted = wp_json_encode( $preset );
		$this->assertSame( $submitted, $subject( '%dept::label%', $submitted ) );
		$this->assertSame( $submitted, $subject( '%dept::label|unknown-filter%', $submitted ) );

		// The value cannot add settings to the author's preset.
		$author = '{"jet_preset":true,"from":"post","post_from":"query_var","current_field_prop":"post_name","query_var":"%dept::label%"}';
		$this->assertStringNotContainsString(
			'Hidden title',
			$subject( $author, 'zz","current_field_prop":"post_title","query_var":"name' )
		);

		$this->assertSame( 'To: Sales team', $subject( 'To: %dept::label%', 'name' ) );
	}

	/**
	 * The macro of the Default Value refers to a value that an action adds
	 * before the mail, like `user_id` after Register User.
	 */
	public function testUnchangedDefaultValueOfAuthorIsResolved(): void {
		$template = '%late_id|user(user_email)%';
		$changed  = '%name|user(user_email)%';
		$preset   = '{"jet_preset":true,"from":"query_var","query_var":"late_id"}';

		add_filter(
			'jet-form-builder/send-email/from-name',
			function ( $name ) {
				jet_fb_context()->update_request( (string) $this->customer, 'late_id' );

				return $name;
			}
		);

		$fields = array(
			'hidden' => array(
				'hidden-field',
				array(
					'field_value'  => 'manual_input',
					'hidden_value' => '',
				),
			),
			'text'   => array( 'text-field', array() ),
			'select' => array( 'select-field', array( 'field_options_from' => 'posts' ) ),
		);

		foreach ( $fields as $name => $field ) {
			$cases = array(
				array( $template, $template, 'customer@lab.example' ),
				array( $template, $changed, $changed ),
				array( $preset, $changed, $changed ),
			);

			foreach ( $cases as $case ) {
				$this->assertSame(
					$case[2],
					$this->submit(
						array(
							'reply_to'         => 'form',
							'reply_from_field' => 'source',
						),
						$this->author_values() + array( 'source' => $case[1] ),
						$this->block( $field[0], $field[1] + array( 'name' => 'source', 'default' => $case[0] ) )
					),
					$name . ': ' . $case[1]
				);
			}
		}
	}

	/* ------------- a preset typed by the author as a field value ------------ */

	/**
	 * The preset works when the author typed it in a hidden field or an option
	 * and the template has only the macro of this field. The same text from a
	 * field that the visitor fills, or a changed value, is data.
	 */
	public function testPresetTypedByAuthorAsFieldValueIsResolved(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_author' => 0,
				'post_title'  => 'Preset title',
			)
		);
		$preset  = '{"jet_preset":true,"from":"post","post_from":"query_var","query_var":"name","current_field_prop":"post_title"}';
		$changed = str_replace( '"name"', '"contact"', $preset );
		$hidden  = array(
			'name'         => 'source',
			'field_value'  => 'manual_input',
			'hidden_value' => $preset,
		);
		$options = array(
			'name'          => 'source',
			'field_options' => array( array( 'label' => 'A', 'value' => $preset ) ),
		);
		$server  = $this->block( 'hidden-field', $hidden + array( 'render' => false ) );
		$visible = $this->block( 'hidden-field', $hidden + array( 'render' => true ) );
		$select  = $this->block( 'select-field', $options );
		$text    = $this->block( 'text-field', array( 'name' => 'source' ) );
		$cases   = array(
			'server hidden, any value'  => array( $server, $changed, 'Preset title' ),
			'rendered hidden'           => array( $visible, $preset, 'Preset title' ),
			'rendered hidden, changed'  => array( $visible, $changed, $changed ),
			'offered option'            => array( $select, $preset, 'Preset title' ),
			'option, not offered'       => array( $select, $changed, $changed ),
			'text field, the same text' => array( $text, $preset, $preset ),
		);

		foreach ( $cases as $name => $case ) {
			$values = array(
				'name'    => (string) $post_id,
				'contact' => (string) $post_id,
				'source'  => $case[1],
			);

			$this->submit( array( 'subject' => '%source%' ), $values, $case[0] );
			$this->assertSame( $case[2], $this->mail['subject'], $name . ', subject' );

			$this->assertSame(
				$case[2],
				$this->submit(
					array(
						'reply_to'       => 'custom',
						'reply_to_email' => '%source%',
					),
					$values,
					$case[0]
				),
				$name . ', Reply-To'
			);
		}
	}

	/* ------------------------------ site code ------------------------------- */

	public function replyToWithoutAuthorTextProvider(): array {
		return array(
			'nothing chosen'       => array( array() ),
			'form, no field'       => array( array( 'reply_to' => 'form' ) ),
			'form, empty field'    => array( array( 'reply_to' => 'form', 'reply_from_field' => 'empty' ) ),
			'admin'                => array( array( 'reply_to' => 'admin' ) ),
			'custom, no address'   => array( array( 'reply_to' => 'custom', 'reply_to_email' => '' ) ),
			'unknown mode'         => array( array( 'reply_to' => 'not-registered' ) ),
		);
	}

	/**
	 * The author wrote no Reply-To, so the value returned by code can come from
	 * the visitor.
	 *
	 * @dataProvider replyToWithoutAuthorTextProvider
	 */
	public function testSubmittedValueReturnedByCodeIsDataWithoutAuthorText( array $settings ): void {
		add_filter(
			'jet-form-builder/send-email/reply-to',
			function () {
				return jet_fb_context()->get_value( 'contact' );
			}
		);

		$this->assertSame(
			'%name|user(user_email)%',
			$this->submit(
				$settings,
				array(
					'name'    => (string) $this->customer,
					'contact' => '%name|user(user_email)%',
					'empty'   => '',
				),
				$this->block(
					'hidden-field',
					array(
						'name'         => 'empty',
						'field_value'  => 'manual_input',
						'hidden_value' => '',
					)
				)
			)
		);
	}

	public function authorReplyToProvider(): array {
		return array(
			'custom address'  => array(
				array(
					'reply_to'       => 'custom',
					'reply_to_email' => 'owner@lab.example',
				),
				'owner@lab.example',
			),
			'custom template' => array(
				array(
					'reply_to'       => 'custom',
					'reply_to_email' => '%name|user(billing_phone)%@lab.example',
				),
				'0600000123@lab.example',
			),
			'hidden field'    => array(
				array(
					'reply_to'         => 'form',
					'reply_from_field' => 'dept',
				),
				'0600000123@lab.example',
			),
		);
	}

	/**
	 * Code of the site changes the Reply-To written by the author. The author's
	 * text is still a template, everything the code adds is data.
	 *
	 * @dataProvider authorReplyToProvider
	 */
	public function testOnlyAuthorTextIsParsedWhenCodeChangesReplyTo( array $settings, string $resolved ): void {
		$submitted = '%name|user(user_email)%';
		$template  = '%name|user(billing_phone)%@lab.example';
		$cases     = array(
			'unchanged'                => array( '{author}', $resolved ),
			'an address is added'      => array( '{author},team@lab.example', $resolved . ',team@lab.example' ),
			'replaced by an address'   => array( 'team@lab.example', 'team@lab.example' ),
			'replaced by a submitted'  => array( '{contact}', $submitted ),
			'a submitted one is added' => array( '{author},{contact}', $resolved . ',' . $submitted ),
			'a submitted one is first' => array( '{contact},{author}', $submitted . ',' . $resolved ),
		);

		foreach ( $cases as $name => $case ) {
			$change = function ( string $current ) use ( $case ): string {
				return strtr(
					$case[0],
					array(
						'{author}'  => $current,
						'{contact}' => jet_fb_context()->get_value( 'contact' ),
					)
				);
			};
			$before = function ( Send_Email_Action $email ) use ( $change ) {
				$email->set_reply_to( $change( $email->get_reply_to() ) );
			};

			foreach (
				array(
					'jet-form-builder/send-email/reply-to'    => $change,
					'jet-form-builder/send-email/send-before' => $before,
				) as $hook => $callback
			) {
				add_filter( $hook, $callback, 5 );

				try {
					$this->assertSame(
						$case[1],
						$this->submit(
							$settings,
							array(
								'name'    => (string) $this->customer,
								'contact' => $submitted,
								'dept'    => $template,
							),
							$this->hidden( $template, true )
						),
						$name . ', ' . $hook
					);
				} finally {
					remove_filter( $hook, $callback, 5 );
				}
			}
		}
	}

	/**
	 * The answer of the site works also when other code changes the address.
	 */
	public function testSiteDecidesWhetherAuthorTextIsParsed(): void {
		$template = '%name|user(user_email)%';
		$same     = function ( $parse ) {
			return $parse;
		};
		$cases    = array(
			array( '__return_false', '', $template ),
			array( '__return_false', ',team@lab.example', $template . ',team@lab.example' ),
			array( $same, '', 'customer@lab.example' ),
			array( $same, ',team@lab.example', 'customer@lab.example,team@lab.example' ),
			array( '__return_true', ',%name%@lab.example', 'customer@lab.example,' . $this->customer . '@lab.example' ),
		);

		foreach ( $cases as $index => $case ) {
			$append = function ( $current ) use ( $case ) {
				return $current . $case[1];
			};
			add_filter( 'jet-form-builder/send-email/parse-reply-to', $case[0] );
			add_filter( 'jet-form-builder/send-email/reply-to', $append );

			try {
				$this->assertSame(
					$case[2],
					$this->submit(
						array(
							'reply_to'       => 'custom',
							'reply_to_email' => $template,
						),
						$this->author_values()
					),
					'Case ' . $index
				);
			} finally {
				remove_filter( 'jet-form-builder/send-email/parse-reply-to', $case[0] );
				remove_filter( 'jet-form-builder/send-email/reply-to', $append );
			}
		}
	}

	public function testCodeCanTurnParsingOnForItsOwnTemplate(): void {
		add_filter(
			'jet-form-builder/send-email/reply-to',
			function () {
				return '%name|user(user_email)%';
			}
		);
		$this->assertSame( '%name|user(user_email)%', $this->submit( self::FROM_FIELD, $this->author_values() ) );

		$received = null;
		add_filter(
			'jet-form-builder/send-email/parse-reply-to',
			function ( $parse, $action ) use ( &$received ) {
				$received = array( $parse, $action );

				return true;
			},
			10,
			2
		);
		$this->assertSame( 'customer@lab.example', $this->submit( self::FROM_FIELD, $this->author_values() ) );
		$this->assertFalse( $received[0] );
		$this->assertInstanceOf( Send_Email_Action::class, $received[1] );
	}

	/**
	 * An action object built by code gets its Reply-To from that code.
	 */
	public function testActionBuiltByCodeResolvesItsTemplate(): void {
		jet_fb_context()->update_request( 'a@visitor.example', 'contact' );

		$email = new Send_Email_Action();
		$email->set_reply_to( '%contact%' );
		Send_Email_Hooks::basic_formatting( $email );

		$this->assertSame( 'a@visitor.example', $email->get_reply_to() );
	}
}
