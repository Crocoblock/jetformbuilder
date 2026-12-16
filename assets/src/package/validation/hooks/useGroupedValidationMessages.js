import ValidationMessages from '../classes/ValidationMessages';

const { messages } = window.jetFormValidation;
const { useState } = wp.element;

const sorted = [ ...messages ].sort( ( prev, next ) => {
	return prev.supported.length - next.supported.length;
} );

// Keep the format message next to the numeric limits in the form dialog.
const formatIndex = sorted.findIndex( ( { id } ) => 'number_format' === id );
if ( -1 !== formatIndex ) {
	const [ format ] = sorted.splice( formatIndex, 1 );
	const maxIndex = sorted.findIndex( ( { id } ) => 'number_max' === id );
	sorted.splice( -1 === maxIndex ? formatIndex : maxIndex + 1, 0, format );
}

function getGroupedMessages() {
	const groups = new ValidationMessages();

	for ( const message of sorted ) {
		groups.push( message );
	}

	return groups.items;
}

function useGroupedValidationMessages() {
	const [ messagesState ] = useState( getGroupedMessages );

	return messagesState;
}

export default useGroupedValidationMessages;
