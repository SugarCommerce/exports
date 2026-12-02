/**
 * Requests go through wp.apiFetch with the nonce; the beacon carries the
 * nonce in the address, because it cannot carry a header.
 */

import { expect, test, vi } from 'vitest';

import { beacon, createAsk, friendly } from '../../assets/js/lib/rest';

const REST = 'https://example.test/wp-json/sugarcommerce-exports/v1/';

test( 'a request carries the nonce and its JSON', async () => {
	const apiFetch = vi.fn( () => Promise.resolve( { ok: 1 } ) );

	await createAsk( apiFetch, { rest: REST, nonce: 'n0nce' } )( 'start', {
		method: 'POST',
		json: { export: 'orders' },
	} );

	expect( apiFetch ).toHaveBeenCalledWith( {
		url: REST + 'start',
		method: 'POST',
		headers: { 'X-WP-Nonce': 'n0nce', 'Content-Type': 'application/json' },
		parse: true,
		body: '{"export":"orders"}',
	} );
} );

test( 'a refusal is said in the server’s words', async () => {
	const apiFetch = vi.fn( () =>
		Promise.reject( {
			code: 'export_empty',
			message: 'There is nothing to export.',
		} )
	);

	const error = await createAsk( apiFetch, { rest: REST, nonce: 'n' } )(
		'start'
	).catch( ( failed ) => failed );

	expect( friendly( error ) ).toBe( 'There is nothing to export.' );
} );

test( 'the beacon posts the token, with the nonce in the address', () => {
	const sent = [];
	const navigator = {
		sendBeacon: ( url, body ) => {
			sent.push( [ url, body.get( 'token' ) ] );
			return true;
		},
	};

	expect( beacon( navigator, { rest: REST, nonce: 'n0nce' }, 'abc' ) ).toBe(
		true
	);
	expect( sent ).toEqual( [ [ REST + 'cancel?_wpnonce=n0nce', 'abc' ] ] );
} );

test( 'a browser without a beacon is not asked', () => {
	expect( beacon( {}, { rest: REST, nonce: 'n' }, 'abc' ) ).toBe( false );
} );

test( 'a message of markup -- core’s critical error -- is said plainly', async () => {
	const apiFetch = vi.fn( () =>
		Promise.reject( {
			code: 'internal_server_error',
			message: '<p>There has been a critical error on this website.</p>',
		} )
	);

	const error = await createAsk( apiFetch, { rest: REST, nonce: 'n' } )(
		'start'
	).catch( ( failed ) => failed );

	expect( friendly( error ) ).toBe(
		'Something went wrong on the server. Try again, and if it keeps happening, ask whoever looks after your site.'
	);
} );
