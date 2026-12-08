/**
 * One export's controls: a browser export from start to file, Cancel, the
 * warning and the beacon on leaving, and a background export followed by
 * polling.
 */

import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';

import {
	COLLECT,
	START,
	setupControls,
} from '../../assets/js/exports/controls';
import { draw, REST, run, settle, shows, site } from './support';

/**
 * A window to hand the controls: jsdom's, with the leaving events and the
 * timers it really has, and a beacon that writes down what it sent.
 *
 * @return {Object} The window, its navigator and what navigate() was given.
 */
function browser() {
	const beacons = [];
	const opened = [];

	return {
		win: window,
		navigator: {
			sendBeacon: vi.fn( ( url, body ) => {
				beacons.push( { url, token: body.get( 'token' ) } );
				return true;
			} ),
		},
		navigate: ( url ) => opened.push( url ),
		beacons,
		opened,
	};
}

/**
 * Fire beforeunload as a browser does, and say whether the page asked to
 * stay.
 *
 * @return {boolean} Whether leaving was questioned.
 */
function leave() {
	const event = new window.Event( 'beforeunload', { cancelable: true } );

	window.dispatchEvent( event );

	return event.defaultPrevented;
}

let page;

beforeEach( () => {
	vi.useFakeTimers();
	page = browser();
} );

afterEach( () => {
	// Whatever a test left listening is let go by leaving for real.
	window.dispatchEvent( new window.Event( 'pagehide' ) );
	vi.useRealTimers();
	document.body.innerHTML = '';
} );

describe( 'an export in the browser', () => {
	test( 'starts, writes batch after batch, and opens the file', async () => {
		const box = draw();
		const apiFetch = site( {
			start: [ run() ],
			batch: [
				run( { done: 10, percent: 40, progress: 'Exporting 10 / 25' } ),
				run( { done: 20, percent: 80, progress: 'Exporting 20 / 25' } ),
				run( {
					status: 'ready',
					done: 25,
					percent: 100,
					summary: '25 rows, 1.2 KB',
					url: 'https://example.test/wp-admin/admin-post.php?signed',
				} ),
			],
		} );

		document
			.querySelector( '.reports-export-card' )
			.addEventListener( COLLECT, ( event ) => {
				event.detail.args.date_preset = 'last_30';
			} );

		setupControls( box, { apiFetch, ...page } );
		box.querySelector( '.sugarcommerce-exports-start' ).click();

		expect( shows( box ) ).toMatchObject( { bar: true, start: false } );

		await settle();

		expect( apiFetch.asked.map( ( asked ) => asked.path ) ).toEqual( [
			'start',
			'batch',
			'batch',
			'batch',
		] );
		expect( apiFetch.asked[ 0 ].body ).toEqual( {
			export: 'shop-orders',
			args: { date_preset: 'last_30' },
			background: false,
		} );
		expect( apiFetch.asked[ 1 ].body ).toEqual( { token: run().token } );
		expect( page.opened ).toEqual( [
			'https://example.test/wp-admin/admin-post.php?signed',
		] );
		expect( shows( box ) ).toMatchObject( {
			ready: true,
			summary: '25 rows, 1.2 KB',
			start: true,
			cancel: false,
		} );
		expect( leave() ).toBe( false );
	} );

	test( 'with no button of its own, is started by the card, once', async () => {
		const box = draw( { button: false } );
		const apiFetch = site( {
			start: [ run() ],
			batch: [
				run( { done: 10, percent: 40 } ),
				new Promise( () => {} ),
			],
		} );

		setupControls( box, { apiFetch, ...page } );

		expect( box.querySelector( '.sugarcommerce-exports-start' ) ).toBe(
			null
		);

		box.dispatchEvent( new window.CustomEvent( START ) );

		expect( shows( box ) ).toMatchObject( { bar: true, start: null } );

		await settle();

		// Asked again while it runs: the one it has carries on.
		box.dispatchEvent( new window.CustomEvent( START ) );
		await settle();

		expect(
			apiFetch.asked.filter( ( asked ) => asked.path === 'start' )
		).toHaveLength( 1 );
		expect( shows( box ) ).toMatchObject( { cancel: true } );
	} );

	test( 'shows the line the server wrote, numbers and all', async () => {
		const box = draw();
		let answer;
		const apiFetch = site( {
			start: [ run() ],
			batch: [ new Promise( ( resolve ) => ( answer = resolve ) ) ],
		} );

		apiFetch.mockImplementationOnce( () => Promise.resolve( run() ) );
		apiFetch.mockImplementationOnce(
			() => new Promise( ( resolve ) => ( answer = resolve ) )
		);

		setupControls( box, { apiFetch, ...page } );
		box.querySelector( '.sugarcommerce-exports-start' ).click();
		await settle();

		answer(
			run( {
				done: 120000,
				total: 508738,
				percent: 23,
				progress: 'Exporting 120.000 / 508.738',
			} )
		);
		apiFetch.mockImplementation( () => new Promise( () => {} ) );
		await settle();

		expect( shows( box ) ).toMatchObject( {
			label: 'Exporting 120.000 / 508.738',
			percent: '23%',
			cancel: true,
			note: false,
		} );
	} );

	test( 'warns before the page is left while it runs', async () => {
		const box = draw();
		const apiFetch = site( { start: [ run() ] } );

		apiFetch.mockImplementationOnce( () => Promise.resolve( run() ) );
		apiFetch.mockImplementation( () => new Promise( () => {} ) );

		expect( leave() ).toBe( false );

		setupControls( box, { apiFetch, ...page } );
		box.querySelector( '.sugarcommerce-exports-start' ).click();
		await settle();

		expect( leave() ).toBe( true );
	} );

	test( 'leaving anyway cancels it with a beacon, once', async () => {
		const box = draw();
		const apiFetch = vi.fn();

		apiFetch.mockImplementationOnce( () => Promise.resolve( run() ) );
		apiFetch.mockImplementation( () => new Promise( () => {} ) );

		setupControls( box, { apiFetch, ...page } );
		box.querySelector( '.sugarcommerce-exports-start' ).click();
		await settle();

		window.dispatchEvent( new window.Event( 'pagehide' ) );
		window.dispatchEvent( new window.Event( 'pagehide' ) );

		expect( page.beacons ).toEqual( [
			{ url: REST + 'cancel?_wpnonce=n0nce', token: run().token },
		] );
	} );

	test( 'a batch the page abandons -- aborted as it goes -- still cancels by beacon', async () => {
		const box = draw();
		const apiFetch = vi.fn( ( request ) => {
			if ( request.url.endsWith( '/start' ) ) {
				return Promise.resolve( run() );
			}

			// What the browser does to a fetch in flight as the page
			// unloads, before it fires pagehide.
			return Promise.reject( {
				code: 'fetch_error',
				message: 'You are probably offline.',
			} );
		} );

		setupControls( box, { apiFetch, ...page } );
		box.querySelector( '.sugarcommerce-exports-start' ).click();
		await settle();

		const cancel = apiFetch.mock.calls.filter( ( [ request ] ) =>
			request.url.endsWith( '/cancel' )
		);

		expect( cancel ).toHaveLength( 1 );

		window.dispatchEvent( new window.Event( 'pagehide' ) );

		expect( page.beacons ).toEqual( [
			{ url: REST + 'cancel?_wpnonce=n0nce', token: run().token },
		] );
	} );

	test( 'Cancel stops the batches, tells the site, and stops warning', async () => {
		const box = draw();
		let answer;
		const apiFetch = vi.fn( ( request ) => {
			if ( request.url.endsWith( '/start' ) ) {
				return Promise.resolve( run() );
			}

			if ( request.url.endsWith( '/cancel' ) ) {
				return Promise.resolve( { cancelled: true } );
			}

			return new Promise( ( resolve ) => ( answer = resolve ) );
		} );

		setupControls( box, { apiFetch, ...page } );
		box.querySelector( '.sugarcommerce-exports-start' ).click();
		await settle();

		box.querySelector( '.sugarcommerce-exports-cancel' ).click();
		await settle();

		const cancel = apiFetch.mock.calls.find( ( [ request ] ) =>
			request.url.endsWith( '/cancel' )
		);

		expect( JSON.parse( cancel[ 0 ].body ) ).toEqual( {
			token: run().token,
		} );
		expect( leave() ).toBe( false );

		// The batch that was being written answers after the cancel, and
		// nothing more is asked.
		const before = apiFetch.mock.calls.length;
		answer( run( { done: 10, percent: 40 } ) );
		await settle();

		expect( apiFetch.mock.calls.length ).toBe( before );
		expect( shows( box ) ).toMatchObject( {
			bar: false,
			cancel: false,
			start: true,
			error: '',
		} );

		window.dispatchEvent( new window.Event( 'pagehide' ) );
		expect( page.beacons ).toEqual( [] );
	} );

	test( 'a refusal says why, and stops warning', async () => {
		const box = draw();
		const apiFetch = site( {
			start: [ run() ],
			batch: [
				{
					code: 'export_unreadable',
					message: 'The export could not be read.',
				},
			],
		} );

		setupControls( box, { apiFetch, ...page } );
		box.querySelector( '.sugarcommerce-exports-start' ).click();
		await settle();

		expect( shows( box ) ).toMatchObject( {
			error: 'The export could not be read.',
			start: true,
			bar: false,
		} );
		expect( leave() ).toBe( false );
	} );
} );

describe( 'an export in the background', () => {
	const background = ( changes ) =>
		run( { mode: 'background', total: 508738, ...changes } );

	test( 'is asked for with the choice, and followed every few seconds', async () => {
		const box = draw( { background: true } );
		const apiFetch = site( {
			start: [ background( { progress: 'Exporting 0 / 508,738' } ) ],
			status: [
				background( {
					done: 120000,
					percent: 23,
					progress: 'Exporting 120,000 / 508,738',
				} ),
				background( {
					status: 'ready',
					percent: 100,
					summary: '508,738 rows, 96 MB',
					until: 'The link works once, until 9 December 2026 14:30.',
					url: 'https://example.test/wp-admin/admin-post.php?signed',
				} ),
			],
		} );

		box.querySelector( '.sugarcommerce-exports-background-input' ).checked =
			true;

		setupControls( box, { apiFetch, ...page, every: 5000 } );
		box.querySelector( '.sugarcommerce-exports-start' ).click();
		await settle();

		expect( apiFetch.asked[ 0 ].body.background ).toBe( true );
		expect( shows( box ) ).toMatchObject( {
			note: true,
			cancel: true,
			label: 'Exporting 0 / 508,738',
		} );
		expect( leave() ).toBe( false );

		await vi.advanceTimersByTimeAsync( 4999 );
		expect( apiFetch.asked ).toHaveLength( 1 );

		await vi.advanceTimersByTimeAsync( 1 );
		await settle();

		expect( apiFetch.asked[ 1 ] ).toMatchObject( {
			path: 'status',
			method: 'GET',
			params: { token: run().token },
		} );
		expect( shows( box ) ).toMatchObject( {
			label: 'Exporting 120,000 / 508,738',
			percent: '23%',
		} );

		await vi.advanceTimersByTimeAsync( 5000 );
		await settle();

		expect( shows( box ) ).toMatchObject( {
			ready: true,
			summary: '508,738 rows, 96 MB',
			link: 'https://example.test/wp-admin/admin-post.php?signed',
		} );
		expect( page.opened ).toEqual( [] );

		await vi.advanceTimersByTimeAsync( 60000 );
		expect( apiFetch.asked ).toHaveLength( 3 );
	} );

	test( 'sent there by the site, unasked, it says what the site says about it', async () => {
		const box = draw();
		const apiFetch = site( {
			start: [
				background( {
					progress: 'Exporting 0 / 48,213',
					note: 'This one’s big (48,213 orders), so we’ll email it to you.',
				} ),
			],
			status: [ background() ],
		} );

		setupControls( box, { apiFetch, ...page, every: 5000 } );
		box.querySelector( '.sugarcommerce-exports-start' ).click();
		await settle();

		expect( apiFetch.asked[ 0 ].body.background ).toBe( false );
		expect( shows( box ) ).toMatchObject( { note: true, cancel: true } );
		expect(
			box.querySelector( '.sugarcommerce-exports-note' ).textContent
		).toBe( 'This one’s big (48,213 orders), so we’ll email it to you.' );
	} );

	test( 'a run already going when the page opens is followed', async () => {
		const box = draw( {
			background: true,
			run: background( {
				done: 50000,
				percent: 9,
				progress: 'Exporting 50,000 / 508,738',
			} ),
		} );
		const apiFetch = site( { status: [ background( { percent: 10 } ) ] } );

		setupControls( box, { apiFetch, ...page, every: 5000 } );

		expect( shows( box ) ).toMatchObject( {
			bar: true,
			cancel: true,
			label: 'Exporting 50,000 / 508,738',
		} );

		await vi.advanceTimersByTimeAsync( 5000 );
		await settle();

		expect( apiFetch.asked.map( ( asked ) => asked.path ) ).toEqual( [
			'status',
		] );
	} );

	test( 'Cancel stops the polling', async () => {
		const box = draw( {
			background: true,
			run: background(),
		} );
		const apiFetch = site( {
			status: [ background() ],
			cancel: [ { cancelled: true } ],
		} );

		setupControls( box, { apiFetch, ...page, every: 5000 } );
		box.querySelector( '.sugarcommerce-exports-cancel' ).click();
		await settle();

		await vi.advanceTimersByTimeAsync( 60000 );

		expect( apiFetch.asked.map( ( asked ) => asked.path ) ).toEqual( [
			'cancel',
		] );
		expect( shows( box ) ).toMatchObject( { bar: false, start: true } );
	} );

	test( 'a run given up is said', async () => {
		const box = draw( { background: true, run: background() } );
		const apiFetch = site( {
			status: [
				background( {
					status: 'failed',
					error: 'The database went away.',
				} ),
			],
		} );

		setupControls( box, { apiFetch, ...page, every: 5000 } );
		await vi.advanceTimersByTimeAsync( 5000 );
		await settle();

		expect( shows( box ).error ).toBe( 'The database went away.' );

		await vi.advanceTimersByTimeAsync( 60000 );
		expect( apiFetch.asked ).toHaveLength( 1 );
	} );

	test( 'a run that is ready shows its link, and is not fetched', () => {
		const box = draw( {
			background: true,
			run: background( {
				status: 'ready',
				summary: '508,738 rows, 96 MB',
				url: 'https://example.test/signed',
			} ),
		} );

		setupControls( box, { apiFetch: vi.fn(), ...page } );

		expect( shows( box ) ).toMatchObject( {
			ready: true,
			link: 'https://example.test/signed',
			start: true,
		} );
		expect( page.opened ).toEqual( [] );
	} );
} );

test( 'controls another copy already wired are left to it', () => {
	const box = draw();

	expect( setupControls( box, { apiFetch: vi.fn(), ...page } ) ).not.toBe(
		null
	);
	expect( setupControls( box, { apiFetch: vi.fn(), ...page } ) ).toBe( null );
} );
