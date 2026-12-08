/**
 * Export controls.
 *
 * Every set of controls on the page (`[data-sugarcommerce-exports]`, drawn
 * by Controls.php) is wired up once the page is ready. The markup is the
 * server's; this starts the export, writes it a batch at a time or follows
 * it in the background, and hands over the file. A button elsewhere opens
 * a panel of controls and starts them (exports/panel.js).
 *
 * Loaded by Controls::enqueue() under the copy's handle
 * (Runtime::handle()), in the footer.
 */

import apiFetch from '@wordpress/api-fetch';
import domReady from '@wordpress/dom-ready';

import { setupControls } from './exports/controls';
import { setupPanels } from './exports/panel';

domReady( () => {
	document
		.querySelectorAll( '[data-sugarcommerce-exports]' )
		.forEach( ( box ) => setupControls( box, { apiFetch } ) );

	setupPanels( document );
} );
