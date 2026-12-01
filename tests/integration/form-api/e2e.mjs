/**
 * Editor + frontend E2E for forms created by the Form API.
 *
 * WP="wp --path=/path/to/wordpress" node tests/integration/form-api/e2e.mjs
 * (WP may be any command prefix that runs WP-CLI for the target site, e.g. "npx wp-env run cli wp".
 * When WP-CLI sees the plugin at another path, set E2E_FIXTURE to the fixture path it sees.)
 *
 * 1. seed a form through the Form API (e2e-fixture.php seed);
 * 2. open it in the real block editor: every block must be valid; save through the editor;
 * 3. submit the published form as a visitor (repeater rows, Back and Next);
 * 4. submit the second form as the logged-in administrator: preset prefill, time/datetime/color/range/phone,
 *    a conditional that hides, and emails sent by OR / negated action conditions;
 * 5. verify semantics after the editor save, the stored records and the captured emails (e2e-fixture.php verify);
 * 6. always clean up.
 */
import { execSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const here = path.dirname( fileURLToPath( import.meta.url ) );
const wpCommand = process.env.WP || 'wp';
const fixture = process.env.E2E_FIXTURE || path.join( here, 'e2e-fixture.php' );
let encodedState = '';

const wp = ( mode ) => execSync( `${ wpCommand } eval-file "${ fixture }" ${ mode } ${ encodedState }`, {
	encoding: 'utf8',
	stdio: [ 'ignore', 'pipe', 'inherit' ],
	maxBuffer: 16 * 1024 * 1024,
} );

let failed = false;
let browser;

try {
	const seeded = wp( 'seed' );
	encodedState = ( seeded.match( /^E2E_STATE (\S+)$/m ) || [] )[ 1 ] || '';
	process.stdout.write( seeded.replace( /^E2E_STATE .*\n/m, '' ) );
	const state = JSON.parse( Buffer.from( encodedState, 'base64' ).toString( 'utf8' ) );
	const host = new URL( state.home ).hostname;

	browser = await chromium.launch( { channel: process.env.PW_CHANNEL || undefined } );

	// Editor: open, check validity, save.
	const admin = await browser.newContext();
	await admin.addCookies( state.cookies.map( ( cookie ) => ( { ...cookie, domain: host } ) ) );
	const editor = await admin.newPage();
	const editorErrors = [];
	editor.on( 'console', ( message ) => {
		if ( 'error' === message.type() ) {
			editorErrors.push( message.text().slice( 0, 300 ) );
		}
	} );
	editor.on( 'response', ( response ) => {
		if ( response.status() >= 400 ) {
			editorErrors.push( `${ response.status() } ${ response.url().slice( 0, 200 ) }` );
		}
	} );
	await editor.goto( state.edit_url );
	await editor.waitForFunction( () => window.wp?.data?.select( 'core/block-editor' )?.getBlocks()?.length > 0, null, { timeout: 60000 } );

	const report = await editor.evaluate( () => {
		const flatten = ( blocks ) => blocks.flatMap( ( block ) => [ block, ...flatten( block.innerBlocks ) ] );
		const all = flatten( wp.data.select( 'core/block-editor' ).getBlocks() );
		return {
			total: all.length,
			invalid: all.filter( ( block ) => ! block.isValid ).map( ( block ) => block.name ),
			names: all.map( ( block ) => block.name ),
		};
	} );
	console.log( `editor: ${ report.total } blocks, invalid: ${ report.invalid.length }` );
	if ( report.invalid.length ) {
		throw new Error( `Invalid blocks in the editor: ${ report.invalid.join( ', ' ) }` );
	}

	// Editor extensions (e.g. Crocoblock Styles) edit blocks on load, which would start an autosave racing the save.
	await editor.evaluate( () => wp.data.dispatch( 'core/editor' ).updateEditorSettings( { autosaveInterval: 3600, localAutosaveInterval: 3600 } ) );
	await editor.waitForFunction( () => ! wp.data.select( 'core/editor' ).isAutosavingPost(), null, { timeout: 180000 } );
	await editor.evaluate( () => wp.data.dispatch( 'core/editor' ).savePost() );
	try {
		await editor.waitForFunction( () => {
			const store = wp.data.select( 'core/editor' );
			return ! store.isSavingPost() && ( ! store.isEditedPostDirty() || store.didPostSaveRequestFail() );
		}, null, { timeout: 180000 } ); // heavy development sites can take minutes to save.
	} catch ( error ) {
		const diagnostics = await editor.evaluate( () => {
			const store = wp.data.select( 'core/editor' );
			const saved = store.getCurrentPostAttribute( 'content' ) || '';
			const edited = store.getEditedPostContent();
			let at = 0;
			while ( at < saved.length && saved[ at ] === edited[ at ] ) {
				at++;
			}
			return {
				saving: store.isSavingPost(),
				locked: store.isPostSavingLocked(),
				autosaving: store.isAutosavingPost(),
				dirty: store.isEditedPostDirty(),
				edits: Object.keys( store.getPostEdits() ),
				saved: saved.slice( Math.max( 0, at - 120 ), at + 200 ),
				edited: edited.slice( Math.max( 0, at - 120 ), at + 200 ),
			};
		} );
		throw new Error( `Editor save did not finish: ${ JSON.stringify( diagnostics ) }\nerrors: ${ JSON.stringify( editorErrors.slice( 0, 15 ) ) }` );
	}
	const failed = await editor.evaluate( () => wp.data.select( 'core/editor' ).didPostSaveRequestFail() );
	if ( failed ) {
		const notices = await editor.evaluate( () => wp.data.select( 'core/notices' ).getNotices().map( ( notice ) => notice.content ) );
		throw new Error( `Editor save request failed: ${ JSON.stringify( notices ) }` );
	}
	console.log( 'editor: saved' );
	await admin.close();

	// Frontend: submit as a visitor.
	const visitor = await browser.newContext();
	const page = await visitor.newPage();
	await page.goto( state.page_url );
	const nameColor = await page.locator( 'input[name="full_name"]' ).evaluate( ( input ) => getComputedStyle( input ).color );
	if ( 'rgb(36, 86, 168)' !== nameColor ) {
		throw new Error( `Styles color not applied on the page: ${ nameColor }` );
	}
	console.log( 'frontend: Crocoblock Styles color applied' );
	await page.fill( 'input[name="full_name"]', 'E2E Visitor' );
	await page.fill( 'input[name="email"]', 'e2e@example.com' );
	// Conditional with a render-state row and a %email% comparison value.
	const mismatch = page.getByText( 'E2E emails differ' );
	await page.fill( 'input[name="email_confirm"]', 'other@example.com' );
	await mismatch.waitFor( { state: 'visible', timeout: 10000 } );
	await page.fill( 'input[name="email_confirm"]', 'e2e@example.com' );
	await mismatch.waitFor( { state: 'hidden', timeout: 10000 } );
	console.log( 'frontend: render-state + %field% condition shows and hides' );
	await page.fill( 'input[name="amount"]', '3' );
	await page.fill( 'input[name="visit_date"]', '2026-11-05' );
	await page.locator( 'input[name="amount"]' ).dispatchEvent( 'change' );
	await page.waitForFunction( () => document.querySelector( 'input[name="doubled"]' )?.value === '8', null, { timeout: 10000 } );
	console.log( 'frontend: calculated value updated in the browser' );
	await page.selectOption( 'select[name="topic"]', 'support' );
	await page.check( 'input[name="contact"][value="phone"]', { force: true } );
	await page.locator( 'input[name="call_time"]' ).waitFor( { state: 'visible', timeout: 10000 } );
	await page.fill( 'input[name="call_time"]', 'evening' );
	console.log( 'frontend: conditional block revealed' );
	await page.check( 'input[name="extras[]"][value="news"]', { force: true } );
	for ( const [ index, name ] of [ 'First item', 'Second item' ].entries() ) {
		await page.click( '.jet-form-builder-repeater__new' );
		await page.locator( `input[name="items[${ index }][item_name]"]` ).fill( name );
	}
	console.log( 'frontend: two repeater rows added' );
	await page.click( '.jet-form-builder__next-page' );
	await page.locator( 'input[name="comment"]' ).waitFor( { state: 'visible', timeout: 10000 } );
	await page.locator( '.jet-form-builder__prev-page' ).filter( { visible: true } ).first().click();
	await page.locator( 'input[name="full_name"]' ).waitFor( { state: 'visible', timeout: 10000 } );
	await page.click( '.jet-form-builder__next-page' );
	await page.locator( 'input[name="comment"]' ).waitFor( { state: 'visible', timeout: 10000 } );
	await page.fill( 'input[name="comment"]', 'Page two' );
	console.log( 'frontend: moved to page 2, back to page 1 and forward again' );
	await page.click( 'button[type="submit"], input[type="submit"]' );
	await page.waitForSelector( '.jet-form-builder-message--success', { timeout: 30000 } );
	console.log( 'frontend: submitted' );
	await visitor.close();

	// Second form as the logged-in administrator.
	const member = await browser.newContext();
	await member.addCookies( state.cookies.map( ( cookie ) => ( { ...cookie, domain: host } ) ) );
	const extended = await member.newPage();
	await extended.goto( state.extended_page_url );
	const prefilled = await extended.locator( 'input[name="me"]' ).inputValue();
	if ( prefilled !== state.admin_email ) {
		throw new Error( `Preset did not prefill the email: ${ JSON.stringify( prefilled ) }` );
	}
	console.log( 'frontend: preset prefilled the logged-in user email' );
	const small = extended.getByText( 'E2E small size' );
	await small.waitFor( { state: 'visible', timeout: 10000 } );
	await extended.fill( 'input[name="at"]', '10:30' );
	await extended.fill( 'input[name="when"]', '2026-11-05T10:30' );
	await extended.fill( 'input[name="shade"]', '#ff0000' );
	await extended.locator( 'input[name="size"]' ).evaluate( ( input ) => {
		input.value = '7';
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	} );
	await small.waitFor( { state: 'hidden', timeout: 10000 } );
	console.log( 'frontend: conditional block hidden by a range value' );
	await extended.locator( 'input[name="tel_no_intl"]' ).fill( '2025550123' ); // intl-tel-input: the visible field; tel_no holds the saved format.
	await extended.locator( 'input[type="file"]' ).first().setInputFiles( {
		name: 'e2e-pixel.png',
		mimeType: 'image/png',
		buffer: Buffer.from( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64' ),
	} );
	await extended.click( 'button[type="submit"], input[type="submit"]' );
	await extended.waitForSelector( '.jet-form-builder-message--success', { timeout: 30000 } );
	console.log( 'frontend: extended form submitted' );
	await member.close();

	process.stdout.write( wp( 'verify' ) );
} catch ( error ) {
	failed = true;
	console.error( error.stdout || '', error.message );
} finally {
	if ( browser ) {
		await browser.close();
	}
	if ( encodedState ) {
		process.stdout.write( wp( 'cleanup' ) );
	}
}

process.exit( failed ? 1 : 0 );
