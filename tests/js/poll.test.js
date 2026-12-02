/**
 * Following a background export: one question at a time, stopping when it
 * is no longer running or when told.
 */

import { afterEach, beforeEach, expect, test, vi } from 'vitest';

import { poll } from '../../assets/js/exports/poll';

beforeEach( () => vi.useFakeTimers() );
afterEach( () => vi.useRealTimers() );

test( 'asks every few seconds until the run is no longer running', async () => {
	const answers = [
		{ status: 'running' },
		{ status: 'running' },
		{ status: 'ready' },
	];
	const ask = vi.fn( () => Promise.resolve( answers.shift() ) );
	const update = vi.fn();

	poll( ask, { every: 3000, update, failed: vi.fn(), win: window } );

	await vi.advanceTimersByTimeAsync( 2999 );
	expect( ask ).not.toHaveBeenCalled();

	await vi.advanceTimersByTimeAsync( 30000 );

	expect( ask ).toHaveBeenCalledTimes( 3 );
	expect( update.mock.calls.map( ( [ run ] ) => run.status ) ).toEqual( [
		'running',
		'running',
		'ready',
	] );
} );

test( 'never asks again before the last question is answered', async () => {
	let answer;
	const ask = vi.fn(
		() => new Promise( ( resolve ) => ( answer = resolve ) )
	);

	poll( ask, { every: 1000, update: vi.fn(), failed: vi.fn(), win: window } );

	await vi.advanceTimersByTimeAsync( 10000 );
	expect( ask ).toHaveBeenCalledTimes( 1 );

	answer( { status: 'running' } );
	await vi.advanceTimersByTimeAsync( 1000 );
	expect( ask ).toHaveBeenCalledTimes( 2 );
} );

test( 'stopped, it asks nothing more and ignores an answer on its way', async () => {
	let answer;
	const ask = vi.fn(
		() => new Promise( ( resolve ) => ( answer = resolve ) )
	);
	const update = vi.fn();
	const stop = poll( ask, {
		every: 1000,
		update,
		failed: vi.fn(),
		win: window,
	} );

	await vi.advanceTimersByTimeAsync( 1000 );
	stop();
	answer( { status: 'running' } );
	await vi.advanceTimersByTimeAsync( 10000 );

	expect( update ).not.toHaveBeenCalled();
	expect( ask ).toHaveBeenCalledTimes( 1 );
} );

test( 'a failure is handed on and the asking stops', async () => {
	const ask = vi.fn( () => Promise.reject( new Error( 'gone' ) ) );
	const failed = vi.fn();

	poll( ask, { every: 1000, update: vi.fn(), failed, win: window } );

	await vi.advanceTimersByTimeAsync( 10000 );

	expect( failed ).toHaveBeenCalledTimes( 1 );
	expect( ask ).toHaveBeenCalledTimes( 1 );
} );
