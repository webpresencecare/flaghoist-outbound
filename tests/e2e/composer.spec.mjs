/**
 * Flaghoist Outbound's Write screen on a WordPress site: Playwright's baseURL is that site, logged in as an
 * administrator, and WP-CLI reaches it (WordPress in the folder E2E_WP_PATH names, or where WP-CLI finds it from the
 * current folder). Flaghoist Log and Flaghoist Outbound must be active on that site.
 *
 * A network, a project, an account and a contact are made with WP-CLI; then a broadcast is written in the screen (a
 * contact picked from the mention search, a typed handle), its preview checked, its variant created, saved, scheduled for
 * tomorrow and taken back to draft. Accessibility (axe, WCAG 2.2 AA) on both views. Everything made here carries STAMP
 * and is deleted at the end; nothing is ever sent.
 */
import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { test, expect } from '@playwright/test';

const SCREEN = '/wp-admin/admin.php?page=flaghoist-outbound';
const STAMP = Date.now();
const WCAG = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];

const NETWORK = `E2E network ${ STAMP }`;
const ACCOUNT = `E2E account ${ STAMP }`;
const PROJECT = `E2E project ${ STAMP }`;
const CONTACT = `Stampy${ STAMP } Person`;
const FRIEND = `friend-${ STAMP }.bsky.social`;
const TYPED = `typed-${ STAMP }.bsky.social`;
const TEXT = `Hello from the E2E run ${ STAMP } with `;
const WP_PATH = process.env.E2E_WP_PATH
	? [ `--path=${ process.env.E2E_WP_PATH }` ]
	: [];

test.describe.configure( { mode: 'serial' } );

let root = '';
let made = {};

const wp = ( ...args ) =>
	execFileSync( 'wp', [ ...args, ...WP_PATH, `--url=${ root }/` ], {
		encoding: 'utf8',
		stdio: [ 'ignore', 'pipe', 'pipe' ],
	} ).trim();
const php = ( code ) => wp( 'eval', code );

test.beforeAll( () => {
	root = test.info().project.use.baseURL;
	made = JSON.parse(
		php( `
			$n = Flaghoist\\Log\\Networks::insert( array( 'network_key' => 'e2e-${ STAMP }', 'label' => '${ NETWORK }', 'publisher' => 'bluesky', 'handle_style' => 'simple', 'url_template' => 'https://bsky.app/profile/{handle}' ) );
			Flaghoist\\Outbound\\Publishing::set_network( $n, array( 'char_limit' => 300, 'mentions' => true ) );
			$p = Flaghoist\\Log\\Workspaces::insert( array( 'name' => '${ PROJECT }' ) );
			$a = Flaghoist\\Log\\Accounts::insert( array( 'label' => '${ ACCOUNT }', 'handle' => 'e2e-${ STAMP }.bsky.social', 'network_id' => $n, 'workspace_id' => $p ) );
			$c = Flaghoist\\Outbound\\Contacts::create( '${ CONTACT }' );
			Flaghoist\\Outbound\\Contacts::add_handle( $c, $n, '${ FRIEND }' );
			echo wp_json_encode( array( 'network' => $n, 'project' => $p, 'account' => $a, 'contact' => $c ) );
		` )
	);
} );

test.afterAll( () => {
	// Broadcasts first (their unsent variants go with them), then contacts, the account, the project, the network.
	php( `
		$ids = get_posts( array( 'post_type' => Flaghoist\\Outbound\\Broadcasts::TYPE, 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids', 's' => '${ STAMP }' ) );
		foreach ( $ids as $id ) { Flaghoist\\Outbound\\Broadcasts::delete( (int) $id ); }
		$typed = Flaghoist\\Outbound\\Contacts::find_by_handle( ${ made.network || 0 }, '${ TYPED }' );
		foreach ( array_filter( array( ${ made.contact || 0 }, $typed ) ) as $id ) { wp_delete_post( (int) $id, true ); }
		if ( ${ made.account || 0 } ) { Flaghoist\\Log\\Accounts::delete( ${ made.account || 0 } ); }
		if ( ${ made.project || 0 } ) { Flaghoist\\Log\\Workspaces::delete( ${ made.project || 0 } ); }
		if ( ${ made.network || 0 } ) { Flaghoist\\Log\\Networks::delete( ${ made.network || 0 } ); }
	` );
} );

/**
 * WCAG 2.2 AA checks on the screen, once animations have ended.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function expectAccessible( page ) {
	await page.waitForFunction( () =>
		document
			.getAnimations()
			.every( ( animation ) => 'running' !== animation.playState )
	);
	const results = await new AxeBuilder( { page } )
		.include( '#wpbody-content' )
		.withTags( WCAG )
		.analyze();
	expect(
		results.violations.map(
			( v ) =>
				`${ v.id }: ${ v.nodes.map( ( n ) => n.target ).join( ', ' ) }`
		)
	).toEqual( [] );
}

async function notice( page, text ) {
	await expect(
		page.locator( '.flaghoist-outbound-notice' ).getByText( text )
	).toBeVisible();
}

test( 'write a broadcast: mention, typed handle, preview, variants', async ( {
	page,
} ) => {
	await page.goto( SCREEN );
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Write' } )
	).toBeVisible();
	const text = page.getByLabel( 'Text', { exact: true } );
	await text.fill( TEXT );
	await text.pressSequentially( `@Stampy${ STAMP }` );
	const result = page.getByRole( 'button', { name: new RegExp( CONTACT ) } );
	await expect( result ).toBeVisible();
	// A contact with a handle on the only network: no "first of the names" choice.
	await expect(
		page.getByRole( 'button', { name: /only the first of the names/i } )
	).toHaveCount( 0 );
	await result.click();
	await expect( text ).toHaveValue(
		`${ TEXT }{{contact:${ made.contact }}}`
	);
	await text.pressSequentially( ` and @${ TYPED }` );

	await page
		.getByRole( 'checkbox', { name: `${ NETWORK }: ${ ACCOUNT }` } )
		.check();
	const preview = page.locator( '.flaghoist-outbound-preview' );
	await expect( preview.getByText( `@${ FRIEND }` ) ).toBeVisible();
	await expect( preview.locator( 'mark.is-new' ) ).toContainText(
		`@${ TYPED }`
	);
	await expect(
		preview.locator( '.flaghoist-outbound-count' )
	).toContainText( '/ 300' );
	await expectAccessible( page );

	await page.getByRole( 'button', { name: 'Create variants' } ).click();
	await notice( page, 'Broadcast created with 1 draft variant.' );
	await expect( page ).toHaveURL( /[?&]broadcast=\d+/ );
	await expect( page.getByText( 'Status: Draft' ) ).toBeVisible();
	await expect(
		page.locator( '.flaghoist-outbound-added' ).getByText( `@${ TYPED }` )
	).toBeVisible();
	expect(
		Number(
			php(
				`echo Flaghoist\\Outbound\\Contacts::find_by_handle( ${ made.network }, '${ TYPED }' );`
			)
		)
	).toBeGreaterThan( 0 );
	await expectAccessible( page );
} );

test( 'edit the variant: save, schedule for tomorrow, back to draft', async ( {
	page,
} ) => {
	const broadcast = Number(
		php(
			`$ids = get_posts( array( 'post_type' => Flaghoist\\Outbound\\Broadcasts::TYPE, 'post_status' => 'any', 'fields' => 'ids', 's' => '${ STAMP }' ) ); echo (int) ( $ids[0] ?? 0 );`
		)
	);
	expect( broadcast ).toBeGreaterThan( 0 );
	await page.goto( `${ SCREEN }&broadcast=${ broadcast }` );
	const card = page.locator( '.flaghoist-outbound-variant' );
	await expect( card.getByText( 'Status: Draft' ) ).toBeVisible();

	const text = card.getByLabel( 'Text', { exact: true } );
	await text.fill( `Changed in the E2E run ${ STAMP }` );
	await card.getByRole( 'button', { name: 'Save draft' } ).click();
	await notice( page, 'Draft saved.' );

	await card.getByRole( 'button', { name: 'Tomorrow, same time' } ).click();
	await expect( card.getByLabel( 'Schedule for' ) ).not.toHaveValue( '' );
	await card.getByRole( 'button', { name: 'Schedule', exact: true } ).click();
	await notice( page, /Scheduled for/ );
	await expect( card.getByText( 'Status: Scheduled' ) ).toBeVisible();

	// Never sent from a test: back to draft.
	await card.getByRole( 'button', { name: 'Save draft' } ).click();
	await notice( page, 'Draft saved.' );
	await expect( card.getByText( 'Status: Draft' ) ).toBeVisible();
	expect(
		php(
			`$v = Flaghoist\\Outbound\\Variants::of_broadcast( ${ broadcast } ); echo get_post_status( $v[0] ) . '|' . get_post_field( 'post_content', $v[0] );`
		)
	).toBe( `draft|Changed in the E2E run ${ STAMP }` );
} );
