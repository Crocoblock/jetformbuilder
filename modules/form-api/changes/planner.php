<?php

namespace JFB_Modules\Form_Api\Changes;

use JFB_Modules\Form_Api\Access;
use JFB_Modules\Form_Api\Errors;
use JFB_Modules\Form_Api\Persistence\Applier;
use JFB_Modules\Form_Api\Persistence\History;
use JFB_Modules\Form_Api\Persistence\Store;
use JFB_Modules\Form_Api\Profiles\Registry;
use JFB_Modules\Form_Api\Serialization\Serializer;
use JFB_Modules\Form_Api\Spec\Model;
use JFB_Modules\Form_Api\Spec\Reader;
use JFB_Modules\Form_Api\Spec\Tree;
use JFB_Modules\Form_Api\Spec\Version;
use JFB_Modules\Form_Api\Validation\Validator;
use JFB_Modules\Post_Type\Module as Post_Type_Module;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Builds an immutable plan: resulting content/meta, diff, validation and serialization checks.
 * Nothing is written to the form here.
 */
final class Planner {

	const MAX_OPERATIONS = 200;
	const MAX_NODES      = 500;
	const MAX_DEPTH      = 6;
	const MAX_CONTENT    = 512000;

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
	 * @param array $input { form_id?, base_version?, operations?, blueprint?, restore_revision_id?, promote_draft_id? }
	 *
	 * @return array|\WP_Error
	 */
	public function plan( array $input ) {
		$form_id = isset( $input['form_id'] ) ? (int) $input['form_id'] : 0;
		$sources = array_filter(
			array(
				isset( $input['operations'] ),
				isset( $input['blueprint'] ),
				isset( $input['restore_revision_id'] ),
				isset( $input['promote_draft_id'] ),
			)
		);
		if ( 1 !== count( $sources ) ) {
			return Errors::make( 'invalid_input', __( 'Provide exactly one of operations, blueprint, restore_revision_id or promote_draft_id.', 'jet-form-builder' ) );
		}
		if ( ! $form_id && ( isset( $input['restore_revision_id'] ) || isset( $input['promote_draft_id'] ) ) ) {
			return Errors::make( 'invalid_input', __( 'restore_revision_id and promote_draft_id need form_id and base_version.', 'jet-form-builder' ) );
		}

		$model = $this->base_model( $form_id, $input );
		if ( is_wp_error( $model ) ) {
			return $model;
		}
		$base_version = $form_id ? Version::of_post( get_post( $form_id ) ) : '';

		if ( isset( $input['restore_revision_id'] ) ) {
			return $this->plan_restore( $model, (int) $input['restore_revision_id'], $base_version );
		}
		if ( isset( $input['promote_draft_id'] ) ) {
			return $this->plan_promote( $model, (int) $input['promote_draft_id'], $base_version );
		}

		$operations = $input['operations'] ?? array();
		$issues     = array();
		if ( isset( $input['blueprint'] ) ) {
			if ( $form_id ) {
				return Errors::make( 'invalid_input', __( 'A blueprint creates a new form; use operations to edit an existing one.', 'jet-form-builder' ) );
			}
			$compiled   = Blueprint::compile( (array) $input['blueprint'] );
			$operations = $compiled['operations'];
			$issues     = $compiled['issues'];
		}

		if ( ! is_array( $operations ) || ! $operations || count( $operations ) > self::MAX_OPERATIONS ) {
			/* translators: %d: maximum number of operations in one plan. */
			return Errors::make( 'limit_exceeded', sprintf( __( 'Provide 1-%d operations.', 'jet-form-builder' ), self::MAX_OPERATIONS ) );
		}

		$runner  = new Operations( $this->registry );
		$changes = array();
		foreach ( array_values( $operations ) as $index => $operation ) {
			$result = $runner->apply( $model, (array) $operation, "operations[{$index}]" );
			if ( is_array( $result ) ) {
				$issues = array_merge( $issues, $result );
			} else {
				$changes[] = $result;
			}
		}

		if ( ! $form_id && '' === trim( $model->title ) ) {
			$issues[] = Errors::issue( 'missing_title', 'A new form needs a title (set_title or blueprint.title).', 'title' );
		}

		return $this->finish( $model, $form_id ? 'edit' : 'create', $base_version, $changes, $issues, $runner->touched_actions, $runner->risks );
	}

	private function base_model( int $form_id, array $input ) {
		if ( ! $form_id ) {
			return Access::can_create()
				? Model::blank()
				: Errors::make( 'permission_denied', __( 'You cannot create forms.', 'jet-form-builder' ) );
		}

		if ( ! Access::can_edit( $form_id ) ) {
			return Access::form_error();
		}

		$post    = get_post( $form_id );
		$current = Version::of_post( $post );
		if ( ( $input['base_version'] ?? null ) !== $current ) {
			return Errors::make(
				'version_conflict',
				__( 'The form changed since it was read. Read it again and plan against the new version.', 'jet-form-builder' ),
				array( 'current_version' => $current )
			);
		}

		return Model::load( $post );
	}

	private function plan_restore( Model $current, int $revision_id, string $base_version ) {
		$state = History::state_of( (int) $current->form_id, $revision_id );
		if ( null === $state ) {
			return Errors::make( 'revision_not_found', __( 'Revision not found for this form.', 'jet-form-builder' ) );
		}

		$restored = Model::from_state(
			(int) $current->form_id,
			$state['title'],
			$current->status,
			$state['content'],
			null === $state['meta'] ? $current->meta : $state['meta']
		);

		$issues = array();
		if ( null === $state['meta'] ) {
			$issues[] = Errors::issue( 'meta_not_restored', 'This revision has no settings snapshot; only title and content are restored.', 'restore_revision_id', 'warning' );
		}

		$writes = array(
			'post_title'   => $state['title'],
			'post_content' => $state['content'],
			'meta'         => null === $state['meta'] ? array() : $this->meta_diff( $current->meta, $state['meta'] ),
		);

		$validation = ( new Validator( $this->registry ) )->validate( $restored );
		$validation = $this->merge_issues( $validation, $issues );

		return $this->store_plan(
			$restored,
			'restore',
			$base_version,
			array( sprintf( 'Restore revision %d', $revision_id ) ),
			$validation,
			array( 'replaces_content' ),
			$writes,
			array()
		);
	}

	private function finish( Model $model, string $kind, string $base_version, array $changes, array $issues, array $touched_actions, array $risks ) {
		if ( Tree::count( $model->blocks ) > self::MAX_NODES || Tree::depth( $model->blocks ) > self::MAX_DEPTH ) {
			$issues[] = Errors::issue( 'limit_exceeded', sprintf( 'Forms are limited to %d blocks and depth %d.', self::MAX_NODES, self::MAX_DEPTH ), 'blocks' );
		}

		$serializer = new Serializer( $this->registry );
		$content    = $serializer->content( $model->blocks );
		if ( strlen( $content ) > self::MAX_CONTENT ) {
			$issues[] = Errors::issue( 'limit_exceeded', 'Resulting content is too large.', 'blocks' );
		}

		$validation = ( new Validator( $this->registry ) )->validate( $model, $touched_actions );
		$validation = $this->merge_issues( $validation, $issues );

		$round_trip = $serializer->round_trip_differences( $model->blocks, $content );
		if ( $round_trip ) {
			$validation = $this->merge_issues(
				$validation,
				array( Errors::issue( 'serialization_mismatch', 'Serialized content does not parse back to the planned blocks.', implode( ', ', $round_trip ) ) )
			);
		}

		$content_changed = 'create' === $kind || $this->content_changed( $model );
		$writes          = array(
			'post_title' => $model->title,
			'meta'       => $model->meta_writes(),
		);
		if ( $content_changed ) {
			$writes['post_content'] = $content;
		}

		$checks = array(
			'round_trip'          => ! $round_trip,
			'opaque_preserved'    => ! $round_trip,
			'profile_fingerprint' => $this->registry->fingerprint(),
		);

		$risks = array_values( array_unique( array_merge( $risks, $validation['risks'] ?? array() ) ) );

		return $this->store_plan( $model, $kind, $base_version, $changes, $validation, $risks, $writes, $checks );
	}

	/**
	 * Draft copy of this form made by apply target "draft_copy": its content, actions, preset,
	 * settings and styles replace the form's own. The form keeps its ID, so embeds and records stay.
	 */
	private function plan_promote( Model $current, int $draft_id, string $base_version ) {
		$draft = get_post( $draft_id );
		if (
			! $draft
			|| Post_Type_Module::SLUG !== $draft->post_type
			|| 'trash' === $draft->post_status
			|| (int) get_post_meta( $draft_id, Applier::DRAFT_OF_KEY, true ) !== (int) $current->form_id
			|| ! Access::can_edit( $draft_id )
		) {
			return Errors::make( 'draft_not_found', __( 'No draft copy of this form with this ID.', 'jet-form-builder' ) );
		}
		if ( (string) get_post_meta( $draft_id, Applier::DRAFT_BASE_KEY, true ) !== $base_version ) {
			return Errors::make( 'draft_outdated', __( 'The form changed after this draft copy was made, so moving the copy would overwrite the newer changes. Make a new draft copy from the current form.', 'jet-form-builder' ) );
		}

		$draft_meta = Model::read_meta( $draft_id );
		$title      = Applier::original_title( (string) $draft->post_title );
		$target     = Model::from_state( (int) $current->form_id, $title, $current->status, (string) $draft->post_content, $draft_meta );

		$meta = $this->meta_diff( $current->meta, $draft_meta );
		foreach ( array_keys( array_diff_key( $current->meta, $draft_meta ) ) as $key ) {
			$meta[ $key ] = null;
		}
		$writes = array(
			'post_title'   => $title,
			'post_content' => (string) $draft->post_content,
			'meta'         => $meta,
		);

		return $this->store_plan(
			$target,
			'promote',
			$base_version,
			array( sprintf( 'Move draft copy %1$d into form %2$d; the copy goes to the trash', $draft_id, $current->form_id ) ),
			( new Validator( $this->registry ) )->validate( $target ),
			array( 'replaces_content' ),
			$writes,
			array(),
			array(
				'promote' => array(
					'draft_id'      => $draft_id,
					'draft_version' => Version::of_post( $draft ),
				),
			)
		);
	}

	private function store_plan( Model $model, string $kind, string $base_version, array $changes, array $validation, array $risks, array $writes, array $checks, array $payload = array() ) {
		// New forms are drafts; an existing form keeps its status, so changes to a published form are live.
		$live = $model->form_id && 'draft' !== $model->status;
		if ( $live ) {
			$risks[] = 'changes_live_form';
		}

		$appliable = $validation['valid'];
		$result    = array(
			'kind'         => $kind,
			'form_id'      => $model->form_id,
			'base_version' => $base_version,
			'appliable'    => $appliable,
			'changes'      => $changes,
			'risks'        => array_values( array_unique( $risks ) ),
			'validation'   => $validation,
			'checks'       => $checks,
		);
		if ( $live ) {
			// apply-changes refuses a live plan until the user chooses one of these targets.
			$result['apply_targets'] = 'promote' === $kind ? array( 'live' ) : array( 'live', 'draft_copy' );
		}
		if ( array_key_exists( '_jf_preset', $writes['meta'] ) ) {
			// The agent shows this to the user and asks them to check the form by hand.
			$result['preset_explanation'] = Preset::explain( $model->preset );
		}
		$suggestion = Preset::suggest( $model->actions );
		$current    = Preset::to_authoring( $model->preset );
		if ( $suggestion && ( null === $current || ( $current['map'] ?? array() ) != $suggestion['preset']['map'] ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- order of keys does not matter.
			// Offer, never apply: the agent asks the user before adding it with set_preset.
			$result['preset_suggestion'] = $suggestion;
		}

		$content = $writes['post_content'] ?? null;
		if ( null !== $content ) {
			$preview = Model::from_state( (int) $model->form_id, $model->title, $model->status, $content, array_merge( $model->meta, $writes['meta'] ) );
			if ( $model->actions_dirty ) {
				$preview->actions = $model->actions;
			}
		} else {
			$preview = $model;
		}
		$result['result'] = ( new Reader( $this->registry ) )->project( $preview, '' );
		unset( $result['result']['version'] );

		if ( ! $appliable ) {
			// Agents with a shell have tried to finish unsupported parts by writing the form directly.
			$result['next_step'] = 'Nothing was planned for saving. Fix the errors with values from get-catalog and plan again. If an error means something is not supported through the Form API (a block or an action of a custom or third-party plugin, or an attribute value outside the catalog), tell the user which parts must be added in the WordPress form editor. Never create or change the form outside the jet-form-builder tools: no WP-CLI, SQL, PHP scripts, REST API or direct database writes.';

			return $result;
		}

		// When the agent offers to save, it also says that the form must be checked before publishing.
		$result['next_step'] = 'Show the user the changes and explain every risk in plain words; save only when they ask. When you offer to save, say that the form is saved as a draft (a published form only by their choice) and that before publishing they must open it, use Preview and check that every action, email, preset and field is as expected.';

		$stored = $this->store->save_plan(
			get_current_user_id(),
			(int) $model->form_id,
			$kind,
			$base_version,
			array_merge(
				$payload,
				array(
					'writes'      => $writes,
					'fingerprint' => $this->registry->fingerprint(),
					'live'        => $live,
					'summary'     => array(
						'changes' => array_slice( $changes, 0, 50 ),
						'risks'   => array_values( array_unique( $risks ) ),
					),
				)
			)
		);

		return array_merge( $stored, $result );
	}

	private function content_changed( Model $model ): bool {
		foreach ( $model->blocks as $index => $node ) {
			if ( Tree::has_dirty( $node ) || ( $node['__id'] ?? '' ) !== "b{$index}" ) {
				return true;
			}
		}

		$original = Tree::from_parsed( parse_blocks( (string) get_post_field( 'post_content', $model->form_id ) ) );

		return count( $original ) !== count( $model->blocks );
	}

	private function meta_diff( array $current, array $target ): array {
		$writes = array();
		foreach ( $target as $key => $value ) {
			if ( 0 === strpos( $key, Model::META_PREFIX ) && ( $current[ $key ] ?? null ) !== $value ) {
				$writes[ $key ] = (string) $value;
			}
		}

		return $writes;
	}

	private function merge_issues( array $validation, array $issues ): array {
		foreach ( $issues as $issue ) {
			if ( 'warning' === $issue['severity'] ) {
				$validation['warnings'][] = $issue;
			} else {
				$validation['errors'][] = $issue;
			}
		}
		$validation['valid'] = ! $validation['errors'];

		return $validation;
	}
}
