<?php

namespace JFB_Compatibility\Jet_Engine;

use Jet_Form_Builder\Classes\Tools;

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Term_Repeater_Separate_Fields {

	/**
	 * Mirror a submitted term repeater using its JetEngine field schema.
	 *
	 * Works like User_Repeater_Separate_Fields::sync(), using the same JetEngine helpers
	 * with term meta in place of user meta (JetEngine 3.9.0 or newer).
	 *
	 * @param int    $term_id         Term whose meta was written.
	 * @param string $meta_key        Top-level term meta key.
	 * @param mixed  $value           Value stored under the top-level key.
	 * @param array  $restricted_keys Restricted term meta keys.
	 */
	public static function sync( int $term_id, string $meta_key, $value, array $restricted_keys = array() ): void {
		if ( ! function_exists( 'jet_engine' ) ) {
			return;
		}

		$engine = jet_engine();

		if (
			! is_object( $engine ) ||
			! isset( $engine->meta_boxes ) ||
			! is_object( $engine->meta_boxes ) ||
			! isset( $engine->meta_boxes->data ) ||
			! is_object( $engine->meta_boxes->data ) ||
			! method_exists( $engine->meta_boxes->data, 'get_raw' ) ||
			! method_exists( $engine->meta_boxes, 'get_fields_for_context' ) ||
			// JetEngine loads both helper classes together with Cherry_X_Term_Meta, so the
			// class check also covers them; the is_callable() checks are a fallback for a
			// build that declares the term class without them.
			! class_exists( '\\Cherry_X_Term_Meta' ) ||
			! is_callable( array( '\\Jet_Engine_Repeater_Separate_Fields', 'save' ) ) ||
			! is_callable( array( '\\Jet_Engine_Repeater_Separate_Fields', 'get_field_key' ) ) ||
			! is_callable( array( '\\Jet_Engine_Repeater_Utils', 'collect_scalar_leaf_values_from_schema' ) ) ||
			! is_callable( array( '\\Jet_Engine_Repeater_Utils', 'collect_scalar_leaf_values' ) )
		) {
			return;
		}

		// The schema is scoped by the taxonomy of this term, so a repeater of the same name on
		// an unrelated taxonomy never changes this term's rows.
		$term = get_term( $term_id );

		if ( ! $term || is_wp_error( $term ) || empty( $term->taxonomy ) ) {
			return;
		}

		$taxonomy = $term->taxonomy;

		$candidate_fields = array();

		// Source 1: standalone taxonomy meta boxes created in the Meta Boxes admin page,
		// scoped by `allowed_tax`.
		$meta_boxes = $engine->meta_boxes->data->get_raw();

		if ( is_array( $meta_boxes ) ) {
			foreach ( $meta_boxes as $meta_box ) {
				if (
					! is_array( $meta_box ) ||
					! isset( $meta_box['args']['object_type'] ) ||
					// JetEngine treats both spellings as the taxonomy object type.
					! in_array( $meta_box['args']['object_type'], array( 'tax', 'taxonomy' ), true ) ||
					! isset( $meta_box['meta_fields'] ) ||
					! is_array( $meta_box['meta_fields'] )
				) {
					continue;
				}

				// A box without `allowed_tax` is never dispatched to any taxonomy by JetEngine,
				// so it does not apply to every taxonomy here either.
				$allowed_tax = $meta_box['args']['allowed_tax'] ?? array();

				if ( ! is_array( $allowed_tax ) || ! in_array( $taxonomy, $allowed_tax, true ) ) {
					continue;
				}

				// get_raw() returns the stored data untouched, so this source needs the
				// `raw-fields` filter that JetEngine applies when it registers a box.
				$fields = apply_filters( 'jet-engine/meta-boxes/raw-fields', $meta_box['meta_fields'], $engine->meta_boxes );

				if ( is_array( $fields ) ) {
					$candidate_fields = array_merge( $candidate_fields, $fields );
				}
			}
		}

		// Source 2: fields defined on a custom or modified built-in taxonomy. JetEngine
		// stores them with store_fields() after applying `raw-fields`, so the filter is not
		// applied again here.
		$taxonomy_fields = $engine->meta_boxes->get_fields_for_context( 'taxonomy', $taxonomy );

		if ( is_array( $taxonomy_fields ) ) {
			$candidate_fields = array_merge( $candidate_fields, $taxonomy_fields );
		}

		// A standalone box for this taxonomy is reachable from both sources; process each
		// field name once.
		$seen_field_names = array();

		foreach ( $candidate_fields as $field ) {
			if (
				! is_array( $field ) ||
				// A Tab/Accordion/Endpoint converted from a Field can keep a stale
				// `type: repeater`; JetEngine never saves such an element.
				( isset( $field['object_type'] ) && 'field' !== $field['object_type'] ) ||
				! isset( $field['name'], $field['type'] ) ||
				$meta_key !== $field['name'] ||
				'repeater' !== $field['type'] ||
				// The raw schema uses `repeater_save_separate`; `save_separate` is only the
				// name JetEngine gives it in its runtime field list.
				! filter_var( $field['repeater_save_separate'] ?? false, FILTER_VALIDATE_BOOLEAN )
			) {
				continue;
			}

			if ( in_array( $field['name'], $seen_field_names, true ) ) {
				continue;
			}
			$seen_field_names[] = $field['name'];

			/** This filter is documented in compatibility/jet-engine/user-repeater-separate-fields.php */
			if ( ! apply_filters( 'jet-form-builder/jet-engine/sync-repeater-separate-fields', true, 'term', $term_id, $meta_key, $field ) ) {
				continue;
			}

			$field = self::normalize_field( $field );
			// An empty or non-array top-level value means "no rows": stale separate rows are
			// cleared, as JetEngine does.
			$rows = ( ! is_array( $value ) || empty( $value ) ) ? array() : $value;

			$allowed = static function ( $key ) use ( $restricted_keys ) {
				return is_string( $key ) && '' !== $key && ! Tools::meta_key_matches_any( $key, $restricted_keys );
			};

			$args = array(
				'host'          => 'term',
				'object_id'     => $term_id,
				'top_key'       => $meta_key,
				'legacy_filter' => 'cx_term_meta/repeater/separate_field_key',
			);

			if ( self::separate_values_match( $term_id, $meta_key, $rows, $field, $args, $allowed ) ) {
				continue;
			}

			// Based on Cherry_X_Term_Meta::_save_repeater_separate_fields(), kept here because
			// that method hard-codes its delete/add callbacks and so cannot apply the
			// restricted-key check to the derived keys. The one difference is that the new
			// values are compared as they are stored, without an extra unslash.
			\Jet_Engine_Repeater_Separate_Fields::save(
				$term_id,
				$meta_key,
				$rows,
				$field,
				static function ( $id, $key ) use ( $allowed ) {
					if ( $allowed( $key ) ) {
						delete_term_meta( $id, $key );
					}
				},
				static function ( $id, $key, $child_value ) use ( $allowed ) {
					if ( $allowed( $key ) ) {
						// add_term_meta() unslashes its value; $child_value is already
						// unslashed (read back from the database), so slash it again or a
						// literal backslash would be stripped.
						add_term_meta( $id, $key, wp_slash( $child_value ) );
					}
				},
				$args
			);
		}
	}

	private static function separate_values_match( int $term_id, string $meta_key, array $rows, array $field, array $args, $allowed ): bool {
		$keys = array();
		foreach ( \Jet_Engine_Repeater_Utils::collect_scalar_leaf_values_from_schema( $field, $meta_key ) as $leaf ) {
			$leaf_args = array(
				'leaf_key' => end( $leaf['path'] ),
				'field'    => $leaf['field'],
			);
			$key_args = array_merge( $args, $leaf_args );
			$key = \Jet_Engine_Repeater_Separate_Fields::get_field_key( $leaf['path'], $key_args );
			if ( $allowed( $key ) ) {
				$keys[] = $key;
			}
		}

		$desired = array();
		foreach ( \Jet_Engine_Repeater_Utils::collect_scalar_leaf_values( $rows, $field, $meta_key ) as $leaf ) {
			$leaf_args = array(
				'leaf_key' => end( $leaf['path'] ),
				'field'    => $leaf['field'],
			);
			$key_args = array_merge( $args, $leaf_args );
			$key = \Jet_Engine_Repeater_Separate_Fields::get_field_key( $leaf['path'], $key_args );
			if ( ! $allowed( $key ) ) {
				continue;
			}
			foreach ( $leaf['value'] as $leaf_value ) {
				// Compared as stored by the add callback above: the in-memory value, once
				// slashed and unslashed again by add_term_meta(), without an extra unslash.
				$desired[ $key ][] = (string) maybe_serialize( $leaf_value );
			}
		}

		return self::stored_values_match( $term_id, $keys, $desired );
	}

	private static function stored_values_match( int $term_id, array $keys, array $desired ): bool {
		$keys = array_values( array_unique( $keys ) );
		if ( ! $keys ) {
			return true;
		}

		global $wpdb;
		$records = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_key, meta_value FROM $wpdb->termmeta WHERE term_id = %d AND meta_key IN (" . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')',
				array_merge( array( $term_id ), $keys )
			),
			ARRAY_A
		);
		if ( ! is_array( $records ) ) {
			return false;
		}

		$existing = array();
		foreach ( $records as $record ) {
			$existing[ $record['meta_key'] ][] = (string) $record['meta_value'];
		}
		ksort( $existing );
		ksort( $desired );

		return $existing === $desired;
	}

	private static function normalize_field( array $field ): array {
		if ( isset( $field['repeater-fields'] ) && is_array( $field['repeater-fields'] ) ) {
			$field['fields'] = array();
			foreach ( $field['repeater-fields'] as $child ) {
				if ( ! is_array( $child ) || empty( $child['name'] ) || ! is_string( $child['name'] ) ) {
					continue;
				}
				$field['fields'][ $child['name'] ] = self::normalize_field( $child );
			}
		} elseif ( isset( $field['fields'] ) && is_array( $field['fields'] ) ) {
			foreach ( $field['fields'] as $child_key => $child ) {
				if ( is_array( $child ) ) {
					$field['fields'][ $child_key ] = self::normalize_field( $child );
				}
			}
		}

		return $field;
	}
}
