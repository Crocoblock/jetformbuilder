<?php

namespace JFB_Compatibility\Jet_Engine;

if ( ! defined( 'WPINC' ) ) {
	die;
}

class User_Repeater_Separate_Fields {

	/**
	 * Mirror a submitted user repeater using its JetEngine field schema.
	 *
	 * @param int    $user_id         User whose meta was written.
	 * @param string $meta_key        Top-level user meta key.
	 * @param mixed  $value           Value written to the top-level key.
	 * @param array  $restricted_keys Restricted user meta keys.
	 */
	public static function sync( int $user_id, string $meta_key, $value, array $restricted_keys ): void {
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
			// jet-engine/includes/components/meta-boxes/user.php require_once's both
			// repeater-utils.php and repeater-separate-fields.php at file scope, each behind
			// its own class_exists() check (user.php:15-21), before declaring
			// Jet_Engine_CPT_User_Meta (user.php:23,28). So when that class exists because
			// this file loaded it, both helper classes are already declared; the
			// is_callable() checks below stay as the fallback for a JetEngine build (or a
			// third party) that declares Jet_Engine_CPT_User_Meta without them. No
			// separate/duplicate guard for those is needed or should be added.
			! class_exists( '\\Jet_Engine_CPT_User_Meta' ) ||
			! is_callable( array( '\\Jet_Engine_Repeater_Separate_Fields', 'save' ) ) ||
			! is_callable( array( '\\Jet_Engine_Repeater_Separate_Fields', 'get_field_key' ) ) ||
			! is_callable( array( '\\Jet_Engine_Repeater_Utils', 'collect_scalar_leaf_values_from_schema' ) ) ||
			! is_callable( array( '\\Jet_Engine_Repeater_Utils', 'collect_scalar_leaf_values' ) )
		) {
			return;
		}

		$meta_boxes = $engine->meta_boxes->data->get_raw();

		if ( ! is_array( $meta_boxes ) ) {
			return;
		}

		foreach ( $meta_boxes as $meta_box ) {
			if (
				! is_array( $meta_box ) ||
				! isset( $meta_box['args']['object_type'] ) ||
				'user' !== $meta_box['args']['object_type'] ||
				! isset( $meta_box['meta_fields'] ) ||
				! is_array( $meta_box['meta_fields'] )
			) {
				continue;
			}

			$fields = apply_filters( 'jet-engine/meta-boxes/raw-fields', $meta_box['meta_fields'], $engine->meta_boxes );
			if ( ! is_array( $fields ) ) {
				continue;
			}

			foreach ( $fields as $field ) {
				if (
					! is_array( $field ) ||
					// Skip layout elements (Tab/Accordion/Endpoint) that retained a stale
					// `type: repeater` + `repeater_save_separate: true` after being converted
					// from a Field in JetEngine's builder. JetEngine's own prepare_meta_fields()
					// (jet-engine/includes/components/meta-boxes/post.php:254) never lets such
					// an element reach its save/delete routines either.
					( isset( $field['object_type'] ) && 'field' !== $field['object_type'] ) ||
					! isset( $field['name'], $field['type'] ) ||
					$meta_key !== $field['name'] ||
					'repeater' !== $field['type'] ||
					! filter_var( $field['repeater_save_separate'] ?? false, FILTER_VALIDATE_BOOLEAN )
				) {
					continue;
				}

				$field = self::normalize_field( $field );
				// Mirror Jet_Engine_CPT_User_Meta::_save_repeater_separate_fields()'s own contract
				// (user.php:640): any empty or non-array top-level value means "no rows",
				// so stale separate rows must still be cleared rather than left untouched.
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
					'host'          => 'user',
					'object_id'     => $user_id,
					'top_key'       => $meta_key,
					'legacy_filter' => 'jet-engine/user-meta/repeater/separate_field_key',
				);

				if ( self::separate_values_match( $user_id, $meta_key, $rows, $field, $args, $allowed ) ) {
					continue;
				}

				// NOTE: this duplicates the comparison performed by
				// Jet_Engine_CPT_User_Meta::_save_repeater_separate_fields() (user.php:638-717).
				// It is kept as a deliberate near-copy, not an unflagged duplicate: that method
				// hard-codes the string callbacks 'delete_user_meta' / 'add_user_meta' into its
				// own call to Jet_Engine_Repeater_Separate_Fields::save() and exposes no way to
				// inject JFB's $allowed()-wrapped callbacks, so delegating to it directly would
				// drop the restricted-key re-check below. Revisit if JetEngine ever adds a
				// callback-injection parameter to _save_repeater_separate_fields().
				\Jet_Engine_Repeater_Separate_Fields::save(
					$user_id,
					$meta_key,
					$rows,
					$field,
					static function ( $id, $key ) use ( $allowed ) {
						if ( $allowed( $key ) ) {
							delete_user_meta( $id, $key );
						}
					},
					static function ( $id, $key, $child_value ) use ( $allowed ) {
						if ( $allowed( $key ) ) {
							// add_user_meta() -> add_metadata() unconditionally calls
							// wp_unslash() on $child_value before storing it (it assumes a
							// raw, slashed-as-from-$_POST caller). $child_value here is
							// already the unslashed in-memory value read back from
							// get_user_meta(), so it must be re-slashed immediately before
							// this call - and only here, after the $allowed() gate - so
							// wp_unslash() exactly undoes it and a literal backslash in the
							// leaf value is not silently stripped.
							add_user_meta( $id, $key, wp_slash( $child_value ) );
						}
					},
					$args
				);
			}
		}
	}

	private static function separate_values_match( int $user_id, string $meta_key, array $rows, array $field, array $args, $allowed ): bool {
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
				// wp_slash()/add_user_meta()-internal-wp_unslash() round trip completes.
				// An extra wp_unslash() here would silently accept a value corrupted by a
				// double-unslash on write as "in sync".
				$desired[ $key ][] = (string) maybe_serialize( $leaf_value );
			}
		}

		return self::stored_values_match( $user_id, $keys, $desired );
	}

	private static function stored_values_match( int $user_id, array $keys, array $desired ): bool {
		$keys = array_values( array_unique( $keys ) );
		if ( ! $keys ) {
			return true;
		}

		global $wpdb;
		$records = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_key, meta_value FROM $wpdb->usermeta WHERE user_id = %d AND meta_key IN (" . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')',
				array_merge( array( $user_id ), $keys )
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
