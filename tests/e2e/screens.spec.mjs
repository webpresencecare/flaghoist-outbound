/**
 * Flaghoist Outbound's list screens on a WordPress site: Playwright's baseURL is that site, logged in as an
 * administrator, and WP-CLI reaches it (WordPress in the folder E2E_WP_PATH names, or where WP-CLI finds it from the
 * current folder). Flaghoist Log and this plugin must be active on that site.
 *
 * A network without a protocol (posted to by hand), a project and an account are made with WP-CLI, with a post going
 * to that account twice: one variant a draft, one waiting for review today (no queue run touches either). Then:
 * Posts lists them and deletes the draft; Calendar shows the other on today with its project in words; Accounts saves
 * an account's character limit and a network's picture size; Settings saves the reminder address and keeps it after a
 * reload. Accessibility (axe, WCAG 2.2 AA) on each screen. Everything made here carries STAMP and is deleted at the end;
 * the settings are put back.
 */
import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { test, expect } from '@playwright/test';

const SCREEN = ( page ) => `/wp-admin/admin.php?page=${ page }`;
const POSTS = SCREEN( 'flaghoist-outbound-variants' );
const CALENDAR = `${ SCREEN( 'flaghoist-outbound-variants' ) }&tab=calendar`;
const ACCOUNTS = `${ SCREEN( 'flaghoist-outbound-settings' ) }&tab=accounts`;
const SETTINGS = `${ SCREEN( 'flaghoist-outbound-settings' ) }&tab=settings`;
const OPTION = 'flaghoist_outbound_settings';
const STAMP = Date.now();
const WCAG = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];

const NETWORK = `E2E Outbound network ${ STAMP }`;
const PROJECT = `E2E Outbound project ${ STAMP }`;
const ACCOUNT = `E2E Outbound account ${ STAMP }`;
const TEXT = `E2E Outbound text ${ STAMP }`;
const WP_PATH = process.env.E2E_WP_PATH
	? [ `--path=${ process.env.E2E_WP_PATH }` ]
	: [];

test.describe.configure( { mode: 'serial' } );

let root = '';
let savedSettings = null;
let made = {};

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

/** PHP run by `wp eval`: the network, project, account, post and its two variants. */
const SETUP = `
$network = \\Flaghoist\\Log\\Networks::insert( array( 'network_key' => 'e2e-outbound-${ STAMP }', 'label' => '${ NETWORK }', 'publisher' => '' ) );
$project = \\Flaghoist\\Log\\Workspaces::insert( array( 'name' => '${ PROJECT }', 'color' => '#6a1b9a' ) );
$account = \\Flaghoist\\Log\\Accounts::insert( array( 'label' => '${ ACCOUNT }', 'network_id' => $network, 'workspace_id' => $project, 'handle' => 'e2e${ STAMP }' ) );
$broadcast = \\Flaghoist\\Outbound\\Broadcasts::create( array( 'text' => '${ TEXT }', 'project_id' => $project ) );
$draft = \\Flaghoist\\Outbound\\Variants::create( $broadcast, $account );
$review = \\Flaghoist\\Outbound\\Variants::create( $broadcast, $account );
$now = gmdate( 'Y-m-d H:i:s' );
wp_update_post( array( 'ID' => $review, 'post_status' => \\Flaghoist\\Outbound\\Variants::REVIEW, 'post_date' => get_date_from_gmt( $now ), 'post_date_gmt' => $now, 'edit_date' => true ) );
echo wp_json_encode( compact( 'network', 'project', 'account', 'broadcast', 'draft', 'review' ) );
`;

test.beforeAll( () => {
	root = test.info().project.use.baseURL;
	savedSettings = tryWp( 'option', 'get', OPTION, '--format=json' );
	made = JSON.parse( wp( 'eval', SETUP ) );
} );

test.afterAll( () => {
	// Only what this run made: the variants and the post first, then the account, the project, the network.
	for ( const id of [ made.draft, made.review, made.broadcast ] ) {
		if ( id ) {
			tryWp( 'post', 'delete', String( id ), '--force' );
		}
	}
	if ( made.account ) {
		tryWp(
			'term',
			'delete',
			'flaghoist_log_account',
			String( made.account )
		);
	}
	if ( made.project ) {
		tryWp(
			'term',
			'delete',
			'flaghoist_log_workspace',
			String( made.project )
		);
	}
	if ( made.network ) {
		tryWp(
			'term',
			'delete',
			'flaghoist_log_network',
			String( made.network )
		);
	}
	if ( null === savedSettings ) {
		tryWp( 'option', 'delete', OPTION );
	} else {
		wp( 'option', 'update', OPTION, savedSettings, '--format=json' );
	}
} );

/**
 * WCAG 2.2 AA checks on the screen, once animations (a dialog fading in) have ended.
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
 * @param {import('@playwright/test').Page}    page  The page.
 * @param {import('@playwright/test').Locator} row   The row.
 * @param {RegExp}                             label The action.
 */
async function rowAction( page, row, label ) {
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

test( 'posts: both variants listed, the draft deleted', async ( { page } ) => {
	await page.goto( POSTS );
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Outbound posts' } )
	).toBeVisible();
	await page.getByRole( 'searchbox', { name: 'Search posts' } ).fill( TEXT );
	const rows = page.getByRole( 'row' ).filter( { hasText: TEXT } );
	await expect( rows ).toHaveCount( 2 );
	const review = rows.filter( { hasText: 'Needs review' } );
	await expect( review ).toContainText( PROJECT );
	// The network is in the account (its column is hidden by default, so the table fits the screen).
	await expect( review ).toContainText( `@e2e${ STAMP }` );
	await expectAccessible( page );

	const draft = rows.filter( { hasText: 'Draft' } );
	await rowAction( page, draft, /^Delete/ );
	const dialog = page.getByRole( 'dialog' );
	await expect( dialog ).toContainText( 'never sent' );
	await expectAccessible( page, '[role="dialog"]' );
	await dialog.getByRole( 'button', { name: 'Delete' } ).click();
	await notice( page, 'Variant deleted.' );
	await expect( rows ).toHaveCount( 1 );
	expect( tryWp( 'post', 'get', String( made.draft ), '--field=ID' ) ).toBe(
		null
	);
	made.draft = 0;
} );

test( 'calendar: the variant on today, its project in words', async ( {
	page,
} ) => {
	await page.goto( CALENDAR );
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Outbound posts' } )
	).toBeVisible();
	await expect(
		page.locator( '.flaghoist-outbound-legend' ).getByText( PROJECT )
	).toBeVisible();
	const event = page
		.getByRole( 'link' )
		.filter( { hasText: `${ PROJECT }, ` } )
		.filter( { hasText: TEXT } );
	await expect( event.first() ).toBeVisible();
	await expect( event.first() ).toHaveAttribute(
		'href',
		new RegExp( `variant=${ made.review }` )
	);
	await expectAccessible( page, '.flaghoist-outbound-calendar' );
} );

test( 'accounts: an account’s limit and a network’s picture size saved', async ( {
	page,
} ) => {
	await page.goto( ACCOUNTS );
	await expect(
		page.getByRole( 'heading', {
			level: 1,
			name: 'Outbound settings',
		} )
	).toBeVisible();
	await expect(
		page.getByRole( 'link', {
			name: 'Add networks and accounts in Flaghoist Log',
		} )
	).toBeVisible();
	await page
		.getByRole( 'searchbox', { name: 'Search accounts' } )
		.fill( String( STAMP ) );
	const row = page.getByRole( 'row' ).filter( { hasText: ACCOUNT } );
	await expect( row ).toContainText( 'Posted by hand' );
	await expectAccessible( page );

	await rowAction( page, row, /^Edit/ );
	const dialog = page.getByRole( 'dialog' );
	await expect( dialog ).toContainText( 'None: posted by hand' );
	await dialog.getByLabel( /^Character limit/ ).fill( '321' );
	await expectAccessible( page, '[role="dialog"]' );
	await dialog.getByRole( 'button', { name: 'Save' } ).click();
	await notice( page, `Account “${ ACCOUNT }” saved.` );
	expect(
		wp(
			'term',
			'meta',
			'get',
			String( made.account ),
			'_flaghoist_outbound_char_limit'
		)
	).toBe( '321' );

	await page.getByRole( 'tab', { name: 'Networks' } ).click();
	await page
		.getByRole( 'searchbox', { name: 'Search networks' } )
		.fill( String( STAMP ) );
	await rowAction(
		page,
		page.getByRole( 'row' ).filter( { hasText: NETWORK } ),
		/^Edit/
	);
	await page
		.getByRole( 'dialog' )
		.getByLabel( /^Suggested picture size/ )
		.fill( '1200x675' );
	await page
		.getByRole( 'dialog' )
		.getByRole( 'button', { name: 'Save' } )
		.click();
	await notice( page, `Network “${ NETWORK }” saved.` );
	expect(
		wp(
			'term',
			'meta',
			'get',
			String( made.network ),
			'_flaghoist_outbound_image_size'
		)
	).toBe( '1200x675' );
	await expectAccessible( page );
} );

test( 'settings: the reminder address is saved and kept', async ( {
	page,
} ) => {
	await page.goto( SETTINGS );
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Outbound settings' } )
	).toBeVisible();
	const save = page.getByRole( 'button', { name: 'Save changes' } );
	await expect( save ).toBeDisabled();
	const address = `e2e-${ STAMP }@example.com`;
	await page.getByLabel( /^E-mail for reminders/ ).fill( address );
	await expect( save ).toBeEnabled();
	await save.click();
	await notice( page, 'Settings saved.' );
	await expect( save ).toBeDisabled();
	await expectAccessible( page );

	await page.reload();
	await expect( page.getByLabel( /^E-mail for reminders/ ) ).toHaveValue(
		address
	);
	expect(
		JSON.parse( wp( 'option', 'get', OPTION, '--format=json' ) ).notify
	).toBe( address );
} );
