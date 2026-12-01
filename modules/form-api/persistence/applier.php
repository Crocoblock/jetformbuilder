<?php

namespace JFB_Modules\Form_Api\Persistence;

use JFB_Modules\Form_Api\Access;
use JFB_Modules\Form_Api\Errors;
use JFB_Modules\Form_Api\Profiles\Registry;
use JFB_Modules\Form_Api\Review\Review;
use JFB_Modules\Form_Api\Spec\Model;
use JFB_Modules\Form_Api\Spec\Version;
use JFB_Modules\Post_Type\Module as Post_Type_Module;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Applies a stored plan through WordPress APIs (revisions, hooks and caches keep working).
 *
 * Content and meta are not written atomically; instead the form is locked, the version is
 * rechecked, the pre-apply state is kept in the operation record, and a readback mismatch
 * or an interrupted operation restores that state. No state can block a form permanently:
 * stale pending operations are reconciled by the next authorized apply on the same form.
 *
 * A plan for a published form needs an explicit target: "live" writes the form, "draft_copy"
 * creates a draft copy with the change next to it and leaves the form untouched. A reviewed
 * copy is moved back with a "promote" plan (see Planner).
 */
final class Applier {

	const STALE_AFTER   = 120;
	const OP_MARKER_KEY = '_jfb_form_api_operation';

	const TARGETS        = array( 'live', 'draft_copy' );
	const DRAFT_OF_KEY   = '_jfb_form_api_draft_of';
	const DRAFT_BASE_KEY = '_jfb_form_api_draft_base';
	const DRAFT_SUFFIX   = ' (draft copy)';

	/**
	 * @var Registry
	 */
	private $registry;

	/**
	 * @var Store
	 */
	private $store;

	public function __construct( Registry $registry, Store $store ) {
		$this->registry = $registry;
		$this->store    = $store;
	}

	/**
	 * @param string|null $target live|draft_copy; required when the plan changes a published form.
	 *
	 * @return array|\WP_Error
	 */
	/**
	 * @var array|null Plan being applied, for the review record.
	 */
	private $plan;

	public function apply( string $plan_id, string $key, $target = null ) {
		if ( ! preg_match( '/^[A-Za-z0-9_.:-]{8,128}$/', $key ) ) {
			return Errors::make( 'invalid_input', __( 'idempotency_key must be 8-128 characters: letters, digits, "_", ".", ":" or "-".', 'jet-form-builder' ) );
		}
		if ( null !== $target && ! in_array( $target, self::TARGETS, true ) ) {
			return Errors::make( 'invalid_input', __( 'target must be "live" or "draft_copy".', 'jet-form-builder' ) );
		}

		$owner    = get_current_user_id();
		$key_hash = self::key_hash( $key );
		$existing = $this->store->find_operation( $owner, $key_hash );

		if ( $existing ) {
			return $this->existing_result( $existing, $plan_id );
		}

		$plan = $this->store->get_plan( $plan_id );
		if ( ! $plan || (int) $plan['owner_id'] !== $owner ) {
			return Errors::make( 'plan_not_found', __( 'Plan not found. Plans belong to the user who created them.', 'jet-form-builder' ) );
		}
		if ( (int) $plan['expires_at'] < time() ) {
			return Errors::make( 'plan_expired', __( 'Plan expired. Create a new plan.', 'jet-form-builder' ) );
		}
		if ( ( $plan['payload']['fingerprint'] ?? '' ) !== $this->registry->fingerprint() ) {
			return Errors::make( 'plan_expired', __( 'Authoring profiles changed since planning. Create a new plan.', 'jet-form-builder' ) );
		}

		$form_id = (int) $plan['form_id'];
		if ( $form_id ? ! Access::can_edit( $form_id ) : ! Access::can_create() ) {
			return $form_id ? Access::form_error() : Errors::make( 'permission_denied', __( 'You cannot create forms.', 'jet-form-builder' ) );
		}

		$copy = 'draft_copy' === $target;
		if ( $copy && ( ! $form_id || ! in_array( $plan['kind'], array( 'edit', 'restore' ), true ) ) ) {
			return Errors::make( 'invalid_input', __( 'A draft copy can be made only for edits and restores of an existing form.', 'jet-form-builder' ) );
		}
		if ( ! empty( $plan['payload']['live'] ) && null === $target ) {
			return Errors::make(
				'live_form_choice_required',
				__( 'This form is published, so the change would be visible on the site right away. Ask the user whether to update the live form (target "live") or to save the change as a draft copy next to it (target "draft_copy"), then apply again with that target.', 'jet-form-builder' ),
				array(
					'targets' => 'promote' === $plan['kind'] ? array( 'live' ) : self::TARGETS,
					'kind'    => $plan['kind'],
					'form_id' => $form_id,
					'title'   => get_the_title( $form_id ),
				)
			);
		}

		if ( $form_id ) {
			$this->reconcile_stale( $form_id );
		}
		$this->plan = $plan;

		$operation_id = $this->store->insert_operation( $owner, $key_hash, $plan_id, $form_id, $copy ? array( 'target' => 'draft_copy' ) : array() );
		if ( null === $operation_id ) {
			$existing = $this->store->find_operation( $owner, $key_hash );

			return $existing ? $this->existing_result( $existing, $plan_id ) : Errors::make( 'operation_in_progress', __( 'Retry the request.', 'jet-form-builder' ) );
		}

		if ( $copy ) {
			return $this->apply_draft_copy( $operation_id, $plan );
		}

		return $form_id
			? $this->apply_edit( $operation_id, $plan )
			: $this->apply_create( $operation_id, $plan );
	}

	/**
	 * Title of the original form for a draft copy title.
	 */
	public static function original_title( string $copy_title ): string {
		$length = strlen( self::DRAFT_SUFFIX );

		return substr( $copy_title, -$length ) === self::DRAFT_SUFFIX ? substr( $copy_title, 0, -$length ) : $copy_title;
	}

	public static function key_hash( string $key ): string {
		return hash( 'sha256', $key );
	}

	/**
	 * Status of the current user's operation by idempotency key.
	 */
	public function status( string $key ) {
		$operation = $this->store->find_operation( get_current_user_id(), self::key_hash( $key ) );

		if ( ! $operation ) {
			return Errors::make( 'operation_not_found', __( 'No operation with this key for the current user.', 'jet-form-builder' ) );
		}
		if ( 'pending' === $operation['status'] && $operation['updated_at'] < time() - self::STALE_AFTER ) {
			$operation = $this->reconcile( $operation );
		}

		return $this->public_operation( $operation );
	}

	private function existing_result( array $operation, string $plan_id ) {
		if ( $operation['plan_id'] !== $plan_id ) {
			return Errors::make( 'idempotency_conflict', __( 'This idempotency key was already used for a different plan.', 'jet-form-builder' ) );
		}
		if ( 'pending' === $operation['status'] ) {
			if ( $operation['updated_at'] >= time() - self::STALE_AFTER ) {
				return Errors::make( 'operation_in_progress', __( 'The operation is still running. Check get-operation-status later.', 'jet-form-builder' ) );
			}
			$operation = $this->reconcile( $operation );
		}

		return $this->public_operation( $operation );
	}

	private function apply_edit( int $operation_id, array $plan ) {
		$form_id = (int) $plan['form_id'];
		$writes  = $plan['payload']['writes'];
		$lock    = new Lock();

		if ( ! $lock->acquire( $form_id ) ) {
			$this->store->delete_operation( $operation_id );

			return Errors::make( 'lock_unavailable', __( 'Another change to this form is in progress. Retry shortly with the same key.', 'jet-form-builder' ) );
		}

		try {
			wp_cache_delete( $form_id, 'posts' );
			wp_cache_delete( $form_id, 'post_meta' );
			$post = get_post( $form_id );

			$editor = self::editor_lock( $form_id );
			if ( $editor ) {
				$this->store->delete_operation( $operation_id );

				return Errors::make(
					'editor_session_active',
					sprintf(
						/* translators: 1: user display name, 2: seconds since the editor was last active, 3: seconds until the current lock expires. */
						__( 'The form is open in the block editor (%1$s, active %2$d s ago); saving now could be overwritten by that editor. Nothing was saved. Ask the user to save or discard their editor changes and close every editor tab of this form, including background tabs. An open tab keeps renewing the lock; once all tabs are closed it expires in at most %3$d s. Then call apply-changes again with the same plan_id and idempotency_key; plan again only if it reports version_conflict. A draft copy (target "draft_copy") is not blocked by the editor.', 'jet-form-builder' ),
						$editor['user'],
						$editor['age'],
						$editor['expires_in']
					),
					$editor
				);
			}
			if ( Version::of_post( $post ) !== $plan['base_version'] ) {
				$this->store->delete_operation( $operation_id );

				return Errors::make( 'version_conflict', __( 'The form changed after planning. Read it again and create a new plan.', 'jet-form-builder' ) );
			}

			$promote = $plan['payload']['promote'] ?? null;
			if ( $promote ) {
				$draft = get_post( (int) $promote['draft_id'] );
				if ( ! $draft || 'trash' === $draft->post_status || Version::of_post( $draft ) !== $promote['draft_version'] ) {
					$this->store->delete_operation( $operation_id );

					return Errors::make( 'version_conflict', __( 'The draft copy changed after planning. Plan the move again.', 'jet-form-builder' ) );
				}
			}

			$before = array(
				'post_title'   => (string) $post->post_title,
				'post_content' => (string) $post->post_content,
				'meta'         => Model::read_meta( $form_id ),
			);
			$this->store->update_operation(
				$operation_id,
				array(
					'payload' => array(
						'before'      => $before,
						'writes_hash' => Version::of_writes( $writes ),
					),
				)
			);

			$pre_revision = History::capture( $form_id );
			$written      = $this->write( $form_id, $writes );

			if ( is_wp_error( $written ) || ! $this->writes_match( $form_id, $writes ) ) {
				$this->write( $form_id, self::restore_writes( $before, $writes ) );

				return $this->fail( $operation_id, 'readback_mismatch', __( 'The saved form did not match the plan; the previous state was restored.', 'jet-form-builder' ) );
			}

			$extra = array();
			if ( $promote ) {
				wp_trash_post( (int) $promote['draft_id'] );
				$extra['draft_copy_trashed'] = (int) $promote['draft_id'];
			}

			return $this->commit( $operation_id, $form_id, $pre_revision, $extra );
		} finally {
			$lock->release();
		}
	}

	private function apply_create( int $operation_id, array $plan ) {
		$writes  = $plan['payload']['writes'];
		$form_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => Post_Type_Module::SLUG,
					'post_status'  => 'draft',
					'post_title'   => $writes['post_title'],
					'post_content' => $writes['post_content'] ?? '',
					'meta_input'   => array( self::OP_MARKER_KEY => (string) $operation_id ),
				)
			),
			true
		);

		if ( is_wp_error( $form_id ) || ! $form_id ) {
			return $this->fail( $operation_id, 'write_failed', __( 'The form could not be created.', 'jet-form-builder' ) );
		}

		$this->store->update_operation( $operation_id, array( 'form_id' => (int) $form_id ) );
		foreach ( $writes['meta'] as $key => $value ) {
			update_post_meta( $form_id, $key, wp_slash( $value ) );
		}
		delete_post_meta( $form_id, self::OP_MARKER_KEY );

		if ( ! $this->writes_match( (int) $form_id, $writes ) ) {
			wp_delete_post( $form_id, true );

			return $this->fail( $operation_id, 'readback_mismatch', __( 'The created form did not match the plan and was removed.', 'jet-form-builder' ) );
		}

		History::capture( (int) $form_id );

		return $this->commit( $operation_id, (int) $form_id, 0 );
	}

	/**
	 * Creates a draft copy of the form with the planned writes; the form itself is not changed.
	 */
	private function apply_draft_copy( int $operation_id, array $plan ) {
		$form_id = (int) $plan['form_id'];
		$writes  = $plan['payload']['writes'];

		wp_cache_delete( $form_id, 'posts' );
		wp_cache_delete( $form_id, 'post_meta' );
		$post = get_post( $form_id );
		if ( Version::of_post( $post ) !== $plan['base_version'] ) {
			$this->store->delete_operation( $operation_id );

			return Errors::make( 'version_conflict', __( 'The form changed after planning. Read it again and create a new plan.', 'jet-form-builder' ) );
		}

		$meta = Model::read_meta( $form_id );
		foreach ( $writes['meta'] as $key => $value ) {
			if ( null === $value ) {
				unset( $meta[ $key ] );
			} else {
				$meta[ $key ] = $value;
			}
		}
		$copy = array(
			'post_title'   => $writes['post_title'] . self::DRAFT_SUFFIX,
			'post_content' => $writes['post_content'] ?? (string) $post->post_content,
			'meta'         => $meta,
		);

		$copy_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => Post_Type_Module::SLUG,
					'post_status'  => 'draft',
					'post_title'   => $copy['post_title'],
					'post_content' => $copy['post_content'],
					'meta_input'   => array( self::OP_MARKER_KEY => (string) $operation_id ),
				)
			),
			true
		);
		if ( is_wp_error( $copy_id ) || ! $copy_id ) {
			return $this->fail( $operation_id, 'write_failed', __( 'The draft copy could not be created.', 'jet-form-builder' ) );
		}

		$this->store->update_operation( $operation_id, array( 'form_id' => (int) $copy_id ) );
		foreach ( $meta as $key => $value ) {
			update_post_meta( $copy_id, $key, wp_slash( $value ) );
		}
		update_post_meta( $copy_id, self::DRAFT_OF_KEY, $form_id );
		update_post_meta( $copy_id, self::DRAFT_BASE_KEY, $plan['base_version'] );
		delete_post_meta( $copy_id, self::OP_MARKER_KEY );

		if ( ! $this->writes_match( (int) $copy_id, $copy ) ) {
			wp_delete_post( $copy_id, true );

			return $this->fail( $operation_id, 'readback_mismatch', __( 'The draft copy did not match the plan and was removed.', 'jet-form-builder' ) );
		}

		History::capture( (int) $copy_id );

		return $this->commit(
			$operation_id,
			(int) $copy_id,
			0,
			array( 'draft_copy_of' => $form_id )
		);
	}

	/**
	 * @return true|\WP_Error
	 */
	private function write( int $form_id, array $writes ) {
		$post = array(
			'ID'         => $form_id,
			'post_title' => $writes['post_title'],
		);
		if ( array_key_exists( 'post_content', $writes ) ) {
			$post['post_content'] = $writes['post_content'];
		}

		return History::forcing_revisions(
			function () use ( $form_id, $post, $writes ) {
				$updated = wp_update_post( wp_slash( $post ), true );
				if ( is_wp_error( $updated ) ) {
					return $updated;
				}
				foreach ( $writes['meta'] as $key => $value ) {
					if ( null === $value ) {
						delete_post_meta( $form_id, $key );
					} else {
						update_post_meta( $form_id, $key, wp_slash( $value ) );
					}
				}
				$revisions = wp_get_post_revisions( $form_id, array( 'posts_per_page' => 1 ) );
				$latest    = $revisions ? reset( $revisions ) : null;
				if ( $latest ) {
					update_metadata( 'post', $latest->ID, History::SNAPSHOT_KEY, wp_slash( wp_json_encode( Model::read_meta( $form_id ) ) ) );
				}

				return true;
			}
		);
	}

	private function writes_match( int $form_id, array $writes ): bool {
		clean_post_cache( $form_id );
		$post = get_post( $form_id );

		if ( ! $post || (string) $post->post_title !== $writes['post_title'] ) {
			return false;
		}
		if ( array_key_exists( 'post_content', $writes ) && (string) $post->post_content !== $writes['post_content'] ) {
			return false;
		}
		foreach ( $writes['meta'] as $key => $value ) {
			if ( null === $value ? metadata_exists( 'post', $form_id, $key ) : (string) get_post_meta( $form_id, $key, true ) !== $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Instruction for the agent after a save: ask the person to check the form before it goes live.
	 */
	public static function check_note( int $form_id, bool $draft_copy = false ): string {
		$list = 'Show the user the checklist in plain words (every action with its settings and warnings, the preset, risky fields; items with level "danger" first) and the risks of the plan.';
		if ( 'publish' === get_post_status( $form_id ) ) {
			return 'Saved to the PUBLISHED form: the change is live now. Tell the user to open the form on the site and check it right away, and how to undo it (restore the previous revision). ' . $list;
		}
		if ( $draft_copy ) {
			return 'Saved as a draft copy; the published form is unchanged. Tell the user: before moving the copy into the form, open it with editor_url, use Preview and check that everything is as it should be. ' . $list;
		}

		return 'Saved as a draft. Tell the user clearly: before publishing, open the form with editor_url, use Preview, submit a test entry if possible and check that everything is as it should be. Publishing is done by the user in WordPress. ' . $list;
	}

	private function commit( int $operation_id, int $form_id, int $pre_revision, array $extra = array() ) {
		clean_post_cache( $form_id );
		$result = array_merge(
			array(
				'form_id'              => $form_id,
				'version'              => Version::of_post( get_post( $form_id ) ),
				'previous_revision_id' => $pre_revision ?: null,
				'editor_url'           => get_edit_post_link( $form_id, 'raw' ),
			),
			$extra
		);

		if ( $this->plan ) {
			Review::record( $form_id, $this->plan, isset( $extra['draft_copy_of'] ) ? array( 'target' => 'draft_copy' ) : array() );
		}
		// What the person checks before publishing; the agent shows it in the chat.
		$result['checklist'] = Review::checklist( $form_id );
		$result['next_step'] = self::check_note( $form_id, isset( $extra['draft_copy_of'] ) );

		$this->store->update_operation(
			$operation_id,
			array(
				'status'  => 'committed',
				'form_id' => $form_id,
				'payload' => array( 'result' => $result ),
			)
		);

		return array_merge( array( 'status' => 'committed' ), $result );
	}

	private function fail( int $operation_id, string $code, string $message ) {
		$this->store->update_operation(
			$operation_id,
			array(
				'status'  => 'failed',
				'payload' => array(
					'error' => array(
						'code'    => $code,
						'message' => $message,
					),
				),
			)
		);

		return Errors::make( $code, $message );
	}

	private function reconcile_stale( int $form_id ) {
		foreach ( $this->store->stale_pending( $form_id, self::STALE_AFTER ) as $operation ) {
			$this->reconcile( $operation );
		}
	}

	/**
	 * Resolves an interrupted operation: committed if the form already holds the planned
	 * writes, otherwise the recorded pre-apply state is restored and the operation fails.
	 */
	private function reconcile( array $operation ): array {
		$plan    = $this->store->get_plan( $operation['plan_id'] );
		$writes  = $plan['payload']['writes'] ?? null;
		$form_id = $operation['form_id'] ?: $this->find_created_form( $operation['id'] );
		$before  = $operation['payload']['before'] ?? null;

		if ( 'draft_copy' === ( $operation['payload']['target'] ?? null ) ) {
			// An unfinished copy is removed; the original form was never written.
			$copy_id = $this->find_created_form( $operation['id'] );
			if ( ! $copy_id && $plan && (int) $operation['form_id'] !== (int) $plan['form_id'] && (int) get_post_meta( $operation['form_id'], self::DRAFT_OF_KEY, true ) === (int) $plan['form_id'] ) {
				$copy_id = (int) $operation['form_id'];
			}
			if ( $copy_id ) {
				wp_delete_post( $copy_id, true );
			}
			$this->fail( $operation['id'], 'interrupted', __( 'The operation was interrupted; the unfinished draft copy was removed.', 'jet-form-builder' ) );

			return $this->store->find_operation( (int) $operation['owner_id'], $operation['key_hash'] );
		}

		if ( $form_id && $writes && $this->writes_match( $form_id, $writes ) ) {
			delete_post_meta( $form_id, self::OP_MARKER_KEY );
			$this->commit( $operation['id'], $form_id, 0 );
		} else {
			$created = $plan && 0 === (int) $plan['form_id'];
			if ( $form_id && $created ) {
				wp_delete_post( $form_id, true );
			} elseif ( $form_id && $before && $writes ) {
				$this->write( $form_id, self::restore_writes( $before, $writes ) );
			}
			$this->fail( $operation['id'], 'interrupted', __( 'The operation was interrupted; the form was returned to its previous state.', 'jet-form-builder' ) );
		}

		return $this->store->find_operation( (int) $operation['owner_id'], $operation['key_hash'] );
	}

	private function find_created_form( int $operation_id ): int {
		$ids = get_posts(
			array(
				'post_type'      => Post_Type_Module::SLUG,
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'meta_key'       => self::OP_MARKER_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => (string) $operation_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);

		return $ids ? (int) $ids[0] : 0;
	}

	private function public_operation( array $operation ) {
		if ( 'failed' === $operation['status'] ) {
			$error = $operation['payload']['error'] ?? array(
				'code'    => 'write_failed',
				'message' => 'Operation failed.',
			);

			return Errors::make( $error['code'], $error['message'], array( 'operation_status' => 'failed' ) );
		}

		return array_merge(
			array( 'status' => $operation['status'] ),
			(array) ( $operation['payload']['result'] ?? array() )
		);
	}

	/**
	 * Whether anyone (including the current user) has the form open in the block editor.
	 */
	/**
	 * Active block-editor lock of the form: who holds it and how long it stays valid.
	 *
	 * @return array|null { user, user_id, age, expires_in } or null when no editor is open.
	 */
	public static function editor_lock( int $form_id ) {
		if ( ! self::editor_open( $form_id ) ) {
			return null;
		}
		list( $time, $user_id ) = array_pad( explode( ':', (string) get_post_meta( $form_id, '_edit_lock', true ) ), 2, 0 );
		/** This filter is documented in wp-admin/includes/post.php */
		$window = (int) apply_filters( 'wp_check_post_lock_window', 150 );
		$user   = get_userdata( (int) $user_id );
		$age    = max( 0, time() - (int) $time );

		return array(
			'user'       => $user ? $user->display_name : __( 'unknown user', 'jet-form-builder' ),
			'user_id'    => (int) $user_id,
			'age'        => $age,
			'expires_in' => max( 0, $window - $age ),
		);
	}

	public static function editor_open( int $form_id ): bool {
		$lock = (string) get_post_meta( $form_id, '_edit_lock', true );
		if ( '' === $lock ) {
			return false;
		}
		list( $time ) = explode( ':', $lock );
		/** This filter is documented in wp-admin/includes/post.php */
		$window = apply_filters( 'wp_check_post_lock_window', 150 );

		return (int) $time > time() - $window;
	}

	/**
	 * Writes that bring the form back to its recorded state, deleting meta keys the plan added.
	 */
	private static function restore_writes( array $before, array $writes ): array {
		$meta = array();
		foreach ( array_keys( $writes['meta'] ) as $key ) {
			$meta[ $key ] = $before['meta'][ $key ] ?? null;
		}

		return array(
			'post_title'   => $before['post_title'],
			'post_content' => $before['post_content'],
			'meta'         => $meta,
		);
	}
}
