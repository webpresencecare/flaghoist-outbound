/**
 * Flaghoist Outbound's Other timelines screen on a WordPress site: Playwright's baseURL is that site, logged in as an
 * administrator, and WP-CLI reaches it (WordPress in the folder E2E_WP_PATH names, or where WP-CLI finds it from the
 * current folder). Flaghoist Log and Outbound must be active on that site.
 *
 * A timeline added (its application password never shown again), Test against an address that cannot exist (the error is
 * shown), the timeline edited and paused, then deleted. Accessibility (axe, WCAG 2.2 AA) on the screen and the dialog.
 * Only timelines whose name carries STAMP are deleted at the end, with their passwords.
 */
import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { test, expect } from '@playwright/test';

const SCREEN = '/wp-admin/admin.php?page=flaghoist-outbound-settings&tab=walls';
const STAMP = Date.now();
const WCAG = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];
const WALL = `E2E timeline ${ STAMP }`;
const WALL_EDITED = `E2E timeline edited ${ STAMP }`;
const ADDRESS = `https://e2e-${ STAMP }.invalid`;
const PASSWORD = 'abcd efgh ijkl mnop qrst uvwx';
const WP_PATH = process.env.E2E_WP_PATH
	? [ `--path=${ process.env.E2E_WP_PATH }` ]
	: [];

test.describe.configure( { mode: 'serial' } );

let root = '';

const tryWp = ( ...args ) => {
	try {
		return execFileSync(
			'wp',
			[ ...args, ...WP_PATH, `--url=${ root }/` ],
			{ encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'pipe' ] }
		).trim();
	} catch {
		return null;
	}
};

test.beforeAll( () => {
	root = test.info().project.use.baseURL;
} );

test.afterAll( () => {
	// Only the timelines this run made, with their application passwords.
	tryWp(
		'eval',
		`foreach ( Flaghoist\\Outbound\\Walls::all() as $wall ) { if ( str_contains( $wall['label'], '${ STAMP }' ) ) { Flaghoist\\Outbound\\Walls::delete( $wall['id'] ); } }`
	);
} );

/**
 * WCAG 2.2 AA checks on part of the page, once animations (a dialog fading in) have ended.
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
		page.locator( '.flaghoist-outbound-walls-notice' ).getByText( text )
	).toBeVisible();
}

test( 'a timeline is added, and its application password is never shown again', async ( {
	page,
} ) => {
	await page.goto( SCREEN );
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Outbound settings' } )
	).toBeVisible();
	await expect(
		page.getByRole( 'heading', { name: 'Recent failures' } )
	).toBeVisible();
	await expectAccessible( page );

	await page.getByRole( 'button', { name: 'Add timeline' } ).click();
	const dialog = page.getByRole( 'dialog' );
	await expect(
		dialog.getByRole( 'button', { name: 'Add timeline' } )
	).toBeDisabled();
	await dialog.getByLabel( /^Name/ ).fill( WALL );
	await dialog.getByLabel( /^Address/ ).fill( ADDRESS );
	await dialog.getByLabel( /^User name/ ).fill( 'admin' );
	await dialog.getByLabel( /^Application password/ ).fill( PASSWORD );
	await expectAccessible( page, '.flaghoist-outbound-walls-modal' );
	await dialog.getByRole( 'button', { name: 'Add timeline' } ).click();
	await notice( page, `Timeline “${ WALL }” saved.` );

	const row = page.getByRole( 'row' ).filter( { hasText: WALL } );
	await expect( row ).toContainText( ADDRESS );
	await expect( row ).toContainText( 'Saved' );
	await expect( row ).toContainText( 'Active' );

	await page.reload();
	await expect(
		page.getByRole( 'row' ).filter( { hasText: WALL } )
	).toBeVisible();
	expect( await page.content() ).not.toContain( PASSWORD );
	await rowAction( page, WALL, /^Edit$/ );
	await expect(
		page.getByRole( 'dialog' ).getByLabel( /^Application password/ )
	).toHaveValue( '' );
	await page
		.getByRole( 'dialog' )
		.getByRole( 'button', { name: 'Cancel' } )
		.click();
} );

test( 'Test shows why a timeline cannot be reached', async ( { page } ) => {
	await page.goto( SCREEN );
	await rowAction( page, WALL, /^Test…?$/ );
	const dialog = page.getByRole( 'dialog' );
	await expect( dialog.getByText( /could not be reached/ ) ).toBeVisible( {
		timeout: 30000,
	} );
	await expectAccessible( page, '[role="dialog"]' );
	await dialog
		.getByRole( 'button', { name: 'Close', exact: true } )
		.last()
		.click();
} );

test( 'a timeline is renamed, paused, then deleted', async ( { page } ) => {
	await page.goto( SCREEN );
	await rowAction( page, WALL, /^Edit$/ );
	const dialog = page.getByRole( 'dialog' );
	await dialog.getByLabel( /^Name/ ).fill( WALL_EDITED );
	await dialog.getByLabel( /^Active/ ).uncheck();
	await dialog.getByRole( 'button', { name: 'Save timeline' } ).click();
	await notice( page, `Timeline “${ WALL_EDITED }” saved.` );
	const row = page.getByRole( 'row' ).filter( { hasText: WALL_EDITED } );
	await expect( row ).toContainText( 'Paused' );
	await expect( row ).toContainText( 'Saved' );

	await rowAction( page, WALL_EDITED, /^Delete…?$/ );
	await page
		.getByRole( 'dialog' )
		.getByRole( 'button', { name: 'Delete' } )
		.click();
	await notice( page, `Timeline “${ WALL_EDITED }” deleted.` );
	await expect(
		page.getByRole( 'row' ).filter( { hasText: WALL_EDITED } )
	).toHaveCount( 0 );
} );
