<?php


namespace JFB_Modules\Post_Type\Admin_Tabs;

use Jet_Form_Builder\Admin\Tabs_Handlers\Base_Handler;
use JFB_Modules\Post_Type\Meta\Messages_Meta;
use JFB_Modules\Post_Type\Module;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Site-wide default messages tab.
 *
 * Stores global overrides for the message types registered in
 * `Messages_Meta` (success, failed, validation_failed, etc.) under the
 * `jet_form_builder_settings__message-manager-tab` option. An empty value
 * means "use the built-in text", so the option never holds a frozen copy of
 * a built-in message. Per-form `_jf_messages` values, when explicitly set,
 * still take precedence - see `Messages_Meta::query()`.
 */
class Message_Manager_Handler extends Base_Handler {

	public function slug() {
		return 'message-manager-tab';
	}

	public function on_get_request() {
		$options = array();
		$builtin = $this->get_builtin_values();

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		foreach ( array_keys( $builtin ) as $type ) {
			if ( ! array_key_exists( $type, $_POST ) ) {
				continue;
			}

			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- kses below unless unfiltered_html; output is kses'd in Message_Content_Processor::finalize
			$raw = wp_unslash( $_POST[ $type ] );

			if ( ! is_string( $raw ) ) {
				continue;
			}

			// Messages may contain limited HTML and macros, so only
			// users without the `unfiltered_html` capability are filtered.
			$value = current_user_can( 'unfiltered_html' ) ? $raw : wp_kses_post( $raw );

			if ( '' === trim( $value ) || $value === $builtin[ $type ] ) {
				$value = '';
			}

			$options[ $type ] = $value;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$result = $this->update_options( $options );

		$this->send_response( $result );
	}

	public function on_load() {
		return $this->get_tab_config();
	}

	public function on_editor_load(): array {
		return $this->get_tab_config();
	}

	/**
	 * Per type: `label`, `value` (site-wide default, empty when not set) and
	 * `default` (built-in text, used as a placeholder).
	 *
	 * @return array Assoc array: type => [ 'label' => ..., 'value' => ..., 'default' => ... ]
	 */
	protected function get_tab_config(): array {
		$messages = $this->get_messages_meta()->messages();
		$saved    = $this->get_saved_values();
		$config   = array();

		foreach ( $messages as $type => $message ) {
			$builtin = is_string( $message['value'] ?? null ) ? $message['value'] : '';
			$value   = $saved[ $type ] ?? '';

			$config[ $type ] = array(
				'label'   => is_string( $message['label'] ?? null ) ? $message['label'] : (string) $type,
				'value'   => $value === $builtin ? '' : $value,
				'default' => $builtin,
			);
		}

		return $config;
	}

	/**
	 * @return string[] type => built-in text in the current locale
	 */
	private function get_builtin_values(): array {
		$builtin = array();

		foreach ( $this->get_messages_meta()->messages() as $type => $message ) {
			$builtin[ $type ] = is_string( $message['value'] ?? null ) ? $message['value'] : '';
		}

		return $builtin;
	}

	/**
	 * Saved non-empty string values. A missing or broken option gives an
	 * empty result.
	 *
	 * @return string[] type => text
	 */
	private function get_saved_values(): array {
		$raw   = get_option( $this->option_name(), '' );
		$saved = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : array();
		$list  = array();

		if ( ! is_array( $saved ) ) {
			return $list;
		}

		foreach ( $saved as $type => $value ) {
			if ( is_string( $value ) && '' !== $value ) {
				$list[ $type ] = $value;
			}
		}

		return $list;
	}

	protected function get_messages_meta(): Messages_Meta {
		/** @var Module $post_type */
		$post_type = jet_form_builder()->module( 'post-type' );
		$meta      = $post_type->get_meta()->get_meta( Messages_Meta::class );

		return $meta instanceof Messages_Meta ? $meta : new Messages_Meta();
	}
}
