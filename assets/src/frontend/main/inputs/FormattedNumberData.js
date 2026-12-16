import { __ } from '@wordpress/i18n';
import { formatNumber, parseNumber } from '../../../shared/numberFormat';
import CalculatedFormula from '../calc.module/CalculatedFormula';
import { escapeHtml } from '../html.macro/escapeHtml';
import BrowserReporting from '../reporting/BrowserReporting';
import Restriction from '../reporting/restrictions/Restriction';
import { STRICT_MODE } from '../signals/BaseSignal';
import InputData from './InputData';
import { getFormattedEdit, getReplacementRange, groupedSelection, removeGrouping } from './numberEntry';
import NumberStepper from './NumberStepper';

class FormattedNumberRestriction extends Restriction {
	isServerSide() {
		return false;
	}

	validate() {
		const [ number ] = this.reporting.input.nodes;

		return !number.willValidate || !number.validity.customError;
	}

	getMessage() {
		const { input } = this.reporting;
		const message = input.nodes[ 0 ].validationMessage;
		return escapeHtml( message === input.formatError ? input.getFormatMessage() : message );
	}
}

class FormattedNumberData extends InputData {
	isSupported( node ) {
		return 'number' === node.type && !node.hidden &&
			node.hasAttribute( 'data-jfb-number-decimal' );
	}

	setNode( number ) {
		super.setNode( number );
		this.decimal = number.dataset.jfbNumberDecimal;
		this.thousands = number.dataset.jfbNumberThousands || '';
		const alternate = ',' === this.decimal ? '.' : ',';
		// A separator configured for grouping always keeps that meaning.
		this.alternateDecimal = alternate === this.thousands ? '' : alternate;
		this.entryCharacters = new Set( '0123456789+-' + this.decimal + this.alternateDecimal + this.thousands +
			( ' ' === this.thousands ? '\u00a0\u202f' : '' ) );
		this.lastEntry = '';
		this.clearEntryHistory();
		this.lastCommittedValue = number.value;
		this.inlineSuffix = number.parentElement.classList.contains( 'jet-form-builder__number-control--inline-suffix' );
		this.display = this.createDisplay( number );
		const buttons = number.parentElement.querySelector( '.jet-form-builder__number-stepper' );
		this.stepper = new NumberStepper(
			number,
			this.display,
			buttons,
			() => this.dispatchNumberChange(),
			value => formatNumber( value, this.decimal, this.thousands ),
		);
		this.description = number.getAttribute( 'aria-describedby' );
	}

	createDisplay( number ) {
		const { ownerDocument } = number;
		const display = ownerDocument.createElement( 'input' );
		display.type = 'text';
		display.inputMode = 'decimal';
		display.dataset.jfbNumberDisplay = '';
		display.setAttribute( 'role', 'spinbutton' );
		// Only the numeric input should be returned for the field's name in form.elements.
		display.setAttribute( 'form', '' );

		for ( const attr of [
			'class', 'placeholder', 'title', 'autocomplete', 'dir',
			'aria-label', 'aria-labelledby', 'aria-description', 'tabindex',
		] ) {
			if ( number.hasAttribute( attr ) ) {
				display.setAttribute( attr, number.getAttribute( attr ) );
			}
		}

		// Keep the public ID and name on the numeric input for delegated events.
		this.labels = [];
		if ( number.id ) {
			const base = number.id + '__display';
			let id = base;
			let suffix = 2;
			while ( ownerDocument.getElementById( id ) ) {
				id = base + '_' + suffix;
				suffix += 1;
			}
			display.id = id;
			this.labels = [ ...number.labels ].filter( label => label.htmlFor === number.id );
			for ( const label of this.labels ) {
				label.htmlFor = id;
			}
		}
		// A separate preview can reliably show ellipsis when the value is too wide.
		this.editor = ownerDocument.createElement( 'div' );
		this.editor.className = 'jet-form-builder__number-editor';
		this.formattedValue = ownerDocument.createElement( 'span' );
		this.formattedValue.hidden = true;
		this.formattedValue.setAttribute( 'aria-hidden', 'true' );
		this.editor.append( display, this.formattedValue );
		number.hidden = true;
		number.after( this.editor );

		return display;
	}

	onObserve() {
		super.onObserve();

		// Malformed text has an empty native value, so check syntax before required.
		if ( ! ( this.reporting instanceof BrowserReporting ) ) {
			const syntax = new FormattedNumberRestriction();
			syntax.setReporting( this.reporting );
			this.reporting.restrictions.unshift( syntax );
		}
	}

	addListeners() {
		super.addListeners();
		const [ number ] = this.nodes;
		const { display } = this;
		this.listeners = new AbortController();
		const options = { signal: this.listeners.signal };

		this.addDisplayEditingListeners( options );
		display.addEventListener( 'keydown', event => this.onKeyDown( event ), options );
		number.form?.addEventListener( 'reset', event => {
			// The browser restores the native value after dispatching reset.
			setTimeout( () => {
				if ( !event.defaultPrevented && !options.signal.aborted && number.isConnected ) {
					this.lastCommittedValue = number.value;
					this.value.current = number.value;
					this.silenceNotify();
				}
			}, 0 );
		}, options );

		this.stepper.addListeners( options );
		this.observeNativeState( number );
	}

	addDisplayEditingListeners( options ) {
		const { display } = this;
		display.addEventListener( 'beforeinput', event => this.onBeforeDisplayInput( event ), options );
		display.addEventListener( 'input', event => {
			event.stopPropagation();
			this.onDisplayInput( event );
		}, options );
		display.addEventListener( 'compositionend', event => this.onDisplayInput( event ), options );
		display.addEventListener( 'change', event => this.onDisplayChange( event ), options );

		if ( !STRICT_MODE ) {
			const field = jQuery( display );
			const onChange = event => {
				if ( !event.originalEvent ) {
					this.onDisplayChange( event );
				}
			};
			field.on( 'change', onChange );
			options.signal.addEventListener( 'abort', () => field.off( 'change', onChange ), { once: true } );
		}
	}

	onBeforeDisplayInput( event ) {
		if ( event.isComposing || this.replacingEntry ) {
			return;
		}

		const text = event.data ?? event.dataTransfer?.getData( 'text/plain' );
		if ( text && !this.acceptsCharacters( text ) ) {
			event.preventDefault();
			return;
		}

		if ( !event.cancelable ) {
			return;
		}

		const { display, thousands } = this;
		const { inputType } = event;
		const inserts = [ 'insertText', 'insertFromPaste' ].includes( inputType ) && 'string' === typeof text;
		const entry = text ?? '';
		const formattedText = this.normalizeDecimal( 'insertFromPaste' === inputType ? entry.trim() : entry );
		if ( !thousands && ( !inserts || formattedText === text ) ) {
			return;
		}
		const grouped = display.value !== removeGrouping( display.value, thousands );
		const deletes = [ 'deleteContentBackward', 'deleteContentForward', 'deleteByCut' ].includes( inputType ) ||
			( grouped && [ 'deleteWordBackward', 'deleteWordForward' ].includes( inputType ) );
		if ( !inserts && !deletes ) {
			return;
		}

		// Preserve malformed pasted or manually entered groups for format validation.
		if ( ( text && text !== removeGrouping( text, thousands ) && null === this.parseEntry( text ) ) ||
			( grouped && null === this.parseEntry( display.value ) ) ) {
			return;
		}

		const edit = getFormattedEdit( display, inputType, entry, thousands, formattedText );
		if ( edit ) {
			event.preventDefault();
			this.applyFormattedEdit( edit, true );
		}
	}

	onDisplayInput( event ) {
		if ( this.replacingEntry ) {
			return;
		}
		if ( event.isComposing ) {
			if ( this.inlineSuffix ) {
				this.editor.dataset.jfbNumberWidth = this.display.value || this.display.placeholder;
			}
			return;
		}

		const type = event.inputType ?? event.type;
		if ( 'historyUndo' === type || 'historyRedo' === type ) {
			this.restoreEntryHistory( type );
			this.updateNumber();
			return;
		}
		this.updateDisplayEntry( type, event.data ?? event.dataTransfer?.getData( 'text/plain' ) );
	}

	onDisplayChange( event ) {
		event.stopPropagation();
		if ( this.display.value !== this.lastEntry ) {
			this.updateDisplayEntry();
		}

		if ( !this.stepper.press && this.nodes[ 0 ].value !== this.lastCommittedValue ) {
			this.dispatchNumberChange();
		}
	}

	dispatchNumberChange() {
		const [ number ] = this.nodes;
		this.lastCommittedValue = number.value;
		number.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	observeNativeState( number ) {
		const constraints = [ 'min', 'max', 'step', 'required', 'disabled', 'readonly' ];
		this.observer = new MutationObserver( records => {
			this.syncDisplayState();

			if ( records.some( record => constraints.includes( record.attributeName ) ) ) {
				this.reporting.valuePrev = undefined;
				this.debouncedReport();
			}
		} );
		this.observer.observe( number, {
			attributeFilter: [ ...constraints, 'aria-invalid', 'aria-describedby' ],
		} );
	}

	acceptsCharacters( text ) {
		return [ ...text.trim() ].every( char => this.entryCharacters.has( char ) );
	}

	normalizeDecimal( entry ) {
		return this.alternateDecimal ? entry.replaceAll( this.alternateDecimal, this.decimal ) : entry;
	}

	parseEntry( entry ) {
		return parseNumber( this.normalizeDecimal( entry ), this.decimal, this.thousands );
	}

	updateDisplayEntry( inputType, text ) {
		const { display, thousands } = this;
		const { value, selectionStart } = display;
		if ( thousands || this.alternateDecimal ) {
			const pasted = 'insertFromPaste' === inputType;
			const entry = pasted ? value.trimStart() : value;
			const normalized = this.normalizeDecimal( pasted ? entry.trimEnd() : entry );
			const position = Math.min( normalized.length, Math.max( 0, selectionStart - ( value.length - entry.length ) ) );
			const plain = removeGrouping( normalized, thousands );
			const edit = thousands && this.canRegroupEntry( value, plain, inputType, text )
				? groupedSelection( plain, removeGrouping( normalized.slice( 0, position ), thousands ).length, thousands )
				: { value: normalized, position };
			if ( edit.value !== value ) {
				this.applyFormattedEdit( edit, Boolean( inputType ) );
				return;
			}
			this.recordEntryEdit( value, null, Boolean( inputType ) );
		}

		this.updateNumber();
	}

	canRegroupEntry( value, plain, inputType, text ) {
		if ( null !== this.parseEntry( value ) ) {
			return true;
		}
		if ( null === this.parseEntry( this.lastEntry ) || null === this.parseEntry( plain ) ) {
			return false;
		}

		// Regroup only when the edit could not have introduced a new grouping mark.
		return inputType?.startsWith( 'delete' ) ||
			( ( 'compositionend' === inputType || inputType?.startsWith( 'insert' ) ) &&
				'string' === typeof text && text.length > 0 && text === removeGrouping( text, this.thousands ) );
	}

	applyFormattedEdit( { value, position }, trackEdit ) {
		const { display } = this;
		const { ownerDocument } = display;
		if ( display.value !== value ) {
			const before = {
				value: display.value,
				start: display.selectionStart,
				end: display.selectionEnd,
				direction: display.selectionDirection,
			};
			const { start, end, text } = getReplacementRange( before.value, value );
			this.replacingEntry = true;
			try {
				// Keep formatting and the typed character in a single browser undo entry.
				if ( ownerDocument.activeElement === display && ownerDocument.execCommand ) {
					display.setSelectionRange( start, end );
					ownerDocument.execCommand( text ? 'insertText' : 'delete', false, text );
				}
				if ( display.value === value ) {
					this.recordEntryEdit( value, { before, position }, trackEdit );
				} else {
					this.clearEntryHistory();
					display.value = value;
				}
			} finally {
				this.replacingEntry = false;
			}
		}
		display.setSelectionRange( position, position );
		this.updateNumber();
	}

	clearEntryHistory() {
		this.entryEdits = [];
		this.entryEditIndex = 0;
	}

	recordEntryEdit( value, formatting, trackEdit ) {
		if ( value === this.lastEntry && !formatting ) {
			return;
		}
		if ( !trackEdit ) {
			this.clearEntryHistory();
			return;
		}

		// A new edit drops the redo branch, as the browser's editor does.
		this.entryEdits.splice( this.entryEditIndex );
		this.entryEdits.push( { previous: this.lastEntry, value, formatting } );
		if ( this.entryEdits.length > 100 ) {
			this.entryEdits.shift();
		}
		this.entryEditIndex = this.entryEdits.length;
	}

	restoreEntryHistory( type ) {
		const { display, lastEntry, entryEdits, entryEditIndex } = this;
		const undo = 'historyUndo' === type;
		const startIndex = undo ? entryEditIndex - 1 : entryEditIndex;
		const edit = entryEdits[ startIndex ];
		if ( !edit || display.value === lastEntry ) {
			return;
		}
		if ( lastEntry !== ( undo ? edit.value : edit.previous ) ) {
			this.clearEntryHistory();
			return;
		}

		const { formatting } = edit;
		const intermediate = formatting && formatting.before.value !== edit.previous;
		if ( intermediate && display.value === formatting.before.value ) {
			// Composition and other non-cancelable edits can create an extra browser undo entry.
			const { ownerDocument } = display;
			if ( ownerDocument.activeElement !== display || !ownerDocument.execCommand ) {
				return;
			}
			this.replacingEntry = true;
			try {
				ownerDocument.execCommand( undo ? 'undo' : 'redo' );
			} finally {
				this.replacingEntry = false;
			}
			if ( display.value !== ( undo ? edit.previous : edit.value ) ) {
				this.clearEntryHistory();
				return;
			}
		}

		// A browser can undo several consecutive native keystrokes in one operation.
		for ( let index = startIndex; 0 <= index && index < entryEdits.length; index += undo ? -1 : 1 ) {
			const entry = entryEdits[ index ];
			if ( display.value !== ( undo ? entry.previous : entry.value ) ) {
				continue;
			}
			this.entryEditIndex = undo ? index : index + 1;
			if ( index === startIndex && formatting ) {
				if ( !undo ) {
					display.setSelectionRange( formatting.position, formatting.position );
				} else if ( !intermediate ) {
					const { start, end, direction } = formatting.before;
					display.setSelectionRange( start, end, direction );
				}
			}
			return;
		}
		this.clearEntryHistory();
	}

	updateNumber() {
		const { display } = this;
		if ( !this.acceptsCharacters( display.value ) ) {
			// Some input methods and autofill events cannot be canceled in beforeinput.
			this.clearEntryHistory();
			display.value = this.lastEntry;
			return;
		}
		this.lastEntry = display.value;

		const [ number ] = this.nodes;
		const value = this.parseEntry( display.value );
		const invalid = null === value;
		const wasInvalid = number.validity.customError;

		number.value = value ?? '';
		this.setFormatError( invalid );
		this.syncDisplayState();

		if ( wasInvalid !== invalid ) {
			this.reporting.valuePrev = undefined;
		}

		this.inDisplayInput = true;
		try {
			number.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} finally {
			this.inDisplayInput = false;
		}

		// An invalid entry can change while the reactive value stays empty.
		if ( wasInvalid !== invalid && this.reporting instanceof BrowserReporting ) {
			this.report();
		}
	}

	setFormatError( invalid ) {
		this.formatError = invalid ? this.getFormatMessage() : '';
		this.nodes[ 0 ].setCustomValidity( this.formatError );
	}

	getFormatMessage() {
		const message = this.reporting.getMessageBySlug?.( 'number_format' );
		const template = 'string' === typeof message && message.trim() ? message : __(
			'Please enter a valid number, for example %this(format_example)%.',
			'jet-form-builder',
		);

		const text = template.replaceAll(
			'%this(format_example)%',
			formatNumber( '1234.56', this.decimal, this.thousands ),
		);
		if ( !text.includes( '%' ) ) {
			return text;
		}

		const formula = new CalculatedFormula( this );
		try {
			formula.observe( text );
			return formula.mapParts( String );
		} finally {
			formula.clearWatchers();
		}
	}

	onChange( previous ) {
		const [ number ] = this.nodes;
		if ( !this.inDisplayInput ) {
			this.setFormatError( false );
		}

		super.onChange( previous );

		if ( !this.inDisplayInput ) {
			this.lastCommittedValue = number.value;
			this.renderDisplay();
			this.syncDisplayState();
		}
	}

	syncDisplayState() {
		const [ number ] = this.nodes;
		const { display } = this;
		display.required = number.required;
		display.disabled = number.disabled;
		display.readOnly = number.readOnly;
		const usesNativeValidation = this.reporting instanceof BrowserReporting;
		display.setCustomValidity( usesNativeValidation || number.validity.customError ? number.validationMessage : '' );
		this.syncValuePresentation( number );
		this.stepper.sync();

		const describedBy = [ this.description, number.getAttribute( 'aria-describedby' ) ]
			.filter( Boolean ).join( ' ' ).split( /\s+/ ).filter( Boolean );
		if ( describedBy.length ) {
			display.setAttribute( 'aria-describedby', [ ...new Set( describedBy ) ].join( ' ' ) );
		} else {
			display.removeAttribute( 'aria-describedby' );
		}

		if ( number.hasAttribute( 'aria-invalid' ) ) {
			display.setAttribute( 'aria-invalid', number.getAttribute( 'aria-invalid' ) );
		} else {
			display.removeAttribute( 'aria-invalid' );
		}
	}

	syncValuePresentation( number ) {
		const { display, formattedValue } = this;
		const formatted = formatNumber( number.value, this.decimal, this.thousands );
		if ( formattedValue.textContent !== formatted ) {
			formattedValue.textContent = formatted;
		}
		formattedValue.hidden = !formatted;
		if ( this.inlineSuffix ) {
			this.editor.dataset.jfbNumberWidth = display.value || display.placeholder;
			this.editor.dataset.jfbNumberFormatted = formatted;
		}

		for ( const [ attr, value ] of [
			[ 'aria-valuemin', formatNumber( number.min, '.' ) ],
			[ 'aria-valuemax', formatNumber( number.max, '.' ) ],
			[ 'aria-valuenow', number.value ],
			[ 'aria-valuetext', formatted ],
		] ) {
			if ( value ) {
				display.setAttribute( attr, value );
			} else {
				display.removeAttribute( attr );
			}
		}
	}

	renderDisplay() {
		const [ number ] = this.nodes;
		if ( number.validity.customError ) {
			return;
		}

		const { display } = this;
		const next = formatNumber( number.value, this.decimal, this.thousands );
		this.lastEntry = next;
		if ( next !== display.value ) {
			this.clearEntryHistory();
			display.value = next;
		}
	}

	onKeyDown( event ) {
		this.handleEnterKey( event );
		this.stepper.handleKeyDown( event );
	}

	getReobserveState() {
		return { entry: this.lastEntry, invalid: this.nodes[ 0 ].validity.customError };
	}

	restoreReobserveState( { entry, invalid } ) {
		this.lastEntry = entry;
		this.display.value = entry;
		this.setFormatError( invalid );
		this.syncDisplayState();
		if ( invalid ) {
			this.reporting.valuePrev = undefined;
			this.report();
		}
	}

	getReportingNode() {
		return this.display;
	}

	focusRaw() {
		this.display.focus( { preventScroll: true } );
	}

	onRemove() {
		this.stepper.destroy();
		this.observer?.disconnect();
		this.listeners?.abort();
		clearTimeout( this.validateTimer );
		this.abortController?.abort();

		const [ number ] = this.nodes;
		for ( const label of this.labels ) {
			if ( label.htmlFor === this.display.id ) {
				label.htmlFor = number.id;
			}
		}
		number.hidden = false;
		number.setCustomValidity( '' );
		this.editor.remove();
	}
}

export default FormattedNumberData;
