import { groupNumberEntry } from '../../../shared/numberFormat';

export function removeGrouping( text, separator ) {
	if ( !separator ) {
		return text;
	}
	if ( ' ' === separator ) {
		return text.replace( /[ \u00a0\u202f]/g, '' );
	}
	return text.replaceAll( separator, '' );
}

export function groupedSelection( plain, position, thousands ) {
	if ( !thousands ) {
		return { value: plain, position };
	}
	const value = groupNumberEntry( plain, thousands );
	let offset = 0;
	for ( let index = 0; index < position; index += 1 ) {
		if ( value[ offset ] === thousands ) {
			offset += 1;
		}
		offset += 1;
	}

	return { value, position: offset };
}

export function getFormattedEdit( display, type, text, thousands, formattedText ) {
	const { value, selectionStart: start, selectionEnd: end } = display;
	const collapsed = start === end;
	const backspace = 'deleteContentBackward' === type && collapsed;
	const forward = 'deleteContentForward' === type && collapsed;
	const wordDeletion = 'deleteWordBackward' === type || 'deleteWordForward' === type;
	let left = removeGrouping( value.slice( 0, start ), thousands );
	let right = removeGrouping( value.slice( end ), thousands );
	if ( collapsed && wordDeletion ) {
		// Work in the editable number so a grouping mark does not split its digits into words.
		if ( 'deleteWordBackward' === type ) {
			left = left.replace( /\d+$|\D+$/, '' );
		} else {
			right = right.replace( /^\d+|^\D+/, '' );
		}
	}
	const previous = backspace ? left.slice( 0, -1 ) : left;
	const next = forward ? right.slice( 1 ) : right;
	const inserted = removeGrouping( formattedText, thousands );
	const edit = groupedSelection( previous + inserted + next, previous.length + inserted.length, thousands );
	const nativeStart = backspace ? Math.max( 0, start - 1 ) : start;
	const nativeEnd = forward ? end + 1 : end;
	const nativeValue = value.slice( 0, nativeStart ) + text + value.slice( nativeEnd );

	if ( wordDeletion ) {
		return edit.value === value ? null : edit;
	}
	return edit.value === nativeValue ? null : edit;
}

export function getReplacementRange( before, after ) {
	let start = 0;
	let end = before.length;
	let newEnd = after.length;
	while ( start < end && start < newEnd && before[ start ] === after[ start ] ) {
		start += 1;
	}
	while ( end > start && newEnd > start && before[ end - 1 ] === after[ newEnd - 1 ] ) {
		end -= 1;
		newEnd -= 1;
	}

	return { start, end, text: after.slice( start, newEnd ) };
}
