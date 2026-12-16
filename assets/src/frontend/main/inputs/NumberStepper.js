const STEP_REPEAT_DELAY = 250;
const STEP_REPEAT_INTERVAL = 50;

class NumberStepper {
	constructor( number, display, element, commit, formatStepValue ) {
		this.number = number;
		this.display = display;
		this.element = element;
		this.commit = commit;
		this.formatStepValue = formatStepValue;
		this.setTarget( display.id );
	}

	addListeners( options ) {
		this.display.addEventListener( 'blur', () => this.stopPress(), options );
		this.element?.addEventListener( 'pointerdown', event => {
			const button = event.target.closest( '[data-jfb-number-step]' );
			if ( button ) {
				this.startPress( event, button );
			}
		}, options );
		this.element?.addEventListener( 'click', event => {
			const button = event.target.closest( '[data-jfb-number-step]' );
			// Pointer activation already stepped on pointerdown.
			if ( button && 0 === event.detail ) {
				const { ownerDocument } = button;
				const restoreFocus = ownerDocument.activeElement === button && this.canStep();
				if ( restoreFocus ) {
					this.display.focus( { preventScroll: true } );
				}
				this.stepAndCommit( 'up' === button.dataset.jfbNumberStep );
				if ( restoreFocus && ownerDocument.activeElement === this.display && button.isConnected && !button.disabled ) {
					button.focus( { preventScroll: true } );
				}
			}
		}, options );
	}

	startPress( event, button ) {
		if ( !event.isPrimary || 0 !== event.button || this.press || !this.canStep() ) {
			return;
		}
		event.preventDefault();
		this.display.focus( { preventScroll: true } );

		const controller = new AbortController();
		const { signal } = controller;
		const { pointerId } = event;
		const press = { controller, timer: null, startValue: this.number.value };
		this.press = press;

		const stop = () => this.stopPress();
		const stopForPointer = current => {
			if ( current.pointerId === pointerId ) {
				stop();
			}
		};
		const { ownerDocument } = button;
		const view = ownerDocument.defaultView;
		view.addEventListener( 'pointerup', stopForPointer, { signal, capture: true } );
		view.addEventListener( 'pointercancel', stopForPointer, { signal, capture: true } );
		view.addEventListener( 'blur', stop, { signal } );
		button.addEventListener( 'pointerleave', stopForPointer, { signal } );
		button.addEventListener( 'lostpointercapture', stopForPointer, { signal } );
		// Touch and pen can capture the pointer while it moves away.
		button.addEventListener( 'pointermove', current => {
			const bounds = button.getBoundingClientRect();
			if ( current.clientX < bounds.left || current.clientX >= bounds.right ||
				current.clientY < bounds.top || current.clientY >= bounds.bottom ) {
				stopForPointer( current );
			}
		}, { signal } );
		ownerDocument.addEventListener( 'visibilitychange', () => {
			if ( ownerDocument.hidden ) {
				stop();
			}
		}, { signal } );

		this.repeatPress( press, 'up' === button.dataset.jfbNumberStep, STEP_REPEAT_DELAY );
	}

	repeatPress( press, increase, delay ) {
		const { signal } = press.controller;
		if ( signal.aborted ) {
			return;
		}
		if ( !this.display.isConnected ) {
			this.stopPress();
			return;
		}
		if ( this.step( increase ) && !signal.aborted ) {
			press.timer = setTimeout( () => this.repeatPress( press, increase, STEP_REPEAT_INTERVAL ), delay );
		}
	}

	stopPress() {
		const press = this.press;
		if ( !press ) {
			return;
		}
		this.press = null;
		clearTimeout( press.timer );
		press.controller.abort();

		if ( this.number.value !== press.startValue ) {
			this.commit();
		}
	}

	stepAndCommit( increase ) {
		if ( this.step( increase ) ) {
			this.commit();
		}
	}

	handleKeyDown( event ) {
		if ( 'ArrowUp' !== event.key && 'ArrowDown' !== event.key ) {
			return;
		}
		const nativeInput = this.display === this.number;
		if ( event.defaultPrevented || event.isComposing || event.altKey || event.ctrlKey ||
			event.metaKey || event.shiftKey || ( !nativeInput && !this.canStep() ) ) {
			return;
		}

		event.preventDefault();
		this.stepAndCommit( 'ArrowUp' === event.key );
	}

	canStep() {
		const { number } = this;
		return !number.readOnly && number.willValidate && !number.validity.customError;
	}

	setTarget( id ) {
		for ( const button of this.element?.children ?? [] ) {
			button.setAttribute( 'aria-controls', id );
		}
	}

	sync() {
		if ( !this.element ) {
			return;
		}
		this.element.hidden = false;
		const enabled = this.canStep();
		if ( !enabled ) {
			this.stopPress();
		}
		for ( const button of this.element.children ) {
			button.disabled = !enabled;
		}
	}

	step( increase ) {
		if ( !this.canStep() ) {
			return false;
		}
		const { number } = this;
		const target = number.cloneNode();
		target.value = number.value;
		if ( !this.updateStepValue( target, increase ) ) {
			return false;
		}
		const entry = this.formatStepValue?.( target.value ) ?? target.value;
		if ( this.insertNativeEdit( entry ) ) {
			return true;
		}

		number.value = target.value;
		number.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		return true;
	}

	insertNativeEdit( value ) {
		const { display } = this;
		const { ownerDocument } = display;
		if ( ownerDocument.activeElement !== display || !ownerDocument.execCommand ) {
			return false;
		}
		// Use the browser's editor so the step can be undone.
		display.select();
		return ownerDocument.execCommand( 'insertText', false, value ) && display.value === value;
	}

	updateStepValue( number, increase ) {
		const { value: previous, valueAsNumber: previousNumber, validity } = number;
		if ( validity.rangeUnderflow || validity.rangeOverflow ) {
			if ( increase ? validity.rangeOverflow : validity.rangeUnderflow ) {
				return false;
			}
			this.stepToBoundary( number, increase );
		} else if ( !this.stepEmptyToBoundary( number, increase ) ) {
			if ( 'any' === number.step.toLowerCase() ) {
				this.stepAny( number, increase );
			} else {
				this.stepFixed( number, increase );
			}
		}
		if ( number.value === previous ) {
			return false;
		}
		const nextNumber = number.valueAsNumber;
		const movesInDirection = increase ? nextNumber > previousNumber : nextNumber < previousNumber;
		if ( !number.value || validity.rangeUnderflow || validity.rangeOverflow || validity.stepMismatch ||
			( previous && !movesInDirection ) ) {
			number.value = previous;
			return false;
		}

		return true;
	}

	stepEmptyToBoundary( number, increase ) {
		const limit = Number( increase ? number.min : number.max );
		if ( number.value || ! ( increase ? limit > 0 : limit < 0 ) ) {
			return false;
		}

		// Starting from zero outside the range, move to its first allowed value.
		this.stepToBoundary( number, increase );
		return '' !== number.value;
	}

	stepToBoundary( number, increase ) {
		number.value = increase ? number.min : number.max;
		if ( number.validity.stepMismatch ) {
			// When the boundary falls between two steps, snap toward the inside of the range.
			number[ increase ? 'stepUp' : 'stepDown' ]();
		}
	}

	stepFixed( number, increase ) {
		const { valueAsNumber: previous, validity } = number;
		const offStep = validity.stepMismatch;
		const method = increase ? 'stepUp' : 'stepDown';
		number[ method ]();

		// WebKit can snap an off-step value to the nearest step in the opposite direction.
		const next = number.valueAsNumber;
		if ( offStep && !validity.stepMismatch && ( increase ? next < previous : next > previous ) ) {
			number[ method ]();
		}
	}

	stepAny( number, increase ) {
		const probe = number.ownerDocument.createElement( 'input' );
		probe.type = 'number';
		probe.step = '1';
		// Use the current value as the step base to preserve its fractional part.
		probe.defaultValue = number.value;
		probe[ increase ? 'stepUp' : 'stepDown' ]();

		probe.min = number.min;
		probe.max = number.max;
		if ( probe.validity.rangeUnderflow ) {
			probe.value = probe.min;
		} else if ( probe.validity.rangeOverflow ) {
			probe.value = probe.max;
			// Use the field's step base to align a maximum crossed by a whole step.
			probe.defaultValue = number.defaultValue;
			if ( number.value && probe.validity.stepMismatch ) {
				probe.stepDown();
			}
		}
		number.value = probe.value;
	}

	destroy() {
		this.stopPress();
		if ( this.element ) {
			this.element.hidden = true;
			this.setTarget( this.number.id );
		}
	}
}

export default NumberStepper;
