/**
 * Parse a localized entry without rounding, returning null for invalid input.
 *
 * @param {string} value     The editable value.
 * @param {string} decimal   The decimal separator.
 * @param {string} thousands The optional thousands separator.
 * @return {?string} A value for the native numeric input.
 */
export function parseNumber( value, decimal, thousands = '' ) {
	const text = value.trim();
	if ( !text ) {
		return '';
	}

	const parts = text.replace( /^[+-]/, '' ).split( decimal );
	const fraction = parts[ 1 ] ?? '';
	if ( parts.length > 2 || !/^\d*$/.test( fraction ) ) {
		return null;
	}

	const digits = parseInteger( parts[ 0 ], thousands );
	if ( null === digits || ( !digits && !fraction ) ) {
		return null;
	}

	const raw = ( text.startsWith( '-' ) ? '-' : '' ) + ( digits || '0' ) +
		( fraction ? '.' + fraction : '' );

	return Number.isFinite( Number( raw ) ) ? raw : null;
}

function parseInteger( integer, thousands ) {
	if ( ' ' === thousands ) {
		integer = integer.replace( /[\u00a0\u202f]/g, ' ' );
	}

	if ( !thousands || !integer.includes( thousands ) ) {
		return /^\d*$/.test( integer ) ? integer : null;
	}

	const groups = integer.split( thousands );
	if ( !/^\d{1,3}$/.test( groups[ 0 ] ) ||
		!groups.slice( 1 ).every( group => /^\d{3}$/.test( group ) ) ) {
		return null;
	}

	return groups.join( '' );
}

/**
 * Render a native numeric value without changing its fractional precision.
 *
 * @param {string|number} value     A native numeric value.
 * @param {string}        decimal   The display decimal separator.
 * @param {string}        thousands The optional thousands separator.
 * @return {string} The localized value.
 */
export function formatNumber( value, decimal, thousands = '' ) {
	const match = /^(-?)(\d*)(?:\.(\d+))?(?:e([+-]?\d+))?$/i.exec( value ?? '' );
	if ( !match || ( !match[ 2 ] && !match[ 3 ] ) || !Number.isFinite( Number( value ) ) ) {
		return '';
	}

	const [ , sign, integer, fraction = '', exponent ] = match;
	const [ whole, decimals ] = undefined === exponent
		? [ integer || '0', fraction ]
		: expandExponent( integer, fraction, exponent, value );
	const grouped = thousands ? groupDigits( whole, thousands ) : whole;

	return sign + grouped + ( decimals ? decimal + decimals : '' );
}

function groupDigits( digits, separator ) {
	const firstGroup = digits.length % 3 || 3;
	return digits.slice( 0, firstGroup ) + digits.slice( firstGroup ).replace( /\d{3}/g, group => separator + group );
}

export function groupNumberEntry( entry, separator ) {
	// Keep the sign and decimal marker the user typed, even in a partial entry.
	return entry.replace( /^([+-]?)(\d+)/, ( match, sign, digits ) => sign + groupDigits( digits, separator ) );
}

function expandExponent( integer, fraction, exponent, value ) {
	// Bound allocation when a native number underflows or has a zero mantissa.
	if ( 0 === Number( value ) ) {
		return [ '0', '' ];
	}

	const digits = integer + fraction;
	const position = integer.length + Number( exponent );
	if ( position <= 0 ) {
		return [ '0', '0'.repeat( -position ) + digits ];
	}

	return [
		digits.slice( 0, position ).padEnd( position, '0' ),
		digits.slice( position ),
	];
}
