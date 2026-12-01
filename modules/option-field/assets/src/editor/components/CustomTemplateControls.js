const { __ } = wp.i18n;

const { ToggleControl, SelectControl } = wp.components;

const { jetEngineVersion } = window.JetFormEditorData;

function CustomTemplateControls( props ) {
	const {
		      listingTypes,
		      attributes,
		      setAttributes,
		      isSelected,
		      editProps: { uniqKey, attrHelp },
	      } = props;

	const { field_options_from = '' } = attributes;

	const sqlTemplateIds = window.JetFormOptionFieldData?.generator_schemas?.get_from_query?.sql_template_ids;
	const showSqlToggle = attributes.custom_item_template && field_options_from === 'generate' &&
		attributes.generator_function === 'get_from_query' &&
		sqlTemplateIds?.includes( String( attributes.custom_item_template_id ) );

	return (
			Boolean( jetEngineVersion.length ) &&
			[ 'terms', 'posts', 'generate' ].includes( field_options_from )
		)
		&& <>
			<ToggleControl
				key={ uniqKey( 'use_custom_template' ) }
				label={ __( 'Use custom template', 'jet-form-builder' ) }
				checked={ attributes.custom_item_template }
				help={ attrHelp( 'custom_item_template' ) }
				onChange={ custom_item_template => setAttributes(
					{ custom_item_template } ) }
			/>
			{ attributes.custom_item_template && <SelectControl
				key={ uniqKey( 'SelectControl-custom_item_template_id' ) }
				label={ __( 'Choose custom template', 'jet-form-builder' ) }
				value={ attributes.custom_item_template_id }
				options={ listingTypes }
				onChange={ custom_item_template_id => setAttributes(
					{ custom_item_template_id } ) }
			/> }
			{ showSqlToggle && <ToggleControl
				label={ __( 'Use SQL query result in template', 'jet-form-builder' ) }
				help={ __( 'By default, the template uses the WordPress post identified by the option value. Enable this setting to access all fields returned for that option by the SQL query, including fields from joined tables.', 'jet-form-builder' ) }
				checked={ attributes.use_sql_result_for_template }
				onChange={ use_sql_result_for_template => setAttributes( { use_sql_result_for_template } ) }
			/> }
		</>;
}

export default CustomTemplateControls;