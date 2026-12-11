import { useEffect, useRef, useState } from '@wordpress/element';

const {
	BaseControl,
	Button,
} = wp.components;

const { __ } = wp.i18n;

const { useMetaState } = JetFBHooks;

const CONTROL_CLASS = 'jet-fb-message-control';

function insertStyles() {
	const styleId = 'jet-fb-message-control-styles';

	if (document.getElementById(styleId)) {
		return;
	}

	const style = document.createElement('style');

	style.id = styleId;
	style.innerHTML = `
		.${CONTROL_CLASS} {
			position: relative;
			width: 100%;
		}

		.${CONTROL_CLASS}__input {
			width: 100%;
			padding-right: 34px !important;
		}

		.${CONTROL_CLASS}__macro {
			position: absolute;
			right: 4px;
			top: 50%;
			transform: translateY(-50%);
			min-width: 28px;
			width: 28px;
			height: 28px;
			padding: 0;
			display: flex;
			align-items: center;
			justify-content: center;
			z-index: 2;
		}

		.${CONTROL_CLASS} .jet-fb-macros-inline-popover {
			width: 100%;
			z-index: 99999;
		}

		.${CONTROL_CLASS} .jet-fb-macros-inline-popover .components-popover__content {
			width: 100%;
			background: #fff;
			border: 1px solid #ddd;
			box-shadow: 0 4px 8px rgba(0, 0, 0, 0.15);
			box-sizing: border-box;
		}

		.${CONTROL_CLASS} .jet-fb-macros-inline-popover .components-panel__body {
			border: 0;
		}
	`;

	document.head.appendChild(style);
}

function insertAtCursor(input, value, insertValue) {
	if (!input) {
		return value + insertValue;
	}

	const start = input.selectionStart ?? value.length;
	const end = input.selectionEnd ?? value.length;

	return value.slice(0, start) + insertValue + value.slice(end);
}

/**
 * While the field is focused the typed text is kept in a local draft, so it is
 * never replaced by the resolved value (a text that matches a built-in one is
 * replaced by the Message Manager value when the form is rendered, not in the
 * input). The field shows the resolved value again when it loses focus.
 */
function MessageControl({ label, value, onChange, help, onReset, willYield }) {
	const inputRef = useRef(null);
	const [draft, setDraft] = useState(null);
	const [ controlElement, setControlElement ] = useState(null);
	const shown = null === draft ? value : draft;
	const MacrosFields = window?.JetFBComponents?.MacrosFields;

	useEffect(() => {
		insertStyles();
	}, []);

	return (
		<BaseControl
			label={label}
			help={null !== draft && willYield?.(draft)
				? __(
					'This text matches a built-in one and will be replaced by the value from Message Manager.',
					'jet-form-builder'
				)
				: help}
		>
			<div ref={setControlElement} className={CONTROL_CLASS}>
				<input
					ref={inputRef}
					type="text"
					className={`components-text-control__input ${CONTROL_CLASS}__input`}
					value={shown}
					onChange={event => {
						setDraft(event.target.value);
						onChange(event.target.value);
					}}
					onBlur={() => setDraft(null)}
				/>

				{MacrosFields ? (
					<MacrosFields
						withCurrent
						popoverProps={{
							inline: true,
							anchor: controlElement,
							position: undefined,
							placement: 'bottom-start',
							offset: 4,
							noArrow: true,
							variant: undefined,
							className: 'jet-fb-macros-inline-popover',
						}}
						className={`${CONTROL_CLASS}__macro`}
						onClick={macroName => {
							// offsets of the cursor refer to the text the input
							// holds, which is what the user sees
							const nextValue = insertAtCursor(
								inputRef.current,
								inputRef.current?.value ?? shown,
								macroName
							);

							onChange(nextValue);

							setTimeout(() => {
								inputRef.current?.focus();
							});
						}}
					/>
				) : null}
			</div>

			{onReset ? (
				<Button
					variant="link"
					onClick={() => {
						setDraft(null);
						onReset();
					}}
				>
					{__('Reset', 'jet-form-builder')}
				</Button>
			) : null}
		</BaseControl>
	);
}

/**
 * Stored value that the visitor will not see: it is a copy of the built-in
 * text and the site-wide default (Message Manager) replaces it.
 */
function yields(type, stored) {
	const info = (JetFormEditorData.messagesInheritance || {})[type];

	return !!info?.has_global && (info.legacy_copies || []).includes(stored);
}

function PluginMessages() {
	const [messages, setMessages] = useMetaState('_jf_messages');
	const stored = messages && 'object' === typeof messages ? messages : {};

	return <>
		{Object.entries(JetFormEditorData.messagesDefault).map(
			([type, { label, value }], id) => {
				const hasStored = 'string' === typeof stored[type];
				const hasGlobal = !!JetFormEditorData.messagesInheritance?.[type]?.has_global;
				// the form keeps its own text: it is not a copy that yields
				const hasOwn = hasStored && !yields(type, stored[type]);
				// a text equal to the current global default still belongs to
				// the form and will not follow a later change of the default
				const canReset = hasOwn && (stored[type] !== value || hasGlobal);
				const inherited = hasGlobal && !hasOwn;

				return (
					<MessageControl
						key={type + id}
						label={label}
						value={hasOwn ? stored[type] : value}
						willYield={text => yields(type, text)}
						help={inherited
							? __('Inherited from Message Manager', 'jet-form-builder')
							: undefined}
						onReset={canReset
							? () => setMessages(prev => {
								const { [type]: _removed, ...rest } = prev;

								return rest;
							})
							: undefined}
						onChange={newValue => setMessages(prev => {
							// store only explicit overrides: a value equal to
							// the inherited one (global or built-in) is dropped
							const { [type]: _removed, ...rest } = prev;

							return newValue === value ? rest : { ...rest, [type]: newValue };
						})}
					/>
				);
			},
		)}
	</>;
}

export default PluginMessages;
