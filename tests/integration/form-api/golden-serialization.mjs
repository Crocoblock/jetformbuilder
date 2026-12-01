/**
 * Checks Form API markup against the real Gutenberg parser/validator/serializer.
 *
 * Usage: node tests/integration/form-api/golden-serialization.mjs /path/to/fixtures.json
 *
 * For each fixture: the block editor must parse it as valid, read back exactly the planned
 * attributes, and re-serialize it to the same bytes (what the editor would save).
 * Leaf JFB fields are dynamic (no save()); containers use their real save() from the repo.
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { createRequire } from 'node:module';
import { Window } from 'happy-dom';

const require = createRequire( import.meta.url );
const root = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '../../..' );
const fixturesPath = process.argv[ 2 ];

if ( ! fixturesPath ) {
	console.error( 'Pass the fixtures JSON exported by export-fixtures.php.' );
	process.exit( 1 );
}

const win = new Window();
for ( const key of [ 'window', 'document', 'navigator', 'HTMLElement', 'Node', 'MutationObserver', 'DOMParser' ] ) {
	Object.defineProperty( globalThis, key, { value: win[ key ] ?? win, writable: true, configurable: true } );
}
globalThis.fetch = () => {
	throw new Error( 'Network access is not allowed in serialization checks.' );
};

const blocks = await import( '@wordpress/blocks' );
const library = await import( '@wordpress/block-library' );
const blockEditor = await import( '@wordpress/block-editor' );
const element = await import( '@wordpress/element' );
globalThis.wp = { blocks, blockEditor, element };
const babel = require( '@babel/core' );

library.registerCoreBlocks();

const containerSaves = {
	'jet-forms/repeater-field': 'modules/blocks-v2/repeater-field/assets/src/editor/block/save.js',
	'jet-forms/conditional-block': 'assets/src/editor/blocks/conditional-block/save.js',
};

async function loadSave( relativePath ) {
	const code = babel.transformSync( fs.readFileSync( path.join( root, relativePath ), 'utf8' ), {
		configFile: false,
		babelrc: false,
		plugins: [ [ require.resolve( '@babel/plugin-transform-react-jsx' ), { pragma: 'wp.element.createElement', pragmaFrag: 'wp.element.Fragment' } ] ],
	} ).code;

	return ( await import( `data:text/javascript;base64,${ Buffer.from( code ).toString( 'base64' ) }` ) ).default;
}

const fixtures = JSON.parse( fs.readFileSync( fixturesPath, 'utf8' ) );

for ( const [ name, attributes ] of Object.entries( fixtures.schemas ) ) {
	const settings = {
		title: name,
		category: 'common',
		attributes,
		edit: () => null,
		save: containerSaves[ name ] ? await loadSave( containerSaves[ name ] ) : () => null,
	};
	blocks.registerBlockType( name, settings );
}

let checks = 0;
const failures = [];
const check = ( condition, message ) => {
	if ( condition ) {
		checks++;
	} else {
		failures.push( message );
	}
};

for ( const fixture of fixtures.blocks ) {
	const label = `${ fixture.name } (${ fixture.variant })`;
	const parsed = blocks.parse( fixture.markup );

	check( parsed.length === 1, `${ label }: one root block` );
	check( parsed[ 0 ].isValid, `${ label }: editor validation` );

	for ( const [ attribute, value ] of Object.entries( fixture.attrs ) ) {
		try {
			assert.deepStrictEqual( parsed[ 0 ].attributes[ attribute ], value );
			checks++;
		} catch {
			failures.push( `${ label }: attribute ${ attribute } read back as ${ JSON.stringify( parsed[ 0 ].attributes[ attribute ] ) }` );
		}
	}

	if ( null !== fixture.text ) {
		const text = new win.DOMParser().parseFromString( String( parsed[ 0 ].attributes.content ), 'text/html' ).body.textContent;
		check( text === fixture.text, `${ label }: text read back as ${ JSON.stringify( text ) }` );
	}

	fixture.children.forEach( ( child, index ) => {
		const inner = parsed[ 0 ].innerBlocks[ index ];
		check( inner && inner.name === child.name && inner.isValid, `${ label }: child ${ index } valid` );
	} );

	// Known normalization: WordPress PHP escapes "\\" as \u005c (safe under wp_unslash), Gutenberg keeps "\\\\".
	// Known normalization: "&" in rich text is written as "&amp;" by PHP and by the live editor (verified by the
	// E2E on WordPress 7.1); this Gutenberg build under happy-dom writes "&". Both parse to the same text.
	const normalize = ( markup ) => markup.replaceAll( '\\u005c', '\\\\' ).replaceAll( '&amp;', '&' );
	check( normalize( blocks.serialize( parsed ) ) === normalize( fixture.markup ), `${ label }: editor re-serializes to identical bytes` );
}

if ( failures.length ) {
	console.error( failures.join( '\n' ) );
	console.error( `${ failures.length } failures, ${ checks } checks passed` );
	process.exit( 1 );
}

console.log( `OK: ${ checks } golden serialization checks passed for ${ fixtures.blocks.length } fixtures` );
