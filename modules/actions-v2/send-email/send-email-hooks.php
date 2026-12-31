<?php


namespace JFB_Modules\Actions_V2\Send_Email;

use JFB_Modules\Rich_Content;

class Send_Email_Hooks {

	public static function register() {
		add_action(
			'jet-form-builder/send-email/send-before',
			array( self::class, 'basic_formatting' )
		);
		add_action(
			'jet-form-builder/send-email/send-before',
			array( self::class, 'basic_content_formatting' )
		);
		add_action(
			'jet-form-builder/send-email/send-before',
			array( self::class, 'content_unslash' )
		);
	}

	public static function basic_formatting( Send_Email_Action $email ) {
		// HTML body: plain-text field values are escaped (see rich_email_html()).
		$email->set_content(
			$email->is_html()
				? Rich_Content\Module::rich_email_html( $email->get_content() )
				: Rich_Content\Module::rich( $email->get_content() )
		);
		$email->set_subject(
			Rich_Content\Module::rich( $email->get_subject() )
		);
		$email->set_from_name(
			Rich_Content\Module::rich( $email->get_from_name() )
		);
		$email->set_from_address(
			Rich_Content\Module::rich( $email->get_from_address() )
		);

		// An address the visitor sent is data: parsed as a template, it would
		// read data of other users and run shortcodes.
		$email->format_reply_to();

		if ( ! is_email( $email->get_from_address() ) ) {
			$email->set_from_address( get_option( 'admin_email' ) );
		}

		$email->update_headers();
	}

	public static function basic_content_formatting( Send_Email_Action $email ) {
		$email->set_content(
			Content_Formatter::format(
				$email->get_content(),
				$email->is_html(),
				! empty( $email->settings['disable_format'] )
			)
		);
	}

	public static function content_unslash( Send_Email_Action $email ) {
		$email->set_content( wp_unslash( $email->get_content() ) );
	}

}
