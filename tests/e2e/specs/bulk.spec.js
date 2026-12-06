/**
 * The bulk page: the library's counts, a run started and stopped, and restoring the library while the page is open.
 */
const { test, expect } = require( '@playwright/test' );
const { seed, seedJson } = require( '../support/wp' );

const bulkPage = '/wp-admin/upload.php?page=iminify-bulk';

test.beforeEach( () => {
	seed( 'reset' );
	seed( 'connect' );
} );

/**
 * The value the library's rows show for one count.
 *
 * @param {import('@playwright/test').Page} page  The page.
 * @param {string}                          label The count's label.
 */
function count( page, label ) {
	return page
		.locator( '.iminify-rows li', { has: page.locator( '.iminify-rows__key', { hasText: new RegExp( `^${ label }$` ) } ) } )
		.locator( '.iminify-rows__value' );
}

test( 'A run sends the images not optimized, and stopping it takes back what waits', async ( { page } ) => {
	const fresh = seedJson( 'fresh', { count: 2 } );
	seedJson( 'optimized' );

	await page.goto( bulkPage );
	await expect( count( page, 'Not optimized' ) ).toHaveText( '2' );
	await expect( count( page, 'Optimized' ) ).toHaveText( '1' );
	await expect( page.getByText( 'Saved so far' ) ).toBeVisible();

	await page.getByRole( 'button', { name: 'Optimize the library' } ).click();
	/* The counter is drawn for the eye, and the same in a sentence for screen readers alone. */
	await expect( page.locator( '.iminify-count' ) ).toHaveText( /^2\s*\/\s*2\s*images sent to Iminify$/, { timeout: 15_000 } );
	await expect( page.locator( '.iminify-progress__row .iminify-sr' ) ).toHaveText( 'Sent 2 of 2 images to Iminify.' );
	await expect( count( page, 'On their way' ) ).toHaveText( '2' );

	for ( const id of fresh ) {
		const record = seedJson( 'record', { id } );
		expect( record.status ).toBe( 'queued' );
		expect( record.trigger ).toBe( 'bulk' );
	}

	await page.getByRole( 'button', { name: 'Stop' } ).click();
	await expect( page.getByText( 'Stopped.' ) ).toBeVisible( { timeout: 15_000 } );
	await expect( count( page, 'Not optimized' ) ).toHaveText( '2' );
	expect( seedJson( 'record', { id: fresh[ 0 ] } ).status ).toBe( 'not_optimized' );
} );

test( 'A run whose window images it never sent fill says what it waits behind, and how many', async ( { page } ) => {
	const fresh = seedJson( 'fresh', { count: 9 } );
	seed( 'queued', { ids: fresh.slice( 0, 8 ) } );

	await page.goto( bulkPage );
	await page.getByRole( 'button', { name: 'Optimize the library' } ).click();

	await expect( page.locator( '.iminify-count' ) ).toHaveText( /^0\s*\/\s*1\s*image sent to Iminify$/, { timeout: 15_000 } );
	await expect( page.locator( '.iminify-status' ) ).toHaveText( 'Waiting for 8 images already on their way to Iminify. The run sends its own as they finish.' );
	/* None of them has reached Iminify yet, so nothing is counted as with it. */
	await expect( page.getByText( /with Iminify now/ ) ).toHaveCount( 0 );
} );

test( 'What the optimized images lack is asked for in the page, sent as a run, and comes back as it was on a stop', async ( { page } ) => {
	seed( 'state', { settings: { avif: true } } );
	const { id } = seedJson( 'optimized' );
	const button = page.getByRole( 'button', { name: 'Make the missing formats' } );

	await page.goto( bulkPage );
	await expect( page.getByText( '1 optimized image lacks a format your site asks for now.' ) ).toBeVisible();

	await button.click();
	await expect( page.getByText( 'Each counts as one more image' ) ).toBeVisible();
	await expect( page.getByRole( 'button', { name: 'Cancel' } ) ).toBeFocused();
	await page.getByRole( 'button', { name: 'Cancel' } ).click();
	await expect( button ).toBeFocused();
	expect( seedJson( 'record', { id } ).status ).toBe( 'optimized' );

	await button.click();
	await page.locator( '.iminify-confirm' ).getByRole( 'button', { name: 'Make the missing formats' } ).click();
	await expect( page.getByRole( 'heading', { name: 'Making the missing formats' } ) ).toBeVisible( { timeout: 15_000 } );
	await expect( page.locator( '.iminify-count' ) ).toHaveText( /^1\s*\/\s*1\s*image sent to Iminify$/ );
	await expect( page.locator( '.iminify-progress__row .iminify-sr' ) ).toHaveText( 'Sent 1 of 1 image to Iminify.' );

	const sent = seedJson( 'record', { id } );
	expect( sent.status ).toBe( 'queued' );
	expect( sent.fill ).toBe( 'formats' );
	expect( sent.trigger ).toBe( 'bulk' );

	await page.getByRole( 'button', { name: 'Stop' } ).click();
	await expect( page.getByText( 'Stopped.' ) ).toBeVisible( { timeout: 15_000 } );
	await expect( count( page, 'Optimized' ) ).toHaveText( '1' );
	await expect( button ).toBeVisible();

	const back = seedJson( 'record', { id } );
	expect( back.status ).toBe( 'optimized' );
	expect( back.fill ).toBeNull();
	expect( back.error ).toBeNull();
	expect( back.result.formats ).toEqual( [ 'webp' ] );
} );

test( 'Restore all asks in the page first, then puts the optimized images back while the page is open', async ( { page } ) => {
	const { id } = seedJson( 'optimized' );
	const question = page.getByText( 'Put every optimized image back as it was uploaded?' );

	await page.goto( bulkPage );
	await page.getByLabel( 'While this page is open' ).check();

	/* Cancel takes the question away and starts nothing. */
	await page.getByRole( 'button', { name: 'Restore all' } ).click();
	await expect( question ).toBeVisible();
	await expect( page.getByRole( 'button', { name: 'Cancel' } ) ).toBeFocused();
	await page.getByRole( 'button', { name: 'Cancel' } ).click();
	await expect( question ).toBeHidden();
	expect( seedJson( 'record', { id } ).status ).toBe( 'optimized' );

	await page.getByRole( 'button', { name: 'Restore all' } ).click();

	/* Undoing a whole library's work costs the account's images to do again, so its yes is red. */
	const yes = page.locator( '.iminify-confirm' ).getByRole( 'button', { name: 'Restore all' } );
	await expect( yes ).toHaveClass( /iminify-btn--danger/ );
	await yes.click();

	/* WordPress makes every size again from the backup, which takes a few seconds. */
	await expect( page.getByText( 'Finished: the images are back as they were uploaded.' ) ).toBeVisible( { timeout: 20_000 } );
	await expect( page.getByRole( 'heading', { name: 'Library restored' } ) ).toBeVisible();
	await expect( count( page, 'Restored' ) ).toHaveText( '1' );
	expect( seedJson( 'record', { id } ).status ).toBe( 'not_optimized' );

	/* A run never takes an image someone put back, so the page doesn't call the library optimized. */
	await expect( page.getByText( 'No image is waiting to be optimized.' ) ).toBeVisible();
	await expect( page.getByText( 'Every image is optimized or on its way.' ) ).toBeHidden();
	await expect( page.getByText( '1 image was restored, and stays as it is' ) ).toBeVisible();
} );
