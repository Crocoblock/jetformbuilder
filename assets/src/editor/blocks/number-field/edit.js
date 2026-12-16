import preview from './preview';
import { formatNumber } from '../../../shared/numberFormat';

const {
	      ToolBarFields,
	      BlockLabel,
	      BlockDescription,
	      BlockAdvancedValue,
	      BlockName,
	      AdvancedFields,
	      FieldWrapper,
	      FieldSettingsWrapper,
	      ValidationToggleGroup,
	      ValidationBlockMessage,
	      AdvancedInspectorControl,
	      AttributeHelp,
      } = JetFBComponents;
const {
	      useIsAdvancedValidation,
	      useUniqueNameOnDuplicate,
      } = JetFBHooks;
const {
	      __,
      } = wp.i18n;
const {
	      InspectorControls,
	      useBlockProps,
      } = wp.blockEditor;
const {
	      PanelBody,
	      SelectControl,
	      TextControl,
	      __experimentalInputControl,
	      __experimentalNumberControl,
      } = wp.components;

let { InputControl, NumberControl } = wp.components;

if ( typeof InputControl === 'undefined' ) {
	InputControl = __experimentalInputControl;
}

if ( typeof NumberControl === 'undefined' ) {
	NumberControl = __experimentalNumberControl;
}

function NumberFormatSettings( { attributes, setAttributes } ) {
	const decimal = attributes.separate_decimals || '.';
	const thousands = attributes.separate_thousands;
	const example = [
		attributes.prefix?.trim(),
		formatNumber( '12345.67', decimal, thousands === decimal ? '' : thousands ),
		attributes.suffix?.trim(),
	].filter( Boolean ).join( ' ' );

	return <PanelBody title={ __( 'Number Format', 'jet-form-builder' ) } initialOpen={ false }>
		<TextControl
			label={ __( 'Prefix', 'jet-form-builder' ) }
			value={ attributes.prefix }
			onChange={ prefix => setAttributes( { prefix } ) }
		/>
		<TextControl
			label={ __( 'Suffix', 'jet-form-builder' ) }
			value={ attributes.suffix }
			onChange={ suffix => setAttributes( { suffix } ) }
		/>
		{ attributes.suffix && <SelectControl
			label={ __( 'Suffix position', 'jet-form-builder' ) }
			value={ attributes.suffix_position }
			options={ [
				{ label: __( 'End of field', 'jet-form-builder' ), value: 'end' },
				{ label: __( 'After the number', 'jet-form-builder' ), value: 'after_value' },
			] }
			onChange={ suffix_position => setAttributes( { suffix_position } ) }
		/> }
		<SelectControl
			label={ __( 'Decimal separator', 'jet-form-builder' ) }
			value={ attributes.separate_decimals }
			options={ [
				{ label: thousands ? __( 'Default (.)', 'jet-form-builder' ) : __( 'Browser default', 'jet-form-builder' ), value: '' },
				{ label: __( 'Dot (.)', 'jet-form-builder' ), value: '.' },
				{ label: __( 'Comma (,)', 'jet-form-builder' ), value: ',' },
			] }
			onChange={ separateDecimals => setAttributes( {
				separate_decimals: separateDecimals,
				separate_thousands: ( separateDecimals || '.' ) === thousands ? '' : thousands,
			} ) }
		/>
		<SelectControl
			label={ __( 'Thousands separator', 'jet-form-builder' ) }
			value={ thousands === decimal ? '' : thousands }
			options={ [
				{ label: __( 'None', 'jet-form-builder' ), value: '' },
				{ label: __( 'Space', 'jet-form-builder' ), value: ' ' },
				{ label: __( 'Comma (,)', 'jet-form-builder' ), value: ',' },
				{ label: __( 'Dot (.)', 'jet-form-builder' ), value: '.' },
				{ label: __( "Apostrophe (')", 'jet-form-builder' ), value: "'" },
			].filter( option => option.value !== decimal ) }
			onChange={ separateThousands => setAttributes( { separate_thousands: separateThousands } ) }
		/>
		<p>
			{ __( 'Example', 'jet-form-builder' ) }{ ' ' }{ example }
		</p>
	</PanelBody>;
}

// eslint-disable-next-line max-lines-per-function
export default function NumberEdit( props ) {
	const blockProps           = useBlockProps();
	const isAdvancedValidation = useIsAdvancedValidation();
	useUniqueNameOnDuplicate();

	const {
		      attributes,
		      setAttributes,
		      isSelected,
		      editProps: { uniqKey },
	      } = props;
	const decimal = attributes.separate_decimals || '.';
	const thousands = attributes.separate_thousands;
	const hasSeparators = attributes.separate_decimals || ( thousands && thousands !== decimal );
	const hasFormat = attributes.prefix || attributes.suffix || hasSeparators;
	const inlineSuffix = attributes.suffix && 'after_value' === attributes.suffix_position;
	const previewValue = formatNumber( attributes.default, decimal, thousands === decimal ? '' : thousands );

	if ( attributes.isPreview ) {
		return <div style={ {
			width: '100%',
			display: 'flex',
			justifyContent: 'center',
		} }>
			{ preview }
		</div>;
	}

	return [
		<ToolBarFields
			key={ uniqKey( 'ToolBarFields' ) }
			{ ...props }
		/>,
		isSelected && (
			<InspectorControls
				key={ uniqKey( 'InspectorControls' ) }
			>
				<PanelBody title={ __( 'General', 'jet-form-builder' ) }>
					<BlockLabel/>
					<BlockName/>
					<BlockDescription/>
				</PanelBody>
				<PanelBody title={ __( 'Value', 'jet-form-builder' ) }>
					<BlockAdvancedValue/>
				</PanelBody>
				<FieldSettingsWrapper { ...props }>
					<AdvancedInspectorControl
						value={ attributes.min }
						label={ __( 'Min Value', 'jet-form-builder' ) }
						onChangePreset={ min => setAttributes( { min } ) }
					>
						{ ( { instanceId } ) => <TextControl
							id={ instanceId }
							className="jet-fb m-unset"
							value={ attributes.min }
							onChange={ min => setAttributes( { min } ) }
						/> }
					</AdvancedInspectorControl>
					<AttributeHelp name="min"/>
					<AdvancedInspectorControl
						value={ attributes.max }
						label={ __( 'Max Value', 'jet-form-builder' ) }
						onChangePreset={ max => setAttributes( { max } ) }
					>
						{ ( { instanceId } ) => <TextControl
							id={ instanceId }
							className="jet-fb m-unset"
							value={ attributes.max }
							onChange={ max => setAttributes( { max } ) }
						/> }
					</AdvancedInspectorControl>
					<AttributeHelp name="max"/>
					<AdvancedInspectorControl
						value={ attributes.step }
						label={ __( 'Step', 'jet-form-builder' ) }
						onChangePreset={ step => setAttributes( { step } ) }
					>
						{ ( { instanceId } ) => <TextControl
							id={ instanceId }
							className="jet-fb m-unset"
							value={ attributes.step }
							onChange={ step => setAttributes( { step } ) }
						/> }
					</AdvancedInspectorControl>
					<AttributeHelp name="step"/>
				</FieldSettingsWrapper>
				<NumberFormatSettings attributes={ attributes } setAttributes={ setAttributes }/>
				<PanelBody
					title={ __( 'Validation', 'jet-form-builder' ) }
				>
					<ValidationToggleGroup/>
					{ isAdvancedValidation && <>
						{ null !== attributes.min && (
							<ValidationBlockMessage name="number_min"/>
						) }
						{ null !== attributes.max && (
							<ValidationBlockMessage name="number_max"/>
						) }
						{ hasSeparators && <ValidationBlockMessage name="number_format"/> }
						<ValidationBlockMessage name="empty"/>
					</> }
				</PanelBody>
				<AdvancedFields/>
			</InspectorControls>
		),
		<div { ...blockProps } key={ uniqKey( 'viewBlock' ) }>
			<FieldWrapper
				key={ uniqKey( 'FieldWrapper' ) }
				{ ...props }
			>
				{ hasFormat ? <InputControl
					className="jet-form-builder__field-preview jet-form-builder__number-preview"
					placeholder={ inlineSuffix ? [ attributes.placeholder, attributes.suffix ].filter( Boolean ).join( ' ' ) : attributes.placeholder }
					prefix={ attributes.prefix }
					suffix={ inlineSuffix ? undefined : attributes.suffix }
					value={ inlineSuffix && previewValue ? previewValue + ' ' + attributes.suffix : previewValue }
					readOnly
				/> : <NumberControl
					placeholder={ attributes.placeholder }
					className="jet-form-builder__field-preview"
					key={ uniqKey( 'place_holder_block' ) }
					min={ attributes.min || 0 }
					max={ attributes.max || 1000 }
					step={ attributes.step || 1 }
				/> }
			</FieldWrapper>
		</div>,
	];
}
