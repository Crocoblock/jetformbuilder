import InputData from './InputData';
import NumberStepper from './NumberStepper';

const stepFieldsByWindow = new WeakMap();

class NativeNumberSuffixData extends InputData {
	isSupported( node ) {
		return 'number' === node.type && node.hasAttribute( 'data-jfb-number-suffix' );
	}

	setNode( number ) {
		super.setNode( number );
		const control = number.closest( '.jet-form-builder__number-control' );
		const buttons = control?.querySelector( '.jet-form-builder__number-stepper' );
		this.stepper = new NumberStepper( number, number, buttons, () => this.commitStep( number ) );
		this.needsWidthMirror = number.parentElement.classList.contains( 'jet-form-builder__number-editor--native' ) &&
			!number.ownerDocument.defaultView.CSS.supports( 'field-sizing', 'content' );
		this.syncWidth();
	}

	addListeners() {
		super.addListeners();
		this.listeners = new AbortController();
		const { signal } = this.listeners;
		const [ number ] = this.nodes;
		this.addStepperChangeListeners( number, signal );
		this.stepper.addListeners( { signal } );
		number.addEventListener( 'keydown', event => {
			if ( 'any' === number.step.toLowerCase() ) {
				this.stepper.handleKeyDown( event );
			}
		}, { signal } );
		this.stepper.sync();
		this.observer = new MutationObserver( () => this.stepper.sync() );
		this.observer.observe( number, { attributeFilter: [ 'disabled', 'readonly' ] } );

		if ( this.needsWidthMirror ) {
			number.form?.addEventListener( 'reset', event => {
				setTimeout( () => {
					if ( !event.defaultPrevented && !signal.aborted ) {
						this.syncWidth();
					}
				}, 0 );
			}, { signal } );
		}
	}

	addStepperChangeListeners( number, signal ) {
		const clearStepChange = () => {
			this.stepChangeValue = undefined;
		};
		number.addEventListener( 'focus', clearStepChange, { signal } );
		number.addEventListener( 'input', clearStepChange, { capture: true, signal } );

		// A pending manual edit can also emit a native change when focus leaves.
		// Capture it before form-level listeners receive the duplicate.
		const view = number.ownerDocument.defaultView;
		let fields = stepFieldsByWindow.get( view );
		if ( !fields ) {
			fields = new WeakMap();
			stepFieldsByWindow.set( view, fields );
			view.addEventListener( 'change', event => {
				if ( event.isTrusted ) {
					fields.get( event.target )?.( event );
				}
			}, { capture: true } );
		}
		const onNativeChange = event => {
			if ( this.stepChangeValue === number.value ) {
				event.stopImmediatePropagation();
			} else if ( this.stepper.press ) {
				this.stepChangeValue = number.value;
			}
		};
		fields.set( number, onNativeChange );
		signal.addEventListener( 'abort', () => fields.delete( number ), { once: true } );
	}

	commitStep( number ) {
		if ( this.stepChangeValue !== number.value ) {
			this.stepChangeValue = number.value;
			number.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	}

	onChange( previous ) {
		super.onChange( previous );
		this.syncWidth();
		this.stepper.sync();
	}

	syncWidth() {
		const [ number ] = this.nodes;
		if ( this.needsWidthMirror ) {
			number.parentElement.dataset.jfbNumberWidth = number.value || number.placeholder;
		}
	}

	onRemove() {
		this.stepper.destroy();
		this.observer?.disconnect();
		this.listeners?.abort();
		super.onRemove();
	}
}

export default NativeNumberSuffixData;
