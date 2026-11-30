<?php

namespace JFB_Compatibility\Jet_Engine;

if ( ! defined( 'WPINC' ) ) {
	die;
}

class Term_Repeater_Separate_Fields {

	/**
	 * Mirror a submitted term repeater using its JetEngine field schema.
	 *
	 * JetEngine's term-meta "save as separate fields" is implemented by
	 * Cherry_X_Term_Meta (jet-engine/framework/term-meta/cherry-x-term-meta.php),
	 * which requires the exact same repeater-utils.php / repeater-separate-fields.php
	 * helper classes as the user-meta implementation and uses the identical
	 * Jet_Engine_Repeater_Separate_Fields::save()/delete() contract, substituting
	 * $wpdb->termmeta/add_term_meta()/delete_term_meta() for their user-meta
	 * equivalents. This method mirrors User_Repeater_Separate_Fields::sync()
	 * for that reason.
	 *
	 * @param int    $term_id         Term whose meta was written.
	 * @param string $meta_key        Top-level term meta key.
	 * @param mixed  $value           Value written to the top-level key.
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
			// Cherry_X_Term_Meta's file unconditionally require_once's both
			// repeater-utils.php and repeater-separate-fields.php before this class is
			// declared (jet-engine/framework/term-meta/cherry-x-term-meta.php:13-19), so this
			// single guard also guarantees Jet_Engine_Repeater_Separate_Fields::save()/
			// get_field_key() and Jet_Engine_Repeater_Utils::collect_scalar_leaf_values_from_schema()/
			// collect_scalar_leaf_values() are callable. No separate/duplicate guard for those
			// is needed or should be added.
			! class_exists( '\\Cherry_X_Term_Meta' ) ||
			! is_callable( array( '\\Jet_Engine_Repeater_Separate_Fields', 'save' ) ) ||
			! is_callable( array( '\\Jet_Engine_Repeater_Separate_Fields', 'get_field_key' ) ) ||
			! is_callable( array( '\\Jet_Engine_Repeater_Utils', 'collect_scalar_leaf_values_from_schema' ) ) ||
			! is_callable( array( '\\Jet_Engine_Repeater_Utils', 'collect_scalar_leaf_values' ) )
		) {
			return;
		}

		// The taxonomy-scoping checks below need to know which taxonomy this term
		// belongs to, so a repeater field name collision on an *unrelated* taxonomy's
		// meta box/registration never deletes or overwrites this term's separate rows.
		$term = get_term( $term_id );

		if ( ! $term || is_wp_error( $term ) || empty( $term->taxonomy ) ) {
			return;
		}

		$taxonomy = $term->taxonomy;

		$candidate_fields = array();

		// Source 1: standalone taxonomy meta boxes registered through the Meta Boxes
		// admin UI (stored in $engine->meta_boxes->data, scoped by `allowed_tax`).
		$meta_boxes = $engine->meta_boxes->data->get_raw();

		if ( is_array( $meta_boxes ) ) {
			foreach ( $meta_boxes as $meta_box ) {
				if (
					! is_array( $meta_box ) ||
					! isset( $meta_box['args']['object_type'] ) ||
					// JetEngine's own meta box dispatcher treats both spellings as the taxonomy
					// object type (jet-engine/includes/components/meta-boxes/manager.php:315-316).
					! in_array( $meta_box['args']['object_type'], array( 'tax', 'taxonomy' ), true ) ||
					! isset( $meta_box['meta_fields'] ) ||
					! is_array( $meta_box['meta_fields'] )
				) {
					continue;
				}

				// `allowed_tax` (jet-engine/includes/components/meta-boxes/manager.php:322,330)
				// is the list of taxonomies the box was registered for; JetEngine never builds a
				// Jet_Engine_CPT_Tax_Meta instance for a taxonomy missing from a non-empty list,
				// so an empty/absent `allowed_tax` means the box was never dispatched to any
				// taxonomy either - treat it the same way here, not as "applies to all".
				$allowed_tax = $meta_box['args']['allowed_tax'] ?? array();

				if ( ! is_array( $allowed_tax ) || ! in_array( $taxonomy, $allowed_tax, true ) ) {
					continue;
				}

				// Source 1 is the raw, unfiltered standalone-meta-box option data (confirmed by
				// get_raw() returning stored rows untouched), so this is the one path that
				// genuinely needs `jet-engine/meta-boxes/raw-fields` applied once here, mirroring
				// what manager.php:266 would have done had the box gone through full registration.
				$fields = apply_filters( 'jet-engine/meta-boxes/raw-fields', $meta_box['meta_fields'], $engine->meta_boxes );

				if ( is_array( $fields ) ) {
					$candidate_fields = array_merge( $candidate_fields, $fields );
				}
			}
		}

		// Source 2: taxonomy-defined fields (custom taxonomies and modified built-in
		// taxonomies registered via the Taxonomies admin UI). These never reach
		// $engine->meta_boxes->data - JetEngine stores and dispatches them directly from
		// Jet_Engine_Taxonomies_Manager (jet-engine/includes/components/taxonomies/manager.php:174-206,
		// 330-365,463-493), which forwards the same raw field list to
		// $engine->meta_boxes->store_fields( $tax_slug, $meta_fields, 'taxonomy' ) before
		// building its own Jet_Engine_CPT_Tax_Meta instance. get_fields_for_context() reads
		// that same raw list back, already scoped to this term's taxonomy by its $object key,
		// so no further `allowed_tax` filtering is needed for this source.
		//
		// Unlike Source 1, every path that populates this context bucket
		// (manager.php:266+343, taxonomies/manager.php:188, taxonomies/manager.php:346) already
		// applies `jet-engine/meta-boxes/raw-fields` before calling store_fields(), so the array
		// returned here is already post-filter. Applying the filter again here would double-apply
		// it for any non-idempotent filter callback, so only the is_array() guard is kept.
		$taxonomy_fields = $engine->meta_boxes->get_fields_for_context( 'taxonomy', $taxonomy );

		if ( is_array( $taxonomy_fields ) ) {
			$candidate_fields = array_merge( $candidate_fields, $taxonomy_fields );
		}

		// A standalone meta box targeting this taxonomy (object_type 'tax'/'taxonomy' with a
		// matching `allowed_tax`) is dispatched by JetEngine into both Source 1 (get_raw()) and
		// Source 2 (store_fields()->get_fields_for_context()) for the same fields. Deduplicate by
		// field `name` - the same identity sync() itself matches on below - so such an overlapping
		// field is only ever processed once. Other, differently-named fields are left untouched.
		$seen_field_names = array();

		foreach ( $candidate_fields as $field ) {
			if (
				! is_array( $field ) ||
				// Skip layout elements (Tab/Accordion/Endpoint) that retained a stale
				// `type: repeater` + `save_separate: true` after being converted from a
				// Field in JetEngine's builder. JetEngine's term meta-box builder shares
				// the same object_type convention as the post/user builder
				// (jet-engine/includes/components/meta-boxes/data.php:224-225,444 and
				// taxonomy-terms-sync.php:74).
				( isset( $field['object_type'] ) && 'field' !== $field['object_type'] ) ||
				! isset( $field['name'], $field['type'] ) ||
				$meta_key !== $field['name'] ||
				'repeater' !== $field['type'] ||
				// Raw schema (both get_raw() and get_fields_for_context()) always uses
				// `repeater_save_separate`; prepare_meta_fields() (post.php:503-504) only
				// renames it to `save_separate` for the runtime $this->fields array used
				// internally by Cherry_X_Term_Meta::save_meta()/_save_repeater_separate_fields(),
				// not for the raw stored schema this method reads.
				! filter_var( $field['repeater_save_separate'] ?? false, FILTER_VALIDATE_BOOLEAN )
			) {
				continue;
			}

			if ( in_array( $field['name'], $seen_field_names, true ) ) {
				continue;
			}
			$seen_field_names[] = $field['name'];

			$field = self::normalize_field( $field );
			// Mirror Cherry_X_Term_Meta::_save_repeater_separate_fields()'s own contract
			// (cherry-x-term-meta.php:527): any empty or non-array top-level value means
			// "no rows", so stale separate rows must still be cleared rather than left
			// untouched.
			$rows  = ( ! is_array( $value ) || empty( $value ) ) ? array() : $value;

			$restricted_normalized = array();
			foreach ( $restricted_keys as $restricted_key ) {
				if ( is_string( $restricted_key ) ) {
					$restricted_normalized[] = self::normalize_meta_key( $restricted_key );
				}
			}
			$allowed = static function ( $key ) use ( $restricted_normalized ) {
				return is_string( $key ) && '' !== $key && ! in_array( self::normalize_meta_key( $key ), $restricted_normalized, true );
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

			// NOTE: this duplicates the comparison performed by
			// Cherry_X_Term_Meta::_save_repeater_separate_fields() (cherry-x-term-meta.php:525-603).
			// It is kept as a deliberate near-copy, not an unflagged duplicate: that method
			// hard-codes the string callbacks 'delete_term_meta' / 'add_term_meta' into its
			// own call to Jet_Engine_Repeater_Separate_Fields::save() and exposes no way to
			// inject JFB's $allowed()-wrapped callbacks, so delegating to it directly would
			// drop the restricted-key re-check below. Revisit if JetEngine ever adds a
			// callback-injection parameter to _save_repeater_separate_fields().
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
						// add_term_meta() -> add_metadata() unconditionally calls
						// wp_unslash() on $child_value before storing it (it assumes a
						// raw, slashed-as-from-$_POST caller). $child_value here is
						// already the unslashed in-memory value read back from
						// get_term_meta(), so it must be re-slashed immediately before
						// this call - and only here, after the $allowed() gate - so
						// wp_unslash() exactly undoes it and a literal backslash in the
						// leaf value is not silently stripped.
						add_term_meta( $id, $key, wp_slash( $child_value ) );
					}
				},
				$args
			);
		}
	}

	private static function separate_values_match( int $term_id, string $meta_key, array $rows, array $field, array $args, $allowed ): bool {
		// Callability of Jet_Engine_Repeater_Separate_Fields::get_field_key() and
		// Jet_Engine_Repeater_Utils::collect_scalar_leaf_values_from_schema()/
		// collect_scalar_leaf_values() is already guaranteed by sync()'s single entry guard
		// (see the comment there); no second guard is added here.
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
				// $leaf_value comes from $rows (the already-unslashed value this method
				// receives), so it must be compared byte-for-byte against that in-memory
				// value - matching what the add-callback below actually persists once its
				// wp_slash()/add_term_meta()-internal-wp_unslash() round trip completes.
				// An extra wp_unslash() here would silently accept a value corrupted by a
				// double-unslash on write as "in sync".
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

	private static function normalize_meta_key( string $key ): string {
		return strtolower( remove_accents( rtrim( wp_unslash( $key ), ' ' ) ) );
	}
}
