/**
 * An export started from a button elsewhere: the button shows its panel
 * and starts the controls in it, the controls are handed the panel's
 * filters as they start, and a panel whose export is already running shows
 * as the page opens.
 */

import { afterEach, describe, expect, test, vi } from 'vitest';

import { COLLECT, START } from '../../assets/js/exports/controls';
import { filtersOf, setupPanels } from '../../assets/js/exports/panel';

/**
 * A heading's button and the panel it opens.
 *
 * @param {string} run The controls' `data-run`: '' for none.
 * @return {Document} The page, wired.
 */
function page( run = '' ) {
	const doc = document.implementation.createHTMLDocument( 'log' );

	doc.body.innerHTML =
		'<h1>Activity <button type="button" class="page-title-action sugarcommerce-exports-trigger" aria-controls="log-export">Export CSV</button></h1>' +
		'<div id="log-export" class="sugarcommerce-exports-panel" data-filters=\'{"type":"login","period":"last_30"}\' hidden>' +
		`<div data-sugarcommerce-exports="activity" data-run='${ run }'></div></div>`;

	setupPanels( doc );

	return doc;
}

afterEach( () => {
	vi.restoreAllMocks();
} );

describe( 'a panel of export controls', () => {
	test( 'its button shows it and starts the export', () => {
		const doc = page();
		const panel = doc.getElementById( 'log-export' );
		const started = vi.fn();

		panel
			.querySelector( '[data-sugarcommerce-exports]' )
			.addEventListener( START, started );

		const click = new window.MouseEvent( 'click', {
			bubbles: true,
			cancelable: true,
		} );

		doc.querySelector( '.sugarcommerce-exports-trigger' ).dispatchEvent(
			click
		);

		expect( panel.hidden ).toBe( false );
		expect( started ).toHaveBeenCalledTimes( 1 );
		expect( click.defaultPrevented ).toBe( true );
	} );

	test( 'the controls start with the panel’s filters', () => {
		const doc = page();
		const detail = { export: 'activity', args: { other: 1 } };

		doc.querySelector( '[data-sugarcommerce-exports]' ).dispatchEvent(
			new window.CustomEvent( COLLECT, { bubbles: true, detail } )
		);

		expect( detail.args ).toEqual( {
			other: 1,
			filters: { type: 'login', period: 'last_30' },
		} );
	} );

	test( 'one being written shows as the page opens', () => {
		expect( page().getElementById( 'log-export' ).hidden ).toBe( true );
		expect(
			page( '{"id":"r1"}' ).getElementById( 'log-export' ).hidden
		).toBe( false );
	} );

	test( 'filters that are not an object are none', () => {
		const panel = document.createElement( 'div' );

		panel.dataset.filters = 'not json';
		expect( filtersOf( panel ) ).toEqual( {} );

		panel.dataset.filters = '7';
		expect( filtersOf( panel ) ).toEqual( {} );
	} );
} );
