/**
 * Flaghoist Outbound's Contacts screen on a WordPress site: Playwright's baseURL is that site, logged in as an
 * administrator, and WP-CLI reaches it (WordPress in the folder E2E_WP_PATH names, or where WP-CLI finds it from the
 * current folder). Flaghoist Log and Flaghoist Outbound must be active on that site.
 *
 * A network of its own (Flaghoist Log's) for the run; a contact added with two handles, found by a handle, split, merged
 * back from the contact's Merge dialog, edited; the export as JSON and CSV downloads; a CSV file checked (nothing
 * written) then imported; a contact deleted. Contacts never answer logged-out visitors or core's routes. Accessibility
 * (axe, WCAG 2.2 AA) on the screen and its dialogs. Everything made here carries STAMP and is deleted at the end.
 */
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import AxeBuilder from '@axe-core/playwright';
import { test, expect, request as playwrightRequest } from '@playwright/test';

const SCREEN = '/wp-admin/admin.php?page=flaghoist-outbound-contacts';
const TYPE = 'flaghoist_ob_contact';
const STAMP = Date.now();
const WCAG = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];

const NETWORK = `E2E contacts network ${ STAMP }`;
const NETWORK_KEY = `e2e-contacts-${ STAMP }`;
const JANE = `E2E Jane ${ STAMP }`;
const JANE_EDITED = `E2E Jane Q ${ STAMP }`;
const OTHER = `E2E Other ${ STAMP }`;
const IMPORTED = `E2E Imported ${ STAMP }`;
const JANE_HANDLE = `jane${ STAMP }@example.social`;
const OTHER_HANDLE = `other${ STAMP }@example.social`;
const WP_PATH = process.env.E2E_WP_PATH
	? [ `--path=${ process.env.E2E_WP_PATH }` ]
	: [];

test.describe.configure( { mode: 'serial' } );

let root = '';
let networkId = 0;

const wp = ( ...args ) =>
	execFileSync( 'wp', [ ...args, ...WP_PATH, `--url=${ root }/` ], {
		encoding: 'utf8',
		stdio: [ 'ignore', 'pipe', 'pipe' ],
	} ).trim();
const tryWp = ( ...args ) => {
	try {
		return wp( ...args );
	} catch {
		return null;
	}
};
const contactIds = () =>
	(
		tryWp(
			'post',
			'list',
			`--post_type=${ TYPE }`,
			'--post_status=any',
			`--s=${ STAMP }`,
			'--field=ID'
		) || ''
	)
		.split( /\s+/ )
		.filter( Boolean )
		.map( Number );
const contactNames = () =>
	(
		tryWp(
			'post',
			'list',
			`--post_type=${ TYPE }`,
			'--post_status=any',
			`--s=${ STAMP }`,
			'--field=post_title',
			'--orderby=title',
			'--order=ASC'
		) || ''
	)
		.split( '\n' )
		.filter( Boolean );

test.beforeAll( () => {
	root = test.info().project.use.baseURL;
	networkId = Number(
		wp(
			'eval',
			`$id = \\Flaghoist\\Log\\Networks::insert( array( 'network_key' => '${ NETWORK_KEY }', 'label' => '${ NETWORK }', 'publisher' => 'fediverse', 'handle_style' => 'fediverse' ) ); echo is_int( $id ) ? $id : 0;`
		)
	);
	expect( networkId ).toBeGreaterThan( 0 );
} );

test.afterAll( () => {
	// Contacts first (their handles go with them), then the network.
	for ( const id of contactIds() ) {
		tryWp( 'post', 'delete', String( id ), '--force' );
	}
	if ( networkId ) {
		tryWp( 'term', 'delete', 'flaghoist_log_network', String( networkId ) );
	}
} );

/**
 * WCAG 2.2 AA checks on part of the screen, once animations (a dialog fading in) have ended.
 *
 * @param {import('@playwright/test').Page} page     The page.
 * @param {string}                          selector Part of the page.
 */
async function expectAccessible( page, selector = '#wpbody-content' ) {
	await page.waitForFunction( () =>
		document
			.getAnimations()
			.every( ( animation ) => 'running' !== animation.playState )
	);
	const results = await new AxeBuilder( { page } )
		.include( selector )
		.withTags( WCAG )
		.analyze();
	expect(
		results.violations.map(
			( v ) =>
				`${ v.id }: ${ v.nodes.map( ( n ) => n.target ).join( ', ' ) }`
		)
	).toEqual( [] );
}

/**
 * Opens a row's action, from the row or its Actions menu.
 *
 * @param {import('@playwright/test').Page} page  The page.
 * @param {string}                          name  Text in the row.
 * @param {RegExp}                          label The action.
 */
async function rowAction( page, name, label ) {
	const row = page.getByRole( 'row' ).filter( { hasText: name } );
	await expect( row ).toBeVisible();
	const direct = row.getByRole( 'button', { name: label } );
	if ( await direct.count() ) {
		await direct.first().click();
		return;
	}
	await row.getByRole( 'button', { name: 'Actions' } ).click();
	await page.getByRole( 'menuitem', { name: label } ).click();
}

async function notice( page, text ) {
	await expect(
		page.locator( '.flaghoist-outbound-notice' ).getByText( text )
	).toBeVisible();
}

/**
 * Shows only this run's contacts.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string}                          text Search text.
 */
async function search( page, text = String( STAMP ) ) {
	await page
		.getByRole( 'searchbox', { name: 'Search names and handles' } )
		.fill( text );
}

test( 'add a contact with two handles, linked to their profiles', async ( {
	page,
} ) => {
	await page.goto( SCREEN );
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Contacts' } )
	).toBeVisible();
	await page.getByRole( 'button', { name: 'Add contact' } ).click();
	const dialog = page.getByRole( 'dialog' );
	await dialog.getByLabel( /^Name/ ).fill( JANE );
	await dialog.getByLabel( /^Alternative names/ ).fill( `Janie ${ STAMP }` );

	await dialog.getByRole( 'button', { name: 'Add handle' } ).click();
	const first = dialog.getByRole( 'group', {
		name: 'Handle 1',
		exact: true,
	} );
	await first
		.getByLabel( 'Network', { exact: true } )
		.selectOption( { label: NETWORK } );
	await first
		.getByLabel( 'Handle', { exact: true } )
		.fill( `@${ JANE_HANDLE }` );

	await dialog.getByRole( 'button', { name: 'Add handle' } ).click();
	const second = dialog.getByRole( 'group', {
		name: 'Handle 2',
		exact: true,
	} );
	await second
		.getByLabel( 'Network', { exact: true } )
		.selectOption( { label: NETWORK } );
	await second.getByLabel( 'Handle', { exact: true } ).fill( OTHER_HANDLE );
	await expectAccessible( page, '[role="dialog"]' );

	await dialog.getByRole( 'button', { name: 'Add contact' } ).click();
	await notice( page, `Contact “${ JANE }” added.` );
	expect( contactNames() ).toEqual( [ JANE ] );

	await search( page );
	const row = page.getByRole( 'row' ).filter( { hasText: JANE } );
	await expect( row ).toBeVisible();
	await expect( row.getByText( `Janie ${ STAMP }` ) ).toBeVisible();
	await expect(
		row.getByRole( 'link', { name: new RegExp( JANE_HANDLE ) } )
	).toHaveAttribute( 'href', `https://example.social/@jane${ STAMP }` );
	await expectAccessible( page );
} );

test( 'find a contact by a handle, split it, and merge it back', async ( {
	page,
} ) => {
	await page.goto( SCREEN );
	await search( page, OTHER_HANDLE );
	await rowAction( page, JANE, /^Split/ );
	const split = page.getByRole( 'dialog' );
	await split
		.getByRole( 'checkbox', { name: `${ NETWORK }: ${ OTHER_HANDLE }` } )
		.check();
	await split.getByLabel( 'Name of the new contact' ).fill( OTHER );
	await expectAccessible( page, '[role="dialog"]' );
	await split
		.getByRole( 'button', { name: 'Move to a new contact' } )
		.click();
	await notice(
		page,
		`New contact “${ OTHER }” made with 1 handle. The other handles stay with “${ JANE }”.`
	);
	expect( contactNames() ).toEqual( [ JANE, OTHER ] );

	await search( page );
	await rowAction( page, JANE, /^Merge/ );
	const merge = page.getByRole( 'dialog' );
	await merge.getByLabel( 'Find the contact to merge with' ).fill( OTHER );
	await merge
		.getByRole( 'button', { name: `Add “${ OTHER }” to the merge` } )
		.click();
	await merge
		.getByRole( 'radio', { name: new RegExp( `^${ JANE }` ) } )
		.check();
	await expectAccessible( page, '[role="dialog"]' );
	await merge.getByRole( 'button', { name: 'Merge', exact: true } ).click();
	await notice(
		page,
		new RegExp( `^Merged into “${ JANE }”\\. Contacts merged: 1\\.` )
	);
	expect( contactNames() ).toEqual( [ JANE ] );
} );

test( 'edit a contact', async ( { page } ) => {
	await page.goto( SCREEN );
	await search( page );
	await rowAction( page, JANE, /^Edit/ );
	const dialog = page.getByRole( 'dialog' );
	await expect(
		dialog
			.getByRole( 'group', { name: 'Handle 2', exact: true } )
			.getByLabel( 'Handle', { exact: true } )
	).toHaveValue( OTHER_HANDLE );
	await dialog.getByLabel( /^Name/ ).fill( JANE_EDITED );
	await dialog.getByRole( 'button', { name: 'Save contact' } ).click();
	await notice( page, `Contact “${ JANE_EDITED }” saved.` );
	expect( contactNames() ).toEqual( [ JANE_EDITED ] );
	// The merged contact's name became an alternative name.
	await expect(
		page.getByRole( 'row' ).filter( { hasText: JANE_EDITED } )
	).toContainText( OTHER );
} );

test( 'export as JSON and CSV', async ( { page } ) => {
	await page.goto( SCREEN );
	const [ json ] = await Promise.all( [
		page.waitForEvent( 'download' ),
		page
			.getByRole( 'button', { name: 'Export all contacts (JSON)' } )
			.click(),
	] );
	expect( json.suggestedFilename() ).toMatch( /^contacts-.+\.json$/ );
	const data = JSON.parse( readFileSync( await json.path(), 'utf8' ) );
	expect( data.format ).toBe( 'flaghoist-outbound-contacts' );
	const mine = data.contacts.find( ( item ) => JANE_EDITED === item.name );
	expect( mine.handles.map( ( handle ) => handle.handle ).sort() ).toEqual(
		[ JANE_HANDLE, OTHER_HANDLE ].sort()
	);
	expect( mine.handles[ 0 ].network ).toBe( NETWORK_KEY );

	const [ csv ] = await Promise.all( [
		page.waitForEvent( 'download' ),
		page
			.getByRole( 'button', { name: 'Export all contacts (CSV)' } )
			.click(),
	] );
	expect( csv.suggestedFilename() ).toMatch( /^contacts-.+\.csv$/ );
	const text = readFileSync( await csv.path(), 'utf8' );
	expect( text.startsWith( '﻿contact,name,alternative_names' ) ).toBe( true );
	expect( text ).toContain( `${ NETWORK_KEY },${ JANE_HANDLE }` );
	await notice( page, /contacts? exported to contacts-.+\.csv\./ );
} );

test( 'import a CSV file: checked first, written after confirming', async ( {
	page,
} ) => {
	await page.goto( SCREEN );
	const file = [
		'contact,name,alternative_names,network,handle,profile_url',
		`1,${ IMPORTED },,${ NETWORK_KEY },imported${ STAMP }@example.social,`,
		`2,Someone,,${ NETWORK_KEY },${ JANE_HANDLE },`,
		`3,Nobody ${ STAMP },,no-such-network-${ STAMP },nobody,`,
	].join( '\n' );
	await page
		.locator( '.flaghoist-outbound-card input[type="file"]' )
		.setInputFiles( {
			name: `contacts-${ STAMP }.csv`,
			mimeType: 'text/csv',
			buffer: Buffer.from( file ),
		} );
	await expect(
		page.getByRole( 'heading', {
			name: `Check of “contacts-${ STAMP }.csv”: importing it would do this`,
		} )
	).toBeVisible();
	const report = page.locator( '.flaghoist-outbound-report' );
	await expect( report ).toContainText( 'New contacts: 2' );
	await expect( report ).toContainText(
		'Existing contacts that get handles or names: 1'
	);
	await expect(
		page
			.locator( '.components-notice__content' )
			.getByText( `no-such-network-${ STAMP } (1)` )
	).toBeVisible();
	expect( contactNames() ).toEqual( [ JANE_EDITED ] );
	await expectAccessible( page );

	await page.getByRole( 'button', { name: 'Import', exact: true } ).click();
	await notice(
		page,
		`“contacts-${ STAMP }.csv” imported. New contacts: 2. Existing contacts completed: 1.`
	);
	await expect(
		page.getByRole( 'heading', {
			name: `Imported: “contacts-${ STAMP }.csv”`,
		} )
	).toBeVisible();
	expect( contactNames() ).toContain( IMPORTED );
} );

test( 'delete a contact', async ( { page } ) => {
	await page.goto( SCREEN );
	await search( page, IMPORTED );
	await rowAction( page, IMPORTED, /^Delete/ );
	const dialog = page.getByRole( 'dialog' );
	await expect( dialog ).toContainText( `Delete “${ IMPORTED }”` );
	await expectAccessible( page, '[role="dialog"]' );
	await dialog.getByRole( 'button', { name: 'Delete', exact: true } ).click();
	await notice( page, '1 contact deleted.' );
	expect( contactNames() ).not.toContain( IMPORTED );
} );

test( 'contacts never reach visitors or core routes', async ( { page } ) => {
	const visitor = await playwrightRequest.newContext( {
		baseURL: root,
		ignoreHTTPSErrors: true,
		storageState: { cookies: [], origins: [] },
	} );
	const list = await visitor.get(
		`/wp-json/flaghoist-outbound/v1/contacts?search=${ STAMP }`
	);
	expect( list.status() ).toBe( 401 );
	expect( await list.text() ).not.toContain( JANE_EDITED );
	await visitor.dispose();

	const core = await page.request.get( `/wp-json/wp/v2/${ TYPE }` );
	expect( core.status() ).toBe( 404 );
} );
