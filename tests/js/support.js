/**
 * The controls as Controls.php draws them, and a site that answers.
 */

import { vi } from 'vitest';

export const REST = 'https://example.test/wp-json/sugarcommerce-exports/v1/';

/**
 * Draw one set of controls.
 *
 * @param {Object}  options            What to draw.
 * @param {boolean} options.background Whether the choice is there.
 * @param {Object=} options.run        A run the person already has.
 * @param {boolean} options.button     Whether the controls have a start
 *                                     button of their own.
 * @return {HTMLElement} The controls.
 */
export function draw( { background = false, run, button = true } = {} ) {
	document.body.innerHTML = `<div class="reports-export-card">
		<div class="sugarcommerce-exports" data-sugarcommerce-exports="shop-orders"
			data-rest="${ REST }" data-nonce="n0nce" data-background="${ background ? 1 : 0 }"
			data-run="">
			<div class="sugarcommerce-exports-progress" hidden>
				<div class="sugarcommerce-exports-bar" role="progressbar" aria-valuenow="0"><div class="sugarcommerce-exports-fill"></div></div>
				<div class="sugarcommerce-exports-info"><span class="sugarcommerce-exports-label"></span><span class="sugarcommerce-exports-percent"></span></div>
				<p class="sugarcommerce-exports-note" hidden>This carries on if you close the page.</p>
			</div>
			<div class="sugarcommerce-exports-ready" hidden>
				<p class="sugarcommerce-exports-ready-text"><span class="sugarcommerce-exports-summary"></span> <a class="sugarcommerce-exports-download" href="">Download</a></p>
				<p class="sugarcommerce-exports-until"></p>
			</div>
			<p class="sugarcommerce-exports-error" hidden></p>
			${
				background
					? '<label class="sugarcommerce-exports-background"><input type="checkbox" class="sugarcommerce-exports-background-input"> Email me</label>'
					: ''
			}
			<div class="sugarcommerce-exports-actions">
				${
					button
						? '<button type="button" class="button sugarcommerce-exports-start" data-text="Export CSV"><span class="button-text">Export CSV</span></button>'
						: ''
				}
				<button type="button" class="button sugarcommerce-exports-cancel" hidden>Cancel</button>
			</div>
		</div>
	</div>`;

	const box = document.querySelector( '.sugarcommerce-exports' );

	if ( run ) {
		box.dataset.run = JSON.stringify( run );
	}

	return box;
}

/**
 * A run, as the site describes one.
 *
 * @param {Object} changes What differs.
 * @return {Object} The run.
 */
export const run = ( changes = {} ) => ( {
	token: '11111111-1111-4111-8111-111111111111',
	export: 'shop-orders',
	mode: 'browser',
	status: 'running',
	done: 0,
	total: 25,
	percent: 0,
	progress: 'Exporting 0 / 25',
	summary: '',
	until: '',
	url: '',
	error: '',
	...changes,
} );

/**
 * A site: each path answers from a list, in turn, and every request is
 * written down.
 *
 * @param {Object} answers Path => list of answers (an Error rejects).
 * @return {Function} apiFetch, with `.asked`.
 */
export function site( answers ) {
	const asked = [];

	const apiFetch = vi.fn( ( request ) => {
		const url = new URL( request.url );
		const path = url.pathname.replace( /^.*\/v1\//, '' );

		asked.push( {
			path,
			method: request.method,
			body: request.body ? JSON.parse( request.body ) : null,
			params: Object.fromEntries( url.searchParams ),
		} );

		const list = answers[ path ] || [];
		const answer = list.length > 1 ? list.shift() : list[ 0 ];

		return answer instanceof Error || ( answer && answer.code )
			? Promise.reject( answer )
			: Promise.resolve( answer );
	} );

	apiFetch.asked = asked;

	return apiFetch;
}

/**
 * Let every promise that can settle, settle.
 *
 * @return {Promise} Settled.
 */
export const settle = async () => {
	for ( let i = 0; i < 20; i++ ) {
		await Promise.resolve();
	}
};

/**
 * What the controls show.
 *
 * @param {HTMLElement} box The controls.
 * @return {Object} The parts that matter.
 */
export function shows( box ) {
	const part = ( name ) =>
		box.querySelector( '.sugarcommerce-exports-' + name );

	return {
		bar: ! part( 'progress' ).hidden,
		label: part( 'label' ).textContent,
		percent: part( 'percent' ).textContent,
		note: ! part( 'note' ).hidden,
		ready: ! part( 'ready' ).hidden,
		summary: part( 'summary' ).textContent,
		link: part( 'download' ).getAttribute( 'href' ),
		error: part( 'error' ).hidden ? '' : part( 'error' ).textContent,
		start: part( 'start' ) ? ! part( 'start' ).disabled : null,
		cancel: ! part( 'cancel' ).hidden,
	};
}
