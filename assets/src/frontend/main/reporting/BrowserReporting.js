import ReportingInterface from './ReportingInterface';
import { allRejected } from '../functions';
import { createDefaultRestrictions } from './functions';

function BrowserReporting() {
	ReportingInterface.call( this );

	this.isSupported = function () {
		return true;
	};

	this.reportRaw   = function () {
	};
	this.reportFirst = function () {
		const node = this.getNode();

		if ( node.willValidate && !node.validity.valid ) {
			const { top, bottom } = node.getBoundingClientRect();
			const { innerHeight } = node.ownerDocument.defaultView;

			// Smooth scrolling can dismiss the native tooltip before the field comes into view.
			node.scrollIntoView( {
				behavior: 'instant',
				block: top < 0 || bottom > innerHeight ? 'center' : 'nearest',
				inline: 'nearest',
			} );
		}
		node.reportValidity();
	};

	this.setRestrictions  = function () {
		const [ node ] = this.input.nodes;

		createDefaultRestrictions( this, node );
	};
	this.clearReport      = function () {
		// browser automatically hide tooltip messages
	};
	this.validateOnChange = function () {
		this.getErrors().then( errors => {
			this.validityState.current = !Boolean( errors.length );

			if ( !errors.length ) {
				this.clearReport();
			}
		} ).catch( () => {} );
	};

	this.getErrorsRaw = async function ( promises ) {
		const errors   = await allRejected( promises );
		this.valuePrev = this.input.getValue();

		return errors;
	};

	this.validateOnChangeState = function () {
		return this.validate();
	};

	this.hasAutoScroll = function () {
		return this.input.hasAutoScroll();
	};

	/**
	 * @return {HTMLInputElement|HTMLElement}
	 */
	this.getNode = function () {
		return this.input.getReportingNode();
	};
}

BrowserReporting.prototype = Object.create( ReportingInterface.prototype );

export default BrowserReporting;
