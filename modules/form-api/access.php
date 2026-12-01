<?php

namespace JFB_Modules\Form_Api;

use JFB_Modules\Post_Type\Module as Post_Type_Module;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Who may use the Form API. Administrators only by default; the filter allows
 * a site to extend access later (for example to a dedicated role).
 */
final class Access {

	public static function can_use(): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		/**
		 * Filters whether the current user may use the Form API at all.
		 * Per-form `edit_post` checks are applied in addition to this.
		 *
		 * @param bool $can_use Default: `manage_options`.
		 * @param int  $user_id Current user ID.
		 */
		return (bool) apply_filters(
			'jet-form-builder/form-api/can-use',
			current_user_can( 'manage_options' ),
			get_current_user_id()
		);
	}

	public static function can_create(): bool {
		$post_type = get_post_type_object( Post_Type_Module::SLUG );

		return self::can_use() && $post_type && current_user_can( $post_type->cap->create_posts );
	}

	public static function can_edit( int $form_id ): bool {
		$post = $form_id > 0 ? get_post( $form_id ) : null;

		return self::can_use()
			&& $post instanceof \WP_Post
			&& Post_Type_Module::SLUG === $post->post_type
			&& 'trash' !== $post->post_status
			&& current_user_can( 'edit_post', $form_id );
	}

	/**
	 * Same message for missing and inaccessible forms, so IDs cannot be probed.
	 */
	public static function form_error(): \WP_Error {
		return Errors::make( 'form_not_found', __( 'Form not found or not editable by the current user.', 'jet-form-builder' ) );
	}
}
