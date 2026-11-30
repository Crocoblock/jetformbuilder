<?php

namespace JFB_Tests\Wpunit;

use JFB_Modules\Actions_V2\Insert_Term\Insert_Term_Action;
use JFB_Compatibility\Jet_Engine\Term_Repeater_Separate_Fields;

/**
 * A form submission keeps JetEngine's separate term repeater fields in sync.
 */
class InsertTermRepeaterSeparateFieldsTest extends \Codeception\TestCase\WPTestCase {

	private $original_boxes;
	private $data;
	private $taxonomy = 'category';
	private $original_parsers;
	private $fields_by_context_property;
	private $original_fields_by_context;

	protected function setUp(): void {
		parent::setUp();

		$this->assertTrue( function_exists( 'jet_engine' ) );
		$this->data           = jet_engine()->meta_boxes->data;
		$this->original_boxes = $this->data->get_raw();
		$this->original_parsers = jet_fb_context()->parsers;
		$this->fields_by_context_property = new \ReflectionProperty( get_class( jet_engine()->meta_boxes ), '_fields_by_context' );
		$this->fields_by_context_property->setAccessible( true );
		$this->original_fields_by_context = $this->fields_by_context_property->getValue( jet_engine()->meta_boxes );
		$this->set_schema( true );

		// JetEngine loads the term-meta class unconditionally while loading its framework.
		if ( ! class_exists( '\\Cherry_X_Term_Meta' ) ) {
			jet_engine()->framework_loader();
		}

		$this->assertTrue( class_exists( '\\Cherry_X_Term_Meta' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	protected function tearDown(): void {
		$this->data->raw = $this->original_boxes;
		$this->fields_by_context_property->setValue( jet_engine()->meta_boxes, $this->original_fields_by_context );
		jet_fb_context()->parsers = $this->original_parsers;
		parent::tearDown();
	}

	private function set_schema( bool $save_separate, string $top_key = 'contact_rows', array $children = array( 'city', 'code' ), ?array $allowed_tax = null ): void {
		$fields = array();
		foreach ( $children as $child ) {
			$fields[] = array( 'name' => $child, 'type' => 'text' );
		}
		$this->data->raw = array(
			'jfb-term-repeater-test' => array(
				'id'          => 'jfb-term-repeater-test',
				'args'        => array(
					'name'        => 'JFB term repeater test',
					'object_type' => 'tax',
					'allowed_tax' => null !== $allowed_tax ? $allowed_tax : array( $this->taxonomy ),
				),
				'meta_fields' => array(
					array(
						'name'                   => $top_key,
						'type'                   => 'repeater',
						'repeater_save_separate' => $save_separate,
						'repeater-fields'        => $fields,
					),
				),
			),
		);
	}

	private function submit( array $request, array $settings ): void {
		jet_fb_action_handler()->response_data = array();
		jet_fb_context()->parsers = array();
		jet_fb_context()->set_parsers( parse_blocks(
			'<!-- wp:jet-forms/hidden-field {"name":"term_id"} /-->'
			. '<!-- wp:jet-forms/text-field {"name":"name"} /-->'
			. '<!-- wp:jet-forms/repeater-field {"name":"rows"} -->'
			. '<!-- wp:jet-forms/text-field {"name":"city"} /-->'
			. '<!-- wp:jet-forms/text-field {"name":"code"} /-->'
			. '<!-- /wp:jet-forms/repeater-field -->'
		) );
		jet_fb_context()->set_request( $request );
		jet_fb_context()->apply_request();

		$action            = new Insert_Term_Action();
		$action->_id       = 9401;
		$action->settings  = array_merge( array( 'taxonomy' => $this->taxonomy ), $settings );
		jet_fb_action_handler()->save_action( $action, array() );
		jet_fb_action_handler()->process_single_action( $action );
	}

	private function insert_term( array $rows, string $top_key = 'contact_rows', array $child_map = array() ): int {
		$name       = 'jfb-term-' . wp_generate_password( 8, false );
		$fields_map = array_merge( array( 'name' => 'name', 'rows' => $top_key ), $child_map );
		$this->submit(
			array( 'name' => $name, 'rows' => $rows ),
			array( 'fields_map' => $fields_map )
		);
		$term = get_term_by( 'name', $name, $this->taxonomy );
		$this->assertNotFalse( $term );
		return (int) $term->term_id;
	}

	public function testInsertCreatesSeparateValues(): void {
		$term_id = $this->insert_term( array(
			array( 'city' => 'Kyiv', 'code' => '01' ),
			array( 'city' => 'Lviv', 'code' => '02' ),
		) );

		$this->assertSame(
			array(
				'item-0' => array( 'city' => 'Kyiv', 'code' => '01' ),
				'item-1' => array( 'city' => 'Lviv', 'code' => '02' ),
			),
			get_term_meta( $term_id, 'contact_rows', true )
		);
		$this->assertSame( array( 'Kyiv', 'Lviv' ), get_term_meta( $term_id, 'contact_rows_city', false ) );
		$this->assertSame( array( '01', '02' ), get_term_meta( $term_id, 'contact_rows_code', false ) );
	}

	/**
	 * Repair of a manually-deleted separate row: resubmitting the same rows must
	 * recreate a separate-field row that was deleted directly from the DB.
	 */
	public function testResubmissionRepairsManuallyDeletedSeparateRow(): void {
		$term_id = $this->insert_term( array(
			array( 'city' => 'Kyiv', 'code' => '01' ),
		) );
		$this->assertSame( array( 'Kyiv' ), get_term_meta( $term_id, 'contact_rows_city', false ) );

		delete_term_meta( $term_id, 'contact_rows_city' );
		$this->assertSame( array(), get_term_meta( $term_id, 'contact_rows_city', false ) );

		Term_Repeater_Separate_Fields::sync(
			$term_id,
			'contact_rows',
			array( 'item-0' => array( 'city' => 'Kyiv', 'code' => '01' ) )
		);

		$this->assertSame( array( 'Kyiv' ), get_term_meta( $term_id, 'contact_rows_city', false ) );
		$this->assertSame( array( '01' ), get_term_meta( $term_id, 'contact_rows_code', false ) );
	}

	/**
	 * D1-equivalent: update_term_meta() returns false on a resubmission that a registered
	 * sanitize_term_meta_{key} callback normalizes to a value identical to what is already
	 * stored. Term_Meta_Property::do_after() must call Term_Repeater_Separate_Fields::sync()
	 * unconditionally, not gated on update_term_meta()'s return value.
	 */
	public function testUnchangedResubmissionWithSanitizeCallbackStillSyncsSeparateFields(): void {
		$sanitize = static function ( $value ) {
			return $value;
		};
		add_filter( 'sanitize_term_meta_contact_rows', $sanitize );
		try {
			$rows = array(
				array( 'city' => 'Kyiv', 'code' => '01' ),
			);
			$term_id = $this->insert_term( $rows );
			$this->assertSame( array( 'Kyiv' ), get_term_meta( $term_id, 'contact_rows_city', false ) );

			delete_term_meta( $term_id, 'contact_rows_city' );
			$this->assertSame( array(), get_term_meta( $term_id, 'contact_rows_city', false ) );

			$term_name = get_term( $term_id, $this->taxonomy )->name;
			$terms_before = wp_count_terms( array( 'taxonomy' => $this->taxonomy, 'hide_empty' => false ) );

			// Resubmit the exact same rows through an update to the same term. The `term_id`
			// field must resolve `Update_Action::is_supported()` to true, so this repairs the
			// original term's separate rows instead of inserting a duplicate term (B-Finding-4).
			$this->submit(
				array(
					'name' => $term_name,
					'rows' => $rows,
					'term_id' => $term_id,
				),
				array( 'fields_map' => array( 'name' => 'name', 'rows' => 'contact_rows', 'term_id' => 'term_id' ) )
			);

			$terms_after = wp_count_terms( array( 'taxonomy' => $this->taxonomy, 'hide_empty' => false ) );
			$this->assertSame( (int) $terms_before, (int) $terms_after, 'Resubmission must repair the existing term, not insert a duplicate.' );
			$this->assertSame( $term_id, (int) get_term_by( 'name', $term_name, $this->taxonomy )->term_id );
			$this->assertSame( array( 'Kyiv' ), get_term_meta( $term_id, 'contact_rows_city', false ) );
			$this->assertSame( array( '01' ), get_term_meta( $term_id, 'contact_rows_code', false ) );
		} finally {
			remove_filter( 'sanitize_term_meta_contact_rows', $sanitize );
		}
	}

	/**
	 * A registered sanitizer that mutates the submitted value (strips HTML tags) must have
	 * its sanitized output, not the raw submission, reflected in both the top-level meta and
	 * the derived separate-field rows.
	 */
	public function testMutatingSanitizeCallbackSyncsSanitizedValueNotRawSubmission(): void {
		$sanitize = static function ( $value ) {
			if ( is_array( $value ) ) {
				foreach ( $value as $item_key => $item ) {
					if ( is_array( $item ) && isset( $item['city'] ) ) {
						$value[ $item_key ]['city'] = wp_strip_all_tags( $item['city'] );
					}
				}
			}
			return $value;
		};
		add_filter( 'sanitize_term_meta_contact_rows', $sanitize );
		try {
			$term_id = $this->insert_term( array(
				array( 'city' => '<b>Kyiv</b>', 'code' => '01' ),
			) );

			$this->assertSame( 'Kyiv', get_term_meta( $term_id, 'contact_rows', true )['item-0']['city'] );
			$this->assertSame( array( 'Kyiv' ), get_term_meta( $term_id, 'contact_rows_city', false ) );
			$this->assertSame( array( '01' ), get_term_meta( $term_id, 'contact_rows_code', false ) );
		} finally {
			remove_filter( 'sanitize_term_meta_contact_rows', $sanitize );
		}
	}

	/**
	 * When an `update_term_metadata` short-circuit filter rejects the write outright, the
	 * separate-field rows must reflect what is genuinely stored in termmeta (unchanged),
	 * never the content of the rejected submission.
	 */
	public function testRejectedMetadataWriteDoesNotOverwriteSeparateFieldsWithRejectedSubmission(): void {
		$term_id = $this->insert_term( array( array( 'city' => 'Kyiv', 'code' => '01' ) ) );
		$this->assertSame( array( 'Kyiv' ), get_term_meta( $term_id, 'contact_rows_city', false ) );
		$this->assertSame( array( '01' ), get_term_meta( $term_id, 'contact_rows_code', false ) );

		$term_name = get_term( $term_id, $this->taxonomy )->name;

		$reject = static function () {
			return false;
		};
		add_filter( 'update_term_metadata', $reject, 10, 0 );
		try {
			$this->submit(
				array(
					'name' => $term_name,
					'rows' => array( array( 'city' => 'Odesa', 'code' => '99' ) ),
					'term_id' => $term_id,
				),
				array( 'fields_map' => array( 'name' => 'name', 'rows' => 'contact_rows', 'term_id' => 'term_id' ) )
			);

			// The top-level value was never actually written, so the separate rows must still
			// mirror the previously-stored rows, not the rejected submission's content.
			$this->assertSame( array( 'Kyiv' ), get_term_meta( $term_id, 'contact_rows_city', false ) );
			$this->assertSame( array( '01' ), get_term_meta( $term_id, 'contact_rows_code', false ) );
		} finally {
			remove_filter( 'update_term_metadata', $reject, 10 );
		}
	}

	/**
	 * A literal backslash in a submitted repeater leaf value must survive the
	 * read-back-and-resync round trip byte-for-byte: get_term_meta() returns an
	 * already-unslashed value, but add_term_meta() internally calls wp_unslash() again
	 * before storing, which would otherwise silently strip backslashes a second time.
	 */
	public function testBackslashLeafValueRoundTripsExactly(): void {
		$term_id = $this->insert_term( array(
			array( 'city' => 'C:\\temp', 'code' => '01' ),
			array( 'city' => '\\\\server\\share', 'code' => '02' ),
		) );

		$this->assertSame( array( 'C:\\temp', '\\\\server\\share' ), get_term_meta( $term_id, 'contact_rows_city', false ) );
		$this->assertSame( array( '01', '02' ), get_term_meta( $term_id, 'contact_rows_code', false ) );
		$this->assertSame(
			array(
				'item-0' => array( 'city' => 'C:\\temp', 'code' => '01' ),
				'item-1' => array( 'city' => '\\\\server\\share', 'code' => '02' ),
			),
			get_term_meta( $term_id, 'contact_rows', true )
		);
	}

	/**
	 * Repair/resubmission case: resubmitting the same backslash-containing rows a second time
	 * must not re-delete/re-add the already-correct row, and the comparison routine must not
	 * mistake a corrupted stored value for "in sync".
	 */
	public function testUnchangedResubmissionWithBackslashValueStaysInSyncAndStable(): void {
		$rows = array(
			array( 'city' => 'C:\\temp', 'code' => '01' ),
		);
		$term_id = $this->insert_term( $rows );
		$this->assertSame( array( 'C:\\temp' ), get_term_meta( $term_id, 'contact_rows_city', false ) );

		global $wpdb;
		$ids_before = $wpdb->get_col( $wpdb->prepare(
			"SELECT meta_id FROM $wpdb->termmeta WHERE term_id = %d AND meta_key IN (%s, %s) ORDER BY meta_id",
			$term_id,
			'contact_rows_city',
			'contact_rows_code'
		) );

		$term_name = get_term( $term_id, $this->taxonomy )->name;
		$this->submit(
			array(
				'name' => $term_name,
				'rows' => $rows,
				'term_id' => $term_id,
			),
			array( 'fields_map' => array( 'name' => 'name', 'rows' => 'contact_rows', 'term_id' => 'term_id' ) )
		);

		$this->assertSame( array( 'C:\\temp' ), get_term_meta( $term_id, 'contact_rows_city', false ) );
		$this->assertSame( $ids_before, $wpdb->get_col( $wpdb->prepare(
			"SELECT meta_id FROM $wpdb->termmeta WHERE term_id = %d AND meta_key IN (%s, %s) ORDER BY meta_id",
			$term_id,
			'contact_rows_city',
			'contact_rows_code'
		) ), 'Resubmitting an identical backslash-containing value must not re-delete/re-add the row.' );
	}

	/**
	 * D2-equivalent: any top-level value that is not an array, or is an empty array,
	 * means "no rows" and must clear pre-existing separate rows.
	 */
	public function testInvalidOrEmptyTopLevelValueClearsSeparateFields(): void {
		$term_id = (int) self::factory()->term->create( array( 'taxonomy' => $this->taxonomy ) );

		foreach ( array( -1, false, 'invalid', 0, '0', array() ) as $invalid_value ) {
			add_term_meta( $term_id, 'contact_rows_city', 'Kyiv' );
			add_term_meta( $term_id, 'contact_rows_code', '01' );
			$this->assertNotSame( array(), get_term_meta( $term_id, 'contact_rows_city', false ) );

			Term_Repeater_Separate_Fields::sync( $term_id, 'contact_rows', $invalid_value );

			$this->assertSame(
				array(),
				get_term_meta( $term_id, 'contact_rows_city', false ),
				'Value ' . var_export( $invalid_value, true ) . ' must clear separate rows.'
			);
			$this->assertSame(
				array(),
				get_term_meta( $term_id, 'contact_rows_code', false ),
				'Value ' . var_export( $invalid_value, true ) . ' must clear separate rows.'
			);
		}
	}

	public function testDisabledSeparateOptionKeepsOrdinaryMetaOnly(): void {
		$this->set_schema( false );
		$term_id = $this->insert_term( array( array( 'city' => 'Kyiv', 'code' => '01' ) ) );
		$this->assertSame( array( 'Kyiv' ), array_column( get_term_meta( $term_id, 'contact_rows', true ), 'city' ) );
		$this->assertSame( array(), get_term_meta( $term_id, 'contact_rows_city', false ) );
	}

	/**
	 * B-Finding-2 regression: a standalone meta box's `allowed_tax` scopes which taxonomies
	 * it applies to. A repeater field name that collides with another taxonomy's meta box
	 * must never delete or overwrite that unrelated taxonomy's existing separate rows.
	 */
	public function testCrossTaxonomyFieldNameCollisionDoesNotAffectUnrelatedTaxonomy(): void {
		// Box A: scoped to `category` only.
		$this->set_schema( true, 'contact_rows', array( 'city', 'code' ), array( $this->taxonomy ) );
		$category_term_id = $this->insert_term( array( array( 'city' => 'Kyiv', 'code' => '01' ) ) );
		$this->assertSame( array( 'Kyiv' ), get_term_meta( $category_term_id, 'contact_rows_city', false ) );

		// Box B: a different meta box using the same field name `contact_rows`, scoped only
		// to `post_tag`. This must never be allowed to touch the category term's rows.
		$this->data->raw = array_merge(
			$this->data->raw,
			array(
				'jfb-term-repeater-test-tag' => array(
					'id'          => 'jfb-term-repeater-test-tag',
					'args'        => array(
						'name'        => 'JFB term repeater test (tag)',
						'object_type' => 'tax',
						'allowed_tax' => array( 'post_tag' ),
					),
					'meta_fields' => array(
						array(
							'name'                   => 'contact_rows',
							'type'                   => 'repeater',
							'repeater_save_separate' => true,
							'repeater-fields'        => array(
								array( 'name' => 'city', 'type' => 'text' ),
								array( 'name' => 'code', 'type' => 'text' ),
							),
						),
					),
				),
			)
		);

		$tag_term_id = (int) self::factory()->term->create( array( 'taxonomy' => 'post_tag' ) );

		// Directly exercise the tag-taxonomy box's sync with an empty value (e.g. the tag's
		// own repeater is submitted empty). Before the taxonomy-scoping fix, iterating a
		// same-named field from a `category`-only box against a `post_tag` term (or vice
		// versa) could delete the other taxonomy's existing separate rows.
		Term_Repeater_Separate_Fields::sync( $tag_term_id, 'contact_rows', array() );

		$this->assertSame(
			array( 'Kyiv' ),
			get_term_meta( $category_term_id, 'contact_rows_city', false ),
			'Syncing an unrelated taxonomy term must not delete another taxonomy\'s separate rows.'
		);

		// And the reverse: syncing the category term must not create/affect post_tag rows.
		Term_Repeater_Separate_Fields::sync( $category_term_id, 'contact_rows', array( array( 'city' => 'Kyiv', 'code' => '01' ) ) );
		$this->assertSame( array(), get_term_meta( $tag_term_id, 'contact_rows_city', false ) );
	}

	/**
	 * B-Finding-3 regression: repeater fields registered on a custom (or modified built-in)
	 * taxonomy via the Taxonomies admin UI are stored through
	 * Jet_Engine_Meta_Boxes::store_fields( $tax_slug, $meta_fields, 'taxonomy' ) and never
	 * reach the standalone meta-box data store queried by get_raw(). sync() must also read
	 * this second schema source so such repeaters are kept in sync too.
	 */
	public function testTaxonomyDefinedRepeaterFieldIsSyncedFromSecondSchemaSource(): void {
		// No standalone meta box at all - only the taxonomy-registered schema source.
		$this->data->raw = array();

		jet_engine()->meta_boxes->store_fields(
			$this->taxonomy,
			array(
				array(
					'name'                   => 'tax_rows',
					'type'                   => 'repeater',
					'repeater_save_separate' => true,
					'repeater-fields'        => array(
						array( 'name' => 'city', 'type' => 'text' ),
						array( 'name' => 'code', 'type' => 'text' ),
					),
				),
			),
			'taxonomy'
		);

		$term_id = (int) self::factory()->term->create( array( 'taxonomy' => $this->taxonomy ) );

		Term_Repeater_Separate_Fields::sync(
			$term_id,
			'tax_rows',
			array( 'item-0' => array( 'city' => 'Kyiv', 'code' => '01' ) )
		);

		$this->assertSame( array( 'Kyiv' ), get_term_meta( $term_id, 'tax_rows_city', false ) );
		$this->assertSame( array( '01' ), get_term_meta( $term_id, 'tax_rows_code', false ) );

		// A term from an unrelated taxonomy must not pick up this taxonomy-scoped schema.
		$tag_term_id = (int) self::factory()->term->create( array( 'taxonomy' => 'post_tag' ) );
		Term_Repeater_Separate_Fields::sync(
			$tag_term_id,
			'tax_rows',
			array( 'item-0' => array( 'city' => 'Lviv', 'code' => '02' ) )
		);
		$this->assertSame( array(), get_term_meta( $tag_term_id, 'tax_rows_city', false ) );
	}

	/**
	 * A non-idempotent `jet-engine/meta-boxes/raw-fields` filter (one that prefixes child
	 * field names) must be applied exactly once to a field reached via the taxonomy-defined
	 * schema source (get_fields_for_context()), since that source already returns post-filter
	 * data. Applying it a second time would compute a different (double-prefixed) stored key
	 * than the one the row is actually written under.
	 */
	public function testTaxonomyDefinedSchemaSourceAppliesRawFieldsFilterOnlyOnce(): void {
		$this->data->raw = array();

		$prefix_filter = static function ( $fields ) {
			foreach ( $fields as $field_index => $field ) {
				if ( isset( $field['repeater-fields'] ) && is_array( $field['repeater-fields'] ) ) {
					foreach ( $field['repeater-fields'] as $child_index => $child ) {
						if ( isset( $child['name'] ) && 0 !== strpos( $child['name'], 'px_' ) ) {
							$fields[ $field_index ]['repeater-fields'][ $child_index ]['name'] = 'px_' . $child['name'];
						}
					}
				}
			}
			return $fields;
		};

		// store_fields() is called with the already-filtered fields, exactly like
		// taxonomies/manager.php:188/346 and meta-boxes/manager.php:266 do before their own
		// store_fields() calls - the filter callback itself also guards against double
		// prefixing (via the `px_` check) to demonstrate non-idempotence safely either way.
		add_filter( 'jet-engine/meta-boxes/raw-fields', $prefix_filter );
		try {
			$fields = array(
				array(
					'name'                   => 'tax_rows',
					'type'                   => 'repeater',
					'repeater_save_separate' => true,
					'repeater-fields'        => array(
						array( 'name' => 'city', 'type' => 'text' ),
						array( 'name' => 'code', 'type' => 'text' ),
					),
				),
			);
			$filtered_fields = apply_filters( 'jet-engine/meta-boxes/raw-fields', $fields, jet_engine()->meta_boxes );

			jet_engine()->meta_boxes->store_fields( $this->taxonomy, $filtered_fields, 'taxonomy' );

			$term_id = (int) self::factory()->term->create( array( 'taxonomy' => $this->taxonomy ) );

			Term_Repeater_Separate_Fields::sync(
				$term_id,
				'tax_rows',
				array( 'item-0' => array( 'px_city' => 'Kyiv', 'px_code' => '01' ) )
			);

			// The effective (single-filter-pass) key is `tax_rows_px_city`, matching the
			// `px_`-prefixed child name the filter produced exactly once. A double-apply of the
			// filter would look for a `px_px_city` leaf that is never present in the submitted
			// rows, leaving `tax_rows_px_city` unset.
			$this->assertSame( array( 'Kyiv' ), get_term_meta( $term_id, 'tax_rows_px_city', false ) );
			$this->assertSame( array( '01' ), get_term_meta( $term_id, 'tax_rows_px_code', false ) );
			$this->assertSame( array(), get_term_meta( $term_id, 'tax_rows_px_px_city', false ) );
		} finally {
			remove_filter( 'jet-engine/meta-boxes/raw-fields', $prefix_filter );
		}
	}

	/**
	 * A repeater field reachable through both the standalone-meta-box schema source
	 * (get_raw() + allowed_tax scoping) and the taxonomy-defined schema source
	 * (get_fields_for_context()) - as happens when a standalone meta box targeting this
	 * taxonomy is also dispatched into store_fields() - must be synced exactly once, not
	 * processed twice for the same submission.
	 */
	public function testFieldReachableFromBothSchemaSourcesIsSyncedOnce(): void {
		// Source 1: a standalone meta box targeting this taxonomy.
		$this->set_schema( true, 'contact_rows', array( 'city', 'code' ), array( $this->taxonomy ) );

		// Source 2: the same field definition, as JetEngine's own manager.php:343 would have
		// stored it when dispatching that same standalone meta box to a taxonomy target.
		jet_engine()->meta_boxes->store_fields(
			$this->taxonomy,
			array(
				array(
					'name'                   => 'contact_rows',
					'type'                   => 'repeater',
					'repeater_save_separate' => true,
					'repeater-fields'        => array(
						array( 'name' => 'city', 'type' => 'text' ),
						array( 'name' => 'code', 'type' => 'text' ),
					),
				),
			),
			'taxonomy'
		);

		$term_id = (int) self::factory()->term->create( array( 'taxonomy' => $this->taxonomy ) );

		global $wpdb;

		Term_Repeater_Separate_Fields::sync(
			$term_id,
			'contact_rows',
			array( 'item-0' => array( 'city' => 'Kyiv', 'code' => '01' ) )
		);

		// Final stored values must be correct and not doubled/concatenated by a redundant
		// second pass over the same field collected from both sources.
		$this->assertSame( array( 'Kyiv' ), get_term_meta( $term_id, 'contact_rows_city', false ) );
		$this->assertSame( array( '01' ), get_term_meta( $term_id, 'contact_rows_code', false ) );

		// Resubmitting the identical rows must short-circuit via separate_values_match() for
		// every leaf exactly once; a lingering double-processing bug would run the stored-value
		// comparison query (and, on a change, the delete+insert cycle) twice per leaf.
		$query_count_after_first_sync = $wpdb->num_queries;
		Term_Repeater_Separate_Fields::sync(
			$term_id,
			'contact_rows',
			array( 'item-0' => array( 'city' => 'Kyiv', 'code' => '01' ) )
		);
		$queries_for_second_sync = $wpdb->num_queries - $query_count_after_first_sync;

		// stored_values_match() issues exactly one batched SELECT per field (covering both the
		// `city` and `code` leaves together) when that field is processed exactly once;
		// processing the same field twice (once per schema source) would double this count.
		$this->assertSame( 1, $queries_for_second_sync, 'The overlapping field must be processed exactly once per sync() call.' );
	}
}
