/**
 * Leaving a page that is writing an export: the warning, and what happens
 * if they leave anyway.
 */

import { describe, expect, test, vi } from 'vitest';

import { guardLeaving } from '../../assets/js/exports/leave';
import { leaveMessage } from '../../assets/js/exports/controls';

/**
 * A window that keeps its listeners where a test can fire them.
 *
 * @return {Object} The window.
 */
function fakeWindow() {
	const listeners = {};

	return {
		listeners,
		addEventListener: ( type, listener ) => {
			( listeners[ type ] = listeners[ type ] || [] ).push( listener );
		},
		removeEventListener: ( type, listener ) => {
			listeners[ type ] = ( listeners[ type ] || [] ).filter(
				( added ) => added !== listener
			);
		},
		fire( type, event = {} ) {
			( listeners[ type ] || [] )
				.slice()
				.forEach( ( listener ) => listener( event ) );

			return event;
		},
	};
}

describe( 'the warning before leaving', () => {
	test( 'asks the browser to question it, in the words it was given', () => {
		const win = fakeWindow();
		const event = { preventDefault: vi.fn() };

		guardLeaving( win, { message: leaveMessage(), leave: vi.fn() } );
		win.fire( 'beforeunload', event );

		expect( event.preventDefault ).toHaveBeenCalled();
		expect( event.returnValue ).toBe(
			'An export is still running. If you leave, it stops.'
		);
	} );

	test( 'leaving anyway is handed on once, and the warning goes', () => {
		const win = fakeWindow();
		const leave = vi.fn();

		guardLeaving( win, { message: 'm', leave } );
		win.fire( 'pagehide' );
		win.fire( 'pagehide' );

		expect( leave ).toHaveBeenCalledTimes( 1 );
		expect( win.listeners.beforeunload ).toEqual( [] );
	} );

	test( 'released, it neither warns nor hands anything on', () => {
		const win = fakeWindow();
		const leave = vi.fn();
		const event = { preventDefault: vi.fn() };

		guardLeaving( win, { message: 'm', leave } )();
		win.fire( 'beforeunload', event );
		win.fire( 'pagehide' );

		expect( event.preventDefault ).not.toHaveBeenCalled();
		expect( leave ).not.toHaveBeenCalled();
	} );
} );
