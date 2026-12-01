<?php

namespace JFB_Modules\Form_Api\Spec;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Opaque version token over everything a plan depends on: title, status, content and `_jf_*` meta.
 * Computed on demand; nothing is stored.
 */
final class Version {

	public static function of_post( \WP_Post $post ): string {
		return self::of_state(
			(string) $post->post_title,
			(string) $post->post_status,
			(string) $post->post_content,
			Model::read_meta( (int) $post->ID )
		);
	}

	public static function of_state( string $title, string $status, string $content, array $meta ): string {
		ksort( $meta );

		return 'v1:' . substr(
			hash( 'sha256', wp_json_encode( array( $title, $status, $content, $meta ) ) ),
			0,
			32
		);
	}

	/**
	 * Hash of exactly the values a plan writes, used for readback and crash reconciliation.
	 */
	public static function of_writes( array $writes ): string {
		ksort( $writes );

		return hash( 'sha256', wp_json_encode( $writes ) );
	}
}
