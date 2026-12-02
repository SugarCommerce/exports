/**
 * Export controls.
 *
 * Every set of controls on the page (`[data-sugarcommerce-exports]`, drawn
 * by Controls.php) is wired up once the page is ready. The markup is the
 * server's; this starts the export, writes it a batch at a time or follows
 * it in the background, and hands over the file.
 *
 * Loaded by Controls::enqueue() under the copy's handle
 * (Runtime::handle()), in the footer.
 */

import apiFetch from '@wordpress/api-fetch';
import domReady from '@wordpress/dom-ready';

import { setupControls } from './exports/controls';

domReady( () => {
	document
		.querySelectorAll( '[data-sugarcommerce-exports]' )
		.forEach( ( box ) => setupControls( box, { apiFetch } ) );
} );
