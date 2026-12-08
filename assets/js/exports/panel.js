/**
 * An export started from a button elsewhere (Controls::trigger()), whose
 * controls sit in a panel (Controls::panel()) hidden until there is
 * something to show.
 *
 * The button shows its panel and starts the export -- unless one is being
 * written already, when the panel shows how far it has got. As the controls
 * start they ask what to start with; the panel says: the filters it was
 * drawn with. A panel whose export started earlier and is still being
 * written in the background, or is ready, shows as the page opens.
 */

import { COLLECT, START } from './controls';

/**
 * The filters a panel carries.
 *
 * @param {HTMLElement} panel The panel.
 * @return {Object} Filter => value.
 */
export function filtersOf( panel ) {
	try {
		const filters = JSON.parse( panel.dataset.filters || '{}' );

		return filters && typeof filters === 'object' ? filters : {};
	} catch {
		return {};
	}
}

/**
 * Wire the buttons and panels on a page.
 *
 * @param {Document} doc The page.
 */
export function setupPanels( doc ) {
	doc.addEventListener( 'click', ( event ) => {
		const button = event.target.closest?.(
			'.sugarcommerce-exports-trigger'
		);
		const panel =
			button &&
			doc.getElementById( button.getAttribute( 'aria-controls' ) );

		if ( ! panel ) {
			return;
		}

		event.preventDefault();
		panel.hidden = false;
		panel
			.querySelector( '[data-sugarcommerce-exports]' )
			?.dispatchEvent( new window.CustomEvent( START ) );
	} );

	doc.addEventListener( COLLECT, ( event ) => {
		const panel = event.target.closest?.( '.sugarcommerce-exports-panel' );
		const args = event.detail && event.detail.args;

		if ( panel && args ) {
			args.filters = filtersOf( panel );
		}
	} );

	doc.querySelectorAll( '.sugarcommerce-exports-panel' ).forEach(
		( panel ) => {
			if ( panel.querySelector( '[data-run]' )?.dataset.run ) {
				panel.hidden = false;
			}
		}
	);
}
