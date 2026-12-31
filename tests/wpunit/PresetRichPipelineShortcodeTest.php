<?php

namespace JFB_Tests\Wpunit;

use JFB_Modules\Rich_Content\Module as Rich_Content_Module;

/**
 * Module::rich() serves e-mail fields (content, subject,
 * from name/address, reply-to), redirect URLs and webhook URLs. A dynamic
 * preset there resolves to visitor data (here a query var) and must not be
 * expanded as a shortcode by the pass's own do_shortcode(). The returned
 * string must stay byte-identical to the source value, and shortcodes the
 * author wrote into the template keep working.
 */
class PresetRichPipelineShortcodeTest extends \Codeception\TestCase\WPTestCase {

	const MARKER_TAG    = 'jfb_test_marker';
	const MARKER_OUTPUT = 'JFB_TEST_MARKER_EXPANDED';

	protected function setUp(): void {
		parent::setUp();

		add_shortcode(
			self::MARKER_TAG,
			function () {
				return self::MARKER_OUTPUT;
			}
		);
	}

	protected function tearDown(): void {
		$_GET = array();
		remove_shortcode( self::MARKER_TAG );

		parent::tearDown();
	}

	private function preset(): string {
		return wp_json_encode(
			array(
				'jet_preset'        => 1,
				'from'              => 'query_var',
				'current_field_key' => 'f',
				'query_var'         => 'f',
			)
		);
	}

	public function testPresetResultIsNotExpandedAndStaysIdentical(): void {
		$value     = 'Order [' . self::MARKER_TAG . '] #42';
		$_GET['f'] = wp_slash( $value );

		$result = Rich_Content_Module::rich( $this->preset() );

		$this->assertSame( $value, $result );
	}

	public function testTrustedPresetResultIsNotExpanded(): void {
		$value     = '[' . self::MARKER_TAG . ']';
		$_GET['f'] = wp_slash( $value );

		/** @var Rich_Content_Module $module */
		$module = jet_form_builder()->module( 'rich-content' );

		$this->assertSame( $value, $module->rich_trusted( $this->preset() ) );
	}

	public function testNoRuntimeTokenLeaksIntoResult(): void {
		$_GET['f'] = wp_slash( 'a [' . self::MARKER_TAG . '] b [' . self::MARKER_TAG . ' x="1"]' );

		$result = Rich_Content_Module::rich( $this->preset() );

		$this->assertStringNotContainsString( 'jfbmacro', $result );
		$this->assertStringNotContainsString( self::MARKER_OUTPUT, $result );
	}

	/**
	 * Backward compatibility: preset values without brackets, including URLs
	 * with query arrays, are returned exactly as before.
	 */
	public function testPlainPresetValuesAreUnchanged(): void {
		foreach (
			array(
				'https://example.com/thanks/?id=5&ref=form',
				'John Doe, john@example.com',
				'',
			) as $value
		) {
			$_GET['f'] = wp_slash( $value );

			$this->assertSame( $value, Rich_Content_Module::rich( $this->preset() ), $value );
		}
	}

	/**
	 * Backward compatibility opt-in restores the previous expansion.
	 */
	public function testOptInFilterRestoresPreviousBehaviour(): void {
		$_GET['f'] = wp_slash( '[' . self::MARKER_TAG . ']' );

		add_filter( 'jet-form-builder/rich-content/allow-preset-shortcodes', '__return_true' );

		try {
			$this->assertSame( self::MARKER_OUTPUT, Rich_Content_Module::rich( $this->preset() ) );
		} finally {
			remove_filter( 'jet-form-builder/rich-content/allow-preset-shortcodes', '__return_true' );
		}
	}

	/**
	 * Backward compatibility: shortcodes the author wrote into an e-mail
	 * template or URL are still expanded.
	 */
	public function testAuthorShortcodeInTemplateStillWorks(): void {
		$this->assertSame(
			'Thanks ' . self::MARKER_OUTPUT,
			Rich_Content_Module::rich( 'Thanks [' . self::MARKER_TAG . ']' )
		);
	}

	private function submit_value( $value, string $block = 'text-field' ): void {
		jet_fb_context()->set_parsers( parse_blocks( '<!-- wp:jet-forms/' . $block . ' {"name":"note"} /-->' ) );
		jet_fb_context()->update_request( $value, 'note' );
	}

	private function reset_context(): void {
		$property = new \ReflectionProperty( \Jet_Form_Builder\Request\Parser_Context::class, 'parsers' );
		$property->setAccessible( true );
		$property->setValue( jet_fb_context(), array() );
	}

	/**
	 * A template that is only `%field%` must not turn a submitted value into
	 * a preset: the value is text in every setting that goes through rich().
	 */
	public function testSubmittedPresetJsonStaysText(): void {
		$_GET['f'] = 'resolved';
		$this->submit_value( $this->preset(), 'wysiwyg-field' );

		/** @var Rich_Content_Module $module */
		$module = jet_form_builder()->module( 'rich-content' );

		try {
			foreach ( array( '%note%', ' %note% ' ) as $template ) {
				$expected = str_replace( '%note%', $this->preset(), $template );

				$this->assertSame( $expected, Rich_Content_Module::rich( $template ) );
				$this->assertSame( $expected, $module->rich_trusted( $template ) );
				$this->assertSame( $expected, Rich_Content_Module::rich_email_html( $template ) );
				$this->assertSame( $expected, apply_filters( Rich_Content_Module::HOOK, $template ) );
			}
		} finally {
			$this->reset_context();
		}
	}

	/**
	 * Backward compatibility: a preset written by the author may take a part
	 * of its settings from a field.
	 */
	public function testAuthorPresetWithFieldMacroIsResolved(): void {
		$_GET['f'] = 'resolved';
		$this->submit_value( 'f' );

		$template = str_replace( '"f"', '"%note%"', $this->preset() );

		try {
			$this->assertStringContainsString( '%note%', $template );
			$this->assertSame( 'resolved', Rich_Content_Module::rich( $template ) );
		} finally {
			$this->reset_context();
		}
	}

	/**
	 * A value inside the author's preset fills one setting. It cannot close
	 * the string and add or replace other settings.
	 */
	public function testSubmittedValueCannotAddSettingsToAuthorPreset(): void {
		$_GET['f']     = 'resolved';
		$_GET['other'] = 'other value';
		$this->submit_value( 'f","current_field_key":"other","query_var":"other' );

		$template = str_replace( '"f"}', '"%note%"}', $this->preset() );

		try {
			$this->assertStringContainsString( '%note%', $template );
			$this->assertStringNotContainsString( 'other value', Rich_Content_Module::rich( $template ) );
		} finally {
			$this->reset_context();
		}
	}
}
