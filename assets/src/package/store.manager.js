import gateways from './gateways/store';
import eventsStore from './events/store';
import blockConditions from './block-conditions/store';
import macros from './macros.button/store';
import validation from './validation/store';
import fields from './blocks/store';
import './migrations/migrate.gateways.settings';

const {
	      register,
	      dispatch,
      } = wp.data;
const {
	      addAction,
      } = wp.hooks;

const stores = [
	gateways,
	eventsStore,
	blockConditions,
	macros,
	validation,
	fields,
];

stores.forEach( register );

dispatch( 'jet-forms/events' ).register( window.jetFormEvents.types );
dispatch( 'jet-forms/events' ).lockActions();
dispatch( 'jet-forms/validation' ).register( window.jetFormValidation );

addAction(
	'jet.fb.change.blockConditions.renderState',
	'jet-form-builder/events',
	function ( states ) {
		dispatch( 'jet-forms/events' ).clearDynamicEvents();

		// Keep built-in help when a saved custom state has the same value.
		const helpByState = new Map(
			states.filter( ( { help } ) => help ).
				map( ( { value, help } ) => [ value, help ] ),
		);

		const events = states.map( ( { value } ) => {
			const help = helpByState.get( value ) ?? '';
			value      = 'ON.' + value;

			return { value, label: value, help, isDynamic: true };
		} );

		dispatch( 'jet-forms/events' ).register( events );
	},
);

dispatch( 'jet-forms/block-conditions' ).register(
	window.jetFormBlockConditions,
);
