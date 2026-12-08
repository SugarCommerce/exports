/**
 * One export's controls: start, the batches or the background, Cancel, and
 * the file at the end.
 *
 * In the browser, each batch is a request, the next sent when the last has
 * answered, and the page warns before it is left; leaving anyway cancels
 * the export with a beacon so its half-written file is deleted at once. In
 * the background, the site writes the file on its own and the page only
 * asks how it is getting on, every few seconds while it is open.
 *
 * Which of the two is the site's decision -- a big export goes to the
 * background whether or not it was asked to -- so the script reads the
 * answer to the start, never its own guess.
 */

import { __ } from '@wordpress/i18n';

import { guardLeaving } from './leave';
import { poll } from './poll';
import { createView } from './view';
import { beacon, createAsk, friendly } from '../lib/rest';

/**
 * The event the controls fire just before they start, for the card around
 * them to add what it knows -- a report's period and filters -- to
 * `detail.args`.
 */
export const COLLECT = 'sugarcommerce-exports:collect';

/**
 * The event a card fires on the controls to start the export from a button
 * of its own -- controls drawn with `'button' => false` have none. While
 * one is running, it does nothing.
 */
export const START = 'sugarcommerce-exports:start';

/**
 * What the warning before leaving says, where a browser shows it.
 *
 * @return {string} The words.
 */
export const leaveMessage = () =>
	__(
		'An export is still running. If you leave, it stops.',
		'sugarcommerce'
	);

/**
 * Ask the card for what to start the export with.
 *
 * @param {HTMLElement} box The controls.
 * @return {Object} The arguments.
 */
export function collect( box ) {
	const detail = { export: box.dataset.sugarcommerceExports || '', args: {} };

	box.dispatchEvent(
		new window.CustomEvent( COLLECT, { bubbles: true, detail } )
	);

	return detail.args && typeof detail.args === 'object' ? detail.args : {};
}

/**
 * Wire up one set of controls.
 *
 * @param {HTMLElement} box               The controls.
 * @param {Object}      options           What it needs.
 * @param {Function}    options.apiFetch  wp.apiFetch, or a stand-in.
 * @param {Window}      options.win       The page's window.
 * @param {Navigator}   options.navigator The browser, for the beacon.
 * @param {Function}    options.navigate  Opens a download.
 * @param {number}      options.every     Milliseconds between polls.
 * @return {Object|null} The controls' own functions, for tests; null for
 *                       controls already wired by another copy.
 */
export function setupControls(
	box,
	{
		apiFetch,
		win = window,
		navigator = win.navigator,
		navigate = ( url ) => win.location.assign( url ),
		every = 5000,
	}
) {
	// Two copies of the library on one page run the same script: the
	// first to reach the controls has them.
	if ( box.dataset.exportsBound ) {
		return null;
	}

	box.dataset.exportsBound = '1';

	const settings = {
		rest: String( box.dataset.rest || '' ).replace( /\/?$/, '/' ),
		nonce: box.dataset.nonce || '',
	};
	const id = box.dataset.sugarcommerceExports || '';
	const ask = createAsk( apiFetch, settings, win.location.origin );
	const view = createView( box );

	let token = '';
	let release = () => {};
	let stopPolling = () => {};

	const settle = () => {
		release();
		release = () => {};
		stopPolling();
		stopPolling = () => {};
		token = '';
	};

	const failed = ( error ) => {
		settle();
		view.failed( friendly( error ) );
	};

	const finished = ( run ) => {
		settle();
		view.ready( run );

		// Written by this page: the file is what was asked for, so it is
		// fetched now. A background export's link waits to be pressed.
		if ( run.mode === 'browser' && run.url ) {
			navigate( run.url );
		}
	};

	const answer = ( run ) => {
		if ( run.status === 'ready' ) {
			finished( run );
		} else if ( run.status === 'failed' ) {
			settle();
			view.failed(
				run.error ||
					__(
						'The export stopped part way. Try again.',
						'sugarcommerce'
					)
			);
		} else {
			view.running( run );
		}
	};

	const batch = () => {
		const asked = token;

		ask( 'batch', { method: 'POST', json: { token: asked } } ).then(
			( run ) => {
				// Cancelled, or another started, while this was written.
				if ( asked !== token ) {
					return;
				}

				answer( run );

				if ( run.status === 'running' ) {
					batch();
				}
			},
			( error ) => {
				if ( asked === token ) {
					abandon( asked );
					failed( error );
				}
			}
		);
	};

	// A run the page stopped writing is nobody's: the site is told to
	// delete it now, and again by beacon if the page goes. Again, because
	// the page going is itself the commonest failure -- the browser aborts
	// the batch in flight before it fires `pagehide`, and a request sent
	// from here then is cancelled with the page.
	const abandon = ( asked ) => {
		ask( 'cancel', { method: 'POST', json: { token: asked } } ).catch(
			() => {}
		);

		win.addEventListener(
			'pagehide',
			() => beacon( navigator, settings, asked, win.location.origin ),
			{ once: true }
		);
	};

	const inBrowser = ( run ) => {
		token = run.token;
		view.running( run );

		const leaving = run.token;

		release = guardLeaving( win, {
			message: leaveMessage(),
			leave: () => {
				beacon( navigator, settings, leaving, win.location.origin );

				// Shown again from the back-forward cache, the page says
				// what is true: the export was cancelled as it was left.
				settle();
				view.idle();
			},
		} );

		batch();
	};

	const inBackground = ( run ) => {
		token = run.token;
		answer( run );

		if ( run.status !== 'running' ) {
			return;
		}

		const asked = run.token;

		stopPolling = poll(
			() => ask( 'status', { params: { token: asked } } ),
			{
				every,
				win,
				update: ( latest ) => {
					if ( asked === token ) {
						answer( latest );
					}
				},
				failed: ( error ) => {
					if ( asked === token ) {
						failed( error );
					}
				},
			}
		);
	};

	const start = () => {
		if ( token ) {
			return;
		}

		const choice = view.parts.choice
			? view.parts.choice.querySelector( 'input' )
			: null;

		view.starting();

		// Something to cancel from the moment it is asked for.
		token = 'starting';

		ask( 'start', {
			method: 'POST',
			json: {
				export: id,
				args: collect( box ),
				background: !! ( choice && choice.checked ),
			},
		} ).then(
			( run ) => {
				// Cancelled before the site answered: it has started one
				// all the same, and is told to stop it.
				if ( token !== 'starting' ) {
					ask( 'cancel', {
						method: 'POST',
						json: { token: run.token },
					} ).catch( () => {} );

					return;
				}

				if ( run.mode === 'background' ) {
					inBackground( run );
				} else {
					inBrowser( run );
				}
			},
			( error ) => {
				if ( token === 'starting' ) {
					failed( error );
				}
			}
		);
	};

	const cancel = () => {
		const asked = token;

		if ( ! asked ) {
			return;
		}

		settle();

		if ( asked === 'starting' ) {
			view.idle();
			return;
		}

		view.cancelling();

		ask( 'cancel', { method: 'POST', json: { token: asked } } ).then(
			() => view.idle(),
			( error ) => view.failed( friendly( error ) )
		);
	};

	if ( view.parts.start ) {
		view.parts.start.addEventListener( 'click', ( event ) => {
			event.preventDefault();
			start();
		} );
	}

	box.addEventListener( START, start );

	if ( view.parts.cancel ) {
		view.parts.cancel.addEventListener( 'click', ( event ) => {
			event.preventDefault();
			cancel();
		} );
	}

	// A background export this person already has: carried on showing
	// where it has got to, or its link if it is done.
	if ( box.dataset.run ) {
		let run = null;

		try {
			run = JSON.parse( box.dataset.run );
		} catch {
			run = null;
		}

		if ( run && run.token && run.status === 'ready' ) {
			view.ready( run );
		} else if ( run && run.token ) {
			inBackground( run );
		}
	}

	return { start, cancel, token: () => token };
}
