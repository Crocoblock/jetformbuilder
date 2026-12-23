/**
 * The HTML parser repeats formatting elements that were left open before the
 * form (<b ...> without </b>) inside the form, with all their attributes.
 * Page content can be written by a visitor, so such a copy must not be taken
 * for a field, a wrapper, a condition or a macro of the form.
 *
 * Only these elements are repeated by the parser.
 *
 * @see https://html.spec.whatwg.org/multipage/parsing.html#the-list-of-active-formatting-elements
 */
const FORMATTING_TAGS = [
	'a', 'b', 'big', 'code', 'em', 'font', 'i', 'nobr', 's', 'small',
	'strike', 'strong', 'tt', 'u',
].join( ',' );

/**
 * The server prints this field at the very start of every form, outside of the
 * content the author can edit.
 */
const FIRST_FIELD = 'input[name="_jet_engine_booking_form_id"]';

/**
 * Controls of a form shadow its own properties: with a field named "matches"
 * form.matches is that field. So methods of the form are taken from here.
 */
const { closest, querySelector, querySelectorAll } = window.Element.prototype;

const PLUGIN_CLASS = /^(jet-form-builder|jet-fb-|jfb[-_])/;

const isPluginClass = name => PLUGIN_CLASS.test( name );

/**
 * Attributes the form scripts act on, the same list as in
 * Tools::remove_script_attributes(). Other data-* attributes belong to the
 * site (data-bs-toggle, data-src...) and are kept.
 */
const PLUGIN_ATTR = /^data-(jfb|validation-|(value|formula|dynamic-value|field-name|switch-on)$)/;

/**
 * Makes the element a field or a condition by itself. Macros are not here:
 * they only print field values.
 */
const ACTIVE_ATTR = /^data-jfb-(?!macro|observed)/;

const isInstruction = ( { name, value } ) => (
	PLUGIN_ATTR.test( name ) ||
	value.includes( 'JFB_FIELD::' ) ||
	( 'class' === name && value.split( /\s+/ ).some( isPluginClass ) )
);

const getInstructions = node => [ ...node.attributes ].filter( isInstruction );

/**
 * What an element has to wrap to break the form: a repeater class hides these
 * from the form, a macro replaces them.
 */
const CONTROLS = '[data-jfb-sync], input, select, textarea, button';

/**
 * Whether the form scripts can run code from the element: it is a field or a
 * condition, or a wrapper found by its class that holds settings. A data-value
 * without them does nothing.
 *
 * @param {Attr[]} instructions
 * @return {boolean}
 */
function isActive( instructions ) {
	const names = instructions.map( ( { name } ) => name );

	return names.some( name => ACTIVE_ATTR.test( name ) ) || (
		names.includes( 'class' ) &&
		names.some( name => PLUGIN_ATTR.test( name ) && !name.startsWith( 'data-jfb' ) )
	);
}

/**
 * All attributes of the element.
 *
 * @param {Element} node
 * @return {string}
 */
function getFullSignature( node ) {
	return JSON.stringify( [
		node.localName,
		...[ ...node.attributes ].map( ( { name, value } ) => [ name, value ] ).sort(),
	] );
}

/**
 * Only the instructions of the element.
 *
 * @param {Element} node
 * @param {Attr[]}  instructions
 * @return {string}
 */
function getInstructionsSignature( node, instructions ) {
	return JSON.stringify( [
		node.localName,
		...instructions.map( ( { name, value } ) => [
			name,
			'class' === name
			? value.split( /\s+/ ).filter( isPluginClass ).sort().join( ' ' )
			: value,
		] ).sort(),
	] );
}

/**
 * The parser reopens every element left open before the form as soon as it
 * meets the first <input>, so all of them wrap the first field of the form.
 * Nothing written by the form author can wrap it. Elements around the form
 * itself are included: the parser can move them inside later.
 *
 * @param {HTMLFormElement} form
 * @return {{full: Set<string>, instructions: Set<string>}}
 */
function getForeignSignatures( form ) {
	const foreign = { full: new Set(), instructions: new Set() };

	// closest() passes through the form without reading its properties.
	let node = closest.call(
		querySelector.call( form, FIRST_FIELD ) ?? form,
		FORMATTING_TAGS,
	);

	while ( node ) {
		const instructions = getInstructions( node );

		if ( instructions.length ) {
			foreign.full.add( getFullSignature( node ) );
			foreign.instructions.add( getInstructionsSignature( node, instructions ) );
		}

		const parent = node.parentElement;

		node = parent && closest.call( parent, FORMATTING_TAGS );
	}

	return foreign;
}

/**
 * An element of the form author can have the same macro, class or data-value
 * as a foreign one, so all attributes are compared. Only the instructions are
 * compared when the element can run code or wraps controls of the form: the
 * site can change copies one by one before the form starts (a gallery that
 * numbers its links), and a changed copy must still be found.
 *
 * @param {Element}                                        node
 * @param {{full: Set<string>, instructions: Set<string>}} foreign
 * @return {boolean}
 */
function isCopy( node, foreign ) {
	const instructions = getInstructions( node );

	if ( !instructions.length ) {
		return false;
	}

	return isActive( instructions ) || node.querySelector( CONTROLS )
	       ? foreign.instructions.has( getInstructionsSignature( node, instructions ) )
	       : foreign.full.has( getFullSignature( node ) );
}

function removeInstructions( node ) {
	for ( const attr of [ ...node.attributes ] ) {
		if ( 'class' !== attr.name && isInstruction( attr ) ) {
			node.removeAttribute( attr.name );
		}
	}

	node.classList.remove( ...[ ...node.classList ].filter( isPluginClass ) );
}

/**
 * @param {HTMLFormElement} form
 */
function cleanForeignElements( form ) {
	const foreign = getForeignSignatures( form );

	if ( !foreign.full.size ) {
		return;
	}

	for ( const node of querySelectorAll.call( form, FORMATTING_TAGS ) ) {
		if ( isCopy( node, foreign ) ) {
			removeInstructions( node );
		}
	}
}

export default cleanForeignElements;
