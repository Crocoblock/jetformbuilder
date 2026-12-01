<?php

namespace JFB_Modules\Form_Api\Persistence;

use JFB_Modules\Form_Api\Spec\Model;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Form history = WordPress revisions + a snapshot of `_jf_*` meta stored on each revision
 * created through the Form API (WordPress does not revision post meta itself).
 */
final class History {

	const SNAPSHOT_KEY = '_jfb_form_api_meta';

	/**
	 * Runs a callback with revision change detection disabled, so a revision is
	 * created even when only meta changed.
	 */
	public static function forcing_revisions( callable $callback ) {
		add_filter( 'wp_save_post_revision_check_for_changes', '__return_false' );
		try {
			return $callback();
		} finally {
			remove_filter( 'wp_save_post_revision_check_for_changes', '__return_false' );
		}
	}

	/**
	 * Creates a revision of the current form state with its meta snapshot.
	 *
	 * @return int Revision ID, or 0 when revisions are disabled.
	 */
	public static function capture( int $form_id ): int {
		$revision_id = (int) self::forcing_revisions(
			function () use ( $form_id ) {
				return wp_save_post_revision( $form_id );
			}
		);

		if ( $revision_id > 0 ) {
			update_metadata( 'post', $revision_id, self::SNAPSHOT_KEY, wp_slash( wp_json_encode( Model::read_meta( $form_id ) ) ) );
		}

		return $revision_id;
	}

	/**
	 * @return array[] Newest first, at most $limit.
	 */
	public static function versions( int $form_id, int $limit = 20 ): array {
		$versions = array();

		foreach ( wp_get_post_revisions( $form_id, array( 'posts_per_page' => $limit ) ) as $revision ) {
			$versions[] = array(
				'revision_id'   => (int) $revision->ID,
				'date_gmt'      => $revision->post_date_gmt,
				'author_id'     => (int) $revision->post_author,
				'title'         => $revision->post_title,
				'includes_meta' => '' !== (string) get_metadata( 'post', $revision->ID, self::SNAPSHOT_KEY, true ),
			);
		}

		return $versions;
	}

	/**
	 * @return array|null [ title, content, meta|null ] of a revision belonging to the form.
	 */
	public static function state_of( int $form_id, int $revision_id ) {
		$revision = wp_get_post_revision( $revision_id );

		if ( ! $revision || (int) $revision->post_parent !== $form_id ) {
			return null;
		}

		$raw  = (string) get_metadata( 'post', $revision_id, self::SNAPSHOT_KEY, true );
		$meta = '' === $raw ? null : json_decode( $raw, true );

		return array(
			'title'   => (string) $revision->post_title,
			'content' => (string) $revision->post_content,
			'meta'    => is_array( $meta ) ? $meta : null,
		);
	}
}
