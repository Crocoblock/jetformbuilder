<?php

namespace JFB_Modules\Form_Api\Review;

use JFB_Modules\Form_Api\Access;
use JFB_Modules\Form_Api\Changes\Action_Conditions;
use JFB_Modules\Form_Api\Changes\Preset;
use JFB_Modules\Form_Api\Site\Site_Schema;
use JFB_Modules\Form_Api\Spec\Model;
use JFB_Modules\Form_Api\Spec\Tree;
use JFB_Modules\Post_Type\Module as Post_Type_Module;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * "Check before publishing": what a person has to look at before a form made or changed through
 * the Form API goes live.
 *
 * Every committed apply records who changed the form, when and what (`_jfb_form_api_review`),
 * and returns a checklist built from the whole saved form (every action with its settings, the
 * preset, risky fields) as `checklist`; the agent shows it to the user in the chat and asks them
 * to check the form before publishing. Publishing marks the review as done.
 *
 * The editor UI (pre-publish panel with a Publish lock, sidebar section, label in the forms list)
 * is kept but switched off for now: see editor_ui().
 */
final class Review {

	const META     = '_jfb_form_api_review';
	const HISTORY  = 10;
	const HANDLE   = 'jet-fb-form-api-review';
	const MAX_TEXT = 300;

	public static function init_hooks() {
		add_action( 'transition_post_status', array( self::class, 'on_status' ), 10, 3 );
		if ( self::editor_ui() ) {
			add_action( 'enqueue_block_editor_assets', array( self::class, 'enqueue' ) );
			add_filter( 'display_post_states', array( self::class, 'post_state' ), 10, 2 );
		}
	}

	/**
	 * Whether the editor shows the check (pre-publish panel with the Publish lock, sidebar
	 * section, notice, label in the forms list). Off for now: the check happens in the chat.
	 */
	public static function editor_ui(): bool {
		/**
		 * Filters whether the "check before publishing" UI is shown in the form editor.
		 *
		 * @param bool $show Default false.
		 */
		return (bool) apply_filters( 'jet-form-builder/form-api/review/editor-ui', false );
	}

	public static function remove_hooks() {
		remove_action( 'enqueue_block_editor_assets', array( self::class, 'enqueue' ) );
		remove_action( 'transition_post_status', array( self::class, 'on_status' ) );
		remove_filter( 'display_post_states', array( self::class, 'post_state' ) );
	}

	/**
	 * Records an API change. Called after a committed apply.
	 */
	public static function record( int $form_id, array $plan, array $extra = array() ) {
		$state   = self::state( $form_id );
		$summary = (array) ( $plan['payload']['summary'] ?? array() );
		$user    = wp_get_current_user();

		$state['changed_gmt'] = gmdate( 'Y-m-d H:i:s' );
		$state['user_id']     = (int) $user->ID;
		$state['user']        = (string) $user->display_name;
		$state['reviewed']    = null;
		$state['history'][]   = array_filter(
			array(
				'at'      => $state['changed_gmt'],
				'user'    => (string) $user->display_name,
				'kind'    => (string) ( $plan['kind'] ?? '' ),
				'target'  => (string) ( $extra['target'] ?? '' ),
				'changes' => array_slice( array_map( array( self::class, 'change_text' ), (array) ( $summary['changes'] ?? array() ) ), 0, 30 ),
				'risks'   => array_values( (array) ( $summary['risks'] ?? array() ) ),
			)
		);
		$state['history']     = array_slice( $state['history'], -self::HISTORY );

		update_post_meta( $form_id, self::META, wp_slash( wp_json_encode( $state ) ) );
	}

	/**
	 * @return array { changed_gmt?, user_id?, user?, reviewed: {user_id, user, at}|null, history[] }
	 */
	public static function state( int $form_id ): array {
		$raw   = (string) get_post_meta( $form_id, self::META, true );
		$state = '' === $raw ? array() : json_decode( $raw, true );
		$state = is_array( $state ) ? $state : array();

		return array_merge(
			array(
				'reviewed' => null,
				'history'  => array(),
			),
			$state
		);
	}

	public static function touched( int $form_id ): bool {
		return '' !== (string) get_post_meta( $form_id, self::META, true );
	}

	public static function needs_review( int $form_id ): bool {
		return self::touched( $form_id ) && empty( self::state( $form_id )['reviewed'] );
	}

	/**
	 * Publishing (from the editor, Quick Edit or anywhere else) completes the review.
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 */
	public static function on_status( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status || 'publish' === $old_status || ! $post instanceof \WP_Post
			|| Post_Type_Module::SLUG !== $post->post_type || ! self::needs_review( (int) $post->ID ) ) {
			return;
		}
		$state             = self::state( (int) $post->ID );
		$state['reviewed'] = array(
			'user_id' => get_current_user_id(),
			'user'    => (string) wp_get_current_user()->display_name,
			'at'      => gmdate( 'Y-m-d H:i:s' ),
		);
		update_post_meta( (int) $post->ID, self::META, wp_slash( wp_json_encode( $state ) ) );
	}

	/**
	 * Label in the forms list.
	 *
	 * @param string[] $states Post states.
	 * @param \WP_Post $post   Post.
	 */
	public static function post_state( $states, $post ) {
		if ( $post instanceof \WP_Post && Post_Type_Module::SLUG === $post->post_type && 'publish' !== $post->post_status && self::needs_review( (int) $post->ID ) ) {
			$states['jfb_form_api_review'] = __( 'Made with the AI assistant: check before publishing', 'jet-form-builder' );
		}

		return $states;
	}

	public static function enqueue() {
		$post = get_post();
		if ( ! $post instanceof \WP_Post || Post_Type_Module::SLUG !== $post->post_type || ! self::touched( (int) $post->ID ) || ! Access::can_edit( (int) $post->ID ) ) {
			return;
		}

		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/review-panel.js', dirname( __DIR__ ) . '/module.php' ),
			array( 'wp-plugins', 'wp-editor', 'wp-element', 'wp-components', 'wp-data', 'wp-i18n' ),
			(string) filemtime( dirname( __DIR__ ) . '/assets/review-panel.js' ),
			true
		);
		wp_add_inline_script(
			self::HANDLE,
			'window.jfbFormApiReview = ' . wp_json_encode( self::for_form( (int) $post->ID ) ) . ';',
			'before'
		);
	}

	/**
	 * Checklist for the saved form.
	 *
	 * @return array { form_id, needs_review, changed_gmt, user, reviewed, history[], items[] }
	 *               item: { level: danger|check|info, area: action|preset|field|change, title, lines[] }
	 */
	public static function for_form( int $form_id ): array {
		$state = self::state( $form_id );
		$post  = get_post( $form_id );
		$items = array();

		if ( $post instanceof \WP_Post ) {
			$model = Model::load( $post );
			$items = array_merge( self::action_items( $model ), self::preset_items( $model ), self::field_items( $model ) );
		}

		return array(
			'form_id'      => $form_id,
			'needs_review' => empty( $state['reviewed'] ),
			'changed_gmt'  => $state['changed_gmt'] ?? null,
			'user'         => $state['user'] ?? null,
			'reviewed'     => $state['reviewed'],
			'history'      => array_reverse( (array) $state['history'] ),
			'items'        => $items,
		);
	}

	/**
	 * Checklist for the chat after a save: items only, most important first.
	 *
	 * @return array[] { level, title, lines[] }
	 */
	public static function checklist( int $form_id ): array {
		$order = array(
			'danger' => 0,
			'check'  => 1,
			'info'   => 2,
		);
		$items = array();
		foreach ( self::for_form( $form_id )['items'] as $item ) {
			$items[] = array(
				'level' => $item['level'],
				'title' => $item['title'],
				'lines' => array_slice( (array) $item['lines'], 0, 12 ),
			);
		}
		usort(
			$items,
			function ( $a, $b ) use ( $order ) {
				return ( $order[ $a['level'] ] ?? 3 ) <=> ( $order[ $b['level'] ] ?? 3 );
			}
		);

		return $items;
	}

	private static function action_items( Model $model ): array {
		$items    = array();
		$registry = jet_form_builder()->form_api()->registry();
		$handlers = isset( jet_form_builder()->actions ) && method_exists( jet_form_builder()->actions, 'get_actions' ) ? jet_form_builder()->actions->get_actions() : array();

		foreach ( $model->actions as $action ) {
			$type     = (string) ( $action['type'] ?? '' );
			$id       = (int) ( $action['id'] ?? 0 );
			$settings = (array) ( $action['settings'][ $type ] ?? array() );
			$profile  = $registry->action( $type );
			$label    = isset( $handlers[ $type ] ) && method_exists( $handlers[ $type ], 'get_name' ) ? (string) $handlers[ $type ]->get_name() : $type;
			$enabled  = ! array_key_exists( 'is_execute', $action ) || false !== $action['is_execute'];
			$lines    = array();
			$level    = 'check';

			if ( $profile && ! $profile->is_raw() ) {
				foreach ( $profile->review( $settings ) as $line ) {
					$lines[] = $line;
					$level   = 'danger';
				}
				$shown = array_keys( $profile->settings_for( $settings ) );
			} else {
				$lines[] = __( 'This action has no strict profile in the Form API: its settings were written as given. Compare every value with what you expect.', 'jet-form-builder' );
				$level   = 'danger';
				$shown   = array_keys( $settings );
			}
			foreach ( $shown as $key ) {
				if ( array_key_exists( $key, $settings ) && '' !== $settings[ $key ] && array() !== $settings[ $key ] && null !== $settings[ $key ] ) {
					$lines[] = $key . ': ' . self::value_text( (string) $key, $settings[ $key ] );
				}
			}

			$conditions = Action_Conditions::to_authoring( (array) ( $action['conditions'] ?? array() ) );
			if ( $conditions ) {
				$rows = array();
				foreach ( $conditions as $row ) {
					$rows[] = trim( ( ! empty( $row['negate'] ) ? 'NOT ' : '' ) . ( $row['field'] ?? '' ) . ' ' . ( $row['operator'] ?? '' ) . ' "' . ( $row['value'] ?? '' ) . '"' );
				}
				/* translators: %s: list of conditions. */
				$lines[] = sprintf( __( 'Runs only when: %s', 'jet-form-builder' ), implode( 'or' === ( $action['condition_operator'] ?? 'and' ) ? ' OR ' : ' AND ', $rows ) );
			}

			$items[] = array(
				'level' => $enabled ? $level : 'info',
				'area'  => 'action',
				'title' => sprintf( '%s #%d%s', $label, $id, $enabled ? '' : ' (' . __( 'disabled', 'jet-form-builder' ) . ')' ),
				'lines' => $lines,
			);
		}

		return $items;
	}

	private static function preset_items( Model $model ): array {
		if ( empty( $model->preset['enabled'] ) ) {
			return array();
		}
		$explain = Preset::explain( $model->preset );
		$lines   = array_merge(
			array( (string) ( $explain['summary'] ?? '' ) ),
			(array) ( $explain['fields'] ?? array() ),
			isset( $explain['who_sees'] ) ? array( __( 'Who sees the values:', 'jet-form-builder' ) . ' ' . $explain['who_sees'] ) : array(),
			(array) ( $explain['dangers'] ?? array() ),
			(array) ( $explain['check_by_hand'] ?? array() )
		);

		return array(
			array(
				'level' => 'off' === ( $explain['access_check'] ?? 'on' ) || 'query_var' === ( Preset::to_authoring( $model->preset )['from'] ?? null ) ? 'danger' : 'check',
				'area'  => 'preset',
				'title' => __( 'Preset: fields filled when the form opens', 'jet-form-builder' ),
				'lines' => array_values( array_filter( $lines, 'strlen' ) ),
			),
		);
	}

	private static function field_items( Model $model ): array {
		$items = array();
		Tree::walk(
			$model->blocks,
			function ( $node ) use ( &$items ) {
				$attrs = (array) ( $node['attrs'] ?? array() );
				$name  = (string) ( $attrs['name'] ?? '' );
				switch ( $node['blockName'] ?? '' ) {
					case 'jet-forms/media-field':
						$who = $attrs['allowed_user_cap'] ?? 'all';
						if ( 'any_user' === $who ) {
							$items[] = array(
								'level' => 'danger',
								'area'  => 'field',
								/* translators: %s: field name. */
								'title' => sprintf( __( 'File upload "%s": anyone can upload, including guests', 'jet-form-builder' ), $name ),
								'lines' => array( __( 'Check the allowed file types and size, and whether files are added to the Media Library.', 'jet-form-builder' ) ),
							);
						} elseif ( 'upload_files' === $who ) {
							$items[] = array(
								'level' => 'check',
								'area'  => 'field',
								/* translators: %s: field name. */
								'title' => sprintf( __( 'File upload "%s": only users who can upload files (authors and above)', 'jet-form-builder' ), $name ),
								'lines' => array( __( 'Subscribers and customers cannot upload here. Choose "logged-in users" if they should.', 'jet-form-builder' ) ),
							);
						}
						break;
					case 'jet-forms/text-field':
						if ( 'password' === ( $attrs['field_type'] ?? '' ) ) {
							$items[] = array(
								'level' => 'check',
								'area'  => 'field',
								/* translators: %s: field name. */
								'title' => sprintf( __( 'Password field "%s"', 'jet-form-builder' ), $name ),
								'lines' => array( __( 'Check which action uses it (Register User, Update User) and that it is not sent by email or saved in records you share.', 'jet-form-builder' ) ),
							);
						}
						break;
					case 'jet-forms/hidden-field':
						$value = (string) ( $attrs['default'] ?? $attrs['field_value'] ?? '' );
						if ( '' !== $value ) {
							$items[] = array(
								'level' => 'check',
								'area'  => 'field',
								/* translators: 1: field name, 2: value. */
								'title' => sprintf( __( 'Hidden field "%1$s" = "%2$s"', 'jet-form-builder' ), $name, self::short( $value ) ),
								'lines' => array( __( 'Visitors can change hidden values in the browser; do not rely on them for prices or permissions.', 'jet-form-builder' ) ),
							);
						}
						break;
				}
			}
		);

		return $items;
	}

	/**
	 * @param mixed $value Setting value.
	 */
	private static function value_text( string $key, $value ): string {
		if ( Site_Schema::is_sensitive_key( $key ) || preg_match( '/(api|secret|token|key|password|pass)$/i', $key ) ) {
			return '' === $value || null === $value ? '' : __( '(set, hidden here)', 'jet-form-builder' );
		}
		if ( is_bool( $value ) ) {
			return $value ? __( 'yes', 'jet-form-builder' ) : __( 'no', 'jet-form-builder' );
		}
		if ( is_scalar( $value ) ) {
			return self::short( (string) $value );
		}
		$parts = array();
		foreach ( (array) $value as $item_key => $item ) {
			$text    = is_scalar( $item ) ? (string) $item : wp_json_encode( $item );
			$parts[] = is_int( $item_key ) ? $text : "{$item_key} → {$text}";
		}

		return self::short( implode( '; ', $parts ) );
	}

	private static function short( string $text ): string {
		$text = trim( preg_replace( '/\s+/', ' ', $text ) );

		return mb_strlen( $text ) > self::MAX_TEXT ? mb_substr( $text, 0, self::MAX_TEXT ) . '…' : $text;
	}

	/**
	 * @param mixed $change Plan change entry (a string or { summary }).
	 */
	private static function change_text( $change ): string {
		if ( is_array( $change ) ) {
			$change = $change['summary'] ?? $change['description'] ?? wp_json_encode( $change );
		}

		return self::short( (string) $change );
	}
}
